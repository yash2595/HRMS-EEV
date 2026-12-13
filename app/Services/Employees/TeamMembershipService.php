<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class TeamMembershipService
{
    public function __construct(private readonly EmployeeStructureLock $structureLock) {}

    public function assign(
        int $employeeId,
        int $teamId,
        string $membershipType,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveTo = null,
        ?Closure $authorize = null,
        ?User $actor = null,
    ): TeamMember {
        if (! in_array($membershipType, ['primary', 'secondary'], true)) {
            throw ValidationException::withMessages(['membership_type' => 'The team membership type is invalid.']);
        }

        $from = CarbonImmutable::instance($effectiveFrom)->utc();
        $to = $effectiveTo === null ? null : CarbonImmutable::instance($effectiveTo)->utc();

        if ($to !== null && $to->lessThanOrEqualTo($from)) {
            throw ValidationException::withMessages(['effective_to' => 'The end time must be later than the start time.']);
        }

        return $this->structureLock->run(function () use ($employeeId, $teamId, $membershipType, $from, $to, $authorize, $actor): TeamMember {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
            $team = Team::query()->whereKey($teamId)->lockForUpdate()->first();

            if ($employee === null || $team === null) {
                throw ValidationException::withMessages(['team_membership' => 'The employee and team must exist.']);
            }

            if ($employee->status !== 'active' || $employee->archived_at !== null || $team->status !== 'active') {
                throw ValidationException::withMessages(['team_membership' => 'Only active employees and teams can be assigned.']);
            }

            if ((int) $employee->designation()->value('department_id') !== (int) $team->department_id) {
                throw ValidationException::withMessages(['team_id' => 'The team must belong to the employee\'s department.']);
            }

            if ($authorize !== null) {
                $authorize($employee, $team);
            }

            $now = CarbonImmutable::now('UTC');
            $status = $to !== null && $to->lessThanOrEqualTo($now)
                ? 'ended'
                : ($from->greaterThan($now) ? 'scheduled' : 'active');

            $replacedMembership = $this->closeReplacedPrimaryMembership($employeeId, $membershipType, $from, $status);
            $this->assertNoOverlappingMembership($employeeId, $teamId, $membershipType, $from, $to);

            try {
                $membership = new TeamMember([
                    'employee_id' => $employeeId,
                    'team_id' => $teamId,
                    'membership_type' => $membershipType,
                    'effective_from' => $from,
                    'effective_to' => $to,
                ]);
                $membership->status = $status;
                $membership->save();

                app(TeamLeadershipService::class)->reconcileMembershipChangeWithinTransaction(
                    $employeeId,
                    $from,
                    $actor,
                );

                if ($actor !== null) {
                    app(OrganizationAudit::class)->record(
                        $actor,
                        $replacedMembership === null ? 'organization.team_membership.assigned' : 'organization.team_membership.transferred',
                        'team_member',
                        (int) $membership->getKey(),
                        $replacedMembership,
                        $membership->only(['id', 'employee_id', 'team_id', 'membership_type', 'status', 'effective_from', 'effective_to']),
                    );
                }

                return $membership;
            } catch (QueryException $exception) {
                if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 3819], true)) {
                    throw ValidationException::withMessages(['team_membership' => 'The team membership conflicts with an existing assignment.']);
                }

                throw $exception;
            }
        });
    }

    private function closeReplacedPrimaryMembership(
        int $employeeId,
        string $membershipType,
        CarbonImmutable $from,
        string $status,
    ): ?array {
        if ($membershipType !== 'primary' || $status === 'ended') {
            return null;
        }

        $assignments = TeamMember::query()
            ->where('employee_id', $employeeId)
            ->where('membership_type', 'primary')
            ->whereIn('status', ['active', 'scheduled'])
            ->orderBy('effective_from')
            ->lockForUpdate()
            ->get();

        $changed = [];
        $now = CarbonImmutable::now('UTC');

        foreach ($assignments as $assignment) {
            $assignmentStart = CarbonImmutable::parse($assignment->effective_from, 'UTC');
            $assignmentEnd = $assignment->effective_to === null ? null : CarbonImmutable::parse($assignment->effective_to, 'UTC');
            $before = $assignment->only(['id', 'employee_id', 'team_id', 'membership_type', 'status', 'effective_from', 'effective_to']);

            if ($assignmentStart->equalTo($from)) {
                throw ValidationException::withMessages(['effective_from' => 'A primary team assignment already starts at this time.']);
            }

            if ($assignmentStart->greaterThan($from)) {
                $assignment->status = 'cancelled';
                $assignment->save();
                $changed[] = $before;

                continue;
            }

            $updated = false;
            if ($assignmentEnd === null || $assignmentEnd->greaterThan($from)) {
                $assignment->effective_to = $from;
                $updated = true;
            }
            if ($from->lessThanOrEqualTo($now) || ($assignmentEnd !== null && $assignmentEnd->lessThanOrEqualTo($now))) {
                $assignment->status = 'ended';
                $updated = true;
            }
            if ($updated) {
                $assignment->save();
                $changed[] = $before;
            }
        }

        return $changed === [] ? null : $changed;
    }

    private function assertNoOverlappingMembership(
        int $employeeId,
        int $teamId,
        string $membershipType,
        CarbonImmutable $from,
        ?CarbonImmutable $to,
    ): void {
        $query = TeamMember::query()
            ->where('employee_id', $employeeId)
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<', $to ?? '9999-12-31 23:59:59.999999')
            ->where(function ($builder) use ($from): void {
                $builder->whereNull('effective_to')->orWhere('effective_to', '>', $from);
            });

        if ($membershipType === 'primary') {
            $query->where('membership_type', 'primary');
        } else {
            $query->where('team_id', $teamId)->where('membership_type', 'secondary');
        }

        if ($query->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['team_membership' => 'The team membership overlaps an existing assignment.']);
        }
    }
}
