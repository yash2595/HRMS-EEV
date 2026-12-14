<?php

namespace App\Services\WorkTasks;

use App\Models\DeadlineExtensionRequest;
use App\Models\User;
use App\Models\WorkTask;
use App\Models\WorkTaskComment;
use App\Services\Employees\NotificationPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Anyone-to-anyone work tasks (Yash spec 2026-12-14).
 *
 * Decline rules (decided):
 *  - Assigner in the assignee's reporting chain (their TL or above),
 *    or an Admin assigner: NO decline, in API or UI (can_decline
 *    false; decline endpoint 403 TASK_DECLINE_NOT_ALLOWED). Only the
 *    assigner/TL edits, deletes or reassigns; the assignee's route
 *    is an extension request or a comment.
 *  - Colleague / cross-team assigner: assignee CAN decline with a
 *    reason; assigner is notified; the assignee's TL is notified at
 *    assignment time (workload guard).
 *
 * Visibility: assigner, assignee, both sides' chain (TL/Manager...)
 * and Admin. Nobody else — detail/comment/extension access 404s so
 * existence does not leak.
 *
 * Due reminders are lazy: evaluated on task-list / extension-inbox
 * load (no scheduler on Render free), deduped per task per day via
 * the notification occurrence key.
 */
class WorkTaskService
{
    public function __construct(
        private readonly ReportingHierarchy $hierarchy,
        private readonly NotificationPublisher $notifications,
        private readonly DeadlineExtensionService $extensions,
    ) {}

    public function actorEmployeeId(User $actor): int
    {
        $employeeId = $actor->employee()->value('id');
        if ($employeeId === null) {
            throw new HttpException(403, 'An employee record is required for work tasks.');
        }

        return (int) $employeeId;
    }

    public function today(): string
    {
        return CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
    }

    /**
     * @param  array{title: string, description?: ?string, assignee_employee_id: int, due_date: string, priority: string, project_id?: ?int}  $data
     */
    public function create(User $actor, array $data): WorkTask
    {
        $assignerId = $this->actorEmployeeId($actor);
        $assigneeId = (int) $data['assignee_employee_id'];
        $this->assertActiveEmployee($assigneeId);
        if (! empty($data['project_id'])) {
            $exists = DB::table('projects')->where('id', (int) $data['project_id'])->exists();
            if (! $exists) {
                throw new HttpException(422, 'The selected project does not exist.');
            }
        }

        $canDecline = $this->computeCanDecline($assignerId, $assigneeId);

        $task = WorkTask::query()->create([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'assigner_employee_id' => $assignerId,
            'assignee_employee_id' => $assigneeId,
            'project_id' => $data['project_id'] ?? null,
            'due_date' => $data['due_date'],
            'original_due_date' => $data['due_date'],
            'priority' => $data['priority'],
            'status' => 'not_started',
            'progress_percent' => 0,
            'can_decline' => $canDecline,
        ]);

        $assignerName = $this->employeeName($assignerId);
        if ($assigneeId !== $assignerId) {
            $this->notifyEmployee($assigneeId, 'work_task.assigned', $task,
                'New task assigned to you',
                $assignerName.' assigned you "'.$task->title.'" (due '.$task->due_date->toDateString().').'
                    .($canDecline ? ' You may decline it with a reason.' : ''));
        }
        if ($canDecline) {
            // Workload guard: assignee's TL sees cross-team/colleague
            // work landing on their report.
            $tlId = $this->hierarchy->teamLeadEmployeeId($assigneeId);
            if ($tlId !== null && $tlId !== $assignerId && $tlId !== $assigneeId) {
                $this->notifyEmployee($tlId, 'work_task.assigned_to_report', $task,
                    'Task assigned to your team member',
                    $assignerName.' assigned "'.$task->title.'" to '.$this->employeeName($assigneeId)
                        .' (due '.$task->due_date->toDateString().'). The assignee may decline it.');
            }
        }

        return $task;
    }

    public function computeCanDecline(int $assignerId, int $assigneeId): bool
    {
        if ($assignerId === $assigneeId) {
            return false;
        }
        if ($this->hierarchy->employeeIsAdmin($assignerId)) {
            return false;
        }

        return ! $this->hierarchy->isAbove($assignerId, $assigneeId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(User $actor, string $scope): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $query = WorkTask::query()->orderBy('due_date')->orderBy('id');

        if ($scope === 'mine') {
            $query->where('assignee_employee_id', $employeeId);
        } elseif ($scope === 'assigned_by_me') {
            $query->where('assigner_employee_id', $employeeId);
        } elseif ($scope === 'team') {
            $subtree = $this->hierarchy->subtreeEmployeeIds($employeeId);
            if ($subtree === []) {
                return [];
            }
            $query->whereIn('assignee_employee_id', $subtree);
        } else {
            throw new HttpException(422, 'scope must be mine, assigned_by_me or team.');
        }

        $tasks = $query->get();
        $this->lazyDueReminders($tasks->all());

        return $tasks->map(fn (WorkTask $task): array => $this->present($task, $employeeId))->all();
    }

    /** @return array<string, mixed> */
    public function detail(User $actor, int $taskId): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        $this->lazyDueReminders([$task]);

        $presented = $this->present($task, $employeeId);
        $presented['comments'] = $task->comments()->orderBy('id')->get()
            ->map(fn (WorkTaskComment $comment): array => $this->presentComment($comment))->all();
        $presented['extension_requests'] = $this->extensionHistory(
            DeadlineExtensionRequest::SUBJECT_WORK_TASK, (int) $task->getKey());

        return $presented;
    }

    /**
     * Assignee updates status/progress; assigner or assignee's chain
     * may also (per rules). Declined tasks are closed to updates.
     *
     * @param  array{status?: string, progress_percent?: int}  $data
     * @return array<string, mixed>
     */
    public function updateProgress(User $actor, int $taskId, array $data): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        if (! $this->canUpdateProgress($employeeId, $task)) {
            throw new HttpException(403, 'Only the assignee, assigner or their Team Lead/Manager can update this task.');
        }
        if ($task->status === 'declined') {
            throw new HttpException(422, 'A declined task cannot be updated.');
        }

        $updates = [];
        if (isset($data['progress_percent'])) {
            $updates['progress_percent'] = (int) $data['progress_percent'];
        }
        if (isset($data['status'])) {
            $updates['status'] = $data['status'];
            if ($data['status'] === 'done') {
                $updates['progress_percent'] = 100;
                $updates['completed_at_utc'] = CarbonImmutable::now('UTC');
            } else {
                $updates['completed_at_utc'] = null;
                if (($updates['progress_percent'] ?? $task->progress_percent) >= 100) {
                    $updates['progress_percent'] = 99;
                }
            }
        } elseif (($updates['progress_percent'] ?? null) === 100 && $task->status !== 'done') {
            $updates['status'] = 'done';
            $updates['completed_at_utc'] = CarbonImmutable::now('UTC');
        }
        if ($updates !== []) {
            $task->forceFill($updates)->save();
        }

        if (($updates['status'] ?? null) === 'done' && (int) $task->assigner_employee_id !== $employeeId) {
            $this->notifyEmployee((int) $task->assigner_employee_id, 'work_task.completed', $task,
                'Task completed', '"'.$task->title.'" was marked done by '.$this->employeeName($employeeId).'.');
        }

        return $this->present($task->fresh(), $employeeId);
    }

    /**
     * Assigner/TL-only detail edits, incl. reassign. Reassigning
     * recomputes can_decline against the new assignee and notifies
     * them (+ their TL when declineable).
     *
     * @param  array{title?: string, description?: ?string, due_date?: string, priority?: string, assignee_employee_id?: int}  $data
     * @return array<string, mixed>
     */
    public function updateDetails(User $actor, int $taskId, array $data): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        if (! $this->canManage($employeeId, $task)) {
            throw new HttpException(403, 'Only the assigner or the assignee\'s Team Lead/Manager can edit this task.');
        }
        if ($task->status === 'declined' && ! isset($data['assignee_employee_id'])) {
            throw new HttpException(422, 'A declined task can only be reassigned or deleted.');
        }

        $updates = [];
        foreach (['title', 'description', 'due_date', 'priority'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        $reassignedTo = null;
        if (isset($data['assignee_employee_id'])
            && (int) $data['assignee_employee_id'] !== (int) $task->assignee_employee_id) {
            $reassignedTo = (int) $data['assignee_employee_id'];
            $this->assertActiveEmployee($reassignedTo);
            $updates['assignee_employee_id'] = $reassignedTo;
            $updates['can_decline'] = $this->computeCanDecline((int) $task->assigner_employee_id, $reassignedTo);
            $updates['decline_reason'] = null;
            $updates['declined_at_utc'] = null;
            if ($task->status === 'declined') {
                $updates['status'] = 'not_started';
                $updates['progress_percent'] = 0;
            }
        }
        if ($updates !== []) {
            $task->forceFill($updates)->save();
        }

        if ($reassignedTo !== null) {
            $task = $task->fresh();
            $this->notifyEmployee($reassignedTo, 'work_task.assigned', $task,
                'Task assigned to you',
                '"'.$task->title.'" was assigned to you (due '.$task->due_date->toDateString().').'
                    .($task->can_decline ? ' You may decline it with a reason.' : ''));
            if ($task->can_decline) {
                $tlId = $this->hierarchy->teamLeadEmployeeId($reassignedTo);
                if ($tlId !== null && $tlId !== (int) $task->assigner_employee_id && $tlId !== $reassignedTo) {
                    $this->notifyEmployee($tlId, 'work_task.assigned_to_report', $task,
                        'Task assigned to your team member',
                        '"'.$task->title.'" was assigned to '.$this->employeeName($reassignedTo)
                            .' (due '.$task->due_date->toDateString().'). The assignee may decline it.');
                }
            }
        }

        return $this->present($task->fresh(), $employeeId);
    }

    public function delete(User $actor, int $taskId): void
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        if (! $this->canManage($employeeId, $task)) {
            throw new HttpException(403, 'Only the assigner or the assignee\'s Team Lead/Manager can delete this task.');
        }
        DB::transaction(function () use ($task): void {
            DeadlineExtensionRequest::query()
                ->where('subject_type', DeadlineExtensionRequest::SUBJECT_WORK_TASK)
                ->where('subject_id', $task->getKey())->delete();
            $task->comments()->delete();
            $task->delete();
        });
    }

    /** @return array<string, mixed> */
    public function decline(User $actor, int $taskId, string $reason): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        if ((int) $task->assignee_employee_id !== $employeeId) {
            throw new HttpException(403, 'Only the assignee can decline this task.');
        }
        if (! $task->can_decline) {
            // Reporting-chain / Director assignment: no decline route.
            // The assignee's options are an extension request or a comment.
            throw new WorkTaskDeclineNotAllowed;
        }
        if (in_array($task->status, ['declined', 'done'], true)) {
            throw new HttpException(422, 'This task can no longer be declined.');
        }

        $task->forceFill([
            'status' => 'declined',
            'decline_reason' => $reason,
            'declined_at_utc' => CarbonImmutable::now('UTC'),
        ])->save();

        $this->notifyEmployee((int) $task->assigner_employee_id, 'work_task.declined', $task,
            'Task declined',
            $this->employeeName($employeeId).' declined "'.$task->title.'". Reason: '.$reason);

        return $this->present($task->fresh(), $employeeId);
    }

    /** @return array<string, mixed> */
    public function addComment(User $actor, int $taskId, string $body): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        $comment = WorkTaskComment::query()->create([
            'work_task_id' => $task->getKey(),
            'author_employee_id' => $employeeId,
            'body' => $body,
        ]);

        $otherId = (int) $task->assignee_employee_id === $employeeId
            ? (int) $task->assigner_employee_id
            : (int) $task->assignee_employee_id;
        if ($otherId !== $employeeId) {
            $this->notifyEmployee($otherId, 'work_task.comment', $task,
                'New comment on task',
                $this->employeeName($employeeId).' commented on "'.$task->title.'".',
                'work_task.comment:'.$comment->getKey());
        }

        return $this->presentComment($comment);
    }

    /**
     * @param  array{reason: string, progress_percent: int, proposed_due_date: string}  $data
     * @return array<string, mixed>
     */
    public function requestExtension(User $actor, int $taskId, array $data): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = $this->visibleTaskOr404($employeeId, $taskId);
        if ((int) $task->assignee_employee_id !== $employeeId) {
            throw new HttpException(403, 'Only the assignee can request an extension for this task.');
        }
        if (in_array($task->status, ['declined', 'done'], true)) {
            throw new HttpException(422, 'Extensions cannot be requested for a '.$task->status.' task.');
        }

        $extension = $this->extensions->request(
            DeadlineExtensionRequest::SUBJECT_WORK_TASK,
            (int) $task->getKey(),
            $task->title,
            $employeeId,
            (int) $task->assigner_employee_id,
            $task->due_date->toDateString(),
            $data,
        );
        $task->forceFill(['progress_percent' => $data['progress_percent']])->save();

        return $this->presentExtension($extension);
    }

    /** @return array<string, mixed> */
    public function forwardExtension(User $actor, int $extensionId, bool $support, ?string $note): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $extension = $this->extensionOr404($extensionId);
        $this->assertExtensionVisible($employeeId, $extension);

        return $this->presentExtension($this->extensions->forward($extension, $employeeId, $support, $note));
    }

    /** @return array<string, mixed> */
    public function decideExtension(User $actor, int $extensionId, bool $approve, ?string $reason): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $extension = $this->extensionOr404($extensionId);
        $this->assertExtensionVisible($employeeId, $extension);

        $decided = $this->extensions->decide($extension, $employeeId, $approve, $reason,
            function (string $newDueDate) use ($extension): void {
                $this->applyApprovedExtensionDate($extension, $newDueDate);
            });

        return $this->presentExtension($decided);
    }

    /**
     * Inbox: extension requests waiting on me — as forwarding TL
     * (Director case) or as decider. Also lazily reminds TLs whose
     * forward step is pending (dedupe per day) and surfaces overdue
     * flags via each row.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingExtensionsForMe(User $actor): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $extensions = DeadlineExtensionRequest::query()
            ->where(function ($query) use ($employeeId): void {
                $query->where(fn ($q) => $q
                    ->where('forwarding_tl_employee_id', $employeeId)
                    ->where('status', DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD))
                    ->orWhere(fn ($q) => $q
                        ->where('decider_employee_id', $employeeId)
                        ->where('status', DeadlineExtensionRequest::STATUS_PENDING_DECISION));
            })
            ->orderBy('id')->get();

        foreach ($extensions as $extension) {
            if ($extension->status === DeadlineExtensionRequest::STATUS_PENDING_TL_FORWARD) {
                $this->notifyEmployee($employeeId, 'work_task.extension.tl_forward_reminder', $extension,
                    'Extension request waiting for your recommendation',
                    'An extension for "'.$this->extensions->subjectTitle($extension)
                        .'" is waiting for you to forward it with your recommendation.',
                    'work_task.extension.tl_forward_reminder:'.$extension->getKey().':'.$this->today());
            }
        }

        return $extensions->map(fn (DeadlineExtensionRequest $extension): array => $this->presentExtension($extension))->all();
    }

    /**
     * TCR auto-pull: own tasks active on a date (created on/before it,
     * due on/after it, not declined; done tasks count when completed
     * on/after it — i.e. they were being worked that day).
     *
     * @return list<array<string, mixed>>
     */
    public function tasksForDate(User $actor, string $date): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $tasks = WorkTask::query()
            ->where('assignee_employee_id', $employeeId)
            ->where('status', '!=', 'declined')
            ->whereDate('created_at', '<=', $date)
            ->where('due_date', '>=', $date)
            ->orderBy('due_date')->orderBy('id')->get();

        return $tasks->map(fn (WorkTask $task): array => $this->present($task, $employeeId))->all();
    }

    // ------------------------------------------------------------------
    // Project / project-task deadline extension (same service + table)
    // ------------------------------------------------------------------

    /**
     * @param  array{reason: string, progress_percent: int, proposed_due_date: string}  $data
     * @return array<string, mixed>
     */
    public function requestProjectExtension(User $actor, int $projectId, array $data): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $project = DB::table('projects')->where('id', $projectId)->first();
        if ($project === null) {
            throw new HttpException(404, 'Project not found.');
        }
        if ($project->ends_on === null) {
            throw new HttpException(422, 'This project has no end date to extend.');
        }
        $deciderId = $project->project_manager_employee_id !== null
            ? (int) $project->project_manager_employee_id
            : $this->employeeIdForUser((int) $project->created_by_user_id);
        if ($deciderId === null) {
            throw new HttpException(422, 'This project has no manager to decide an extension.');
        }
        if ($deciderId === $employeeId) {
            throw new HttpException(422, 'You manage this project; edit its end date directly instead of requesting an extension.');
        }
        $isMember = DB::table('project_members')
            ->where('project_id', $projectId)->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])->exists();
        if (! $isMember && ! $this->hierarchy->employeeIsAdmin($employeeId)) {
            throw new HttpException(404, 'Project not found.');
        }

        $extension = $this->extensions->request(
            DeadlineExtensionRequest::SUBJECT_PROJECT,
            $projectId,
            (string) $project->name,
            $employeeId,
            $deciderId,
            (string) $project->ends_on,
            $data,
        );

        return $this->presentExtension($extension);
    }

    /** @return list<array<string, mixed>> */
    public function projectExtensionHistory(User $actor, int $projectId): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $project = DB::table('projects')->where('id', $projectId)->first();
        if ($project === null) {
            throw new HttpException(404, 'Project not found.');
        }
        $isMember = DB::table('project_members')
            ->where('project_id', $projectId)->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])->exists();
        $isManager = $project->project_manager_employee_id !== null
            && (int) $project->project_manager_employee_id === $employeeId;
        if (! $isMember && ! $isManager && ! $this->hierarchy->employeeIsAdmin($employeeId)) {
            throw new HttpException(404, 'Project not found.');
        }

        return $this->extensionHistory(DeadlineExtensionRequest::SUBJECT_PROJECT, $projectId);
    }

    /**
     * Extension for an existing project task: assignee requests,
     * the task's assigner (assigned_by_user_id) decides, Director
     * routing applies the same way.
     *
     * @param  array{reason: string, progress_percent: int, proposed_due_date: string}  $data
     * @return array<string, mixed>
     */
    public function requestProjectTaskExtension(User $actor, int $projectId, int $projectTaskId, array $data): array
    {
        $employeeId = $this->actorEmployeeId($actor);
        $task = DB::table('project_tasks')
            ->where('project_id', $projectId)->where('id', $projectTaskId)->first();
        if ($task === null) {
            throw new HttpException(404, 'Project task not found.');
        }
        if ($task->assigned_employee_id === null || (int) $task->assigned_employee_id !== $employeeId) {
            throw new HttpException(403, 'Only the assigned employee can request an extension for this project task.');
        }
        if ($task->due_on === null) {
            throw new HttpException(422, 'This project task has no due date to extend.');
        }
        $deciderId = $this->employeeIdForUser((int) $task->assigned_by_user_id);
        if ($deciderId === null) {
            throw new HttpException(422, 'This project task has no assigner to decide an extension.');
        }

        $extension = $this->extensions->request(
            DeadlineExtensionRequest::SUBJECT_PROJECT_TASK,
            $projectTaskId,
            (string) $task->title,
            $employeeId,
            $deciderId,
            (string) $task->due_on,
            $data,
        );

        return $this->presentExtension($extension);
    }

    // ------------------------------------------------------------------
    // Visibility / permissions
    // ------------------------------------------------------------------

    public function visibleTaskOr404(int $employeeId, int $taskId): WorkTask
    {
        $task = WorkTask::query()->find($taskId);
        if ($task === null || ! $this->canView($employeeId, $task)) {
            throw new HttpException(404, 'Task not found.');
        }

        return $task;
    }

    public function canView(int $employeeId, WorkTask $task): bool
    {
        if ($employeeId === (int) $task->assigner_employee_id
            || $employeeId === (int) $task->assignee_employee_id) {
            return true;
        }
        if ($this->hierarchy->employeeIsAdmin($employeeId)) {
            return true;
        }

        return $this->hierarchy->isAbove($employeeId, (int) $task->assignee_employee_id)
            || $this->hierarchy->isAbove($employeeId, (int) $task->assigner_employee_id);
    }

    /** Assigner, or anyone above the assignee (TL/Manager...), or Admin. */
    public function canManage(int $employeeId, WorkTask $task): bool
    {
        if ($employeeId === (int) $task->assigner_employee_id) {
            return true;
        }
        if ($this->hierarchy->employeeIsAdmin($employeeId)) {
            return true;
        }

        return $this->hierarchy->isAbove($employeeId, (int) $task->assignee_employee_id);
    }

    public function canUpdateProgress(int $employeeId, WorkTask $task): bool
    {
        return $employeeId === (int) $task->assignee_employee_id
            || $this->canManage($employeeId, $task);
    }

    private function extensionOr404(int $extensionId): DeadlineExtensionRequest
    {
        $extension = DeadlineExtensionRequest::query()->find($extensionId);
        if ($extension === null) {
            throw new HttpException(404, 'Extension request not found.');
        }

        return $extension;
    }

    private function assertExtensionVisible(int $employeeId, DeadlineExtensionRequest $extension): void
    {
        $involved = [
            (int) $extension->requested_by_employee_id,
            (int) $extension->decider_employee_id,
            $extension->forwarding_tl_employee_id !== null ? (int) $extension->forwarding_tl_employee_id : null,
        ];
        if (in_array($employeeId, $involved, true)
            || $this->hierarchy->employeeIsAdmin($employeeId)
            || $this->hierarchy->isAbove($employeeId, (int) $extension->requested_by_employee_id)) {
            return;
        }
        throw new HttpException(404, 'Extension request not found.');
    }

    private function applyApprovedExtensionDate(DeadlineExtensionRequest $extension, string $newDueDate): void
    {
        match ($extension->subject_type) {
            DeadlineExtensionRequest::SUBJECT_WORK_TASK => DB::table('work_tasks')
                ->where('id', $extension->subject_id)->update(['due_date' => $newDueDate, 'updated_at' => now('UTC')]),
            DeadlineExtensionRequest::SUBJECT_PROJECT_TASK => DB::table('project_tasks')
                ->where('id', $extension->subject_id)->update(['due_on' => $newDueDate, 'updated_at' => now('UTC')]),
            DeadlineExtensionRequest::SUBJECT_PROJECT => DB::table('projects')
                ->where('id', $extension->subject_id)->update(['ends_on' => $newDueDate, 'updated_at' => now('UTC')]),
            default => throw new HttpException(422, 'Unknown extension subject.'),
        };
    }

    // ------------------------------------------------------------------
    // Lazy due reminders / overdue flags
    // ------------------------------------------------------------------

    /** @param list<WorkTask> $tasks */
    private function lazyDueReminders(array $tasks): void
    {
        $today = $this->today();
        $tomorrow = CarbonImmutable::parse($today)->addDay()->toDateString();
        foreach ($tasks as $task) {
            if (in_array($task->status, ['done', 'declined'], true)) {
                continue;
            }
            $due = $task->due_date->toDateString();
            if ($due < $today) {
                // Overdue flag to assigner, assignee and assignee's TL.
                $recipients = [(int) $task->assignee_employee_id, (int) $task->assigner_employee_id];
                $tlId = $this->hierarchy->teamLeadEmployeeId((int) $task->assignee_employee_id);
                if ($tlId !== null) {
                    $recipients[] = $tlId;
                }
                foreach (array_unique($recipients) as $recipientId) {
                    $this->notifyEmployee($recipientId, 'work_task.overdue', $task,
                        'Task overdue',
                        '"'.$task->title.'" was due '.$due.' and is still '.$task->status.'.',
                        'work_task.overdue:'.$task->getKey().':'.$today);
                }
            } elseif ($due === $today || $due === $tomorrow) {
                $this->notifyEmployee((int) $task->assignee_employee_id, 'work_task.due_reminder', $task,
                    $due === $today ? 'Task due today' : 'Task due tomorrow',
                    '"'.$task->title.'" is due '.$due.'.',
                    'work_task.due_reminder:'.$task->getKey().':'.$today);
            }
        }
    }

    // ------------------------------------------------------------------
    // Presentation
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function present(WorkTask $task, ?int $viewerEmployeeId = null): array
    {
        $today = $this->today();
        $extensionStatus = DeadlineExtensionRequest::query()
            ->where('subject_type', DeadlineExtensionRequest::SUBJECT_WORK_TASK)
            ->where('subject_id', $task->getKey())
            ->orderByDesc('id')->value('status');

        return [
            'id' => (int) $task->getKey(),
            'title' => $task->title,
            'description' => $task->description,
            'assigner_employee_id' => (int) $task->assigner_employee_id,
            'assigner_name' => $this->employeeName((int) $task->assigner_employee_id),
            'assignee_employee_id' => (int) $task->assignee_employee_id,
            'assignee_name' => $this->employeeName((int) $task->assignee_employee_id),
            'project_id' => $task->project_id !== null ? (int) $task->project_id : null,
            'due_date' => $task->due_date->toDateString(),
            'original_due_date' => $task->original_due_date->toDateString(),
            'priority' => $task->priority,
            'status' => $task->status,
            'progress_percent' => (int) $task->progress_percent,
            'can_decline' => (bool) $task->can_decline,
            'decline_reason' => $task->decline_reason,
            'overdue' => ! in_array($task->status, ['done', 'declined'], true)
                && $task->due_date->toDateString() < $today,
            'extension_status' => $extensionStatus,
            'created_at' => $task->created_at?->toIso8601String(),
            'updated_at' => $task->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentComment(WorkTaskComment $comment): array
    {
        return [
            'id' => (int) $comment->getKey(),
            'work_task_id' => (int) $comment->work_task_id,
            'author_employee_id' => (int) $comment->author_employee_id,
            'author_name' => $this->employeeName((int) $comment->author_employee_id),
            'body' => $comment->body,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentExtension(DeadlineExtensionRequest $extension): array
    {
        $today = $this->today();

        return [
            'id' => (int) $extension->getKey(),
            'subject_type' => $extension->subject_type,
            'subject_id' => (int) $extension->subject_id,
            'subject_title' => $this->extensions->subjectTitle($extension),
            'requested_by_employee_id' => (int) $extension->requested_by_employee_id,
            'requested_by_name' => $this->employeeName((int) $extension->requested_by_employee_id),
            'decider_employee_id' => (int) $extension->decider_employee_id,
            'decider_name' => $this->employeeName((int) $extension->decider_employee_id),
            'forwarding_tl_employee_id' => $extension->forwarding_tl_employee_id !== null
                ? (int) $extension->forwarding_tl_employee_id : null,
            'forwarding_tl_name' => $extension->forwarding_tl_employee_id !== null
                ? $this->employeeName((int) $extension->forwarding_tl_employee_id) : null,
            'status' => $extension->status,
            'original_due_date' => $extension->original_due_date->toDateString(),
            'proposed_due_date' => $extension->proposed_due_date->toDateString(),
            'progress_percent' => (int) $extension->progress_percent,
            'reason' => $extension->reason,
            'tl_support' => $extension->tl_support !== null ? (bool) $extension->tl_support : null,
            'tl_note' => $extension->tl_note,
            'tl_forwarded_at' => $extension->tl_forwarded_at_utc?->toIso8601String(),
            'decision_reason' => $extension->decision_reason,
            'decided_by_employee_id' => $extension->decided_by_employee_id !== null
                ? (int) $extension->decided_by_employee_id : null,
            'decided_at' => $extension->decided_at_utc?->toIso8601String(),
            'overdue' => $extension->isPending()
                && $extension->original_due_date->toDateString() < $today,
            'created_at' => $extension->created_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function extensionHistory(string $subjectType, int $subjectId): array
    {
        return DeadlineExtensionRequest::query()
            ->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->orderBy('id')->get()
            ->map(fn (DeadlineExtensionRequest $extension): array => $this->presentExtension($extension))
            ->all();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assertActiveEmployee(int $employeeId): void
    {
        $active = DB::table('employees')->where('id', $employeeId)
            ->where('status', 'active')->whereNull('archived_at')->exists();
        if (! $active) {
            throw new HttpException(422, 'The assignee must be an active employee.');
        }
    }

    private function employeeIdForUser(int $userId): ?int
    {
        $employeeId = DB::table('employees')->where('user_id', $userId)->value('id');

        return $employeeId === null ? null : (int) $employeeId;
    }

    public function employeeName(int $employeeId): ?string
    {
        $name = DB::table('employees')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.id', $employeeId)
            ->value('users.name');

        return is_string($name) ? $name : null;
    }

    private function notifyEmployee(int $employeeId, string $eventKey, object $reference, string $title, string $body, ?string $occurrenceKey = null): void
    {
        $userId = $this->hierarchy->userIdForEmployee($employeeId);
        if ($userId === null) {
            return;
        }
        $referenceType = $reference instanceof DeadlineExtensionRequest
            ? 'deadline_extension_request' : 'work_task';
        $this->notifications->publish($userId, $eventKey, 'work_tasks',
            $referenceType, (int) $reference->getKey(), $title, $body,
            $occurrenceKey ?? $eventKey.':'.$reference->getKey());
    }
}
