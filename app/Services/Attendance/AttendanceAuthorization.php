<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AttendanceAuthorization
{
    public function __construct(private readonly EmployeeScopedAuthorization $employees) {}

    public function ownEmployee(User $actor, string $permission): Employee
    {
        abort_unless($this->employees->hasPermission($actor, $permission), 403);

        if ($actor->relationLoaded('employee')) {
            $loaded = $actor->getRelation('employee');
            if ($loaded instanceof Employee
                && $loaded->status === 'active'
                && $loaded->archived_at === null
                && $loaded->employment_ended_at === null) {
                return $loaded;
            }
        }

        return Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->firstOrFail();
    }

    public function viewableEmployees(User $actor): Builder
    {
        if ($this->employees->hasPermission($actor, 'attendance.history.view.all')) {
            return $this->activeEmployees();
        }

        if ($this->employees->hasPermission($actor, 'attendance.history.view.department')) {
            $departmentId = $this->actorDepartmentId($actor);
            // Department scope plus the actor's reporting subtree: a
            // Manager must be able to view their reports' attendance even
            // when a report sits in another department (or none), matching
            // the dashboard / presence / org-chart subtree visibility.
            $subtreeIds = $this->subtreeIdsIncludingSelf($actor);

            return $this->activeEmployees()->where(function (Builder $query) use ($departmentId, $subtreeIds): void {
                if ($departmentId !== null) {
                    $query->whereHas('designation', fn ($designation) => $designation->where('department_id', $departmentId));
                }
                $query->orWhereIn('employees.id', $subtreeIds === [] ? [0] : $subtreeIds);
            });
        }

        if ($this->employees->hasPermission($actor, 'attendance.history.view.team')) {
            $subtreeIds = $this->subtreeIdsIncludingSelf($actor);
            $leaderScoped = $this->leaderScopedEmployees($actor)->select('employees.id');

            return $this->activeEmployees()->where(fn (Builder $query) => $query
                ->whereIn('employees.id', $leaderScoped)
                ->orWhereIn('employees.id', $subtreeIds === [] ? [0] : $subtreeIds));
        }

        if ($this->employees->hasPermission($actor, 'attendance.history.view-own')) {
            return $this->activeEmployees()->where('user_id', $actor->getKey());
        }

        return $this->activeEmployees()->whereRaw('1 = 0');
    }

    public function assertCanViewEmployee(User $actor, Employee $employee): void
    {
        abort_unless($this->viewableEmployees($actor)->whereKey($employee->getKey())->exists(), 404);
    }

    public function assertCanViewActivityEmployee(User $actor, Employee $employee): void
    {
        $this->assertCanViewEmployee($actor, $employee);
        if ($this->employees->hasPermission($actor, 'attendance.history.view.department')
            && ! $this->employees->hasPermission($actor, 'attendance.history.view.all')) {
            abort_unless($this->employees->employees($actor, 'attendance.history.view.department',
                ['self', 'direct_reports', 'indirect_reports'])->whereKey($employee->getKey())->exists(), 404);
        }
    }

    /**
     * Batch form of assertCanViewActivityEmployee(): identical rule,
     * checked for a whole employee set in at most two queries instead of
     * two per employee (analytics over a team-month).
     *
     * @param  list<int>  $employeeIds
     */
    public function assertCanViewActivityEmployees(User $actor, array $employeeIds): void
    {
        if ($employeeIds === []) {
            return;
        }
        $viewable = $this->viewableEmployees($actor)->whereIn('employees.id', $employeeIds)
            ->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all();
        abort_unless(array_diff($employeeIds, $viewable) === [], 404);
        if ($this->employees->hasPermission($actor, 'attendance.history.view.department')
            && ! $this->employees->hasPermission($actor, 'attendance.history.view.all')) {
            $scoped = $this->employees->employees($actor, 'attendance.history.view.department',
                ['self', 'direct_reports', 'indirect_reports'])
                ->whereIn('employees.id', $employeeIds)
                ->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all();
            abort_unless(array_diff($employeeIds, $scoped) === [], 404);
        }
    }

    public function reviewableEmployees(User $actor): Builder
    {
        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.all')) {
            return $this->activeEmployees();
        }

        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.department')) {
            $departmentId = $this->actorDepartmentId($actor);

            return $departmentId === null
                ? $this->activeEmployees()->whereRaw('1 = 0')
                : $this->activeEmployees()->whereHas('designation', fn ($query) => $query->where('department_id', $departmentId));
        }

        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.team')) {
            abort_unless($this->employees->hasPermission($actor, 'attendance.history.view.team'), 403);

            return $this->employees->employees($actor, 'attendance.history.view.team', ['self', 'shared_teams']);
        }

        abort(403);
    }

    public function assertCanReviewEmployee(User $actor, Employee $employee): void
    {
        abort_if((int) $employee->user_id === (int) $actor->getKey(), 403);

        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.all')) {
            return;
        }

        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.department')) {
            $departmentId = $this->actorDepartmentId($actor);
            abort_unless($departmentId !== null && (int) $employee->designation?->department_id === $departmentId, 404);

            return;
        }

        if ($this->employees->hasPermission($actor, 'attendance.corrections.review.team')) {
            abort_unless($this->employees->hasPermission($actor, 'attendance.history.view.team')
                && $this->leaderScopedEmployees($actor)->whereKey($employee->getKey())->exists(), 404);

            return;
        }

        abort(403);
    }

    /** @return list<int> */
    private function subtreeIdsIncludingSelf(User $actor): array
    {
        $ids = $this->employees->descendantEmployeeIds($actor);
        $actorEmployeeId = $this->employees->activeEmployeeId($actor);
        if ($actorEmployeeId !== null) {
            $ids[] = $actorEmployeeId;
        }

        return array_values(array_unique($ids));
    }

    private function actorDepartmentId(User $actor): ?int
    {
        // Memoized per request: viewableEmployees() is rebuilt for every
        // per-employee authorization check in analytics loops.
        return RequestMemo::remember('attendance.actor_department.'.$actor->getKey(),
            fn (): ?int => $this->resolveActorDepartmentId($actor));
    }

    private function resolveActorDepartmentId(User $actor): ?int
    {
        if ($actor->relationLoaded('employee')) {
            $loaded = $actor->getRelation('employee');
            if ($loaded instanceof Employee
                && $loaded->status === 'active'
                && $loaded->archived_at === null
                && $loaded->employment_ended_at === null) {
                $loaded->loadMissing('designation');
                $departmentId = $loaded->designation?->department_id;

                return $departmentId === null ? null : (int) $departmentId;
            }

            return null;
        }

        $employee = Employee::query()
            ->with('designation')
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first();

        $departmentId = $employee?->designation?->department_id;

        return $departmentId === null ? null : (int) $departmentId;
    }

    private function activeEmployees(): Builder
    {
        return Employee::query()
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at');
    }

    private function leaderScopedEmployees(User $actor): Builder
    {
        $leaderId = $this->employees->activeEmployeeId($actor);
        $query = $this->activeEmployees();
        if ($leaderId === null) {
            return $query->whereRaw('1 = 0');
        }

        $now = CarbonImmutable::now('UTC');
        $leadTeams = DB::table('team_lead_assignments as leadership')
            ->join('teams as lead_teams', 'lead_teams.id', '=', 'leadership.team_id')
            ->join('team_members as leader_memberships', function ($join): void {
                $join->on('leader_memberships.team_id', '=', 'leadership.team_id')
                    ->on('leader_memberships.employee_id', '=', 'leadership.employee_id');
            })
            ->where('leadership.employee_id', $leaderId)
            ->whereIn('leadership.status', ['active', 'scheduled'])
            ->where('leadership.effective_from', '<=', $now)
            ->where(fn ($builder) => $builder->whereNull('leadership.effective_to')->orWhere('leadership.effective_to', '>', $now))
            ->where('lead_teams.status', 'active')
            ->whereNull('lead_teams.deleted_at')
            ->where('leader_memberships.status', 'active')
            ->where('leader_memberships.effective_from', '<=', $now)
            ->where(fn ($builder) => $builder->whereNull('leader_memberships.effective_to')->orWhere('leader_memberships.effective_to', '>', $now))
            ->select('leadership.team_id');

        $teamEmployeeIds = DB::table('team_members as memberships')
            ->join('teams', 'teams.id', '=', 'memberships.team_id')
            ->join('employees as team_employees', 'team_employees.id', '=', 'memberships.employee_id')
            ->whereIn('memberships.team_id', $leadTeams)
            ->where('memberships.status', 'active')
            ->where('memberships.effective_from', '<=', $now)
            ->where(fn ($builder) => $builder->whereNull('memberships.effective_to')->orWhere('memberships.effective_to', '>', $now))
            ->where('teams.status', 'active')
            ->whereNull('teams.deleted_at')
            ->where('team_employees.status', 'active')
            ->whereNull('team_employees.archived_at')
            ->whereNull('team_employees.employment_ended_at')
            ->select('memberships.employee_id');

        return $query->whereIn('employees.id', $teamEmployeeIds);
    }
}
