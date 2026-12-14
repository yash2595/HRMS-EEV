<?php

namespace App\Services\Projects;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProjectMembershipService
{
    public function __construct(
        private readonly ProjectAccess $access,
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly NotificationPublisher $notifications,
    ) {}

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function assign(User $actor, int $projectId, array $data, ?int $replacesId = null): array
    {
        abort_unless($this->access->allowed($actor, 'projects.members.allocate'), 403);
        $from = CarbonImmutable::parse($data['effective_from_utc'])->utc();
        if ($from->lessThan(CarbonImmutable::now('UTC')->subMinute())) {
            throw ValidationException::withMessages(['effective_from_utc' => 'Assignments cannot be backdated.']);
        }
        if ($replacesId !== null) {
            if ($from->greaterThan(CarbonImmutable::now('UTC')->addMinute())) {
                throw ValidationException::withMessages(['effective_from_utc' => 'Reassignment must take effect now.']);
            }
            $from = CarbonImmutable::now('UTC');
        }

        return DB::transaction(function () use ($actor, $projectId, $data, $from, $replacesId): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            if (! in_array($project->status, ['planning', 'active'], true)) {
                throw new ConflictHttpException('This project cannot accept assignments.');
            }
            $teamId = (int) $data['team_id'];
            abort_unless($this->access->canManageTeam($actor, $project, $teamId), 403);
            $projectStarts = $project->starts_on === null ? null : ($project->starts_on instanceof \DateTimeInterface ? $project->starts_on->format('Y-m-d') : substr((string) $project->starts_on, 0, 10));
            $projectEnds = $project->ends_on === null ? null : ($project->ends_on instanceof \DateTimeInterface ? $project->ends_on->format('Y-m-d') : substr((string) $project->ends_on, 0, 10));
            if ($projectStarts !== null && $from->toDateString() < $projectStarts
                || $projectEnds !== null && $from->toDateString() > $projectEnds) {
                throw ValidationException::withMessages(['effective_from_utc' => 'Assignment date must be inside the project period.']);
            }
            $employeeId = (int) $data['employee_id'];
            $employee = Employee::query()->whereKey($employeeId)->active()
                ->whereNull('employment_ended_at')
                ->whereHas('user', fn ($user) => $user->where('account_status', 'active')->whereNull('deleted_at'))
                ->lockForUpdate()->first();
            if ($employee === null) {
                throw ValidationException::withMessages(['employee_id' => 'Choose an active employee.']);
            }
            $scopes = $this->access->allowed($actor, 'projects.manage.all')
                ? ['organization']
                : ($this->access->canManage($actor, $project)
                    ? ['self', 'direct_reports', 'shared_teams'] : ['self', 'shared_teams']);
            abort_unless($this->scope->containsEmployee($actor, 'projects.members.allocate', $employeeId, $scopes), 403);
            $team = DB::table('teams')->where('id', $teamId)->where('status', 'active')->whereNull('deleted_at')->first();
            if ($team === null || ! DB::table('team_members')->where('team_id', $teamId)
                ->where('employee_id', $employeeId)->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from', '<=', $from)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from))->exists()) {
                throw ValidationException::withMessages(['team_id' => 'Employee must belong to the active team at the assignment time.']);
            }
            if ($replacesId !== null) {
                $old = DB::table('project_members')->where('id', $replacesId)
                    ->where('project_id', $projectId)->lockForUpdate()->first();
                abort_if($old === null, 404);
                abort_unless($this->access->canManageTeam($actor, $project, (int) $old->team_id), 403);
                if ($old->status !== 'active' || (int) $old->employee_id !== $employeeId
                    || CarbonImmutable::parse($old->effective_from_utc, 'UTC')->greaterThanOrEqualTo($from)) {
                    throw new ConflictHttpException('This membership cannot be reassigned.');
                }
                DB::table('project_members')->where('id', $replacesId)->update([
                    'status' => 'ended', 'effective_to_utc' => $from, 'updated_at' => CarbonImmutable::now('UTC'),
                ]);
            }
            // The new period is open-ended, so any other active or scheduled period conflicts.
            $existing = DB::table('project_members')->where('project_id', $projectId)
                ->where('employee_id', $employeeId)->whereIn('status', ['active', 'scheduled'])
                ->lockForUpdate()->exists();
            if ($existing) {
                throw new ConflictHttpException('Employee already has a project assignment at this time.');
            }
            $allocationPercent = (int) ($data['allocation_percent'] ?? 100);
            $maxAllocation = (int) config('projects.max_member_allocation_percent', 100);
            $currentAllocation = (int) DB::table('project_members as pm')
                ->join('projects as p', 'p.id', '=', 'pm.project_id')
                ->where('pm.employee_id', $employeeId)
                ->whereIn('pm.status', ['active', 'scheduled'])
                ->whereIn('p.status', ['planning', 'active'])
                ->when($replacesId !== null, fn ($q) => $q->where('pm.id', '!=', $replacesId))
                ->lockForUpdate()
                ->sum('pm.allocation_percent');
            if ($currentAllocation + $allocationPercent > $maxAllocation) {
                throw ValidationException::withMessages([
                    'allocation_percent' => "Employee allocation ({$currentAllocation}% + {$allocationPercent}%) exceeds {$maxAllocation}% capacity.",
                ]);
            }

            $now = CarbonImmutable::now('UTC');
            $id = DB::table('project_members')->insertGetId([
                'project_id' => $projectId, 'employee_id' => $employeeId, 'team_id' => $teamId,
                'project_role' => $data['project_role'],
                'responsibilities' => isset($data['responsibilities']) ? trim((string) $data['responsibilities']) : null,
                'allocation_percent' => $allocationPercent,
                'status' => $from->lessThanOrEqualTo($now) ? 'active' : 'scheduled',
                'effective_from_utc' => $from, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, $replacesId === null ? 'projects.member.assigned' : 'projects.member.reassigned',
                'project_member', $id, $replacesId === null ? null : ['replaces_id' => $replacesId],
                [
                    'project_id' => $projectId, 'employee_id' => $employeeId, 'team_id' => $teamId,
                    'allocation_percent' => $allocationPercent,
                ]);
            if ($employee->user_id !== null) {
                $this->notifications->publish((int) $employee->user_id, 'project.assignment', 'project',
                    'project', $projectId, 'Project assignment', 'Your project assignment has changed.',
                    'project-member:'.$id);
            }

            $row = (array) DB::table('project_members')->where('id', $id)->first();
            if (RequestMemo::hasTable('leave_applications')) {
                $rangeStart = $from->toDateString();
                $rangeEnd = $projectEnds ?? $rangeStart;
                $hasLeave = DB::table('leave_applications')
                    ->where('employee_id', $employeeId)
                    ->where('status', 'approved')
                    ->where('starts_on', '<=', $rangeEnd)
                    ->where('ends_on', '>=', $rangeStart)
                    ->exists();
                if ($hasLeave) {
                    $row['leave_warning'] = 'Employee has approved leave overlapping this project period.';
                }
            }

            return $row;
        }, 3);
    }

    /** @return array<string, mixed> */
    public function end(User $actor, int $projectId, int $membershipId): array
    {
        abort_unless($this->access->allowed($actor, 'projects.members.allocate'), 403);

        return DB::transaction(function () use ($actor, $projectId, $membershipId): array {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $identity = DB::table('project_members')->where('id', $membershipId)->where('project_id', $projectId)
                ->first(['employee_id']);
            abort_if($identity === null, 404);
            Employee::query()->whereKey((int) $identity->employee_id)->lockForUpdate()->firstOrFail();
            $member = DB::table('project_members')->where('id', $membershipId)
                ->where('project_id', $projectId)->lockForUpdate()->first();
            abort_if($member === null, 404);
            abort_unless($this->access->canManageTeam($actor, $project, (int) $member->team_id), 403);
            if (! in_array($member->status, ['active', 'scheduled'], true)) {
                throw new ConflictHttpException('This membership is already closed.');
            }
            $now = CarbonImmutable::now('UTC');
            $status = $member->status === 'scheduled'
                && CarbonImmutable::parse($member->effective_from_utc, 'UTC')->greaterThan($now) ? 'cancelled' : 'ended';
            if ($status === 'ended') {
                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    (int) $member->employee_id, $now, 'membership_ended', (int) $actor->getKey(),
                    projectId: $projectId,
                );
            }
            DB::table('project_members')->where('id', $membershipId)->update([
                'status' => $status, 'effective_to_utc' => $status === 'ended' ? $now : null,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'projects.member.'.$status, 'project_member', $membershipId,
                ['status' => $member->status], ['status' => $status]);

            return (array) DB::table('project_members')->where('id', $membershipId)->first();
        }, 3);
    }
}
