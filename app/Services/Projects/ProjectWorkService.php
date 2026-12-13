<?php

namespace App\Services\Projects;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProjectWorkService
{
    public function __construct(
        private readonly ProjectAccess $access,
        private readonly OrganizationAudit $audit,
        private readonly NotificationPublisher $notifications,
    ) {}

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addMilestone(User $actor, int $projectId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $project);
            $this->writable($project);
            $this->validProjectDate($project, $data['due_on'] ?? null, 'due_on');
            if (DB::table('project_milestones')->where('project_id', $projectId)
                ->where('sequence_number', $data['sequence_number'])->exists()) {
                throw ValidationException::withMessages(['sequence_number' => 'Milestone sequence is already used.']);
            }
            $now = CarbonImmutable::now('UTC');
            $id = DB::table('project_milestones')->insertGetId([
                'project_id' => $projectId, 'sequence_number' => $data['sequence_number'],
                'title' => $data['title'], 'description' => $data['description'] ?? null,
                'due_on' => $data['due_on'] ?? null, 'status' => 'planned',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.milestone.created', 'project_milestone', $id, null,
                ['project_id' => $projectId, 'sequence_number' => $data['sequence_number']]);

            return (array) DB::table('project_milestones')->where('id', $id)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function changeMilestoneStatus(User $actor, int $projectId, int $milestoneId, string $status): array
    {
        $allowed = ['planned' => ['in_progress', 'on_hold', 'cancelled'],
            'in_progress' => ['completed', 'on_hold'], 'on_hold' => ['in_progress', 'cancelled']];

        return DB::transaction(function () use ($actor, $projectId, $milestoneId, $status, $allowed): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $project);
            $this->writable($project);
            $milestone = DB::table('project_milestones')->where('project_id', $projectId)
                ->where('id', $milestoneId)->lockForUpdate()->first();
            abort_if($milestone === null, 404);
            if (! in_array($status, $allowed[$milestone->status] ?? [], true)) {
                throw new ConflictHttpException('This milestone transition is not allowed.');
            }
            if ($status === 'completed' && DB::table('project_tasks')->where('milestone_id', $milestoneId)
                ->where('project_id', $projectId)->where('status', '!=', 'completed')->exists()) {
                throw new ConflictHttpException('Complete linked tasks before this milestone.');
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('project_milestones')->where('id', $milestoneId)->update([
                'status' => $status, 'completed_at_utc' => $status === 'completed' ? $now : null,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.milestone.status.changed', 'project_milestone', $milestoneId,
                ['status' => $milestone->status], ['status' => $status]);

            return (array) DB::table('project_milestones')->where('id', $milestoneId)->first();
        }, 3);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createTask(User $actor, int $projectId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            abort_unless($this->access->allowed($actor, 'projects.tasks.manage'), 403);
            $teamId = isset($data['assigned_team_id']) ? (int) $data['assigned_team_id'] : null;
            abort_unless($this->access->canManage($actor, $project)
                || ($teamId !== null && $this->access->canManageTeam($actor, $project, $teamId)), 403);
            $this->validProjectDate($project, $data['starts_on'] ?? null, 'starts_on');
            $this->validProjectDate($project, $data['due_on'] ?? null, 'due_on');
            if (isset($data['starts_on'], $data['due_on']) && $data['due_on'] < $data['starts_on']) {
                throw ValidationException::withMessages(['due_on' => 'Deadline must follow start date.']);
            }
            if (isset($data['milestone_id'])) {
                $milestone = DB::table('project_milestones')
                    ->where('id', $data['milestone_id'])->where('project_id', $projectId)->first();
                if ($milestone === null) {
                    throw ValidationException::withMessages(['milestone_id' => 'Choose a milestone in this project.']);
                }
                if ($milestone->due_on !== null && isset($data['due_on']) && $data['due_on'] > $milestone->due_on) {
                    throw ValidationException::withMessages(['due_on' => 'Task deadline cannot exceed milestone deadline.']);
                }
            }
            if (isset($data['parent_task_id']) && ! DB::table('project_tasks')
                ->where('id', $data['parent_task_id'])->where('project_id', $projectId)->exists()) {
                throw ValidationException::withMessages(['parent_task_id' => 'Choose a parent task in this project.']);
            }
            $employeeId = isset($data['assigned_employee_id']) ? (int) $data['assigned_employee_id'] : null;
            if ($employeeId !== null) {
                $this->requireCurrentMember($projectId, $employeeId, $teamId);
            } elseif ($teamId !== null && ! DB::table('project_members')->where('project_id', $projectId)
                ->where('team_id', $teamId)->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from_utc', '<=', CarbonImmutable::now('UTC'))
                ->where(fn ($q) => $q->whereNull('effective_to_utc')
                    ->orWhere('effective_to_utc', '>', CarbonImmutable::now('UTC')))->exists()) {
                throw ValidationException::withMessages(['assigned_team_id' => 'Choose an active team on this project.']);
            }
            if (isset($data['task_code']) && DB::table('project_tasks')->where('project_id', $projectId)
                ->where('task_code', $data['task_code'])->exists()) {
                throw ValidationException::withMessages(['task_code' => 'Task ID is already used in this project.']);
            }
            $now = CarbonImmutable::now('UTC');
            $id = DB::table('project_tasks')->insertGetId([
                'project_id' => $projectId, 'milestone_id' => $data['milestone_id'] ?? null,
                'parent_task_id' => $data['parent_task_id'] ?? null,
                'assigned_employee_id' => $employeeId, 'assigned_team_id' => $teamId,
                'assigned_by_user_id' => $actor->getKey(), 'task_code' => $data['task_code'] ?? null,
                'title' => $data['title'], 'description' => $data['description'] ?? null,
                'priority' => $data['priority'] ?? 'normal', 'status' => 'not_started',
                'starts_on' => $data['starts_on'] ?? null, 'due_on' => $data['due_on'] ?? null,
                'completion_percent' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->statusHistory($id, $actor, null, 'not_started', null);
            if ($employeeId !== null || $teamId !== null) {
                // The existing assignment table permits exactly one target per row.
                $this->newAssignment($id, $actor, $employeeId, $employeeId === null ? $teamId : null, $now);
            }
            $this->audit->record($actor, 'projects.task.created', 'project_task', $id, null,
                ['project_id' => $projectId, 'assigned_employee_id' => $employeeId]);
            $this->notifyAssignee($id, $employeeId, $now);
            $this->recalculateProjectCompletion($projectId);

            return (array) DB::table('project_tasks')->where('id', $id)->first();
        }, 3);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateTask(User $actor, int $projectId, int $taskId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $taskId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
                ->with('project')->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manage', $task);
            if ($task->status === 'completed' || $task->status === 'cancelled') {
                throw new ConflictHttpException('This task is closed.');
            }
            $allowed = ['title', 'description', 'priority', 'starts_on', 'due_on', 'milestone_id'];
            $changes = array_intersect_key($data, array_flip($allowed));
            $starts = array_key_exists('starts_on', $changes) ? $changes['starts_on'] : $task->starts_on;
            $ends = array_key_exists('due_on', $changes) ? $changes['due_on'] : $task->due_on;
            $this->validProjectDate($project, $starts, 'starts_on');
            $this->validProjectDate($project, $ends, 'due_on');
            if ($starts !== null && $ends !== null && $ends < $starts) {
                throw ValidationException::withMessages(['due_on' => 'Deadline must follow start date.']);
            }
            $milestoneId = array_key_exists('milestone_id', $changes) ? $changes['milestone_id'] : $task->milestone_id;
            if ($milestoneId !== null) {
                $milestone = DB::table('project_milestones')
                    ->where('id', $milestoneId)->where('project_id', $projectId)->first();
                if ($milestone === null) {
                    throw ValidationException::withMessages(['milestone_id' => 'Choose a milestone in this project.']);
                }
                if ($milestone->due_on !== null && $ends !== null && $ends > $milestone->due_on) {
                    throw ValidationException::withMessages(['due_on' => 'Task deadline cannot exceed milestone deadline.']);
                }
            }
            if ($changes !== []) {
                $before = array_intersect_key($task->only($allowed), $changes);
                DB::table('project_tasks')->where('id', $taskId)->update([
                    ...$changes, 'updated_at' => CarbonImmutable::now('UTC'),
                ]);
                $this->audit->record($actor, 'projects.task.updated', 'project_task', $taskId,
                    $before, $changes);
            }

            return (array) DB::table('project_tasks')->where('id', $taskId)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function changeStatus(User $actor, int $projectId, int $taskId, string $status, ?string $reason = null): array
    {
        if ($status === 'on_hold' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required when placing a task on hold.']);
        }

        $transitions = config('projects.task_transitions', [
            'not_started' => ['in_progress', 'on_hold'],
            'in_progress' => ['pending_review', 'on_hold'],
            'pending_review' => ['completed', 'in_progress', 'on_hold'],
            'on_hold' => ['in_progress'],
            'delayed' => ['in_progress', 'pending_review', 'on_hold'],
            'completed' => [],
        ]);

        return DB::transaction(function () use ($actor, $projectId, $taskId, $status, $reason, $transitions): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            $identity = DB::table('project_tasks')->where('project_id', $projectId)->where('id', $taskId)->first(['assigned_employee_id']);
            abort_if($identity === null, 404);
            if (in_array($status, ['completed', 'on_hold'], true) && $identity->assigned_employee_id !== null) {
                Employee::query()->whereKey((int) $identity->assigned_employee_id)->lockForUpdate()->first();
            }
            $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
                ->with('project')->lockForUpdate()->firstOrFail();
            if ($status === 'completed' || $task->status === 'pending_review') {
                Gate::forUser($actor)->authorize('review', $task);
            } elseif (! Gate::forUser($actor)->allows('manage', $task)) {
                Gate::forUser($actor)->authorize('progress', $task);
            }
            if (! in_array($status, $transitions[$task->status] ?? [], true)) {
                throw new ConflictHttpException('This task status transition is not allowed.');
            }
            $now = CarbonImmutable::now('UTC');
            if (in_array($status, ['completed', 'on_hold'], true) && $task->assigned_employee_id !== null) {
                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    (int) $task->assigned_employee_id, $now,
                    $status === 'completed' ? 'task_closed' : 'authorization_revoked',
                    (int) $actor->getKey(), projectId: $projectId, taskId: $taskId,
                );
            }
            DB::table('project_tasks')->where('id', $taskId)->update([
                'status' => $status, 'completion_percent' => $status === 'completed' ? 100 : min(99, (int) $task->completion_percent),
                'updated_at' => $now,
            ]);
            $this->recalculateProjectCompletion($projectId);
            $this->statusHistory($taskId, $actor, $task->status, $status, $reason);
            $this->audit->record($actor, 'projects.task.status.changed', 'project_task', $taskId,
                ['status' => $task->status], ['status' => $status]);
            if ($status === 'pending_review' && $project->project_manager_employee_id !== null) {
                $reviewerUserId = DB::table('employees')->where('id', $project->project_manager_employee_id)->value('user_id');
                if ($reviewerUserId !== null && (int) $reviewerUserId !== (int) $actor->getKey()) {
                    $this->notifications->publish((int) $reviewerUserId, 'project.task.review', 'project_task',
                        'project_task', $taskId, 'Task needs review', 'A project task is ready for review.',
                        'project-task-review:'.$taskId.':'.$now->format('U.u'), 'projects.tasks.review');
                }
            }

            return (array) DB::table('project_tasks')->where('id', $taskId)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function progress(User $actor, int $projectId, int $taskId, int $percent): array
    {
        return DB::transaction(function () use ($actor, $projectId, $taskId, $percent): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
                ->with('project')->lockForUpdate()->firstOrFail();
            if (! Gate::forUser($actor)->allows('manage', $task)) {
                Gate::forUser($actor)->authorize('progress', $task);
            }
            if (! in_array($task->status, ['not_started', 'in_progress', 'pending_review'], true)) {
                throw new ConflictHttpException('Progress cannot be changed in this status.');
            }
            DB::table('project_tasks')->where('id', $taskId)->update([
                'completion_percent' => $percent, 'updated_at' => CarbonImmutable::now('UTC'),
            ]);
            $this->recalculateProjectCompletion($projectId);
            $this->audit->record($actor, 'projects.task.progress.changed', 'project_task', $taskId,
                ['completion_percent' => $task->completion_percent], ['completion_percent' => $percent]);

            return (array) DB::table('project_tasks')->where('id', $taskId)->first();
        }, 3);
    }

    /**
     * Pure completion-percentage rollup formula (0..100, 0-task safe).
     *
     * @param  array<int, int|float>  $taskCompletionPercents
     */
    public static function computeCompletionPercent(array $taskCompletionPercents): int
    {
        $count = count($taskCompletionPercents);
        if ($count === 0) {
            return 0;
        }
        $sum = 0.0;
        foreach ($taskCompletionPercents as $pct) {
            $sum += max(0, min(100, (float) $pct));
        }

        return max(0, min(100, (int) round($sum / $count)));
    }

    public function recalculateProjectCompletion(int $projectId): int
    {
        $percents = DB::table('project_tasks')
            ->where('project_id', $projectId)
            ->where('status', '!=', 'cancelled')
            ->pluck('completion_percent')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $rolledUp = self::computeCompletionPercent($percents);
        DB::table('projects')->where('id', $projectId)->update([
            'completion_percent' => $rolledUp,
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        return $rolledUp;
    }

    /** @return array<string, mixed> */
    public function reassign(User $actor, int $projectId, int $taskId, int $employeeId, int $teamId, string $reason = ''): array
    {
        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 3) {
            throw ValidationException::withMessages(['reason' => 'A reassignment reason (at least 3 characters) is required.']);
        }

        return DB::transaction(function () use ($actor, $projectId, $taskId, $employeeId, $teamId, $trimmedReason): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            $identity = DB::table('project_tasks')->where('project_id', $projectId)->where('id', $taskId)
                ->first(['assigned_employee_id']);
            abort_if($identity === null, 404);
            $employeeIds = array_values(array_unique(array_filter([
                $identity->assigned_employee_id === null ? null : (int) $identity->assigned_employee_id,
                $employeeId,
            ])));
            sort($employeeIds, SORT_NUMERIC);
            Employee::query()->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
                ->with('project')->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('manage', $task);
            abort_unless($this->access->canManageTeam($actor, $project, $teamId), 403);
            if ($task->status === 'completed' || $task->status === 'cancelled') {
                throw new ConflictHttpException('Completed work cannot be reassigned.');
            }
            $this->requireCurrentMember($projectId, $employeeId, $teamId);
            if ((int) $task->assigned_employee_id === $employeeId && (int) $task->assigned_team_id === $teamId) {
                throw new ConflictHttpException('Task already has this assignment.');
            }
            $now = CarbonImmutable::now('UTC');
            if ($task->assigned_employee_id !== null) {
                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    (int) $task->assigned_employee_id, $now, 'assignment_ended', (int) $actor->getKey(),
                    projectId: $projectId, taskId: $taskId,
                );
            }
            if (DB::table('project_task_assignments')->where('project_task_id', $taskId)
                ->where('status', 'active')->where('effective_from_utc', '>=', $now->startOfSecond())
                ->lockForUpdate()->exists()) {
                throw new ConflictHttpException('Assignment changed this second. Retry shortly.');
            }
            DB::table('project_task_assignments')->where('project_task_id', $taskId)->where('status', 'active')
                ->update(['status' => 'ended', 'effective_to_utc' => $now, 'updated_at' => $now]);
            $this->newAssignment($taskId, $actor, $employeeId, null, $now);
            DB::table('project_tasks')->where('id', $taskId)->update([
                'assigned_employee_id' => $employeeId, 'assigned_team_id' => $teamId,
                'assigned_by_user_id' => $actor->getKey(), 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.task.reassigned', 'project_task', $taskId,
                ['employee_id' => $task->assigned_employee_id, 'team_id' => $task->assigned_team_id],
                ['employee_id' => $employeeId, 'team_id' => $teamId, 'reason' => $trimmedReason]);
            if ($task->assigned_employee_id !== null && (int) $task->assigned_employee_id !== $employeeId) {
                $oldUserId = DB::table('employees')->where('id', (int) $task->assigned_employee_id)->value('user_id');
                if ($oldUserId !== null) {
                    $this->notifications->publish((int) $oldUserId, 'project.task.reassigned', 'project_task',
                        'project_task', $taskId, 'Task reassigned', 'A task previously assigned to you has been reassigned.',
                        'project-task-unassigned:'.$taskId.':'.$now->format('U.u'));
                }
            }
            $this->notifyAssignee($taskId, $employeeId, $now);

            return (array) DB::table('project_tasks')->where('id', $taskId)->first();
        }, 3);
    }

    public function comment(User $actor, int $projectId, int $taskId, string $body): int
    {
        abort_unless($this->access->visible($actor)->where('projects.id', $projectId)->exists(), 404);
        $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)->firstOrFail();
        Gate::forUser($actor)->authorize('view', $task);
        $now = CarbonImmutable::now('UTC');

        return DB::table('project_task_comments')->insertGetId([
            'project_task_id' => $taskId, 'author_user_id' => $actor->getKey(),
            'body' => $body, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function writable(Project $project): void
    {
        if (! in_array($project->status, ['planning', 'active'], true)) {
            throw new ConflictHttpException('Project is not open for task changes.');
        }
    }

    private function validProjectDate(Project $project, ?string $date, string $field): void
    {
        if ($date !== null && ($project->starts_on !== null && $date < $project->starts_on
            || $project->ends_on !== null && $date > $project->ends_on)) {
            throw ValidationException::withMessages([$field => 'Date must be inside the project period.']);
        }
    }

    private function requireCurrentMember(int $projectId, int $employeeId, ?int $teamId): void
    {
        $member = DB::table('project_members')->where('project_id', $projectId)->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])->where('effective_from_utc', '<=', CarbonImmutable::now('UTC'))
            ->where(fn ($q) => $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', CarbonImmutable::now('UTC')));
        if ($teamId !== null) {
            $member->where('team_id', $teamId);
        }
        if (! $member->exists()) {
            throw ValidationException::withMessages(['assigned_employee_id' => 'Choose an active member of this project and team.']);
        }
    }

    private function newAssignment(int $taskId, User $actor, ?int $employeeId, ?int $teamId, CarbonImmutable $now): void
    {
        DB::table('project_task_assignments')->insert([
            'project_task_id' => $taskId, 'employee_id' => $employeeId, 'team_id' => $teamId,
            'assigned_by_user_id' => $actor->getKey(), 'effective_from_utc' => $now,
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function statusHistory(int $taskId, User $actor, ?string $from, string $to, ?string $reason): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::table('project_task_status_history')->insert([
            'project_task_id' => $taskId, 'changed_by_user_id' => $actor->getKey(),
            'from_status' => $from, 'to_status' => $to, 'reason' => $reason,
            'changed_at_utc' => $now, 'created_at' => $now,
        ]);
    }

    private function notifyAssignee(int $taskId, ?int $employeeId, CarbonImmutable $now): void
    {
        if ($employeeId === null) {
            return;
        }
        $userId = DB::table('employees')->where('id', $employeeId)->value('user_id');
        if ($userId !== null) {
            $this->notifications->publish((int) $userId, 'project.task.assigned', 'project_task',
                'project_task', $taskId, 'Task assigned', 'A project task has been assigned to you.',
                'project-task:'.$taskId.':'.$now->format('U.u'));
        }
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addDeliverable(User $actor, int $projectId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            Gate::forUser($actor)->authorize('update', $project);
            $this->validProjectDate($project, $data['due_on'] ?? null, 'due_on');

            $milestoneId = isset($data['milestone_id']) ? (int) $data['milestone_id'] : null;
            if ($milestoneId !== null) {
                $milestone = DB::table('project_milestones')
                    ->where('id', $milestoneId)->where('project_id', $projectId)->first();
                if ($milestone === null) {
                    throw ValidationException::withMessages(['milestone_id' => 'Choose a milestone in this project.']);
                }
                if ($milestone->due_on !== null && isset($data['due_on']) && $data['due_on'] > $milestone->due_on) {
                    throw ValidationException::withMessages(['due_on' => 'Deliverable deadline cannot exceed milestone deadline.']);
                }
            }

            $ownerId = isset($data['owner_employee_id']) ? (int) $data['owner_employee_id'] : null;
            if ($ownerId !== null) {
                $this->requireCurrentMember($projectId, $ownerId, null);
            }

            $now = CarbonImmutable::now('UTC');
            $id = DB::table('project_deliverables')->insertGetId([
                'project_id' => $projectId,
                'milestone_id' => $milestoneId,
                'owner_employee_id' => $ownerId,
                'title' => trim((string) $data['title']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'due_on' => $data['due_on'],
                'status' => 'pending',
                'attachment_url' => $data['attachment_url'] ?? null,
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.deliverable.created', 'project_deliverable', $id, null,
                ['project_id' => $projectId, 'title' => trim((string) $data['title']), 'due_on' => $data['due_on']]);

            return (array) DB::table('project_deliverables')->where('id', $id)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function changeDeliverableStatus(User $actor, int $projectId, int $deliverableId, string $status): array
    {
        return DB::transaction(function () use ($actor, $projectId, $deliverableId, $status): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            $deliverable = DB::table('project_deliverables')->where('id', $deliverableId)
                ->where('project_id', $projectId)->lockForUpdate()->first();
            abort_if($deliverable === null, 404);

            $isManager = $this->access->canManage($actor, $project);
            $actorEmpId = $this->access->employeeId($actor);
            $isOwner = $actorEmpId !== null && (int) $deliverable->owner_employee_id === $actorEmpId;
            abort_unless($isManager || $isOwner, 403);

            if (in_array($status, ['completed', 'rejected'], true) && ! $isManager) {
                abort(403, 'Only a project manager or reviewer can approve or reject deliverables.');
            }

            $now = CarbonImmutable::now('UTC');
            DB::table('project_deliverables')->where('id', $deliverableId)->update([
                'status' => $status,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.deliverable.status_changed', 'project_deliverable', $deliverableId,
                ['status' => $deliverable->status], ['status' => $status]);

            if ($status === 'pending_review' && $project->project_manager_employee_id !== null) {
                $pmUserId = DB::table('employees')->where('id', (int) $project->project_manager_employee_id)->value('user_id');
                if ($pmUserId !== null && (int) $pmUserId !== (int) $actor->getKey()) {
                    $this->notifications->publish((int) $pmUserId, 'project.deliverable.review', 'project_deliverable',
                        'project_deliverable', $deliverableId, 'Deliverable pending review',
                        'A project deliverable is ready for your review.',
                        'project-deliverable:'.$deliverableId.':'.$now->format('U.u'));
                }
            }

            return (array) DB::table('project_deliverables')->where('id', $deliverableId)->first();
        }, 3);
    }

    public static function computeKpiAchievementPercent(float $target, float $actual): float
    {
        if ($target <= 0.0) {
            return 0.0;
        }

        return round(max(0.0, min(100.0, ($actual / $target) * 100.0)), 2);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addKpi(User $actor, int $projectId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            Gate::forUser($actor)->authorize('update', $project);

            $ownerId = isset($data['owner_employee_id']) ? (int) $data['owner_employee_id'] : null;
            if ($ownerId !== null) {
                $this->requireCurrentMember($projectId, $ownerId, null);
            }

            $target = (float) $data['target_value'];
            $actual = (float) ($data['actual_value'] ?? 0);
            $achievement = self::computeKpiAchievementPercent($target, $actual);
            $now = CarbonImmutable::now('UTC');

            $id = DB::table('project_kpis')->insertGetId([
                'project_id' => $projectId,
                'owner_employee_id' => $ownerId,
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'metric_unit' => trim((string) ($data['metric_unit'] ?? '%')),
                'target_value' => $target,
                'actual_value' => $actual,
                'weight_percent' => (int) ($data['weight_percent'] ?? 100),
                'measurement_period' => trim((string) ($data['measurement_period'] ?? 'monthly')),
                'achievement_percent' => $achievement,
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.kpi.created', 'project_kpi', $id, null,
                ['project_id' => $projectId, 'name' => trim((string) $data['name']), 'target_value' => $target, 'actual_value' => $actual]);

            return (array) DB::table('project_kpis')->where('id', $id)->first();
        }, 3);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateKpi(User $actor, int $projectId, int $kpiId, array $data): array
    {
        return DB::transaction(function () use ($actor, $projectId, $kpiId, $data): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $this->writable($project);
            Gate::forUser($actor)->authorize('update', $project);

            $kpi = DB::table('project_kpis')->where('id', $kpiId)->where('project_id', $projectId)->lockForUpdate()->first();
            abort_if($kpi === null, 404);

            $target = array_key_exists('target_value', $data) ? (float) $data['target_value'] : (float) $kpi->target_value;
            $actual = array_key_exists('actual_value', $data) ? (float) $data['actual_value'] : (float) $kpi->actual_value;
            $achievement = self::computeKpiAchievementPercent($target, $actual);
            $now = CarbonImmutable::now('UTC');

            $updates = [
                'target_value' => $target,
                'actual_value' => $actual,
                'achievement_percent' => $achievement,
                'updated_at' => $now,
            ];
            if (array_key_exists('name', $data)) {
                $updates['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $updates['description'] = $data['description'] !== null ? trim((string) $data['description']) : null;
            }
            if (array_key_exists('weight_percent', $data)) {
                $updates['weight_percent'] = (int) $data['weight_percent'];
            }

            DB::table('project_kpis')->where('id', $kpiId)->update($updates);
            $this->audit->record($actor, 'projects.kpi.updated', 'project_kpi', $kpiId,
                ['target_value' => $kpi->target_value, 'actual_value' => $kpi->actual_value, 'achievement_percent' => $kpi->achievement_percent],
                ['target_value' => $target, 'actual_value' => $actual, 'achievement_percent' => $achievement]);

            return (array) DB::table('project_kpis')->where('id', $kpiId)->first();
        }, 3);
    }
}
