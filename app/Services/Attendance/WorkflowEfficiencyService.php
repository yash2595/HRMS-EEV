<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Workflow efficiency report (spec-compliance gap, worker 3).
 *
 * Per-employee and per-team rows combining task completion with tracked
 * time for one period (max 31 days, matching the activity-report cap so
 * tracked totals reconcile exactly with the daily/monthly numbers):
 *
 * - Work tasks (work_tasks, assignee) + project tasks (project_tasks,
 *   assigned_employee_id or a project_task_assignments row overlapping
 *   the period, deduplicated per employee/task).
 * - "Assigned" = task created inside the period (business timezone).
 *   "Completed" = the subset now done/completed. "On time" = completion
 *   date (business tz) on/before the due date; tasks without a due date
 *   or without a completion timestamp are excluded from that rate.
 *   Project-task completion time comes from project_task_status_history
 *   (latest transition to completed), falling back to updated_at.
 *   "Overdue" = still open (not done/completed/declined/cancelled) with
 *   a due date before the as-of date (min(today, period end)).
 * - Tracked time comes from ProductivityAggregator (the same buckets as
 *   monthly analytics: active / productive / verified productive / idle),
 *   never from a parallel calculation.
 * - Derived: completion rate, on-time rate, average completion time
 *   (created -> completed), completed tasks per productive hour and
 *   productive seconds per completed task. This is an efficiency report,
 *   NOT a KPI score — no KPI formula is invented here.
 *
 * Scoping reuses AttendanceAuthorization::viewableEmployees, identical to
 * monthly analytics: Admin/HR org-wide, Manager department+subtree,
 * Team Leader team/subtree, Employee self only. Asking for an employee
 * outside the visible set 404s; asking for a team with no visible
 * members 404s. Team rows aggregate the visible members of each team;
 * an employee in two teams counts in both team rows (org totals count
 * each employee once).
 */
class WorkflowEfficiencyService
{
    public const MAX_PERIOD_DAYS = 31;

    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly ProductivityAggregator $aggregator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function report(User $actor, ?string $from, ?string $to, ?int $employeeId, ?int $teamId): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        [$first, $last] = $this->period($from, $to, $timezone);
        $employees = $this->resolveEmployees($actor, $employeeId, $teamId);

        $this->aggregator->prime($actor, $employees, $first, $last);
        $employees->loadMissing('user');

        $taskMetrics = $this->taskMetrics($employees, $first, $last, $timezone);
        $rows = [];
        foreach ($employees as $employee) {
            $id = (int) $employee->getKey();
            $tracked = $this->aggregator->sumDays(
                $this->aggregator->daysForEmployees($actor, collect([$employee]), $first, $last, $timezone)
            );
            $rows[] = $this->row(
                [
                    'employee_id' => $id,
                    'employee_number' => $employee->employee_number,
                    'full_name' => trim(($employee->first_name ?? '').' '.($employee->last_name ?? ''))
                        ?: ($employee->user?->name ?? $employee->employee_number),
                ],
                $taskMetrics[$id] ?? $this->emptyTaskMetrics(),
                $tracked,
            );
        }
        usort($rows, static fn (array $a, array $b): int =>
            ($b['tasks']['completed'] <=> $a['tasks']['completed'])
            ?: strcasecmp((string) $a['full_name'], (string) $b['full_name']));

        return [
            'period' => [
                'from' => $first->toDateString(),
                'to' => $last->toDateString(),
                'timezone' => $timezone,
                'as_of' => $this->asOf($last, $timezone)->toDateString(),
            ],
            'scope' => [
                'employee_id' => $employeeId,
                'team_id' => $teamId,
                'employee_count' => $employees->count(),
            ],
            'basis' => 'completed_sessions',
            'employees' => $rows,
            'teams' => $this->teamRows($rows),
            'totals' => $this->aggregate($rows),
            'notes' => [
                'Assigned = task created in the period; completed/on-time/overdue follow the definitions in WorkflowEfficiencyService.',
                'Tracked time uses the same completed-session buckets as monthly analytics.',
                'Efficiency figures only — this is not a KPI score; KPI rules are still pending Director approval.',
            ],
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(?string $from, ?string $to, string $timezone): array
    {
        $now = CarbonImmutable::now($timezone);
        $first = $from !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone)
            : $now->startOfMonth();
        $last = $to !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)
            : $first->endOfMonth();
        abort_if($first === false || $last === false, 422, 'Choose valid period dates.');
        abort_if($last->lessThan($first), 422, 'The period end must follow the period start.');
        abort_if($first->diffInDays($last) + 1 > self::MAX_PERIOD_DAYS, 422,
            'Workflow efficiency periods are limited to '.self::MAX_PERIOD_DAYS.' days so tracked totals reconcile with the activity report.');

        return [$first->startOfDay(), $last->startOfDay()];
    }

    private function asOf(CarbonImmutable $last, string $timezone): CarbonImmutable
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return $today->lessThan($last) ? $today : $last;
    }

    /** @return Collection<int, Employee> */
    private function resolveEmployees(User $actor, ?int $employeeId, ?int $teamId): Collection
    {
        if ($employeeId !== null) {
            $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
            $this->attendance->assertCanViewEmployee($actor, $employee);

            return collect([$employee]);
        }

        $viewable = $this->attendance->viewableEmployees($actor);
        if ($teamId !== null) {
            $memberIds = $this->teamMemberIds([$teamId])[$teamId] ?? [];
            $employees = $viewable->whereIn('employees.id', $memberIds === [] ? [0] : $memberIds)->get();
            abort_if($employees->isEmpty(), 404);

            return $employees;
        }

        return $viewable->get();
    }

    /**
     * Current active team memberships grouped by team (same basis as
     * monthly analytics team scope; membership history is not replayed
     * for past periods).
     *
     * @param  list<int>  $teamIds  Empty = every team.
     * @return array<int, list<int>>
     */
    private function teamMemberIds(array $teamIds): array
    {
        if (! RequestMemo::hasTable('team_members')) {
            return [];
        }
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $query = DB::table('team_members')->where('status', 'active')
            ->where('effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now));
        if ($teamIds !== []) {
            $query->whereIn('team_id', $teamIds);
        }
        $grouped = [];
        foreach ($query->get(['team_id', 'employee_id']) as $row) {
            $grouped[(int) $row->team_id][] = (int) $row->employee_id;
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $grouped);
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, mixed>> Task metrics keyed by employee id.
     */
    private function taskMetrics(Collection $employees, CarbonImmutable $first, CarbonImmutable $last, string $timezone): array
    {
        $ids = $employees->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $metrics = [];
        if ($ids === []) {
            return $metrics;
        }
        $fromUtc = $first->startOfDay()->utc()->format('Y-m-d H:i:s');
        $toUtc = $last->endOfDay()->utc()->format('Y-m-d H:i:s');
        $asOf = $this->asOf($last, $timezone)->toDateString();

        if (RequestMemo::hasTable('work_tasks')) {
            $tasks = DB::table('work_tasks')->whereIn('assignee_employee_id', $ids)
                ->whereBetween('created_at', [$fromUtc, $toUtc])
                ->get(['assignee_employee_id', 'status', 'due_date', 'created_at', 'completed_at_utc']);
            foreach ($tasks as $task) {
                $this->accumulate($metrics, (int) $task->assignee_employee_id, 'work_tasks', [
                    'completed' => $task->status === 'done',
                    'closed_without_completion' => $task->status === 'declined',
                    'due_on' => $task->due_date !== null ? substr((string) $task->due_date, 0, 10) : null,
                    'created_at' => $task->created_at,
                    'completed_at' => $task->completed_at_utc,
                ], $asOf, $timezone);
            }
        }

        if (RequestMemo::hasTable('project_tasks')) {
            foreach ($this->projectTaskAssignments($ids, $fromUtc, $toUtc) as $assignment) {
                $this->accumulate($metrics, $assignment['employee_id'], 'project_tasks', $assignment, $asOf, $timezone);
            }
        }

        return $metrics;
    }

    /**
     * One entry per (employee, project task) created in the period where
     * the employee is the direct assignee or holds an assignment row
     * overlapping the period.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function projectTaskAssignments(array $ids, string $fromUtc, string $toUtc): array
    {
        $tasks = DB::table('project_tasks')->whereBetween('created_at', [$fromUtc, $toUtc])
            ->where(fn ($q) => $q->whereIn('assigned_employee_id', $ids)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('project_task_assignments')
                    ->whereColumn('project_task_assignments.project_task_id', 'project_tasks.id')
                    ->whereIn('project_task_assignments.employee_id', $ids)
                    ->where('project_task_assignments.status', '!=', 'cancelled')
                    ->where('project_task_assignments.effective_from_utc', '<=', $toUtc)
                    ->where(fn ($w) => $w->whereNull('project_task_assignments.effective_to_utc')
                        ->orWhere('project_task_assignments.effective_to_utc', '>=', $fromUtc))))
            ->get(['id', 'assigned_employee_id', 'status', 'due_on', 'created_at', 'updated_at']);
        if ($tasks->isEmpty()) {
            return [];
        }

        $taskIds = $tasks->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $assignees = [];
        foreach ($tasks as $task) {
            if ($task->assigned_employee_id !== null && in_array((int) $task->assigned_employee_id, $ids, true)) {
                $assignees[(int) $task->id][(int) $task->assigned_employee_id] = true;
            }
        }
        if (RequestMemo::hasTable('project_task_assignments')) {
            $rows = DB::table('project_task_assignments')->whereIn('project_task_id', $taskIds)
                ->whereIn('employee_id', $ids)->where('status', '!=', 'cancelled')
                ->where('effective_from_utc', '<=', $toUtc)
                ->where(fn ($q) => $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>=', $fromUtc))
                ->get(['project_task_id', 'employee_id']);
            foreach ($rows as $row) {
                $assignees[(int) $row->project_task_id][(int) $row->employee_id] = true;
            }
        }

        $completedAt = [];
        if (RequestMemo::hasTable('project_task_status_history')) {
            $history = DB::table('project_task_status_history')->whereIn('project_task_id', $taskIds)
                ->where('to_status', 'completed')->orderBy('changed_at_utc')
                ->get(['project_task_id', 'changed_at_utc']);
            foreach ($history as $row) {
                // Ordered ascending: the last write is the latest completion.
                $completedAt[(int) $row->project_task_id] = $row->changed_at_utc;
            }
        }

        $entries = [];
        foreach ($tasks as $task) {
            foreach (array_keys($assignees[(int) $task->id] ?? []) as $employeeId) {
                $entries[] = [
                    'employee_id' => $employeeId,
                    'completed' => $task->status === 'completed',
                    'closed_without_completion' => $task->status === 'cancelled',
                    'due_on' => $task->due_on !== null ? substr((string) $task->due_on, 0, 10) : null,
                    'created_at' => $task->created_at,
                    'completed_at' => $task->status === 'completed'
                        ? ($completedAt[(int) $task->id] ?? $task->updated_at)
                        : null,
                ];
            }
        }

        return $entries;
    }

    /**
     * @param  array<int, array<string, mixed>>  $metrics
     * @param  array<string, mixed>  $task
     */
    private function accumulate(array &$metrics, int $employeeId, string $source, array $task, string $asOf, string $timezone): void
    {
        $metrics[$employeeId] ??= $this->emptyTaskMetrics();
        foreach (['all', $source] as $bucket) {
            $metrics[$employeeId][$bucket]['assigned']++;
            if ($task['completed']) {
                $metrics[$employeeId][$bucket]['completed']++;
                if ($task['completed_at'] !== null && $task['created_at'] !== null) {
                    $created = CarbonImmutable::parse((string) $task['created_at'], 'UTC');
                    $completed = CarbonImmutable::parse((string) $task['completed_at'], 'UTC');
                    $metrics[$employeeId][$bucket]['completion_seconds_total'] += max(0, $completed->getTimestamp() - $created->getTimestamp());
                    $metrics[$employeeId][$bucket]['completion_timed']++;
                    if ($task['due_on'] !== null) {
                        $metrics[$employeeId][$bucket]['on_time_eligible']++;
                        if ($completed->setTimezone($timezone)->toDateString() <= $task['due_on']) {
                            $metrics[$employeeId][$bucket]['on_time']++;
                        }
                    }
                }
            } elseif (! $task['closed_without_completion'] && $task['due_on'] !== null && $task['due_on'] < $asOf) {
                $metrics[$employeeId][$bucket]['overdue']++;
            }
        }
    }

    /** @return array<string, array<string, int>> */
    private function emptyTaskMetrics(): array
    {
        $bucket = ['assigned' => 0, 'completed' => 0, 'on_time' => 0, 'on_time_eligible' => 0,
            'overdue' => 0, 'completion_seconds_total' => 0, 'completion_timed' => 0];

        return ['all' => $bucket, 'work_tasks' => $bucket, 'project_tasks' => $bucket];
    }

    /**
     * @param  array<string, mixed>  $identity
     * @param  array<string, array<string, int>>  $taskMetrics
     * @param  array<string, mixed>  $tracked
     * @return array<string, mixed>
     */
    private function row(array $identity, array $taskMetrics, array $tracked): array
    {
        return [
            ...$identity,
            'tasks' => $this->presentTasks($taskMetrics['all']),
            'work_tasks' => $this->presentTasks($taskMetrics['work_tasks']),
            'project_tasks' => $this->presentTasks($taskMetrics['project_tasks']),
            'tracked' => [
                'active_seconds' => (int) $tracked['active_seconds'],
                'idle_seconds' => (int) $tracked['idle_seconds'],
                'productive_seconds' => (int) $tracked['productive_seconds'],
                'verified_productive_seconds' => (int) $tracked['verified_productive_seconds'],
                'worked_days' => (int) $tracked['worked_days'],
                'productivity_percent' => $tracked['productivity_percent'],
            ],
            'efficiency' => $this->efficiency($taskMetrics['all'], (int) $tracked['productive_seconds']),
            // Raw sums kept for exact team/org aggregation, stripped before
            // the response is returned by aggregate()/teamRows() callers.
            '_raw' => ['tasks' => $taskMetrics, 'tracked' => $tracked],
        ];
    }

    /** @param array<string, int> $bucket @return array<string, mixed> */
    private function presentTasks(array $bucket): array
    {
        return [
            'assigned' => $bucket['assigned'],
            'completed' => $bucket['completed'],
            'on_time' => $bucket['on_time'],
            'on_time_eligible' => $bucket['on_time_eligible'],
            'overdue' => $bucket['overdue'],
            'completion_rate_percent' => $bucket['assigned'] > 0
                ? (int) round($bucket['completed'] / $bucket['assigned'] * 100) : null,
            'on_time_rate_percent' => $bucket['on_time_eligible'] > 0
                ? (int) round($bucket['on_time'] / $bucket['on_time_eligible'] * 100) : null,
            'avg_completion_seconds' => $bucket['completion_timed'] > 0
                ? (int) round($bucket['completion_seconds_total'] / $bucket['completion_timed']) : null,
        ];
    }

    /** @param array<string, int> $bucket @return array<string, mixed> */
    private function efficiency(array $bucket, int $productiveSeconds): array
    {
        return [
            'completed_per_productive_hour' => $productiveSeconds > 0
                ? round($bucket['completed'] / ($productiveSeconds / 3600), 2) : null,
            'productive_seconds_per_completed_task' => $bucket['completed'] > 0
                ? (int) round($productiveSeconds / $bucket['completed']) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function teamRows(array $rows): array
    {
        if (! RequestMemo::hasTable('teams')) {
            return [];
        }
        $rowsByEmployee = [];
        foreach ($rows as $row) {
            $rowsByEmployee[(int) $row['employee_id']] = $row;
        }
        $memberships = $this->teamMemberIds([]);
        $teamIds = array_keys(array_filter($memberships, static fn (array $memberIds): bool =>
            array_intersect($memberIds, array_keys($rowsByEmployee)) !== []));
        if ($teamIds === []) {
            return [];
        }
        $names = DB::table('teams')->whereIn('id', $teamIds)->pluck('name', 'id');
        $teams = [];
        foreach ($teamIds as $teamId) {
            $memberRows = array_values(array_filter(array_map(
                static fn (int $id): ?array => $rowsByEmployee[$id] ?? null,
                $memberships[$teamId],
            )));
            $teams[] = [
                'team_id' => $teamId,
                'team_name' => $names[$teamId] ?? ('Team #'.$teamId),
                'member_count' => count($memberRows),
                ...$this->aggregate($memberRows),
            ];
        }
        usort($teams, static fn (array $a, array $b): int =>
            ($b['tasks']['completed'] <=> $a['tasks']['completed'])
            ?: strcasecmp((string) $a['team_name'], (string) $b['team_name']));

        return $teams;
    }

    /**
     * Exact aggregation from the raw per-employee sums (rates and averages
     * are recomputed from totals, never averaged from rounded rows).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function aggregate(array $rows): array
    {
        $taskMetrics = $this->emptyTaskMetrics();
        $tracked = ['active_seconds' => 0, 'idle_seconds' => 0, 'productive_seconds' => 0,
            'verified_productive_seconds' => 0, 'worked_days' => 0];
        foreach ($rows as $row) {
            foreach (['all', 'work_tasks', 'project_tasks'] as $bucket) {
                foreach ($taskMetrics[$bucket] as $key => $value) {
                    $taskMetrics[$bucket][$key] = $value + (int) $row['_raw']['tasks'][$bucket][$key];
                }
            }
            foreach (array_keys($tracked) as $key) {
                $tracked[$key] += (int) $row['_raw']['tracked'][$key];
            }
        }

        return [
            'tasks' => $this->presentTasks($taskMetrics['all']),
            'work_tasks' => $this->presentTasks($taskMetrics['work_tasks']),
            'project_tasks' => $this->presentTasks($taskMetrics['project_tasks']),
            'tracked' => [
                ...$tracked,
                'productivity_percent' => ProductivityAggregator::productivityPercent(
                    $tracked['active_seconds'], $tracked['idle_seconds']),
            ],
            'efficiency' => $this->efficiency($taskMetrics['all'], $tracked['productive_seconds']),
        ];
    }

    /**
     * Strip the internal raw sums from employee rows before responding.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function present(array $report): array
    {
        $report['employees'] = array_map(static function (array $row): array {
            unset($row['_raw']);

            return $row;
        }, $report['employees']);

        return $report;
    }

    /**
     * Export table (headers + rows) for CSV/XLSX/PDF — employee rows plus
     * a TOTAL row, same numbers as the JSON report.
     *
     * @param  array<string, mixed>  $report
     * @return array{0: list<string>, 1: list<list<int|string|null>>}
     */
    public function exportTable(array $report): array
    {
        $headers = ['employee_id', 'employee_number', 'full_name', 'assigned', 'completed',
            'on_time', 'on_time_eligible', 'overdue', 'completion_rate_percent',
            'on_time_rate_percent', 'avg_completion_seconds', 'work_tasks_assigned',
            'work_tasks_completed', 'project_tasks_assigned', 'project_tasks_completed',
            'active_seconds', 'productive_seconds', 'verified_productive_seconds',
            'idle_seconds', 'worked_days', 'productivity_percent',
            'completed_per_productive_hour', 'productive_seconds_per_completed_task'];
        $line = static fn (array $identity, array $aggregate): array => [
            $identity['employee_id'] ?? '', $identity['employee_number'] ?? '', $identity['full_name'] ?? 'TOTAL',
            $aggregate['tasks']['assigned'], $aggregate['tasks']['completed'],
            $aggregate['tasks']['on_time'], $aggregate['tasks']['on_time_eligible'],
            $aggregate['tasks']['overdue'], $aggregate['tasks']['completion_rate_percent'],
            $aggregate['tasks']['on_time_rate_percent'], $aggregate['tasks']['avg_completion_seconds'],
            $aggregate['work_tasks']['assigned'], $aggregate['work_tasks']['completed'],
            $aggregate['project_tasks']['assigned'], $aggregate['project_tasks']['completed'],
            $aggregate['tracked']['active_seconds'], $aggregate['tracked']['productive_seconds'],
            $aggregate['tracked']['verified_productive_seconds'], $aggregate['tracked']['idle_seconds'],
            $aggregate['tracked']['worked_days'], $aggregate['tracked']['productivity_percent'],
            $aggregate['efficiency']['completed_per_productive_hour'] !== null
                ? (string) $aggregate['efficiency']['completed_per_productive_hour'] : null,
            $aggregate['efficiency']['productive_seconds_per_completed_task'],
        ];
        $rows = [];
        foreach ($report['employees'] as $row) {
            $rows[] = $line($row, $row);
        }
        $rows[] = $line([], $report['totals']);

        return [$headers, $rows];
    }
}
