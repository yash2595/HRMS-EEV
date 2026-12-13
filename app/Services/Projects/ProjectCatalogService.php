<?php

namespace App\Services\Projects;

use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProjectCatalogService
{
    public function __construct(private readonly ProjectAccess $access, private readonly OrganizationAudit $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): Project
    {
        Gate::forUser($actor)->authorize('create', Project::class);

        return DB::transaction(function () use ($actor, $data): Project {
            $manager = Employee::query()->whereKey($data['project_manager_employee_id'])
                ->active()->whereNull('employment_ended_at')
                ->whereHas('user', fn ($user) => $user->where('account_status', 'active')->whereNull('deleted_at'))
                ->lockForUpdate()->first();
            if ($manager === null) {
                throw ValidationException::withMessages(['project_manager_employee_id' => 'Choose an active project manager.']);
            }
            if (! $this->access->allowed($actor, 'projects.manage.all')
                && (int) $manager->getKey() !== $this->access->employeeId($actor)) {
                abort(403);
            }
            $projectCode = trim((string) ($data['project_code'] ?? ''));
            if ($projectCode === '') {
                $prefix = strtoupper((string) config('projects.project_code_prefix', 'PRJ'));
                $datePart = CarbonImmutable::now('UTC')->format('Ymd');
                do {
                    $projectCode = $prefix.'-'.$datePart.'-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                } while (DB::table('projects')->where('project_code', $projectCode)->exists());
            } elseif (DB::table('projects')->where('project_code', $projectCode)->exists()) {
                throw ValidationException::withMessages(['project_code' => 'This project ID is already in use.']);
            }
            $now = CarbonImmutable::now('UTC');
            $priority = (string) ($data['priority'] ?? 'normal');
            $id = DB::table('projects')->insertGetId([
                'project_code' => $projectCode,
                'name' => trim((string) $data['name']),
                'client_or_partner' => trim((string) $data['client_or_partner']),
                'description' => trim((string) $data['description']),
                'project_manager_employee_id' => $manager->getKey(),
                'created_by_user_id' => $actor->getKey(),
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'status' => 'planning',
                'priority' => $priority,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.created', 'project', $id, null,
                ['project_code' => $projectCode, 'status' => 'planning', 'priority' => $priority]);

            $work = app(ProjectWorkService::class);
            foreach ($data['milestones'] ?? [] as $milestone) {
                $work->addMilestone($actor, $id, $milestone);
            }
            foreach ($data['deliverables'] ?? [] as $deliverable) {
                $work->addDeliverable($actor, $id, $deliverable);
            }
            $membership = app(ProjectMembershipService::class);
            foreach ($data['members'] ?? [] as $member) {
                $membership->assign($actor, $id, $member);
            }

            return Project::query()->findOrFail($id);
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(User $actor, int $id, array $data): Project
    {
        return DB::transaction(function () use ($actor, $id, $data): Project {
            $project = Project::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $project);
            $before = $project->only(['name', 'client_or_partner', 'description', 'starts_on', 'ends_on', 'project_manager_employee_id', 'priority']);
            $changes = array_intersect_key($data, array_flip(array_keys($before)));
            if (array_key_exists('project_manager_employee_id', $changes)) {
                $manager = Employee::query()->whereKey($changes['project_manager_employee_id'])
                    ->active()->whereNull('employment_ended_at')
                    ->whereHas('user', fn ($user) => $user->where('account_status', 'active')->whereNull('deleted_at'))
                    ->lockForUpdate()->first();
                if ($manager === null) {
                    throw ValidationException::withMessages(['project_manager_employee_id' => 'Choose an active project manager.']);
                }
                if (! $this->access->allowed($actor, 'projects.manage.all')
                    && (int) $manager->getKey() !== $this->access->employeeId($actor)) {
                    abort(403);
                }
            }
            $starts = $changes['starts_on'] ?? $project->starts_on;
            $ends = $changes['ends_on'] ?? $project->ends_on;
            if ($starts !== null && $ends !== null && $ends < $starts) {
                throw ValidationException::withMessages(['ends_on' => 'End date must be on or after start date.']);
            }
            if ($starts !== null && (DB::table('project_tasks')->where('project_id', $id)
                ->whereNotNull('starts_on')->where('starts_on', '<', $starts)->exists()
                || DB::table('project_milestones')->where('project_id', $id)
                    ->where('due_on', '<', $starts)->exists()
                || DB::table('project_deliverables')->where('project_id', $id)
                    ->where('due_on', '<', $starts)->exists()
                || DB::table('project_members')->where('project_id', $id)
                    ->whereDate('effective_from_utc', '<', $starts)->exists())) {
                throw ValidationException::withMessages(['starts_on' => 'Existing project work starts before this date.']);
            }
            if ($ends !== null && (DB::table('project_tasks')->where('project_id', $id)
                ->whereNotNull('due_on')->where('due_on', '>', $ends)->exists()
                || DB::table('project_milestones')->where('project_id', $id)
                    ->where('due_on', '>', $ends)->exists()
                || DB::table('project_deliverables')->where('project_id', $id)
                    ->where('due_on', '>', $ends)->exists()
                || DB::table('project_members')->where('project_id', $id)
                    ->whereDate('effective_from_utc', '>', $ends)->exists())) {
                throw ValidationException::withMessages(['ends_on' => 'Existing project work ends after this date.']);
            }
            if ($changes !== []) {
                $beforeChanged = array_intersect_key($before, $changes);
                DB::table('projects')->where('id', $id)->update([...$changes, 'updated_at' => CarbonImmutable::now('UTC')]);
                $this->audit->record($actor, 'projects.updated', 'project', $id, $beforeChanged, $changes);
            }

            return Project::query()->findOrFail($id);
        }, 3);
    }

    public function transition(User $actor, int $id, string $status): Project
    {
        $allowed = [
            'planning' => ['active', 'cancelled'],
            'active' => ['on_hold', 'completed', 'cancelled'],
            'on_hold' => ['active', 'cancelled'],
            'completed' => [],
            'cancelled' => [],
            'archived' => [],
        ];

        return DB::transaction(function () use ($actor, $id, $status, $allowed): Project {
            $project = Project::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $project);
            if (! in_array($status, $allowed[$project->status] ?? [], true)) {
                throw new ConflictHttpException('This project status transition is not allowed.');
            }
            if ($status === 'completed' && (DB::table('project_tasks')->where('project_id', $id)
                ->where('status', '!=', 'completed')->exists()
                || DB::table('project_milestones')->where('project_id', $id)
                    ->where('status', '!=', 'completed')->exists()
                || DB::table('project_deliverables')->where('project_id', $id)
                    ->where('status', '!=', 'completed')->exists())) {
                throw new ConflictHttpException('Complete project tasks, milestones, and deliverables first.');
            }
            $now = CarbonImmutable::now('UTC');
            if ($status !== 'active') {
                app(EmployeeTaskTimeTrackingService::class)->closeProjectWithinTransaction(
                    $id, $now, 'project_closed', (int) $actor->getKey(),
                );
            }
            DB::table('projects')->where('id', $id)->update(['status' => $status, 'updated_at' => $now]);
            $this->audit->record($actor, 'projects.status.changed', 'project', $id,
                ['status' => $project->status], ['status' => $status]);

            return Project::query()->findOrFail($id);
        }, 3);
    }

    public function archive(User $actor, int $id): Project
    {
        return DB::transaction(function () use ($actor, $id): Project {
            $project = Project::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('archive', $project);
            if (DB::table('project_tasks')->where('project_id', $id)
                ->whereIn('status', ['in_progress', 'pending_review'])->exists()) {
                throw new ConflictHttpException('Resolve active task work before archiving this project.');
            }
            $now = CarbonImmutable::now('UTC');
            app(EmployeeTaskTimeTrackingService::class)->closeProjectWithinTransaction(
                $id, $now, 'project_closed', (int) $actor->getKey(),
            );
            DB::table('projects')->where('id', $id)->update(['status' => 'archived', 'updated_at' => $now]);
            $this->audit->record($actor, 'projects.archived', 'project', $id,
                ['status' => $project->status], ['status' => 'archived']);

            return Project::query()->findOrFail($id);
        }, 3);
    }
}
