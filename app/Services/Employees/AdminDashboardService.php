<?php

namespace App\Services\Employees;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use App\Services\Attendance\ProductivityAggregator;
use App\Services\Projects\ProjectAccess;
use App\Services\Projects\ProjectFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminDashboardService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly ProjectAccess $projectAccess,
        private readonly ProjectFinanceService $finance,
        private readonly CentralApprovalService $approvals,
        private readonly ProductivityAggregator $productivity,
    ) {}

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function dashboard(User $actor, array $filters, bool $includeAllFinanceRows = false): array
    {
        abort_unless($this->scope->hasPermission($actor, 'organization.dashboard.view'), 403);

        // 60s cache (2026-12-21 all-portal audit): ye endpoint har poll par
        // 56 query-calls fresh compute karta tha. Permission check cache se
        // pehle hai, key actor+filters par hai — scope leak nahi hoga.
        ksort($filters);
        $cacheKey = 'admin-dash:'.$actor->getKey().':'.md5(json_encode($filters).':'.($includeAllFinanceRows ? '1' : '0'));

        return Cache::remember($cacheKey, 60, fn (): array => $this->computeDashboard($actor, $filters, $includeAllFinanceRows));
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    private function computeDashboard(User $actor, array $filters, bool $includeAllFinanceRows = false): array
    {

        $from = (string) $filters['from'];
        $to = (string) $filters['to'];
        $businessTimezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $periodStartUtc = CarbonImmutable::parse($from, $businessTimezone)->startOfDay()->utc();
        $asOfUtc = CarbonImmutable::parse($to, $businessTimezone)->endOfDay()->utc();
        $asOfDate = $asOfUtc->setTimezone($businessTimezone)->toDateString();
        $employeeQuery = fn (): Builder => $this->filteredEmployees($filters, $periodStartUtc, $asOfUtc);

        $overview = [
            'headcount' => $this->widget('headcount', function () use ($employeeQuery, $asOfDate): array {
                $statusCounts = $employeeQuery()->select('employees.status')->selectRaw('COUNT(*) AS total')
                    ->groupBy('employees.status')->get()->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();
                $active = $employeeQuery()->where('employees.status', config('admin_dashboard.employee_active_status', 'active'))->whereNull('employees.archived_at')
                    ->where(fn (Builder $query) => $query->whereNull('employees.employment_ended_at')->orWhere('employees.employment_ended_at', '>', $asOfDate));
                $activeCount = (int) (clone $active)->count('employees.id');
                $probationCount = (int) (clone $active)->whereNotNull('employees.probation_ends_on')
                    ->whereRaw('COALESCE(employees.probation_extended_to, employees.probation_ends_on) >= ?', [$asOfDate])
                    ->where('employees.employment_started_at', '<=', $asOfDate)->count('employees.id');
                $departments = $employeeQuery()->leftJoin('designations', 'designations.id', '=', 'employees.designation_id')
                    ->leftJoin('departments', 'departments.id', '=', 'designations.department_id')
                    ->select('departments.id as department_id', 'departments.name as department_name')
                    ->selectRaw('COUNT(DISTINCT employees.id) AS employee_count')
                    ->selectRaw('COUNT(DISTINCT CASE WHEN employees.status = ? AND employees.archived_at IS NULL AND (employees.employment_ended_at IS NULL OR employees.employment_ended_at > ?) THEN employees.id END) AS active_employee_count', [config('admin_dashboard.employee_active_status', 'active'), $asOfDate])
                    ->groupBy('departments.id', 'departments.name')->orderByRaw('departments.name IS NULL DESC')
                    ->orderBy('departments.name')->get()->map(fn ($row): array => [
                        'department_id' => $row->department_id === null ? null : (int) $row->department_id,
                        'department_name' => $row->department_name === null ? 'Unassigned' : (string) $row->department_name,
                        'employee_count' => (int) $row->employee_count,
                        'active_employee_count' => (int) $row->active_employee_count,
                    ])->all();
                $totalEmployeeRecords = array_sum($statusCounts);
                $departmentTotal = array_sum(array_column($departments, 'employee_count'));
                $activeDepartmentTotal = array_sum(array_column($departments, 'active_employee_count'));

                return [
                    'total_employee_records' => $totalEmployeeRecords,
                    'total_employee_definition' => config('admin_dashboard.needs_management_input.total_employee_definition'),
                    'status_counts' => $statusCounts,
                    'active_employees' => $activeCount,
                    'probation_employees' => $probationCount,
                    'as_of' => $asOfDate,
                    'department_headcount' => $departments,
                    'department_headcount_total' => $departmentTotal,
                    'department_headcount_reconciles' => $departmentTotal === $totalEmployeeRecords,
                    'active_department_headcount_total' => $activeDepartmentTotal,
                    'active_department_headcount_reconciles' => $activeDepartmentTotal === $activeCount,
                ];
            }),
            'offices' => $this->widget('offices', fn (): array => $this->officeSummary()),
            'notice_period' => $this->widget('notice_period', function () use ($employeeQuery, $asOfDate): array {
                $notice = DB::table('employee_exit_records as exits')->where('exits.status', config('admin_dashboard.notice_period_status', 'notice_period'))
                    ->whereNotNull('exits.notice_given_on')->where('exits.notice_given_on', '<=', $asOfDate)
                    ->where(fn (Builder $query) => $query->whereNull('exits.last_working_day')->orWhere('exits.last_working_day', '>=', $asOfDate))
                    ->whereIn('exits.employee_id', $employeeQuery()->select('employees.id'));

                return ['employee_count' => (int) $notice->distinct()->count('exits.employee_id'), 'as_of' => $asOfDate];
            }),
            'attendance' => $this->widget('attendance', fn (): array => $this->attendanceSummary($employeeQuery, $from, $to)),
            'tcr' => $this->widget('tcr', fn (): array => $this->tcrSummary($employeeQuery, $filters, $from, $to)),
            'leave' => $this->widget('leave', fn (): array => $this->leaveSummary($employeeQuery, $from, $to, $asOfDate)),
            'performance' => $this->widget('performance', fn (): array => $this->performanceSummary($employeeQuery, $from, $to, $asOfDate, (int) ($filters['appraisal_per_page'] ?? config('admin_dashboard.default_per_page')))),
            'department_productivity' => $this->widget('department_productivity', fn (): array => $this->departmentProductivitySummary($actor, $employeeQuery, $from, $to)),
            'approvals' => $this->widget('approvals', fn (): array => $this->approvalSummary($actor, $filters)),
        ];

        $projectData = $this->widget('projects', fn (): array => $this->projectSummary($actor, $filters, $from, $to, $asOfDate, $periodStartUtc, $asOfUtc));
        $financeData = ! $this->scope->hasPermission($actor, 'finance.organization.view')
            ? ['availability' => 'restricted', 'message' => 'Finance access requires the organization finance permission.']
            : (($projectData['availability'] ?? null) !== 'available'
                ? ['availability' => 'unavailable', 'message' => 'Project finance is temporarily unavailable.']
                : $this->widget('finance', fn (): array => $this->financeSummary($actor, $filters, $projectData['data'], $includeAllFinanceRows)));
        if (is_array($projectData['data'] ?? null)) {
            unset($projectData['data']['finance_rows']);
        }

        return [
            'generated_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            'refresh_interval_ms' => (int) config('admin_dashboard.refresh_interval_ms', 30000),
            'max_per_page' => (int) config('admin_dashboard.max_per_page', 100),
            'filters' => [
                'from' => $from, 'to' => $to,
                'department_id' => $filters['department_id'] ?? null,
                'project_id' => $filters['project_id'] ?? null,
                'project_status' => $filters['project_status'] ?? null,
                'client' => $filters['client'] ?? null,
                'sort_by' => $filters['sort_by'] ?? 'project_code',
                'sort_direction' => $filters['sort_direction'] ?? 'asc',
                'page' => (int) ($filters['page'] ?? 1),
                'per_page' => (int) ($filters['per_page'] ?? config('admin_dashboard.default_per_page')),
            ],
            'definitions' => config('admin_dashboard.definitions'),
            'source_tables' => [
                'headcount' => ['employees'],
                'active_employees' => ['employees'],
                'probation_employees' => ['employees'],
                'notice_period' => ['employee_exit_records', 'employees'],
                'department_headcount' => ['employees', 'designations', 'departments'],
                'department_productivity' => ['employees', 'designations', 'departments', 'attendance_days', 'attendance_sessions', 'desktop_activity_intervals'],
                'attendance' => ['attendance_days', 'attendance_reconciliations'],
                'tcr' => ['daily_tcr_reports', 'tcr_entries'],
                'leave' => ['leave_applications', 'leave_types'],
                'performance' => ['performance_reviews', 'performance_cycles', 'employees', 'users'],
                'pending_appraisals' => ['performance_reviews', 'performance_cycles', 'employees', 'users'],
                'approvals' => [
                    'approval_records', 'employee_wfh_requests', 'official_duty_requests', 'overtime_requests',
                    'attendance_correction_requests', 'project_expenses', 'project_invoices', 'project_revenue_records',
                    'daily_tcr_reports', 'incentive_requests', 'leave_applications',
                ],
                'projects' => ['projects', 'project_members', 'project_tasks', 'employees', 'users'],
                'offices' => ['offices'],
                'finance' => [
                    'projects', 'project_revenue_records', 'project_invoices', 'project_invoice_payments',
                    'project_expenses', 'expense_categories', 'project_expense_allocations',
                    'employee_project_cost_allocations', 'tcr_entries', 'daily_tcr_reports',
                ],
            ],
            'needs_management_input' => config('admin_dashboard.needs_management_input'),
            'filter_options' => $this->widget('filter_options', fn (): array => $this->filterOptions($actor)),
            'overview' => $overview,
            'projects' => $projectData,
            'finance' => $financeData,
        ];
    }

    /** @param callable(): Builder $employeeQuery @return array<string, mixed> */
    private function attendanceSummary(callable $employeeQuery, string $from, string $to): array
    {
        $systemStatus = "COALESCE(reconciliations.system_status, reconciliations.result_status, 'unreconciled')";
        $rows = DB::table('attendance_days as days')
            ->leftJoin('attendance_reconciliations as reconciliations', function ($join): void {
                $join->on('reconciliations.attendance_day_id', '=', 'days.id')->on('reconciliations.employee_id', '=', 'days.employee_id');
            })
            ->whereIn('days.employee_id', $employeeQuery()->select('employees.id'))
            ->whereBetween('days.work_date', [$from, $to])
            ->selectRaw($systemStatus.' AS status')
            ->selectRaw('COUNT(DISTINCT days.id) AS total')->groupByRaw($systemStatus)->get()
            ->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();
        $finalRows = DB::table('attendance_days as days')
            ->leftJoin('attendance_reconciliations as reconciliations', function ($join): void {
                $join->on('reconciliations.attendance_day_id', '=', 'days.id')->on('reconciliations.employee_id', '=', 'days.employee_id');
            })
            ->whereIn('days.employee_id', $employeeQuery()->select('employees.id'))
            ->whereBetween('days.work_date', [$from, $to])
            ->whereNotNull('reconciliations.final_status')->select('reconciliations.final_status as status')
            ->selectRaw('COUNT(DISTINCT days.id) AS total')->groupBy('reconciliations.final_status')->get()
            ->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();

        return ['system_status_counts' => $rows, 'hr_final_status_counts' => $finalRows,
            'recorded_day_count' => array_sum($rows), 'from' => $from, 'to' => $to];
    }

    /** @return array<string, int> */
    private function officeSummary(): array
    {
        $activeStatuses = array_values((array) config('admin_dashboard.office_active_statuses', ['active']));
        $row = DB::table('offices')->whereNull('deleted_at')
            ->selectRaw('COUNT(id) AS total')
            ->when($activeStatuses !== [],
                fn ($query) => $query->selectRaw(
                    'COUNT(CASE WHEN status IN ('.implode(',', array_fill(0, count($activeStatuses), '?')).') THEN id END) AS active',
                    $activeStatuses,
                ),
                fn ($query) => $query->selectRaw('0 AS active'))
            ->first();

        return ['total_offices' => (int) ($row->total ?? 0), 'active_offices' => (int) ($row->active ?? 0)];
    }

    /** @param callable(): Builder $employeeQuery @param array<string, mixed> $filters @return array<string, mixed> */
    private function tcrSummary(callable $employeeQuery, array $filters, string $from, string $to): array
    {
        $query = DB::table('daily_tcr_reports as reports')
            ->whereIn('reports.employee_id', $employeeQuery()->select('employees.id'))
            ->whereBetween('reports.work_date', [$from, $to]);
        if (isset($filters['project_id'])) {
            $query->whereExists(fn (Builder $entries) => $entries->selectRaw('1')->from('tcr_entries')
                ->whereColumn('tcr_entries.daily_tcr_report_id', 'reports.id')->where('tcr_entries.project_id', $filters['project_id']));
        }
        $counts = (clone $query)->select('reports.status')->selectRaw('COUNT(*) AS total')
            ->groupBy('reports.status')->get()->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();

        return ['report_count' => array_sum($counts), 'status_counts' => $counts,
            'compliance_percent' => null, 'formula_status' => 'needs_management_definition',
            'definition' => config('admin_dashboard.needs_management_input.tcr_compliance_formula')];
    }

    /** @param callable(): Builder $employeeQuery @return array<string, mixed> */
    private function leaveSummary(callable $employeeQuery, string $from, string $to, string $asOfDate): array
    {
        $base = DB::table('leave_applications as applications')
            ->join('leave_types as types', 'types.id', '=', 'applications.leave_type_id')
            ->whereIn('applications.employee_id', $employeeQuery()->select('employees.id'))
            ->where('applications.starts_on', '<=', $to)->where('applications.ends_on', '>=', $from);
        $statusCounts = (clone $base)->select('applications.status')->selectRaw('COUNT(*) AS total')
            ->groupBy('applications.status')->get()->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();
        $typeCounts = (clone $base)->select('types.id as leave_type_id', 'types.code as leave_type_code', 'types.name as leave_type_name', 'applications.status')
            ->selectRaw('COUNT(*) AS application_count')
            ->selectRaw('COALESCE(SUM(applications.requested_days), 0) AS requested_days')
            ->selectRaw('COALESCE(SUM(applications.paid_days), 0) AS paid_days')
            ->selectRaw('COALESCE(SUM(applications.unpaid_days), 0) AS unpaid_days')
            ->groupBy('types.id', 'types.code', 'types.name', 'applications.status')->orderBy('types.name')->get()
            ->map(fn ($row): array => [
                'leave_type_id' => (int) $row->leave_type_id, 'code' => (string) $row->leave_type_code,
                'name' => (string) $row->leave_type_name, 'status' => (string) $row->status,
                'application_count' => (int) $row->application_count, 'requested_days' => (string) $row->requested_days,
                'paid_days' => (string) $row->paid_days, 'unpaid_days' => (string) $row->unpaid_days,
            ])->all();
        $onLeaveToday = (clone $base)->whereIn('applications.status', config('admin_dashboard.leave_approved_statuses', ['approved']))
            ->where('applications.starts_on', '<=', $asOfDate)->where('applications.ends_on', '>=', $asOfDate)
            ->distinct()->count('applications.employee_id');
        $unpaidDays = (string) (clone $base)->whereIn('applications.status', config('admin_dashboard.leave_approved_statuses', ['approved']))
            ->selectRaw('COALESCE(SUM(applications.unpaid_days), 0) AS total')->value('total');
        $pendingUnpaidDays = (string) (clone $base)->whereIn('applications.status', config('admin_dashboard.leave_pending_statuses', ['pending']))
            ->selectRaw('COALESCE(SUM(applications.unpaid_days), 0) AS total')->value('total');
        $approvedUnpaidCount = (int) (clone $base)->where('applications.unpaid_days', '>', 0)
            ->whereIn('applications.status', config('admin_dashboard.leave_approved_statuses', ['approved']))->count();
        $pendingUnpaidCount = (int) (clone $base)->where('applications.unpaid_days', '>', 0)
            ->whereIn('applications.status', config('admin_dashboard.leave_pending_statuses', ['pending']))->count();

        return ['status_counts' => $statusCounts, 'by_leave_type' => $typeCounts,
            'employees_on_leave_as_of_end_date' => (int) $onLeaveToday,
            'approved_unpaid_application_count' => $approvedUnpaidCount,
            'pending_unpaid_application_count' => $pendingUnpaidCount,
            'approved_unpaid_days' => $unpaidDays, 'pending_unpaid_days' => $pendingUnpaidDays, 'from' => $from, 'to' => $to];
    }

    /** @param callable(): Builder $employeeQuery @return array<string, mixed> */
    /**
     * Department analytics beyond the headcount donut (spec-gaps G1, PDF §9):
     * per-department performance scores (the same productivity % formula —
     * active / (active+idle), NOT a KPI), worked vs idle hours, and
     * productive seconds, over the dashboard's selected date range. Same
     * ProductivityAggregator as monthly analytics, so the numbers reconcile
     * with the daily work-mode summaries. Bounded at 50 employees: past
     * that, departments are listed with headcount only and a skipped note.
     *
     * @param  callable(): Builder  $employeeQuery
     * @return array<string, mixed>
     */
    private function departmentProductivitySummary(User $actor, callable $employeeQuery, string $from, string $to): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $first = CarbonImmutable::parse($from, $timezone)->startOfDay();
        $last = CarbonImmutable::parse($to, $timezone)->endOfDay();
        $ids = $employeeQuery()->pluck('employees.id')->unique()->values()->all();
        $employees = $ids === [] ? collect() : Employee::query()->whereIn('id', $ids)->get();
        $designationIds = $employees->pluck('designation_id')->filter()->unique()->values()->all();
        $departmentByDesignation = $designationIds === [] ? collect()
            : Designation::query()->whereIn('id', $designationIds)->pluck('department_id', 'id');
        $departmentIds = $departmentByDesignation->filter()->unique()->values()->all();
        $departmentNames = $departmentIds === [] ? collect()
            : Department::query()->whereIn('id', $departmentIds)->pluck('name', 'id');

        $grouped = [];
        foreach ($employees as $employee) {
            $departmentId = $employee->designation_id === null ? null : $departmentByDesignation->get($employee->designation_id);
            $key = $departmentId === null ? 'unassigned' : 'dept-'.$departmentId;
            $grouped[$key] ??= ['department_id' => $departmentId, 'members' => collect()];
            $grouped[$key]['members']->push($employee);
        }

        $overBudget = $employees->count() > 50;
        if (! $overBudget) {
            // One batch for the whole set; per-department group totals
            // below then cost zero queries.
            $this->productivity->prime($actor, $employees, $first, $last);
        }
        $rows = [];
        $orgActive = 0;
        $orgIdle = 0;
        foreach ($grouped as $group) {
            $members = $group['members'];
            $totals = null;
            $skipped = null;
            if ($overBudget) {
                $skipped = 'Department productivity is skipped when more than 50 employees match the filters ('.$employees->count().' matched). Narrow the filters to see scores.';
            } else {
                $totals = $this->productivity->dayTotalsForEmployees($members, $first, $last, $timezone, $actor)['totals'];
                $orgActive += $totals['active_seconds'];
                $orgIdle += $totals['idle_seconds'];
            }
            $rows[] = [
                'department_id' => $group['department_id'],
                'department_name' => $group['department_id'] === null ? 'Unassigned' : (string) ($departmentNames->get($group['department_id']) ?? 'Department #'.$group['department_id']),
                'employee_count' => $members->count(),
                'active_seconds' => $totals['active_seconds'] ?? null,
                'idle_seconds' => $totals['idle_seconds'] ?? null,
                'productive_seconds' => $totals['productive_seconds'] ?? null,
                'verified_productive_seconds' => $totals['verified_productive_seconds'] ?? null,
                'break_seconds' => $totals['break_seconds'] ?? null,
                'worked_hours' => $totals === null ? null : round($totals['active_seconds'] / 3600, 2),
                'idle_hours' => $totals === null ? null : round($totals['idle_seconds'] / 3600, 2),
                'worked_days' => $totals['worked_days'] ?? null,
                'productivity_percent' => $totals['productivity_percent'] ?? null,
                'skipped' => $skipped,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => ($b['productivity_percent'] ?? -1) <=> ($a['productivity_percent'] ?? -1));
        foreach ($rows as $index => &$row) {
            $row['rank'] = $row['productivity_percent'] === null ? null : $index + 1;
        }
        unset($row);

        return [
            'from' => $from,
            'to' => $to,
            'departments' => $rows,
            'organization_productivity_percent' => ProductivityAggregator::productivityPercent($orgActive, $orgIdle),
            'organization_active_seconds' => $orgActive,
            'organization_idle_seconds' => $orgIdle,
            'basis' => 'completed_sessions',
            'note' => $overBudget ? 'Scores skipped: more than 50 employees match the filters.' : null,
        ];
    }

    private function performanceSummary(callable $employeeQuery, string $from, string $to, string $asOfDate, int $perPage): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $periodStartUtc = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $periodEndUtc = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();
        $startTimestamp = $periodStartUtc->format('Y-m-d H:i:s.u');
        $endTimestamp = $periodEndUtc->format('Y-m-d H:i:s.u');
        $base = DB::table('performance_reviews as reviews')->whereIn('reviews.employee_id', $employeeQuery()->select('employees.id'))
            ->whereBetween('reviews.created_at', [$startTimestamp, $endTimestamp]);
        $statusCounts = (clone $base)->select('reviews.status')->selectRaw('COUNT(*) AS total')->groupBy('reviews.status')
            ->get()->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])->all();
        $completed = config('admin_dashboard.completed_appraisal_statuses', ['finalized']);
        $pendingQuery = DB::table('performance_reviews as reviews')->join('employees', 'employees.id', '=', 'reviews.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')->leftJoin('performance_cycles as cycles', 'cycles.id', '=', 'reviews.performance_cycle_id')
            ->whereIn('reviews.employee_id', $employeeQuery()->select('employees.id'))
            ->whereNotIn('reviews.status', $completed)->whereBetween('reviews.created_at', [$startTimestamp, $endTimestamp]);
        $totalPending = (clone $pendingQuery)->count('reviews.id');
        $pending = $pendingQuery->select('users.name as employee_name', 'reviews.status',
            'reviews.created_at', 'cycles.code as cycle_code', 'cycles.name as cycle_name')
            ->orderBy('reviews.created_at')->orderBy('reviews.id')->forPage(1, $perPage)->get()
            ->map(fn ($row): array => [
                'employee_name' => (string) ($row->employee_name ?? 'Employee'), 'status' => (string) $row->status,
                'cycle_code' => (string) ($row->cycle_code ?? ''), 'cycle_name' => (string) ($row->cycle_name ?? ''),
                'created_at_utc' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
                'age_days' => max(0, (int) CarbonImmutable::parse($row->created_at, 'UTC')->diffInDays(CarbonImmutable::parse($asOfDate, (string) config('app.business_timezone', 'Asia/Kolkata'))->endOfDay()->utc())),
            ])->all();

        return ['status_counts' => $statusCounts, 'overview_status' => 'needs_management_definition',
            'overview_definition' => config('admin_dashboard.needs_management_input.performance_overview'),
            'pending_appraisals' => ['count' => (int) $totalPending, 'rows' => $pending, 'per_page' => $perPage,
                'queue_path' => '/performance'],
        ];
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    private function approvalSummary(User $actor, array $filters): array
    {
        $counts = $this->approvals->counts($actor, $filters);
        $categories = [];
        foreach ($counts['by_category'] as $category => $count) {
            $categories[] = ['category' => (string) $category, 'count' => (int) $count,
                'queue_path' => '/approvals?category='.rawurlencode((string) $category)];
        }

        return ['total' => (int) $counts['total'], 'by_category' => $categories];
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    private function projectSummary(User $actor, array $filters, string $from, string $to, string $asOfDate, CarbonImmutable $periodStartUtc, CarbonImmutable $periodEndUtc): array
    {
        abort_unless($this->projectAccess->allowed($actor, 'projects.view.all'), 403);
        $query = $this->projectAccess->visible($actor)->select([
            'projects.id', 'projects.project_code', 'projects.name', 'projects.client_or_partner', 'projects.currency',
            'projects.status', 'projects.project_manager_employee_id', 'projects.starts_on', 'projects.ends_on',
            'projects.approved_budget', 'projects.completion_percent',
        ]);
        $query->where(fn (Builder $period) => $period->whereNull('projects.starts_on')->orWhere('projects.starts_on', '<=', $to))
            ->where(fn (Builder $period) => $period->whereNull('projects.ends_on')->orWhere('projects.ends_on', '>=', $from));
        if (isset($filters['project_id'])) {
            $query->where('projects.id', $filters['project_id']);
        }
        if (isset($filters['project_status'])) {
            $query->where('projects.status', $filters['project_status']);
        }
        if (isset($filters['client'])) {
            $query->where('projects.client_or_partner', 'like', '%'.$filters['client'].'%');
        }
        if (isset($filters['department_id'])) {
            $query->whereExists(fn (Builder $members) => $members->selectRaw('1')->from('project_members')
                ->join('employees as member_employees', 'member_employees.id', '=', 'project_members.employee_id')
                ->join('designations as member_designations', 'member_designations.id', '=', 'member_employees.designation_id')
                ->whereColumn('project_members.project_id', 'projects.id')->where('member_designations.department_id', $filters['department_id'])
                ->whereIn('project_members.status', config('admin_dashboard.active_membership_statuses', ['active', 'scheduled']))
                ->where('project_members.effective_from_utc', '<=', $periodEndUtc)
                ->where(fn (Builder $period) => $period->whereNull('project_members.effective_to_utc')->orWhere('project_members.effective_to_utc', '>', $periodStartUtc)));
        }
        $projectIds = (clone $query)->reorder()->select('projects.id');
        $projects = $query->orderBy('projects.project_code')->get();
        $ids = $projects->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $bucketCounts = ['active' => 0, 'completed' => 0, 'delayed' => 0, 'on_hold' => 0, 'other' => []];
        $bucketStatuses = config('admin_dashboard.project_status_buckets', []);
        $delayedEligible = config('admin_dashboard.delayed_eligible_project_statuses', []);
        $delayedDateField = (string) config('admin_dashboard.delayed_date_field', 'ends_on');
        foreach ($projects as $project) {
            $status = (string) $project->status;
            $deadline = $delayedDateField === 'ends_on' ? $project->ends_on : null;
            if (in_array($status, $bucketStatuses['completed'] ?? [], true)) {
                $bucketCounts['completed']++;
            } elseif (in_array($status, $bucketStatuses['on_hold'] ?? [], true)) {
                $bucketCounts['on_hold']++;
            } elseif (in_array($status, $delayedEligible, true) && $deadline !== null && $deadline < $asOfDate) {
                $bucketCounts['delayed']++;
            } elseif (in_array($status, $bucketStatuses['active'] ?? [], true)) {
                $bucketCounts['active']++;
            } else {
                $bucketCounts['other'][$status] = ($bucketCounts['other'][$status] ?? 0) + 1;
            }
        }
        $bucketTotal = $bucketCounts['active'] + $bucketCounts['completed'] + $bucketCounts['delayed'] + $bucketCounts['on_hold'] + array_sum($bucketCounts['other']);

        $taskCompletionByProject = $ids === [] ? [] : DB::table('project_tasks')
            ->whereIn('project_id', $projectIds)
            ->whereNotIn('status', config('admin_dashboard.excluded_task_statuses', ['cancelled']))
            ->select('project_id')
            ->selectRaw('AVG(CASE WHEN completion_percent IS NULL OR completion_percent < 0 THEN 0 WHEN completion_percent > 100 THEN 100 ELSE completion_percent END) AS average_completion_percent')
            ->groupBy('project_id')
            ->pluck('average_completion_percent', 'project_id')->all();
        $allocationCounts = $ids === [] ? collect() : DB::table('project_members')->whereIn('project_id', $projectIds)
            ->whereIn('status', config('admin_dashboard.active_membership_statuses', ['active', 'scheduled']))
            ->where('effective_from_utc', '<=', $periodEndUtc)
            ->where(fn (Builder $period) => $period->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $periodStartUtc))
            ->select('project_id')->selectRaw('COUNT(DISTINCT employee_id) AS employee_count')
            ->groupByRaw('project_id WITH ROLLUP')->get();
        $allocations = [];
        $uniqueAllocated = 0;
        foreach ($allocationCounts as $allocationCount) {
            if ($allocationCount->project_id === null) {
                $uniqueAllocated = (int) $allocationCount->employee_count;

                continue;
            }
            $allocations[(int) $allocationCount->project_id] = (int) $allocationCount->employee_count;
        }
        $managerCounts = $projects->filter(fn ($project) => $project->project_manager_employee_id !== null)
            ->groupBy('project_manager_employee_id')->map(fn ($items): int => $items->count());
        $managerIds = $managerCounts->keys()->map(static fn ($id): int => (int) $id)->all();
        $managerNames = $managerIds === [] ? collect() : DB::table('employees')->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employees.id', $managerIds)->select('employees.id', 'users.name')->get()->keyBy('id');
        $managers = $managerCounts->map(fn ($count, $id): array => [
            'name' => (string) ($managerNames->get($id)?->name ?? 'Employee'),
            'project_count' => $count,
        ])->values()->all();

        $rows = $projects->map(function ($project) use ($taskCompletionByProject, $allocations): array {
            return [
                'project_id' => (int) $project->id, 'project_code' => (string) $project->project_code,
                'project_name' => (string) $project->name, 'client_or_partner' => (string) ($project->client_or_partner ?? ''),
                'status' => (string) $project->status,
                'completion_percent' => max(0, min(100, (int) round((float) ($taskCompletionByProject[$project->id] ?? 0)))),
                'allocated_employee_count' => $allocations[(int) $project->id] ?? 0,
                'starts_on' => $project->starts_on, 'ends_on' => $project->ends_on,
            ];
        })->all();
        $financeRows = [];
        if ($this->scope->hasPermission($actor, 'finance.organization.view')) {
            $financeProjects = $projects->map(static fn ($project): Project => (new Project())->newFromBuilder((array) $project))->all();
            $financeRows = $this->finance->organizationDashboardRows($actor, $financeProjects, $filters['from'], $filters['to']);
        }
        $completionByProject = [];
        foreach ($rows as $projectRow) {
            $completionByProject[(int) $projectRow['project_id']] = (int) $projectRow['completion_percent'];
        }
        foreach ($financeRows as &$financeRow) {
            $financeRow['work_completed_percent'] = $completionByProject[(int) $financeRow['project']['id']] ?? 0;
        }
        unset($financeRow);

        $financeByProject = [];
        foreach ($financeRows as $financeRow) {
            $financeByProject[(int) $financeRow['project']['id']] = $financeRow;
        }
        usort($rows, function (array $left, array $right) use ($filters, $financeByProject): int {
            $sort = (string) ($filters['sort_by'] ?? 'project_code');
            $direction = ($filters['sort_direction'] ?? 'asc') === 'desc' ? -1 : 1;
            $projectId = (int) $left['project_id'];
            $otherProjectId = (int) $right['project_id'];
            $leftValue = match ($sort) {
                'project_name' => $left['project_name'],
                'completion_percent' => $left['completion_percent'],
                'status' => $left['status'],
                'earned_revenue', 'employee_cost', 'total_project_cost', 'profit', 'outstanding_receivables', 'budget_utilization_percent' => $financeByProject[$projectId][$sort] ?? null,
                default => $left['project_code'],
            };
            $rightValue = match ($sort) {
                'project_name' => $right['project_name'],
                'completion_percent' => $right['completion_percent'],
                'status' => $right['status'],
                'earned_revenue', 'employee_cost', 'total_project_cost', 'profit', 'outstanding_receivables', 'budget_utilization_percent' => $financeByProject[$otherProjectId][$sort] ?? null,
                default => $right['project_code'],
            };
            if (is_numeric($leftValue) && is_numeric($rightValue)) {
                return bccomp((string) $leftValue, (string) $rightValue, 2) * $direction;
            }

            return strcasecmp((string) $leftValue, (string) $rightValue) * $direction;
        });
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, (int) ($filters['per_page'] ?? config('admin_dashboard.default_per_page')));
        $total = count($rows);
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return [
            'availability' => 'available', 'status_buckets' => $bucketCounts,
            'total_projects' => $projects->count(), 'bucket_total' => $bucketTotal,
            'employees_allocated_unique' => $uniqueAllocated, 'project_managers' => $managers,
            'data' => $rows, 'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total], 'finance_rows' => $financeRows,
        ];
    }

    /** @param array<string, mixed> $filters @param array<string, mixed> $projectData @return array<string, mixed> */
    private function financeSummary(User $actor, array $filters, array $projectData, bool $includeAllRows = false): array
    {
        if (! $this->scope->hasPermission($actor, 'finance.organization.view')) {
            abort(403);
        }
        if (($projectData['availability'] ?? null) !== 'available') {
            abort(403);
        }
        $financeRows = $projectData['finance_rows'] ?? [];
        $currencyGroups = [];
        foreach ($financeRows as $row) {
            $currencyGroups[$row['currency']][] = $row;
        }
        $totalsByCurrency = [];
        foreach ($currencyGroups as $currency => $rows) {
            $totals = ['earned_revenue' => '0.00', 'employee_cost' => '0.00', 'fixed_expenses' => '0.00',
                'vendor_expenses' => '0.00', 'other_expenses' => '0.00', 'total_project_cost' => '0.00',
                'profit' => '0.00', 'outstanding_receivables' => '0.00', 'vendor_payments' => '0.00'];
            foreach ($rows as $row) {
                foreach (array_keys($totals) as $field) {
                    $totals[$field] = \App\Services\Projects\FinancialDecimal::add($totals[$field], (string) $row[$field]);
                }
            }
            $totalsByCurrency[$currency] = $totals;
        }
        $reportingCurrency = (string) config('admin_dashboard.reporting_currency', 'INR');
        $tableRows = $financeRows;
        $sort = (string) ($filters['sort_by'] ?? 'project_code');
        $direction = ($filters['sort_direction'] ?? 'asc') === 'desc' ? -1 : 1;
        usort($tableRows, static function (array $left, array $right) use ($sort, $direction): int {
            $leftValue = match ($sort) {
                'project_code' => $left['project']['code'] ?? '',
                'project_name' => $left['project']['name'] ?? '',
                'status' => $left['project']['status'] ?? '',
                'completion_percent' => $left['work_completed_percent'] ?? 0,
                default => $left[$sort] ?? '',
            };
            $rightValue = match ($sort) {
                'project_code' => $right['project']['code'] ?? '',
                'project_name' => $right['project']['name'] ?? '',
                'status' => $right['project']['status'] ?? '',
                'completion_percent' => $right['work_completed_percent'] ?? 0,
                default => $right[$sort] ?? '',
            };
            if (is_numeric($leftValue) && is_numeric($rightValue)) {
                return bccomp((string) $leftValue, (string) $rightValue, 2) * $direction;
            }

            return strcasecmp((string) $leftValue, (string) $rightValue) * $direction;
        });
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, (int) ($filters['per_page'] ?? config('admin_dashboard.default_per_page')));
        $pageRows = array_slice($tableRows, ($page - 1) * $perPage, $perPage);
        $financeAvailableInReportingCurrency = count($currencyGroups) <= 1 && (array_key_first($currencyGroups) ?? $reportingCurrency) === $reportingCurrency;
        $charts = $financeAvailableInReportingCurrency
            ? $this->financeCharts($tableRows, (int) config('admin_dashboard.chart_top_n', 10))
            : ['availability' => 'needs_management_definition', 'reason' => config('admin_dashboard.needs_management_input.mixed_currency_conversion')];

        return [
            'availability' => 'available', 'reporting_currency' => $reportingCurrency,
            'aggregation_status' => $financeAvailableInReportingCurrency ? 'available' : 'mixed_currency_conversion_required',
            'totals' => $financeAvailableInReportingCurrency ? ($totalsByCurrency[$reportingCurrency] ?? [
                'earned_revenue' => '0.00', 'employee_cost' => '0.00', 'fixed_expenses' => '0.00', 'vendor_expenses' => '0.00',
                'other_expenses' => '0.00', 'total_project_cost' => '0.00', 'profit' => '0.00',
                'outstanding_receivables' => '0.00', 'vendor_payments' => '0.00']) : null,
            'totals_by_currency' => $totalsByCurrency,
            'table' => ['columns' => ['Project', 'Revenue (Earned)', 'Employee Cost', 'Fixed Cost', 'Vendor Cost', 'Other Expenses', 'Total Cost', 'Profit/Loss'],
                'data' => $includeAllRows ? $tableRows : $pageRows,
                'meta' => ['current_page' => $includeAllRows ? 1 : $page, 'per_page' => $includeAllRows ? count($tableRows) : $perPage, 'total' => count($tableRows)]],
            'charts' => $charts,
            'employee_cost_chart' => ['availability' => 'needs_management_definition',
                'reason' => config('admin_dashboard.needs_management_input.employee_salary_cost')],
            'monthly_revenue' => ['availability' => 'needs_management_definition',
                'reason' => config('admin_dashboard.needs_management_input.monthly_revenue_basis')],
            'monthly_expenditure' => ['availability' => 'needs_management_definition',
                'reason' => config('admin_dashboard.needs_management_input.monthly_expenditure_basis')],
        ];
    }

    /** @param list<array<string, mixed>> $rows @return array<string, mixed> */
    private function financeCharts(array $rows, int $topN): array
    {
        $make = function (string $field, string $label, bool $nonzeroOnly = false) use ($rows, $topN): array {
            $source = $nonzeroOnly ? array_filter($rows, static fn ($row): bool => bccomp((string) $row[$field], '0', 2) !== 0) : $rows;
            usort($source, static fn ($a, $b): int => bccomp((string) $b[$field], (string) $a[$field], 2));
            $top = array_slice($source, 0, max(1, $topN));
            $other = '0.00';
            foreach (array_slice($source, max(1, $topN)) as $row) {
                $other = \App\Services\Projects\FinancialDecimal::add($other, (string) $row[$field]);
            }
            $values = array_map(static fn ($row): array => ['project_id' => $row['project']['id'],
                'label' => $row['project']['code'].' · '.$row['project']['name'], 'value' => (string) $row[$field]], $top);
            if ($other !== '0.00') {
                $values[] = ['project_id' => null, 'label' => 'Other projects', 'value' => $other];
            }

            return ['title' => $label, 'basis' => $field, 'data' => $values];
        };
        $budgetRows = array_values(array_filter($rows, static fn ($row): bool => $row['budget_utilization_percent'] !== null));
        usort($budgetRows, static fn ($left, $right): int => bccomp((string) $right['budget_utilization_percent'], (string) $left['budget_utilization_percent'], 2));

        return [
            'availability' => 'available',
            'project_revenue' => $make('earned_revenue', 'Project-wise Revenue (Earned)'),
            'project_expenses' => $make('total_project_cost', 'Project-wise Expenses (Total Project Cost)'),
            'project_profitability' => $make('profit', 'Project Profitability'),
            'vendor_payments' => $make('vendor_payments', 'Vendor Payments (Paid Amount)', true),
            'outstanding_invoices' => $make('outstanding_receivables', 'Outstanding Invoices', true),
            'budget_utilisation' => ['title' => 'Budget Utilisation', 'data' => array_map(static fn ($row): array => [
                'project_id' => $row['project']['id'], 'label' => $row['project']['code'].' · '.$row['project']['name'],
                'value' => $row['budget_utilization_percent'], 'status' => $row['budget_utilization_status'], 'over_budget' => $row['over_budget'],
            ], array_slice($budgetRows, 0, max(1, $topN)))],
        ];
    }

    /** @param array<string, mixed> $filters */
    private function filteredEmployees(array $filters, CarbonImmutable $periodStartUtc, CarbonImmutable $periodEndUtc): Builder
    {
        $query = DB::table('employees as employees');
        if (isset($filters['department_id'])) {
            $query->whereIn('employees.designation_id', DB::table('designations')->where('department_id', $filters['department_id'])->select('id'));
        }
        if (isset($filters['project_id'])) {
            $query->whereExists(fn (Builder $members) => $members->selectRaw('1')->from('project_members')
                ->whereColumn('project_members.employee_id', 'employees.id')->where('project_members.project_id', $filters['project_id'])
                ->whereIn('project_members.status', config('admin_dashboard.active_membership_statuses', ['active', 'scheduled']))
                ->where('project_members.effective_from_utc', '<=', $periodEndUtc)
                ->where(fn (Builder $period) => $period->whereNull('project_members.effective_to_utc')->orWhere('project_members.effective_to_utc', '>', $periodStartUtc)));
        }

        return $query;
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    private function filterOptions(User $actor): array
    {
        $departments = DB::table('departments')->orderBy('name')->get(['id', 'name'])
            ->map(static fn ($row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all();
        $projects = $this->projectAccess->allowed($actor, 'projects.view.all')
            ? $this->projectAccess->visible($actor)->select(['projects.id', 'projects.project_code', 'projects.name'])
                ->orderBy('projects.project_code')->limit((int) config('admin_dashboard.max_project_filter_options', 500))->get()
                ->map(static fn ($row): array => ['id' => (int) $row->id, 'code' => (string) $row->project_code, 'name' => (string) $row->name])->all()
            : [];

        $statuses = config('projects.project_statuses', []);
        $sortFields = config('admin_dashboard.project_sort_fields', []);
        $maxPageSize = max(1, (int) config('admin_dashboard.max_per_page', 100));
        $defaultPageSize = min($maxPageSize, max(1, (int) config('admin_dashboard.default_per_page', 20)));
        $pageSizes = array_values(array_unique(array_filter(
            config('admin_dashboard.page_size_options', [10, 20, 50, 100]),
            static fn (int $size): bool => $size > 0 && $size <= $maxPageSize,
        )));
        if (! in_array($defaultPageSize, $pageSizes, true)) {
            $pageSizes[] = $defaultPageSize;
        }
        sort($pageSizes);

        return [
            'departments' => $departments,
            'projects' => $projects,
            'project_statuses' => array_map(static fn (string $status): array => ['value' => $status, 'label' => str($status)->replace('_', ' ')->title()->toString()], $statuses),
            'project_sort_fields' => array_map(static fn (string $field): array => ['value' => $field, 'label' => str($field)->replace('_', ' ')->title()->toString()], $sortFields),
            'page_size_options' => $pageSizes,
        ];
    }

    /** @param callable(): mixed $resolve @return array<string, mixed> */
    private function widget(string $name, callable $resolve): array
    {
        try {
            return ['availability' => 'available', 'data' => $resolve()];
        } catch (Throwable) {
            Log::warning('Admin dashboard widget failed to load.', ['widget' => $name]);

            return ['availability' => 'unavailable', 'message' => 'This dashboard section is temporarily unavailable.'];
        }
    }
}
