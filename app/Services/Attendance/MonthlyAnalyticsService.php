<?php

namespace App\Services\Attendance;

use App\Models\Department;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Monthly performance analytics (Dec 2026, audit #13c — was NOT DONE).
 *
 * Read-only aggregates, no new tables. Per-day figures come from the SAME
 * calculation as the daily work-mode summary: WorkModeService::activityReport
 * (which calls WorkModeSummaryCalculator::calculateActivity per day), so a
 * month's totals reconcile exactly with the daily numbers the portal
 * already shows. One honest limit, inherited from that report: only
 * COMPLETED sessions (clocked out) are counted — an open session today
 * appears in the live work-mode summary / SSE feed, and lands in the
 * monthly figures after clock-out.
 *
 * Scoping reuses the existing attendance visibility rules
 * (AttendanceAuthorization::viewableEmployees — view.all / view.department /
 * view.team / view-own). No new auth system is invented:
 * - employee (view-own only): self; ?employee_id must be self.
 * - Manager / Team Leader: their team (leader-scoped employees);
 *   ?team_id narrows to one team they lead or that contains members of
 *   their reporting subtree, 404 otherwise.
 * - Admin / HR (view.all): the organisation; ?employee_id / ?department_id
 *   narrow it, 404 when the employee is outside the visible set.
 *
 * The response also carries the weekly productivity score (#13b: current
 * week Mon–Sun, active/(active+idle) % + productive seconds + total idle)
 * and, for team/department scope, per-employee rows with ranking plus team
 * and department averages (#13d/#13e).
 */
class MonthlyAnalyticsService
{
    public function __construct(
        private readonly WorkModeService $workModes,
        private readonly AttendanceAuthorization $attendance,
        private readonly ProductivityAggregator $aggregator,
    ) {}

    /** @return array<string, mixed> */
    public function monthly(User $actor, ?string $month, ?int $employeeId, ?int $teamId, ?int $departmentId): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $first = $this->monthStart($month, $timezone);
        $last = $first->endOfMonth();
        $scope = $this->resolveScope($actor, $employeeId, $teamId, $departmentId);
        $employees = $scope['employees'];

        $days = $this->aggregator->daysForEmployees($actor, $employees, $first, $last, $timezone);
        $totals = $this->aggregator->sumDays($days);
        $prevFirst = $first->subMonthNoOverflow()->startOfMonth();
        $previousDays = $this->daysForEmployees($actor, $employees, $prevFirst, $prevFirst->endOfMonth(), $timezone);
        $previous = $this->previousMonth($prevFirst, $previousDays, $totals);
        $weekly = $this->weekly($actor, $employees, $timezone, $first, $last, $days, $previousDays);

        $response = [
            'month' => $first->format('Y-m'),
            'timezone' => $timezone,
            'scope' => [
                'type' => $scope['type'],
                'employee_id' => $scope['employee_id'],
                'team_id' => $scope['team_id'],
                'department_id' => $scope['department_id'],
                'employee_count' => $employees->count(),
            ],
            'days' => $days,
            'totals' => $totals,
            'averages' => $this->averages($days, $totals),
            'previous_month' => $previous,
            'weekly' => $weekly,
            'basis' => 'completed_sessions',
            'notes' => [
                'Only completed (clocked-out) sessions are counted; an open session today appears after clock-out.',
                'Productive seconds use the spec formula Login − Idle − Break; verified productive seconds also remove unknown/unverified seconds.',
            ],
        ];

        if (in_array($scope['type'], ['team', 'department'], true)) {
            $response['employees'] = $this->employeeRows($actor, $employees, $first, $last, $timezone, $scope);
        }

        return $response;
    }

    /**
     * Daily / weekly / monthly switcher for the Admin dashboard analytics
     * (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
     *
     * Same source as monthly(): per-day figures come from
     * WorkModeService::activityReport, so the switcher reconciles exactly
     * with the daily numbers the portal already shows and with the monthly
     * totals. Daily = one date; weekly = the Mon–Sun week containing the
     * date; monthly = the calendar month containing the date (same shape as
     * monthly(), without the previous-month comparison and weekly score).
     *
     * @return array<string, mixed>
     */
    public function range(User $actor, string $range, ?string $date, ?int $employeeId, ?int $teamId, ?int $departmentId): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $anchor = $this->anchorDate($date, $timezone);
        [$first, $last] = match ($range) {
            'daily' => [$anchor, $anchor],
            'weekly' => [$anchor->startOfWeek(CarbonImmutable::MONDAY), $anchor->endOfWeek(CarbonImmutable::SUNDAY)],
            default => [$anchor->startOfMonth(), $anchor->endOfMonth()],
        };
        $scope = $this->resolveScope($actor, $employeeId, $teamId, $departmentId);
        $employees = $scope['employees'];

        $days = $this->daysForEmployees($actor, $employees, $first, $last, $timezone);
        $totals = $this->sumDays($days);

        return [
            'range' => $range,
            'start' => $first->toDateString(),
            'end' => $last->toDateString(),
            'month' => $range === 'monthly' ? $first->format('Y-m') : null,
            'timezone' => $timezone,
            'scope' => [
                'type' => $scope['type'],
                'employee_id' => $scope['employee_id'],
                'team_id' => $scope['team_id'],
                'department_id' => $scope['department_id'],
                'employee_count' => $employees->count(),
            ],
            'days' => $days,
            'totals' => $totals,
            'averages' => $this->averages($days, $totals),
            'basis' => 'completed_sessions',
            'notes' => [
                'Only completed (clocked-out) sessions are counted; an open session today appears after clock-out.',
                'Productive seconds use the spec formula Login − Idle − Break; verified productive seconds also remove unknown/unverified seconds.',
            ],
        ];
    }

    /**
     * Department performance scores (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
     *
     * One row per department that has viewable employees, with the SAME
     * productivity formula as the Productive Hours metric
     * (active / (active + idle) %, from WorkModeService::activityReport via
     * daysForEmployees). Rows are ordered best-first; departments with no
     * recorded activity have a null score and sort last.
     *
     * @return array<string, mixed>
     */
    public function departmentScores(User $actor, ?string $month): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $first = $this->monthStart($month, $timezone);
        $last = $first->endOfMonth();
        // Viewable employees fetched once (with designation) and grouped
        // in PHP, instead of one whereHas query per department.
        $viewableByDepartment = $this->attendance->viewableEmployees($actor)
            ->with('designation')->get()
            ->groupBy(fn (Employee $e) => $e->designation?->department_id);

        $this->aggregator->prime($actor,
            $viewableByDepartment->flatten()->unique('id')->values(), $first, $last);

        $rows = [];
        foreach (Department::query()->orderBy('name')->get() as $department) {
            $employees = $viewableByDepartment->get($department->getKey(), collect());
            if ($employees->isEmpty()) {
                continue;
            }
            $totals = $this->sumDays($this->daysForEmployees($actor, $employees, $first, $last, $timezone));
            $rows[] = [
                'department_id' => (int) $department->getKey(),
                'department_name' => $department->name,
                'employee_count' => $employees->count(),
                'worked_days' => $totals['worked_days'],
                'active_seconds' => $totals['active_seconds'],
                'idle_seconds' => $totals['idle_seconds'],
                'productive_seconds' => $totals['productive_seconds'],
                'verified_productive_seconds' => $totals['verified_productive_seconds'],
                'break_seconds' => $totals['break_seconds'],
                'unknown_seconds' => $totals['unknown_seconds'],
                'productivity_percent' => $totals['productivity_percent'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => ($b['productivity_percent'] ?? -1) <=> ($a['productivity_percent'] ?? -1)
            ?: strcasecmp((string) $a['department_name'], (string) $b['department_name']));
        foreach ($rows as $index => &$row) {
            $row['rank'] = $index + 1;
        }
        unset($row);

        return [
            'month' => $first->format('Y-m'),
            'timezone' => $timezone,
            'basis' => 'completed_sessions',
            'departments' => $rows,
        ];
    }

    /**
     * Team ranking (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
     *
     * One row per team that has viewable members, ordered best-first by the
     * same productivity formula as departmentScores. Teams with no recorded
     * activity have a null score and sort last.
     *
     * @return array<string, mixed>
     */
    public function teamRanking(User $actor, ?string $month): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $first = $this->monthStart($month, $timezone);
        $last = $first->endOfMonth();

        $teams = Team::query()->with('department')->orderBy('name')->get();
        $membersByTeam = $this->teamMembersForTeams($teams->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        $visibleByTeam = [];
        foreach ($teams as $team) {
            $members = $membersByTeam[(int) $team->getKey()] ?? collect();
            if ($members->isEmpty()) {
                continue;
            }
            // Same visibility filter as the team branch of resolveScope
            // (includes reporting-subtree members for Managers).
            $visible = $this->visibleTeamMembers($actor, (int) $team->getKey(), $members);
            if ($visible->isNotEmpty()) {
                $visibleByTeam[(int) $team->getKey()] = $visible;
            }
        }
        $this->aggregator->prime($actor,
            collect($visibleByTeam)->flatten()->unique('id')->values(), $first, $last);

        $rows = [];
        foreach ($teams as $team) {
            $visible = $visibleByTeam[(int) $team->getKey()] ?? null;
            if ($visible === null) {
                continue;
            }
            $totals = $this->sumDays($this->daysForEmployees($actor, $visible, $first, $last, $timezone));
            $rows[] = [
                'team_id' => (int) $team->getKey(),
                'team_name' => $team->name,
                'department_id' => $team->department_id,
                'department_name' => $team->department?->name,
                'member_count' => $visible->count(),
                'worked_days' => $totals['worked_days'],
                'active_seconds' => $totals['active_seconds'],
                'idle_seconds' => $totals['idle_seconds'],
                'productive_seconds' => $totals['productive_seconds'],
                'verified_productive_seconds' => $totals['verified_productive_seconds'],
                'break_seconds' => $totals['break_seconds'],
                'unknown_seconds' => $totals['unknown_seconds'],
                'productivity_percent' => $totals['productivity_percent'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => ($b['productivity_percent'] ?? -1) <=> ($a['productivity_percent'] ?? -1)
            ?: strcasecmp((string) $a['team_name'], (string) $b['team_name']));
        foreach ($rows as $index => &$row) {
            $row['rank'] = $index + 1;
        }
        unset($row);

        return [
            'month' => $first->format('Y-m'),
            'timezone' => $timezone,
            'basis' => 'completed_sessions',
            'teams' => $rows,
        ];
    }

    /** @return array{type: string, employee_id: int|null, team_id: int|null, department_id: int|null, employees: \Illuminate\Support\Collection<int, Employee>} */
    private function resolveScope(User $actor, ?int $employeeId, ?int $teamId, ?int $departmentId): array
    {
        $viewable = $this->attendance->viewableEmployees($actor);

        if ($employeeId !== null) {
            $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
            $this->attendance->assertCanViewEmployee($actor, $employee);

            return ['type' => 'employee', 'employee_id' => $employeeId, 'team_id' => null,
                'department_id' => null, 'employees' => collect([$employee])];
        }

        if ($teamId !== null) {
            $team = Team::query()->whereKey($teamId)->firstOrFail();
            $members = $this->teamMembers($teamId);
            abort_unless($members->isNotEmpty(), 404);
            // Admin/HR (view.all) may view any team; a leader may view a team
            // they lead; a Manager/Team Leader may view a team containing
            // members of their reporting subtree (membership not required);
            // anyone else gets 404 (same shape as the other attendance
            // visibility denials).
            abort_unless($this->isOrgViewer($actor) || $this->isTeamLeader($actor, $teamId)
                || $this->isSubtreeTeamViewer($actor, $teamId), 404);
            $visible = $this->visibleTeamMembers($actor, $teamId, $members);

            return ['type' => 'team', 'employee_id' => null, 'team_id' => $teamId,
                'department_id' => null, 'employees' => $visible];
        }

        if ($departmentId !== null) {
            $inDepartment = $viewable->whereHas('designation', fn ($q) => $q->where('department_id', $departmentId))->get();
            abort_unless($inDepartment->isNotEmpty(), 404);

            return ['type' => 'department', 'employee_id' => null, 'team_id' => null,
                'department_id' => $departmentId, 'employees' => $inDepartment];
        }

        if ($this->isOrgViewer($actor)) {
            return ['type' => 'organization', 'employee_id' => null, 'team_id' => null,
                'department_id' => null, 'employees' => $viewable->get()];
        }

        $scoped = $viewable->get();

        return ['type' => $scoped->count() === 1 && (int) $scoped->first()->user_id === (int) $actor->getKey() ? 'employee' : 'team',
            'employee_id' => null, 'team_id' => null, 'department_id' => null, 'employees' => $scoped];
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

    private function isSubtreeTeamViewer(User $actor, int $teamId): bool
    {
        $scope = app(\App\Services\Employees\EmployeeScopedAuthorization::class);
        if (! $scope->hasPermission($actor, 'attendance.history.view.department')
            && ! $scope->hasPermission($actor, 'attendance.history.view.team')) {
            return false;
        }

        return in_array($teamId, $scope->subtreeTeamIds($actor), true);
    }

    /**
     * Members the actor may see in a team they can access: attendance-
     * viewable members, plus reporting-subtree members and the actor
     * themself; a team leader sees the whole team they lead.
     *
     * @param  \Illuminate\Support\Collection<int, Employee>  $members
     * @return \Illuminate\Support\Collection<int, Employee>
     */
    private function visibleTeamMembers(User $actor, int $teamId, \Illuminate\Support\Collection $members): \Illuminate\Support\Collection
    {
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

    /** @return \Illuminate\Support\Collection<int, Employee> */
    private function teamMembers(int $teamId): \Illuminate\Support\Collection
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

    /**
     * Active members for many teams in one query, grouped by team id.
     * Same membership window as teamMembers().
     *
     * @param  list<int>  $teamIds
     * @return array<int, \Illuminate\Support\Collection<int, Employee>>
     */
    private function teamMembersForTeams(array $teamIds): array
    {
        if ($teamIds === []) {
            return [];
        }
        $now = CarbonImmutable::now('UTC');
        $rows = Employee::query()
            ->join('team_members as tm', 'tm.employee_id', '=', 'employees.id')
            ->whereIn('tm.team_id', $teamIds)->where('tm.status', 'active')
            ->where('tm.effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('tm.effective_to')->orWhere('tm.effective_to', '>', $now))
            ->where('employees.status', 'active')->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->select('employees.*', 'tm.team_id as membership_team_id')->distinct()->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->membership_team_id][] = $row;
        }

        return array_map(static fn (array $members) => collect($members), $grouped);
    }

    private function monthStart(?string $month, string $timezone): CarbonImmutable
    {
        if ($month !== null && preg_match('/\A\d{4}-\d{2}\z/', $month) === 1) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m', $month, $timezone);
            if ($parsed !== false) {
                return $parsed->startOfMonth();
            }
        }

        return CarbonImmutable::now($timezone)->startOfMonth();
    }

    private function anchorDate(?string $date, string $timezone): CarbonImmutable
    {
        if ($date !== null && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) === 1) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);
            if ($parsed !== false) {
                return $parsed;
            }
        }

        return CarbonImmutable::now($timezone);
    }

    /**
     * Delegates to the shared ProductivityAggregator so monthly, weekly,
     * team/department and admin-dashboard numbers can never drift apart.
     *
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     * @return list<array<string, mixed>>
     */
    private function daysForEmployees(User $actor, \Illuminate\Support\Collection $employees, CarbonImmutable $first, CarbonImmutable $last, string $timezone): array
    {
        return $this->aggregator->daysForEmployees($actor, $employees, $first, $last, $timezone);
    }

    /** @param list<array<string, mixed>> $days @return array<string, mixed> */
    private function sumDays(array $days): array
    {
        return $this->aggregator->sumDays($days);
    }

    /** @param list<array<string, mixed>> $days @return array<string, mixed> */
    private function averages(array $days, array $totals): array
    {
        $worked = max(1, (int) $totals['worked_days']);

        return [
            'per_worked_day' => [
                'active_seconds' => (int) round($totals['active_seconds'] / $worked),
                'idle_seconds' => (int) round($totals['idle_seconds'] / $worked),
                'productive_seconds' => (int) round($totals['productive_seconds'] / $worked),
                'break_seconds' => (int) round($totals['break_seconds'] / $worked),
            ],
            'per_calendar_day' => [
                'active_seconds' => (int) round($totals['active_seconds'] / max(1, count($days))),
                'productive_seconds' => (int) round($totals['productive_seconds'] / max(1, count($days))),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $days  Previous month's aggregated days.
     * @return array<string, mixed>
     */
    private function previousMonth(CarbonImmutable $prevFirst, array $days, array $currentTotals): array
    {
        $totals = $this->sumDays($days);
        $current = $currentTotals;

        return [
            'month' => $prevFirst->format('Y-m'),
            'totals' => $totals,
            'delta_percent' => [
                'productive_seconds' => $totals['productive_seconds'] > 0
                    ? (int) round(($current['productive_seconds'] - $totals['productive_seconds']) / $totals['productive_seconds'] * 100)
                    : null,
                'productivity_percent_points' => $totals['productivity_percent'] === null || $current['productivity_percent'] === null
                    ? null
                    : $current['productivity_percent'] - $totals['productivity_percent'],
            ],
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     * @param  list<array<string, mixed>>  $monthDays  Requested month's aggregated days.
     * @param  list<array<string, mixed>>  $previousDays  Previous month's aggregated days.
     * @return array<string, mixed>
     */
    private function weekly(User $actor, \Illuminate\Support\Collection $employees, string $timezone, CarbonImmutable $first, CarbonImmutable $last, array $monthDays, array $previousDays): array
    {
        $today = CarbonImmutable::now($timezone);
        $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
        $weekEnd = $weekStart->endOfWeek(CarbonImmutable::SUNDAY);
        // When the requested month is the current month and the whole
        // week falls inside previous+current month, the week's days are
        // already in hand — slicing them avoids a third batch fetch.
        // (Weekly is always the CURRENT week, even for a past ?month=.)
        if ($first->equalTo($today->startOfMonth()) && $weekEnd->lessThanOrEqualTo($last)) {
            $byDate = [];
            foreach (array_merge($previousDays, $monthDays) as $day) {
                $byDate[$day['date']] = $day;
            }
            $days = [];
            for ($cursor = $weekStart; $cursor->lessThanOrEqualTo($weekEnd); $cursor = $cursor->addDay()) {
                $days[] = $byDate[$cursor->toDateString()]
                    ?? $this->aggregator->emptyDay($cursor->toDateString());
            }
        } else {
            $days = $this->daysForEmployees($actor, $employees, $weekStart, $weekEnd, $timezone);
        }
        $totals = $this->sumDays($days);

        return [
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            // Same number as WeeklyProductivityScore::score($days): the
            // worked-seconds-weighted mean of the daily productivity %,
            // which equals the aggregate active/(active+idle) ratio.
            'score' => WeeklyProductivityScore::score($days),
            'productive_seconds' => $totals['productive_seconds'],
            'active_seconds' => $totals['active_seconds'],
            'idle_seconds' => $totals['idle_seconds'],
            'worked_days' => $totals['worked_days'],
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Employee>  $employees
     * @return array<string, mixed>
     */
    private function employeeRows(User $actor, \Illuminate\Support\Collection $employees, CarbonImmutable $first, CarbonImmutable $last, string $timezone, array $scope): array
    {
        // designation/user are read per row below; load once for the set.
        $employees->loadMissing(['designation', 'user']);
        $rows = [];
        foreach ($employees as $employee) {
            $days = $this->daysForEmployees($actor, collect([$employee]), $first, $last, $timezone);
            $totals = $this->sumDays($days);
            $rows[] = [
                'employee_id' => (int) $employee->getKey(),
                'employee_number' => $employee->employee_number,
                'full_name' => trim(($employee->first_name ?? '').' '.($employee->last_name ?? '')) ?: $employee->user?->name,
                'department_id' => $employee->designation?->department_id,
                'active_seconds' => $totals['active_seconds'],
                'idle_seconds' => $totals['idle_seconds'],
                'productive_seconds' => $totals['productive_seconds'],
                'verified_productive_seconds' => $totals['verified_productive_seconds'],
                'break_seconds' => $totals['break_seconds'],
                'unknown_seconds' => $totals['unknown_seconds'],
                'worked_days' => $totals['worked_days'],
                'productivity_percent' => $totals['productivity_percent'],
            ];
        }
        usort($rows, static fn (array $a, array $b): int => ($b['productivity_percent'] ?? -1) <=> ($a['productivity_percent'] ?? -1));
        foreach ($rows as $index => &$row) {
            $row['rank'] = $index + 1;
        }
        unset($row);

        $avg = static function (array $values): ?int {
            $values = array_values(array_filter($values, static fn ($v): bool => $v !== null));
            return $values === [] ? null : (int) round(array_sum($values) / count($values));
        };
        $teamAverage = $avg(array_column($rows, 'productivity_percent'));

        // Department average: mean productivity across every viewable employee
        // in the same department(s) as the scoped employees. Bounded: skipped
        // (null) when that population is over 50, so the endpoint stays fast.
        $departmentIds = array_values(array_unique(array_filter(array_column($rows, 'department_id'))));
        $departmentAverage = null;
        if ($departmentIds !== []) {
            $deptEmployees = $this->attendance->viewableEmployees($actor)
                ->whereHas('designation', fn ($q) => $q->whereIn('department_id', $departmentIds))->get();
            if ($deptEmployees->count() <= 50) {
                $deptScores = [];
                foreach ($deptEmployees as $deptEmployee) {
                    $days = $this->daysForEmployees($actor, collect([$deptEmployee]), $first, $last, $timezone);
                    $deptScores[] = $this->sumDays($days)['productivity_percent'];
                }
                $departmentAverage = $avg($deptScores);
            }
        }

        return [
            'rows' => $rows,
            'team_average_productivity_percent' => $scope['type'] === 'team' ? $teamAverage : null,
            'department_average_productivity_percent' => $departmentAverage,
            'note' => $scope['type'] === 'department'
                ? 'Team average is null for a department scope (no single team); department average is the mean across the rows above.'
                : null,
        ];
    }
}
