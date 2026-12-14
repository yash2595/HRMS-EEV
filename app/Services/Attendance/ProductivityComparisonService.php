<?php

namespace App\Services\Attendance;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Team-wise and department-wise productivity comparison (Dec 2026,
 * spec-gaps G1, PDF §3 + §9).
 *
 * Team productivity % per team and department % per department, aggregated
 * from MEMBERS' productive/active seconds via the same ProductivityAggregator
 * the monthly analytics uses — so a team's numbers reconcile with the daily
 * work-mode summaries of its members. Same formula as everywhere else
 * (active / (active+idle) * 100, rounded; null when nothing recorded).
 * No KPI scoring is invented; this is the PDF's own productivity %.
 *
 * Scoping reuses the existing attendance visibility rules
 * (AttendanceAuthorization::viewableEmployees):
 * - Admin / HR (view.all): every team and department.
 * - Manager / Team Leader: teams they lead or that contain members of
 *   their reporting subtree, and only the departments that contain
 *   employees they may view.
 * - Employee (view-own only): no comparison rows (comparing other people
 *   is outside their visibility); the response is an empty list with a note.
 *
 * Bounded: at most 100 employees are aggregated per request (one
 * activityReport call per employee). Groups past that budget are still
 * listed, with null seconds and a `skipped` note, so the response stays
 * honest instead of silently partial.
 */
class ProductivityComparisonService
{
    private const MAX_EMPLOYEES_PER_REQUEST = 100;

    public function __construct(
        private readonly ProductivityAggregator $aggregator,
        private readonly AttendanceAuthorization $attendance,
    ) {}

    /** @return array<string, mixed> */
    public function teams(User $actor, ?string $month): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        [$first, $last] = $this->monthBounds($month, $timezone);

        $teams = $this->visibleTeams($actor);
        $membersByTeam = [];
        foreach ($teams as $team) {
            $membersByTeam[(int) $team->getKey()] = $this->visibleTeamMembers($actor, (int) $team->getKey());
        }
        $this->primeWithinBudget($actor, array_values($membersByTeam), $first, $last);
        $budget = self::MAX_EMPLOYEES_PER_REQUEST;
        $rows = [];
        $orgActive = 0;
        $orgIdle = 0;
        foreach ($teams as $team) {
            $members = $membersByTeam[(int) $team->getKey()];
            $row = $this->groupRow($actor, $members, $first, $last, $timezone, $budget);
            $budget = $row['_budget_left'];
            unset($row['_budget_left']);
            $rows[] = [
                'team_id' => (int) $team->getKey(),
                'team_name' => (string) $team->name,
                'team_code' => $team->code,
                'department_id' => $team->department_id === null ? null : (int) $team->department_id,
                'department_name' => $team->department?->name,
                'member_count' => $members->count(),
            ] + $row;
            if ($row['active_seconds'] !== null) {
                $orgActive += $row['active_seconds'];
                $orgIdle += $row['idle_seconds'];
            }
        }

        return $this->rankedResponse($rows, $orgActive, $orgIdle, $first, $last,
            $teams->isEmpty() ? 'No teams are visible to this account — employees see their own analytics only; Managers and Team Leaders see teams they lead or that contain their reporting subtree.' : null);
    }

    /** @return array<string, mixed> */
    public function departments(User $actor, ?string $month): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        [$first, $last] = $this->monthBounds($month, $timezone);

        $departments = $this->visibleDepartments($actor);
        // Viewable employees fetched once (with designation) and grouped
        // in PHP, instead of one whereHas query per department.
        $viewableByDepartment = $departments->isEmpty() ? collect()
            : $this->attendance->viewableEmployees($actor)->with('designation')->get()
                ->groupBy(fn (Employee $e) => $e->designation?->department_id);
        $this->primeWithinBudget($actor, $departments
            ->map(fn (Department $department) => $viewableByDepartment->get($department->getKey(), collect()))
            ->all(), $first, $last);
        $budget = self::MAX_EMPLOYEES_PER_REQUEST;
        $rows = [];
        $orgActive = 0;
        $orgIdle = 0;
        foreach ($departments as $department) {
            $members = $viewableByDepartment->get($department->getKey(), collect());
            $row = $this->groupRow($actor, $members, $first, $last, $timezone, $budget);
            $budget = $row['_budget_left'];
            unset($row['_budget_left']);
            $rows[] = [
                'department_id' => (int) $department->getKey(),
                'department_name' => (string) $department->name,
                'department_code' => $department->code,
                'employee_count' => $members->count(),
            ] + $row;
            if ($row['active_seconds'] !== null) {
                $orgActive += $row['active_seconds'];
                $orgIdle += $row['idle_seconds'];
            }
        }

        return $this->rankedResponse($rows, $orgActive, $orgIdle, $first, $last,
            $departments->isEmpty() ? 'No departments are visible to this account — employees see their own analytics only; Managers and Team Leaders see departments of employees they may view.' : null);
    }

    /**
     * Batch-fetch activity rows for exactly the groups that will be
     * aggregated (same budget walk as the row loop), so each groupRow()
     * then costs zero queries.
     *
     * @param  list<Collection<int, Employee>>  $groups
     */
    private function primeWithinBudget(User $actor, array $groups, CarbonImmutable $first, CarbonImmutable $last): void
    {
        $budget = self::MAX_EMPLOYEES_PER_REQUEST;
        $union = collect();
        foreach ($groups as $members) {
            if ($members->count() > $budget) {
                continue;
            }
            $budget -= $members->count();
            $union = $union->merge($members);
        }
        $this->aggregator->prime($actor, $union->unique('id')->values(), $first, $last);
    }

    /**
     * @param  Collection<int, Employee>  $members
     * @return array<string, mixed>
     */
    private function groupRow(User $actor, Collection $members, CarbonImmutable $first, CarbonImmutable $last, string $timezone, int $budget): array
    {
        if ($members->count() > $budget) {
            return $this->skippedRow($members->count(), $budget);
        }
        $result = $this->aggregator->dayTotalsForEmployees($members, $first, $last, $timezone, $actor);
        $totals = $result['totals'];

        return [
            'active_seconds' => $totals['active_seconds'],
            'idle_seconds' => $totals['idle_seconds'],
            'productive_seconds' => $totals['productive_seconds'],
            'verified_productive_seconds' => $totals['verified_productive_seconds'],
            'break_seconds' => $totals['break_seconds'],
            'unknown_seconds' => $totals['unknown_seconds'],
            'worked_days' => $totals['worked_days'],
            'productivity_percent' => $totals['productivity_percent'],
            'skipped' => null,
            '_budget_left' => $budget - $members->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function skippedRow(int $memberCount, int $budget): array
    {
        return [
            'active_seconds' => null, 'idle_seconds' => null, 'productive_seconds' => null,
            'verified_productive_seconds' => null, 'break_seconds' => null, 'unknown_seconds' => null,
            'worked_days' => null, 'productivity_percent' => null,
            'skipped' => 'Employee budget of '.self::MAX_EMPLOYEES_PER_REQUEST.' exceeded ('.$memberCount.' members, '.$budget.' left).',
            '_budget_left' => $budget,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function rankedResponse(array $rows, int $orgActive, int $orgIdle, CarbonImmutable $first, CarbonImmutable $last, ?string $note): array
    {
        usort($rows, static fn (array $a, array $b): int => ($b['productivity_percent'] ?? -1) <=> ($a['productivity_percent'] ?? -1));
        foreach ($rows as $index => &$row) {
            $row['rank'] = $row['productivity_percent'] === null ? null : $index + 1;
        }
        unset($row);

        return [
            'month' => $first->format('Y-m'),
            'from' => $first->toDateString(),
            'to' => $last->toDateString(),
            'timezone' => (string) config('app.business_timezone', 'Asia/Kolkata'),
            'rows' => $rows,
            'organization_productivity_percent' => ProductivityAggregator::productivityPercent($orgActive, $orgIdle),
            'organization_active_seconds' => $orgActive,
            'organization_idle_seconds' => $orgIdle,
            'basis' => 'completed_sessions',
            'note' => $note,
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function monthBounds(?string $month, string $timezone): array
    {
        $first = null;
        if ($month !== null && preg_match('/\A\d{4}-\d{2}\z/', $month) === 1) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m', $month, $timezone);
            if ($parsed !== false) {
                $first = $parsed->startOfMonth();
            }
        }
        $first ??= CarbonImmutable::now($timezone)->startOfMonth();

        return [$first, $first->endOfMonth()];
    }

    /** @return Collection<int, Team> */
    private function visibleTeams(User $actor): Collection
    {
        if ($this->isOrgViewer($actor)) {
            return Team::query()->with('department')->where('status', 'active')->orderBy('name')->get();
        }

        $scope = app(\App\Services\Employees\EmployeeScopedAuthorization::class);
        // Employees (view-own only) get no comparison rows; Managers and
        // Team Leaders see led teams plus teams containing members of
        // their reporting subtree (a Manager need not be a team member).
        if (! $scope->hasPermission($actor, 'attendance.history.view.department')
            && ! $scope->hasPermission($actor, 'attendance.history.view.team')) {
            return collect();
        }
        $teamIds = $scope->subtreeTeamIds($actor);

        return $teamIds === [] ? collect()
            : Team::query()->with('department')->whereIn('id', $teamIds)->where('status', 'active')->orderBy('name')->get();
    }

    /** @return Collection<int, Department> */
    private function visibleDepartments(User $actor): Collection
    {
        $designationIds = $this->attendance->viewableEmployees($actor)
            ->whereNotNull('employees.designation_id')
            ->pluck('employees.designation_id')->unique()->values()->all();
        if ($designationIds === []) {
            return collect();
        }
        $departmentIds = DB::table('designations')->whereIn('id', $designationIds)
            ->whereNotNull('department_id')->pluck('department_id')->unique()->values()->all();

        return $departmentIds === [] ? collect()
            : Department::query()->whereIn('id', $departmentIds)->orderBy('name')->get();
    }

    /** @return Collection<int, Employee> */
    private function visibleTeamMembers(User $actor, int $teamId): Collection
    {
        $members = $this->teamMembers($teamId);
        if ($this->isOrgViewer($actor) || $this->isTeamLeader($actor, $teamId)) {
            return $members->values();
        }
        $scope = app(\App\Services\Employees\EmployeeScopedAuthorization::class);
        $subtreeIds = $scope->descendantEmployeeIds($actor);
        $actorEmployeeId = $scope->activeEmployeeId($actor);
        if ($actorEmployeeId !== null) {
            $subtreeIds[] = $actorEmployeeId;
        }
        // One query for the viewable subset of this team, instead of an
        // exists() round trip per member.
        $viewableIds = $this->attendance->viewableEmployees($actor)
            ->whereIn('employees.id', $members->pluck('id')->all())
            ->pluck('employees.id')->map(static fn ($id): int => (int) $id)->all();

        return $members->filter(fn (Employee $e): bool => in_array((int) $e->getKey(), $subtreeIds, true)
            || in_array((int) $e->getKey(), $viewableIds, true))->values();
    }

    private function isTeamLeader(User $actor, int $teamId): bool
    {
        return RequestMemo::remember('analytics.team_leader.'.$actor->getKey().'.'.$teamId,
            fn (): bool => $this->resolveIsTeamLeader($actor, $teamId));
    }

    private function resolveIsTeamLeader(User $actor, int $teamId): bool
    {
        $leaderId = app(\App\Services\Employees\EmployeeScopedAuthorization::class)->activeEmployeeId($actor);
        if ($leaderId === null || ! RequestMemo::hasTable('team_lead_assignments')) {
            return false;
        }
        $now = CarbonImmutable::now('UTC');

        return DB::table('team_lead_assignments')
            ->where('team_id', $teamId)->where('employee_id', $leaderId)
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->exists();
    }

    /** @return Collection<int, Employee> */
    private function teamMembers(int $teamId): Collection
    {
        $now = CarbonImmutable::now('UTC');

        return Employee::query()
            ->join('team_members as tm', 'tm.employee_id', '=', 'employees.id')
            ->where('tm.team_id', $teamId)->where('tm.status', 'active')
            ->where('tm.effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('tm.effective_to')->orWhere('tm.effective_to', '>', $now))
            ->where('employees.status', 'active')->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->select('employees.*')->distinct()->get();
    }

    private function isOrgViewer(User $actor): bool
    {
        // Memoized per request; permission check first (request-cached,
        // no query) so non-org viewers never pay the count query. This
        // was re-run per team/member in the analytics loops.
        return RequestMemo::remember('analytics.org_viewer.'.$actor->getKey(), fn (): bool =>
            app(\App\Services\Employees\EmployeeScopedAuthorization::class)->hasPermission($actor, 'attendance.history.view.all')
            && $this->attendance->viewableEmployees($actor)->count() > 0);
    }
}
