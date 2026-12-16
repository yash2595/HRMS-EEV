<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Team;
use App\Models\TeamLeadAssignment;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Spatie\Permission\Models\Role;

class TeamLeadershipService
{
    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function assign(
        int $teamId,
        int $employeeId,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo,
        Closure $authorize,
        User $actor,
    ): TeamLeadAssignment {
        try {
            $period = new TeamLeadershipPeriod($effectiveFrom, $effectiveTo);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['effective_to' => 'The end time must be later than the start time.']);
        }
        $from = $period->from;
        $to = $period->to;

        return $this->structureLock->run(function () use ($teamId, $employeeId, $period, $from, $to, $authorize, $actor): TeamLeadAssignment {
            $team = Team::withTrashed()->whereKey($teamId)->lockForUpdate()->first();
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();

            if ($team === null || $team->status !== 'active' || $team->deleted_at !== null) {
                throw ValidationException::withMessages(['team_id' => 'An active team is required.']);
            }

            if (
                $employee === null
                || $employee->status !== 'active'
                || $employee->archived_at !== null
                || $employee->employment_ended_at !== null
            ) {
                throw ValidationException::withMessages(['employee_id' => 'Only active employees can lead a team.']);
            }

            $user = User::withTrashed()->whereKey($employee->user_id)->lockForUpdate()->first();
            if ($user === null || $user->account_status !== 'active' || $user->deleted_at !== null) {
                throw ValidationException::withMessages(['employee_id' => 'The employee account is not eligible for team leadership.']);
            }

            if ((int) $user->getKey() === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['employee_id' => 'You cannot assign yourself as a team leader.']);
            }

            if ((int) $employee->designation()->value('department_id') !== (int) $team->department_id) {
                throw ValidationException::withMessages(['employee_id' => 'The team leader must belong to the team department.']);
            }

            $authorize($team, $employee);

            $now = CarbonImmutable::now('UTC');
            if ($from->lessThan($now->subSeconds(2))) {
                throw ValidationException::withMessages(['effective_from' => 'Leadership assignments cannot be backdated.']);
            }

            $this->normalizeExpiredAssignments($teamId, $now);
            $this->assertMembershipCovers($employeeId, $teamId, $from, $to);

            $overlapping = TeamLeadAssignment::query()
                ->where('team_id', $teamId)
                ->where('status', '!=', 'cancelled')
                ->where('effective_from', '<', $to?->format('Y-m-d H:i:s.u') ?? '9999-12-31 23:59:59.999999')
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $from->format('Y-m-d H:i:s.u')))
                ->orderBy('effective_from')
                ->lockForUpdate()
                ->get();

            $predecessors = $overlapping->filter(
                static fn (TeamLeadAssignment $assignment): bool => (new TeamLeadershipPeriod($assignment->effective_from, $assignment->effective_to))->overlaps($period)
                    && $assignment->effective_from->lessThan($from),
            );
            $successors = $overlapping->filter(
                static fn (TeamLeadAssignment $assignment): bool => (new TeamLeadershipPeriod($assignment->effective_from, $assignment->effective_to))->overlaps($period)
                    && $assignment->effective_from->greaterThanOrEqualTo($from),
            );

            if ($successors->isNotEmpty() || $predecessors->count() > 1) {
                throw ValidationException::withMessages(['team_lead_assignment' => 'The requested period overlaps an existing leadership assignment.']);
            }

            $before = null;
            $affectedEmployeeIds = [];
            if ($predecessors->isNotEmpty()) {
                $previous = $predecessors->first();
                $affectedEmployeeIds[] = (int) $previous->employee_id;
                $before = $this->state($previous);
                $previous->effective_to = $from;
                $previous->termination_recorded_at = $now;
                $previous->terminated_by_user_id = $actor->getKey();
                $previous->termination_reason = 'replaced';

                if ($from->lessThanOrEqualTo($now)) {
                    $previous->status = 'ended';
                }

                $previous->save();
            }

            try {
                $assignment = new TeamLeadAssignment([
                    'team_id' => $teamId,
                    'employee_id' => $employeeId,
                    'effective_from' => $from,
                    'effective_to' => $to,
                ]);
                $assignment->assigned_by_user_id = $actor->getKey();
                $assignment->status = $from->greaterThan($now) ? 'scheduled' : 'active';
                $assignment->save();

                $affectedEmployeeIds[] = $employeeId;
                foreach (array_unique($affectedEmployeeIds) as $affectedEmployeeId) {
                    $this->syncTeamLeaderWorkspaceRole($affectedEmployeeId);
                }

                app(OrganizationAudit::class)->record(
                    $actor,
                    $before === null ? 'organization.team_lead.assigned' : 'organization.team_lead.replaced',
                    'team_lead_assignment',
                    (int) $assignment->getKey(),
                    $before,
                    $this->state($assignment),
                );

                return $assignment;
            } catch (QueryException $exception) {
                if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 3819], true)) {
                    throw ValidationException::withMessages(['team_lead_assignment' => 'The leadership assignment conflicts with an existing assignment.']);
                }

                throw $exception;
            }
        });
    }

    public function remove(
        int $teamId,
        int $assignmentId,
        ?CarbonInterface $effectiveAt,
        Closure $authorize,
        User $actor,
    ): TeamLeadAssignment {
        $at = $effectiveAt === null ? CarbonImmutable::now('UTC') : CarbonImmutable::instance($effectiveAt)->utc();

        return $this->structureLock->run(function () use ($teamId, $assignmentId, $at, $authorize, $actor): TeamLeadAssignment {
            $team = Team::withTrashed()->whereKey($teamId)->lockForUpdate()->first();
            $assignment = TeamLeadAssignment::query()
                ->where('team_id', $teamId)
                ->whereKey($assignmentId)
                ->lockForUpdate()
                ->first();

            if ($team === null || $assignment === null) {
                throw ValidationException::withMessages(['team_lead_assignment' => 'The team leadership assignment was not found.']);
            }

            $employee = Employee::query()->whereKey($assignment->employee_id)->lockForUpdate()->firstOrFail();
            $authorize($team, $employee, $assignment);

            if (! in_array($assignment->status, ['active', 'scheduled'], true)) {
                throw ValidationException::withMessages(['team_lead_assignment' => 'Only an active or scheduled assignment can be removed.']);
            }

            $now = CarbonImmutable::now('UTC');
            if ($at->lessThan($now->subSeconds(2))) {
                throw ValidationException::withMessages(['effective_at' => 'Leadership assignments cannot be removed retroactively.']);
            }

            $before = $this->state($assignment);
            if ($assignment->status === 'scheduled' && $at->lessThanOrEqualTo($assignment->effective_from)) {
                $assignment->status = 'cancelled';
                $assignment->cancelled_at = $now;
                $assignment->cancelled_by_user_id = $actor->getKey();
                $assignment->cancellation_reason = 'removed';
            } else {
                if ($assignment->effective_to !== null && $at->greaterThan($assignment->effective_to)) {
                    throw ValidationException::withMessages(['effective_at' => 'The removal time cannot extend the assignment.']);
                }

                if ($at->lessThanOrEqualTo($assignment->effective_from)) {
                    throw ValidationException::withMessages(['effective_at' => 'The removal time must follow the assignment start.']);
                }

                $assignment->effective_to = $at;
                $assignment->terminated_by_user_id = $actor->getKey();
                $assignment->termination_recorded_at = $now;
                $assignment->termination_reason = 'removed';
                if ($at->lessThanOrEqualTo($now)) {
                    $assignment->status = 'ended';
                }
            }
            $assignment->save();
            $this->syncTeamLeaderWorkspaceRole((int) $assignment->employee_id);

            app(OrganizationAudit::class)->record(
                $actor,
                $assignment->status === 'cancelled' ? 'organization.team_lead.cancelled' : 'organization.team_lead.removed',
                'team_lead_assignment',
                $assignmentId,
                $before,
                $this->state($assignment),
            );

            return $assignment->refresh();
        });
    }

    /** Must be called inside EmployeeStructureLock's transaction after membership changes. */
    public function reconcileMembershipChangeWithinTransaction(
        int $employeeId,
        CarbonInterface $effectiveAt,
        ?User $actor,
        string $reason = 'membership_transfer',
    ): void {
        if (DB::connection()->transactionLevel() === 0) {
            throw new LogicException('Team leadership membership reconciliation requires the organization structure transaction.');
        }

        if (! in_array($reason, ['membership_transfer', 'employee_archived'], true)) {
            throw new LogicException('The team leadership lifecycle reason is invalid.');
        }

        $at = CarbonImmutable::instance($effectiveAt)->utc();
        $now = CarbonImmutable::now('UTC');
        $assignments = TeamLeadAssignment::query()
            ->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])
            ->orderBy('team_id')
            ->orderBy('effective_from')
            ->lockForUpdate()
            ->get();

        foreach ($assignments as $assignment) {
            $start = $assignment->effective_from;
            $end = $assignment->effective_to;
            $covered = $this->hasMembershipCoverage(
                $employeeId,
                (int) $assignment->team_id,
                $start,
                $end,
            );

            if ($covered) {
                continue;
            }

            $before = $this->state($assignment);
            if ($start->greaterThanOrEqualTo($at)) {
                $assignment->status = 'cancelled';
                $assignment->cancelled_at = $now;
                $assignment->cancelled_by_user_id = $actor?->getKey();
                $assignment->cancellation_reason = $reason;
            } elseif ($end === null || $end->greaterThan($at)) {
                $assignment->effective_to = $at;
                $assignment->termination_recorded_at = $now;
                $assignment->terminated_by_user_id = $actor?->getKey();
                $assignment->termination_reason = $reason;
                if ($at->lessThanOrEqualTo($now)) {
                    $assignment->status = 'ended';
                }
            } else {
                continue;
            }

            $assignment->save();
            if ($actor !== null) {
                app(OrganizationAudit::class)->record(
                    $actor,
                    $assignment->status === 'cancelled' ? 'organization.team_lead.cancelled' : 'organization.team_lead.ended',
                    'team_lead_assignment',
                    (int) $assignment->getKey(),
                    $before,
                    $this->state($assignment),
                );
            }
        }

        $this->syncTeamLeaderWorkspaceRole($employeeId);
    }

    private function normalizeExpiredAssignments(int $teamId, CarbonImmutable $now): void
    {
        $expired = TeamLeadAssignment::query()
            ->where('team_id', $teamId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereNotNull('effective_to')
            ->where('effective_to', '<=', $now->format('Y-m-d H:i:s.u'))
            ->lockForUpdate()
            ->get();

        foreach ($expired as $assignment) {
            $assignment->status = 'ended';
            $assignment->termination_recorded_at ??= $now;
            $assignment->termination_reason ??= 'completed';
            $assignment->save();
        }

        foreach ($expired->pluck('employee_id')->unique() as $employeeId) {
            $this->syncTeamLeaderWorkspaceRole((int) $employeeId);
        }
    }

    private function syncTeamLeaderWorkspaceRole(int $employeeId): void
    {
        $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
        if ($employee === null) {
            return;
        }

        $user = User::withTrashed()->whereKey($employee->user_id)->lockForUpdate()->first();
        if ($user === null) {
            return;
        }

        $role = Role::query()->where('name', 'Team Leader')->where('guard_name', 'web')->first();
        if ($role === null) {
            throw new LogicException('The Team Leader role must be seeded before managing team leadership assignments.');
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $hasEligibleAssignment = $employee->status === 'active'
            && $employee->archived_at === null
            && $employee->employment_ended_at === null
            && $user->account_status === 'active'
            && ! $user->trashed()
            && DB::table('team_lead_assignments as assignments')
                ->join('teams', 'teams.id', '=', 'assignments.team_id')
                ->where('assignments.employee_id', $employeeId)
                ->whereIn('assignments.status', ['active', 'scheduled'])
                ->where(fn ($query) => $query->whereNull('assignments.effective_to')->orWhere('assignments.effective_to', '>', $now))
                ->where('teams.status', 'active')
                ->whereNull('teams.deleted_at')
                ->exists();

        if ($hasEligibleAssignment) {
            $user->assignRole($role);
        } else {
            $hasLeadershipHistory = DB::table('team_lead_assignments')->where('employee_id', $employeeId)->exists();
            $hasLeaderDesignation = DB::table('designations')
                ->where('id', $employee->designation_id)
                ->whereIn('name', ['Team Lead', 'Team Leader'])
                ->exists();
            if ($hasLeadershipHistory && ! $hasLeaderDesignation && ! $user->roles()->where('roles.name', 'Manager')->where('roles.guard_name', 'web')->exists()) {
                $user->removeRole($role);
            }
        }

        app(WorkspaceContext::class)->forgetAssignedRolesCache((int) $user->getKey());
    }

    private function assertMembershipCovers(
        int $employeeId,
        int $teamId,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
    ): void {
        if (! $this->hasMembershipCoverage($employeeId, $teamId, $from, $to, true)) {
            throw ValidationException::withMessages(['employee_id' => 'The team leader must be a member of the team for the full assignment period.']);
        }
    }

    private function hasMembershipCoverage(
        int $employeeId,
        int $teamId,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
        bool $lock = false,
    ): bool {
        $query = TeamMember::query()
            ->where('employee_id', $employeeId)
            ->where('team_id', $teamId)
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from', '<=', $from->format('Y-m-d H:i:s.u'));

        if ($to === null) {
            $query->whereNull('effective_to');
        } else {
            $query->where(fn ($builder) => $builder->whereNull('effective_to')->orWhere('effective_to', '>=', $to->format('Y-m-d H:i:s.u')));
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    /** @return array<string, mixed> */
    private function state(TeamLeadAssignment $assignment): array
    {
        return $assignment->only([
            'id', 'team_id', 'employee_id', 'assigned_by_user_id', 'status', 'effective_from', 'effective_to',
            'terminated_by_user_id', 'termination_recorded_at', 'termination_reason',
            'cancelled_by_user_id', 'cancelled_at', 'cancellation_reason',
        ]);
    }
}
