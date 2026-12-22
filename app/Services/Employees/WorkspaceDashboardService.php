<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AdminAttendanceVisibilityService;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceQueryService;
use App\Services\Attendance\WorkModeService;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use App\Services\Projects\ProjectAccess;
use App\Services\Projects\ProjectFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WorkspaceDashboardService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly AttendanceAuthorization $attendanceAuthorization,
        private readonly AttendanceQueryService $attendance,
        private readonly WorkModeService $workModes,
        private readonly EmployeeTaskTimeTrackingService $taskTime,
        private readonly ProjectAccess $projects,
        private readonly ProjectFinanceService $finance,
        private readonly CentralApprovalService $approvals,
        private readonly EmployeeOfficeAssignmentResolver $offices,
        private readonly AdminAttendanceVisibilityService $adminAttendance,
    ) {}

    /**
     * Drop the actor's cached dashboard (default 7-day range, every
     * workspace) after an attendance action. Without this the 120s cache
     * kept showing pre-clock-in sections after clock-in/clock-out/break
     * (2026-12-21 slow-loading report: clock-in showed, data lagged).
     */
    public static function forgetCachedFor(User $actor): void
    {
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $from = CarbonImmutable::parse($today)->subDays(6)->toDateString();
        foreach (['Employee', 'Team Leader', 'Manager', 'HR', 'Admin'] as $workspace) {
            Cache::forget("ws-dash:{$actor->getKey()}:{$workspace}:{$from}:{$today}");
        }
    }

    /** @return array<string, mixed> */
    public function forWorkspace(User $actor, string $workspace, string $from, string $to): array
    {
        $build = function () use ($actor, $workspace, $from, $to): array {
            $approvalCounts = null;
            $memoizedApprovals = function () use (&$approvalCounts, $actor): array {
                return $approvalCounts ??= $this->approvals->counts($actor);
            };
            $sections = match ($workspace) {
                'Employee' => $this->employee($actor, $from, $to),
                'Team Leader', 'Manager' => $this->team($actor, $workspace, $from, $to, $memoizedApprovals),
                'HR', 'Admin' => $this->organization($actor, $workspace, $from, $to, $memoizedApprovals),
                default => abort(403),
            };

            return [
                'workspace' => $workspace,
                'range' => ['from' => $from, 'to' => $to, 'basis' => 'attendance_work_date'],
                'generated_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
                'sections' => $sections,
            ];
        };

        if (! app()->environment('testing')) {
            $ttlSeconds = app()->isProduction() ? 120 : 45;

            return Cache::remember("ws-dash:{$actor->getKey()}:{$workspace}:{$from}:{$to}", $ttlSeconds, $build);
        }

        return $build();
    }

    /** @return array<string, mixed> */
    private function employee(User $actor, string $from, string $to): array
    {
        abort_unless($this->scope->hasPermission($actor, 'attendance.history.view-own'), 403);
        $employee = $this->scope->employees($actor, 'attendance.history.view-own', ['self'])
            ->with('designation.department')->firstOrFail();
        $employeeId = (int) $employee->getKey();
        $day = $this->attendance->summary($actor, $employeeId, $to);
        $canViewProjects = $this->projects->allowed($actor, 'projects.view.own');
        $timer = $canViewProjects ? $this->taskTime->current($actor) : null;
        $activity = $this->workModes->activityReport($actor, $employeeId, $from, $to, 31);
        $taskDay = $canViewProjects ? $this->taskTime->daily($actor, $to) : null;
        $empScalars = DB::query()
            ->selectSub(
                DB::table('attendance_break_sessions as breaks')
                    ->join('attendance_sessions as sessions', 'sessions.id', '=', 'breaks.attendance_session_id')
                    ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
                    ->where('days.employee_id', $employeeId)->where('days.work_date', $to)
                    ->where('sessions.status', 'active')->whereNull('sessions.check_out_at_utc')
                    ->where('breaks.status', 'active')->whereNull('breaks.ended_at_utc')
                    ->limit(1)->selectRaw('1'),
                'active_break',
            )
            ->selectSub(
                DB::table('attendance_session_work_summaries as summaries')
                    ->join('attendance_days as days', 'days.id', '=', 'summaries.attendance_day_id')
                    ->where('summaries.employee_id', $employeeId)->whereBetween('days.work_date', [$from, $to])
                    ->where('summaries.status', 'draft')->selectRaw('COUNT(*)'),
                'pending_work_summaries',
            )
            ->selectSub(
                DB::table('notifications')->where('notifiable_type', User::class)
                    ->where('notifiable_id', $actor->getKey())->whereNull('read_at')->selectRaw('COUNT(*)'),
                'unread_notifications',
            )
            ->selectSub(
                DB::table('overtime_requests')->where('employee_id', $employeeId)
                    ->whereBetween('work_date', [$from, $to])->where('status', 'approved')
                    ->selectRaw('COALESCE(SUM(approved_minutes), 0)'),
                'approved_overtime_minutes',
            )
            ->first();
        $activeBreak = $empScalars?->active_break !== null;
        $attendanceSummary = $day['summary'];
        $breakAllowance = $attendanceSummary['scheduled_break_minutes'];
        $recordedBreak = (int) $attendanceSummary['recorded_break_minutes'];
        $workDateIsToday = $to === CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        // Open session regardless of its work_date: a session that crossed
        // midnight belongs to yesterday's attendance day, so today's
        // summary alone reported no open session and carried no
        // check_in_at_utc for the daily timer to clip against
        // (2026-12-14 role-flow check). The payload now always names the
        // open session with its check-in instant and work_date.
        $openSessionRow = $this->schemaTableExists('attendance_sessions') && $this->schemaTableExists('attendance_days')
            ? DB::table('attendance_sessions as sessions')
                ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
                ->where('sessions.employee_id', $employeeId)
                ->where('sessions.status', 'active')
                ->whereNotNull('sessions.check_in_at_utc')
                ->whereNull('sessions.check_out_at_utc')
                ->orderByDesc('sessions.check_in_at_utc')
                ->first(['sessions.id', 'sessions.attendance_day_id', 'sessions.check_in_at_utc', 'days.work_date'])
            : null;
        $openSession = $openSessionRow === null ? null : [
            'id' => (int) $openSessionRow->id,
            'attendance_day_id' => (int) $openSessionRow->attendance_day_id,
            'work_date' => is_string($openSessionRow->work_date)
                ? substr($openSessionRow->work_date, 0, 10)
                : CarbonImmutable::parse($openSessionRow->work_date)->toDateString(),
            'check_in_at_utc' => CarbonImmutable::parse($openSessionRow->check_in_at_utc, 'UTC')->utc()->toIso8601String(),
        ];
        $openSessions = max((int) $attendanceSummary['open_session_count'], $openSession === null ? 0 : 1);
        $currentWorkState = ! $workDateIsToday ? 'not_current_work_date'
            : ($openSessions === 0 ? ($day['attendance_day_status'] === null ? 'no_recorded_session' : 'not_in_session')
                : ($activeBreak ? 'on_break' : 'in_session'));

        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $todayIst = CarbonImmutable::now($tz)->startOfDay();
        $joiningDate = $employee->joining_date ? CarbonImmutable::parse($employee->joining_date, $tz)->startOfDay() : null;
        $employeeColumns = $this->schemaColumns('employees');
        $probationExtended = in_array('probation_extended_to', $employeeColumns, true) && $employee->probation_extended_to
            ? CarbonImmutable::parse($employee->probation_extended_to, $tz)->startOfDay() : null;
        $probationEnds = in_array('probation_ends_on', $employeeColumns, true) && $employee->probation_ends_on
            ? CarbonImmutable::parse($employee->probation_ends_on, $tz)->startOfDay()
            // Admin-configured probation period; default 90 days preserves
            // the historical joining + 90 fallback. Explicit per-employee
            // probation_ends_on / probation_extended_to above still win.
            : ($joiningDate ? $joiningDate->addDays(app(PolicySettings::class)->employmentProbationPeriodDays()) : null);
        $effectiveProbationEnd = $probationExtended ?? $probationEnds;
        $probationDaysLeft = $effectiveProbationEnd ? max(0, (int) $todayIst->diffInDays($effectiveProbationEnd, false)) : null;
        $probationStatus = $effectiveProbationEnd === null ? null
            : ($todayIst->gt($effectiveProbationEnd) ? 'Confirmed'
                : ($probationExtended !== null ? 'Extended' : 'On probation'));

        $managerEmployeeId = DB::table('reporting_relationships')
            ->where('employee_id', $employeeId)
            ->where('relationship_type', 'primary')
            ->where('status', 'active')
            ->where('effective_from', '<=', CarbonImmutable::now('UTC'))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', CarbonImmutable::now('UTC')))
            ->value('reports_to_employee_id');
        $managerRow = null;
        if ($managerEmployeeId !== null) {
            $managerNameExpression = RequestMemo::hasColumn('employees', 'full_name')
                ? "COALESCE(NULLIF(m.full_name, ''), manager_user.name)"
                : 'manager_user.name';
            $managerEmailExpression = RequestMemo::hasColumn('employees', 'official_email')
                ? "COALESCE(NULLIF(m.official_email, ''), manager_user.email)"
                : 'manager_user.email';
            $managerRow = DB::table('employees as m')
                ->leftJoin('users as manager_user', 'manager_user.id', '=', 'm.user_id')
                ->leftJoin('designations as d', 'd.id', '=', 'm.designation_id')
                ->where('m.id', $managerEmployeeId)
                ->first([
                    DB::raw($managerNameExpression.' as full_name'),
                    DB::raw($managerEmailExpression.' as official_email'),
                    'd.name as designation',
                ]);
        }

        $photoDocId = $this->schemaTableExists('employee_documents')
            && in_array('document_type', $this->schemaColumns('employee_documents'), true)
            ? DB::table('employee_documents')
                ->where('employee_id', $employeeId)
                ->where('document_type', 'passport_photo')
                ->orderByDesc('id')
                ->value('id')
            : null;

        $accessDayStartUtc = CarbonImmutable::parse($to, $tz)->startOfDay()->utc();
        $accessDayEndUtc = CarbonImmutable::parse($to, $tz)->endOfDay()->utc();
        $accessSummary = $this->schemaTableExists('system_access_sessions')
            ? DB::table('system_access_sessions')
                ->where('employee_id', $employeeId)
                ->whereBetween('logged_in_at_utc', [$accessDayStartUtc, $accessDayEndUtc])
                ->selectRaw('MIN(logged_in_at_utc) as first_login_at_utc, MAX(logged_out_at_utc) as last_logout_at_utc, COUNT(*) as session_count')
                ->first()
            : null;

        $sections = [
            'profile' => $this->ready([
                'employee_id' => $employeeId,
                'employee_number' => $employee->employee_number,
                'full_name' => $employee->full_name,
                'designation' => $employee->designation?->name,
                'department' => $employee->designation?->department?->name,
                'current_office' => $this->offices->officeAt($employee, CarbonImmutable::now('UTC'))?->name,
                'joining_date' => $joiningDate?->toDateString(),
                'probation_status' => $probationStatus,
                'probation_ends_on' => $effectiveProbationEnd?->toDateString(),
                'probation_days_left' => $probationDaysLeft,
                'reporting_manager' => $managerRow ? [
                    'name' => $managerRow->full_name,
                    'designation' => $managerRow->designation,
                    'official_email' => $managerRow->official_email,
                ] : null,
                'photo_url' => $photoDocId ? "/api/v1/employees/{$employeeId}/documents/{$photoDocId}/download" : null,
            ]),
            'attendance_today' => $this->ready($day, '/api/v1/attendance/me/summary'),
            'current_work_state' => $this->ready([
                'work_date' => $to,
                'state' => $currentWorkState,
                'open_session_count' => $openSessions,
                'open_session' => $openSession,
                'check_in_at_utc' => $openSession['check_in_at_utc'] ?? null,
                'open_session_work_date' => $openSession['work_date'] ?? null,
                'active_break' => $workDateIsToday ? $activeBreak : null,
                'first_login_at_utc' => $accessSummary?->first_login_at_utc,
                'last_logout_at_utc' => $accessSummary?->last_logout_at_utc,
                'access_session_count' => (int) ($accessSummary->session_count ?? 0),
            ]),
            'break_summary' => $this->ready([
                'work_date' => $to,
                'scheduled_allowance_minutes' => $breakAllowance,
                'recorded_minutes' => $recordedBreak,
                'remaining_allowance_minutes' => $breakAllowance === null ? null : max(0, (int) $breakAllowance - $recordedBreak),
            ]),
            'attendance_trend' => $this->ready($this->attendanceTrend(
                $this->scope->employees($actor, 'attendance.history.view-own', ['self']), $from, $to,
            )),
            'activity_summary' => $this->ready($this->workModes->dailySummary($actor, $employeeId, $to),
                '/api/v1/attendance/me/days/'.$to.'/work-mode-summary'),
            'activity_trend' => $this->ready([
                'days' => $activity->items(),
                'recorded_day_count' => $activity->total(),
                'basis' => 'completed_attendance_sessions_and_recorded_activity_evidence',
            ], '/api/v1/attendance/me/activity-report'),
            'task_time_day' => $taskDay === null ? $this->unavailable('permission_required') : $this->ready([
                'work_date' => $taskDay['work_date'], 'work_timezone' => $taskDay['work_timezone'],
                'eligible_work_seconds' => $taskDay['eligible_work_seconds'],
                'recorded_task_seconds' => $taskDay['recorded_task_seconds'],
                'unallocated_work_seconds' => $taskDay['unallocated_work_seconds'],
                'duration_notice' => $taskDay['duration_notice'],
            ], '/api/v1/attendance/me/task-time/days/'.$to),
            'task_timer' => $this->ready($timer === null ? null : [
                'id' => (int) $timer->getKey(), 'project_id' => (int) $timer->project_id,
                'task_id' => (int) $timer->project_task_id,
                'started_at_utc' => $timer->started_at_utc?->toIso8601String(),
            ], '/api/v1/attendance/me/task-time/current'),
            'projects' => $canViewProjects
                ? $this->ready(['count' => $this->projects->visible($actor)->count()], '/api/v1/project-dashboard/employee')
                : $this->unavailable('permission_required'),
            'work_summaries' => $this->ready([
                'pending' => (int) ($empScalars->pending_work_summaries ?? 0),
            ]),
            'notifications' => $this->ready([
                'unread_count' => (int) ($empScalars->unread_notifications ?? 0),
            ], '/api/v1/notifications/counts'),
            'pending_requests' => $this->ready($this->ownPendingRequests($employeeId)),
            'wfh_requests' => $this->ready(null, '/api/v1/wfh-requests'),
            'overtime_requests' => $this->ready(null, '/api/v1/overtime/me/requests'),
            'official_duty_requests' => $this->ready(null, '/api/v1/official-duty-requests'),
            'desktop_presence' => $this->scope->hasPermission($actor, 'desktop.presence.view-own')
                ? $this->ready(null, '/api/v1/desktop/presence') : $this->unavailable('permission_required'),
            'approved_overtime' => $this->ready([
                'minutes' => (int) ($empScalars->approved_overtime_minutes ?? 0),
            ], '/api/v1/overtime/me/requests'),
        ];

        return $sections + $this->dependentSections($actor, 'Employee', $from, $to);
    }

    /** @param callable(): array<string, mixed> $memoizedApprovals @return array<string, mixed> */
    private function team(User $actor, string $workspace, string $from, string $to, callable $memoizedApprovals): array
    {
        $permission = $workspace === 'Manager' ? 'attendance.history.view.department' : 'attendance.history.view.team';
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
        $employees = $workspace === 'Manager'
            ? $this->scope->employees($actor, $permission, ['direct_reports', 'indirect_reports'])
            : $this->attendanceAuthorization->viewableEmployees($actor);
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);
        if ($actorEmployeeId !== null) {
            $employees->where('employees.id', '<>', $actorEmployeeId);
        }
        $canViewProjectTasks = $this->projects->allowed($actor, 'projects.dashboard.team');
        $recordedTaskDuration = $canViewProjectTasks
            ? $this->recordedTaskDuration(clone $employees, $actor, $from, $to)
            : $this->unavailable('permission_required');
        $sections = [
            'team' => $this->ready(['employee_count' => (clone $employees)->count()]),
            'current_work_status' => $this->ready($this->currentWorkStatus(clone $employees)),
            'attendance_trend' => $this->ready($this->attendanceTrend(clone $employees, $from, $to)),
            'attendance_discrepancies' => $this->ready([
                'open_count' => $this->exceptionCount(clone $employees, $from, $to),
            ], '/api/v1/attendance/discrepancies'),
            'projects' => $canViewProjectTasks
                ? $this->ready(['status_counts' => $this->projectStatusCounts($actor)],
                    '/api/v1/project-dashboard/team') : $this->unavailable('permission_required'),
            'project_task_workload' => $canViewProjectTasks
                ? $this->ready($this->projectTaskWorkload($actor), '/api/v1/project-dashboard/team')
                : $this->unavailable('permission_required'),
            'recorded_task_duration' => $canViewProjectTasks
                ? $this->ready($recordedTaskDuration)
                : $recordedTaskDuration,
            'approvals' => $this->ready($memoizedApprovals(), '/api/v1/approvals'),
            'work_summaries' => $this->ready([
                'submitted_count' => DB::table('attendance_session_work_summaries as summaries')
                    ->join('attendance_days as days', 'days.id', '=', 'summaries.attendance_day_id')
                    ->whereIn('summaries.employee_id', (clone $employees)->select('employees.id'))
                    ->whereBetween('days.work_date', [$from, $to])->where('summaries.status', 'submitted')->count(),
            ]),
            'activity_reports' => $this->ready(null, '/api/v1/attendance/employees/{employee}/activity-report'),
            'desktop_connectivity' => $this->scope->hasPermission($actor, $workspace === 'Manager'
                ? 'desktop.presence.view.department' : 'desktop.presence.view.team')
                ? $this->ready(null, '/api/v1/desktop/presence') : $this->unavailable('permission_required'),
        ];
        $sections['project_finance'] = $workspace === 'Manager' && $this->scope->hasPermission($actor, 'finance.project.view')
            ? $this->ready(null, '/api/v1/projects/{project}/finance') : $this->unavailable('permission_required');

        return $sections + $this->dependentSections($actor, $workspace, $from, $to, $memoizedApprovals);
    }

    /** @param callable(): array<string, mixed> $memoizedApprovals @return array<string, mixed> */
    private function organization(User $actor, string $workspace, string $from, string $to, callable $memoizedApprovals): array
    {
        abort_unless($this->scope->hasPermission($actor, 'attendance.history.view.all'), 403);
        $employees = $this->scope->employees($actor, 'attendance.history.view.all', ['organization']);
        $statusRows = DB::table('employees')->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->get()->mapWithKeys(fn ($row) => [$row->status => (int) $row->total])->all();
        $departments = DB::table('employees as staff')->join('designations', 'designations.id', '=', 'staff.designation_id')
            ->join('departments', 'departments.id', '=', 'designations.department_id')
            ->where('staff.status', 'active')->whereNull('staff.archived_at')->whereNull('staff.employment_ended_at')
            ->select('departments.id', 'departments.name')->selectRaw('COUNT(*) AS employee_count')
            ->groupBy('departments.id', 'departments.name')->orderByDesc('employee_count')->limit(50)->get();

        $designationDistribution = DB::table('employees as staff')->join('designations', 'designations.id', '=', 'staff.designation_id')
            ->where('staff.status', 'active')->whereNull('staff.archived_at')->whereNull('staff.employment_ended_at')
            ->select('designations.id', 'designations.name')->selectRaw('COUNT(*) AS employee_count')
            ->groupBy('designations.id', 'designations.name')->orderByDesc('employee_count')->limit(100)->get();
        $nowUtc = CarbonImmutable::now('UTC');
        $cutoff = $nowUtc->subSeconds(app(PolicySettings::class)->desktopPresenceOnlineSeconds())->format('Y-m-d H:i:s');
        $canInvite = $this->scope->hasPermission($actor, 'employees.provision');
        $canReviewDocs = $this->scope->hasPermission($actor, 'employees.documents.review.all');
        $canViewPresence = $this->scope->hasPermission($actor, 'desktop.presence.view.all');

        $scalarQuery = DB::query()
            ->selectSub(
                DB::table('notifications')->where('notifiable_type', User::class)
                    ->where('notifiable_id', $actor->getKey())->whereNull('read_at')->selectRaw('COUNT(*)'),
                'unread_notifications',
            );
        if ($canInvite) {
            $scalarQuery->selectSub(
                DB::table('employee_invitations')->where('status', 'pending')
                    ->where('expires_at', '>', $nowUtc)->selectRaw('COUNT(*)'),
                'pending_invitations',
            );
        }
        if ($canReviewDocs) {
            $scalarQuery->selectSub(
                DB::table('employee_documents')->where('verification_status', 'pending')->selectRaw('COUNT(*)'),
                'pending_documents',
            );
        }
        if ($canViewPresence) {
            $scalarQuery->selectSub(
                DB::table('desktop_devices')->where('status', 'active')->selectRaw('COUNT(*)'),
                'active_devices',
            )->selectSub(
                DB::table('desktop_devices')->where('status', 'active')
                    ->where('last_heartbeat_at_utc', '>=', $cutoff)->selectRaw('COUNT(*)'),
                'recent_heartbeat_devices',
            );
        }
        $scalars = $scalarQuery->first();

        $sections = [
            'workforce' => $this->ready(['status_counts' => $statusRows, 'departments' => $departments,
                'designations' => $designationDistribution]),
            'attendance_trend' => $this->ready($this->attendanceTrend(clone $employees, $from, $to), '/api/v1/attendance/admin/records'),
            'attendance_today_summary' => $this->ready($this->adminAttendance->todaySummaryForDashboard($to), '/api/v1/attendance/admin/records?from='.$to.'&to='.$to),
            'attendance_discrepancies' => $this->ready(['open_count' => $this->exceptionCount(clone $employees, $from, $to)],
                '/api/v1/attendance/discrepancies'),
            'projects' => $this->scope->hasPermission($actor, 'projects.view.all')
                ? $this->ready(['status_counts' => $this->projectStatusCounts($actor)],
                    '/api/v1/project-dashboard/team') : $this->unavailable('permission_required'),
            'approvals' => $this->ready($memoizedApprovals(), '/api/v1/approvals'),
            'invitations' => $canInvite
                ? $this->ready(['pending_count' => (int) ($scalars->pending_invitations ?? 0)])
                : $this->unavailable('permission_required'),
            'onboarding' => $canInvite
                ? $this->ready(['status_counts' => DB::table('employee_onboarding_records')->select('status')
                    ->selectRaw('COUNT(*) AS total')->groupBy('status')->get()
                    ->mapWithKeys(fn ($row) => [$row->status => (int) $row->total])->all()],
                    '/api/v1/onboarding/review-queue') : $this->unavailable('permission_required'),
            'documents' => $canReviewDocs
                ? $this->ready(['pending_verification_count' => (int) ($scalars->pending_documents ?? 0)],
                    '/api/v1/onboarding/document-review-queue')
                : $this->unavailable('permission_required'),
            'policy_compliance' => $canInvite
                ? $this->ready($this->policyCompliance($employees), '/api/v1/onboarding/policies')
                : $this->unavailable('permission_required'),
            'orientation_completion' => $this->unavailable('no_authoritative_mandatory_orientation_catalog'),
            'notifications' => $this->ready([
                'unread_count' => (int) ($scalars->unread_notifications ?? 0),
            ], '/api/v1/notifications'),
            'activity_reports' => $this->ready(null, '/api/v1/attendance/employees/{employee}/activity-report'),
            'recent_activity' => $this->unavailable('no_reviewed_admin_activity_feed_contract'),
            'desktop_connectivity' => $canViewPresence
                ? $this->ready([
                    'active_devices' => (int) ($scalars->active_devices ?? 0),
                    'recent_heartbeat_devices' => (int) ($scalars->recent_heartbeat_devices ?? 0),
                ], '/api/v1/desktop/presence')
                : $this->unavailable('permission_required'),
        ];
        if ($workspace === 'Admin') {
            $sections['archived_employees'] = $this->scope->hasPermission($actor, 'employees.lifecycle.manage')
                ? $this->ready(['count' => (int) ($statusRows['archived'] ?? 0)], '/api/v1/employees/archived')
                : $this->unavailable('permission_required');
            $sections['system_health'] = $this->unavailable('no_authoritative_system_health_provider');
        }
        $sections['finance'] = $this->scope->hasPermission($actor, 'finance.organization.view')
            ? $this->ready([
                'report_endpoint' => '/api/v1/finance/reports',
                'scope' => 'organization',
            ], '/api/v1/finance/reports')
            : $this->unavailable('permission_required');

        return $sections + $this->dependentSections($actor, $workspace, $from, $to, $memoizedApprovals);
    }

    /** @return list<array{work_date: string, recorded_days: int, recorded_sessions: int}> */
    private function attendanceTrend(Builder $employees, string $from, string $to): array
    {
        return DB::table('attendance_days as days')
            ->whereIn('days.employee_id', $employees->select('employees.id'))
            ->whereBetween('days.work_date', [$from, $to])
            ->leftJoin('attendance_sessions as sessions', 'sessions.attendance_day_id', '=', 'days.id')
            ->select('days.work_date')
            ->selectRaw('COUNT(DISTINCT days.id) AS recorded_days, COUNT(sessions.id) AS recorded_sessions')
            ->groupBy('days.work_date')->orderBy('days.work_date')->get()
            ->map(fn ($row) => ['work_date' => $row->work_date, 'recorded_days' => (int) $row->recorded_days,
                'recorded_sessions' => (int) $row->recorded_sessions])->all();
    }

    private function exceptionCount(Builder $employees, string $from, string $to): int
    {
        return DB::table('attendance_exceptions as exceptions')
            ->join('attendance_days as days', 'days.id', '=', 'exceptions.attendance_day_id')
            ->whereIn('exceptions.employee_id', $employees->select('employees.id'))
            ->whereBetween('days.work_date', [$from, $to])->whereIn('exceptions.status', ['open', 'under_review'])->count();
    }

    /** @return array<string, int> */
    private function ownPendingRequests(int $employeeId): array
    {
        $row = DB::selectOne(
            'SELECT
                (SELECT COUNT(*) FROM employee_wfh_requests WHERE employee_id = ? AND status = ?) AS wfh,
                (SELECT COUNT(*) FROM overtime_requests WHERE employee_id = ? AND status = ?) AS overtime,
                (SELECT COUNT(*) FROM official_duty_requests WHERE employee_id = ? AND status = ?) AS official_duty,
                (SELECT COUNT(*) FROM attendance_correction_requests WHERE employee_id = ? AND status = ?) AS attendance_corrections',
            [$employeeId, 'pending', $employeeId, 'submitted', $employeeId, 'pending', $employeeId, 'pending'],
        );

        return [
            'wfh' => (int) ($row->wfh ?? 0),
            'overtime' => (int) ($row->overtime ?? 0),
            'official_duty' => (int) ($row->official_duty ?? 0),
            'attendance_corrections' => (int) ($row->attendance_corrections ?? 0),
        ];
    }

    /** @return list<array{work_date: string, in_session: int, on_break: int}> */
    private function currentWorkStatus(Builder $employees): array
    {
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $now = CarbonImmutable::now('UTC');
        $rows = DB::table('attendance_sessions as sessions')->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
            ->whereIn('sessions.employee_id', $employees->select('employees.id'))->where('days.work_date', $today)
            ->where('sessions.status', 'active')->whereNotNull('sessions.check_in_at_utc')->where('sessions.check_in_at_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('sessions.check_out_at_utc')->orWhere('sessions.check_out_at_utc', '>', $now))
            ->select('sessions.employee_id')
            ->selectRaw('MAX(CASE WHEN EXISTS (SELECT 1 FROM attendance_break_sessions AS breaks WHERE breaks.attendance_session_id = sessions.id AND breaks.status = ? AND breaks.ended_at_utc IS NULL) THEN 1 ELSE 0 END) AS on_break', ['active'])
            ->groupBy('sessions.employee_id')->get();

        return [['work_date' => $today, 'in_session' => $rows->where('on_break', 0)->count(), 'on_break' => $rows->where('on_break', 1)->count()]];
    }

    /** @return array<string, int> */
    private function projectStatusCounts(User $actor): array
    {
        return $this->projects->visible($actor)->select('projects.status')->selectRaw('COUNT(*) AS total')
            ->groupBy('projects.status')->get()->mapWithKeys(fn ($row) => [$row->status => (int) $row->total])->all();
    }

    /** @return array<string, mixed> */
    private function projectTaskWorkload(User $actor): array
    {
        $projects = $this->projects->visible($actor)->whereNotIn('projects.status', ['cancelled', 'archived']);
        $tasks = $this->projects->visibleTasks($actor, (clone $projects)->select('projects.id'));
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $statusCounts = (clone $tasks)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')
            ->get()->mapWithKeys(fn ($row) => [$row->status => (int) $row->total])->all();
        $activeTaskCount = 0;
        foreach ($statusCounts as $status => $count) {
            if (! in_array($status, ['completed', 'cancelled'], true)) {
                $activeTaskCount += $count;
            }
        }
        $aggregates = (clone $tasks)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN due_on IS NOT NULL AND due_on < ? AND status NOT IN (?, ?, ?) THEN 1 ELSE 0 END), 0) AS overdue_task_count, COUNT(DISTINCT CASE WHEN status NOT IN (?, ?) AND assigned_employee_id IS NOT NULL THEN assigned_employee_id END) AS assigned_employee_count',
                [$today, 'completed', 'cancelled', 'on_hold', 'completed', 'cancelled'],
            )
            ->first();

        return [
            'project_count' => (clone $projects)->count(),
            'task_status_counts' => $statusCounts,
            'active_task_count' => $activeTaskCount,
            'pending_review_count' => (int) ($statusCounts['pending_review'] ?? 0),
            'overdue_task_count' => (int) ($aggregates->overdue_task_count ?? 0),
            'assigned_employee_count' => (int) ($aggregates->assigned_employee_count ?? 0),
            'workload_basis' => 'currently_visible_projects_and_authorized_project_tasks',
        ];
    }

    /** @return array{recorded_seconds:int, closed_interval_count:int, employee_count:int, basis:string, duration_notice:string} */
    private function recordedTaskDuration(Builder $employees, User $actor, string $from, string $to): array
    {
        $visibleProjects = $this->projects->visible($actor);
        $visibleTasks = $this->projects->visibleTasks($actor, $visibleProjects);
        $scopedIntervals = DB::table('employee_task_time_intervals as intervals')
            ->leftJoin('attendance_days as days', 'days.id', '=', 'intervals.attendance_day_id')
            ->leftJoin('official_duty_requests as duties', function ($join): void {
                $join->on('duties.id', '=', 'intervals.official_duty_request_id')
                    ->on('duties.employee_id', '=', 'intervals.employee_id');
            })
            ->whereIn('intervals.employee_id', $employees->select('employees.id'))
            ->whereIn('intervals.project_task_id', $visibleTasks->select('project_tasks.id'))
            ->whereNotNull('intervals.ended_at_utc')
            ->where(function ($query) use ($from, $to): void {
                $query->whereBetween('days.work_date', [$from, $to])
                    ->orWhere(function ($dutyOnly) use ($from, $to): void {
                        $dutyOnly->whereNull('intervals.attendance_day_id')
                            ->whereBetween('duties.duty_date', [$from, $to]);
                    });
            })
            ->select('intervals.employee_id', 'intervals.started_at_utc', 'intervals.ended_at_utc');
        $orderedIntervals = DB::query()->fromSub($scopedIntervals, 'scoped_intervals')
            ->select('employee_id', 'started_at_utc', 'ended_at_utc')
            ->selectRaw('MAX(ended_at_utc) OVER (PARTITION BY employee_id ORDER BY started_at_utc, ended_at_utc ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS previous_ended_at_utc');
        $totals = DB::query()->fromSub($orderedIntervals, 'ordered_intervals')
            ->selectRaw('COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(MICROSECOND, CASE WHEN previous_ended_at_utc IS NULL OR previous_ended_at_utc < started_at_utc THEN started_at_utc ELSE previous_ended_at_utc END, ended_at_utc))), 0) AS elapsed_microseconds')
            ->selectRaw('COUNT(*) AS interval_count')
            ->selectRaw('COUNT(DISTINCT employee_id) AS employee_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN previous_ended_at_utc > started_at_utc THEN 1 ELSE 0 END), 0) AS overlap_interval_count')
            ->first();

        return [
            'recorded_seconds' => intdiv((int) $totals->elapsed_microseconds, 1_000_000),
            'closed_interval_count' => (int) $totals->interval_count,
            'overlap_interval_count' => (int) $totals->overlap_interval_count,
            'employee_count' => (int) $totals->employee_count,
            'basis' => 'closed_task_timer_intervals_within_current_reporting_and_project_scope',
            'duration_notice' => 'Recorded task time is not proof of task completion, approved TCR time, billable time, or payroll time. Open timers are excluded and overlapping timer ranges are unioned to avoid double counting.',
        ];
    }

    /** @return array{active_required_policies: int, employee_acceptances: int, missing_acceptances: int} */
    private function policyCompliance(Builder $employees): array
    {
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')->where('mandatory', true)
            ->where('effective_from_utc', '<=', $now)->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now));
        $row = DB::query()
            ->selectSub((clone $policies)->selectRaw('COUNT(*)'), 'policy_count')
            ->selectSub(DB::table('employees')->whereIn('id', (clone $employees)->select('employees.id'))->selectRaw('COUNT(*)'), 'employee_count')
            ->selectSub(
                DB::table('employee_policy_acceptances as acceptances')
                    ->joinSub((clone $policies)->select('id'), 'required_policies', 'required_policies.id', '=', 'acceptances.policy_document_id')
                    ->whereIn('acceptances.employee_id', (clone $employees)->select('employees.id'))
                    ->selectRaw('COUNT(*)'),
                'acceptance_count',
            )
            ->first();
        $policyCount = (int) ($row->policy_count ?? 0);
        $employeeCount = (int) ($row->employee_count ?? 0);
        $acceptanceCount = (int) ($row->acceptance_count ?? 0);

        return ['active_required_policies' => $policyCount, 'employee_acceptances' => $acceptanceCount,
            'missing_acceptances' => max(0, ($employeeCount * $policyCount) - $acceptanceCount)];
    }

    /** @param ?callable(): array<string, mixed> $memoizedApprovals @return array<string, mixed> */
    /**
     * Business-date range as UTC bounds [fromUtc, toExclusiveUtc):
     * $from/$to are IST business dates, created_at/*_at_utc columns are
     * UTC. Naive "$from 00:00:00" comparisons leaked the first 5.5 IST
     * hours into the previous day.
     *
     * @return array{0: string, 1: string}
     */
    private function businessRangeUtc(string $from, string $to): array
    {
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');

        return [
            CarbonImmutable::parse($from, $timezone)->startOfDay()->utc()->format('Y-m-d H:i:s.u'),
            CarbonImmutable::parse($to, $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u'),
        ];
    }

    private function dependentSections(User $actor, string $workspace, string $from, string $to, ?callable $memoizedApprovals = null): array
    {
        [$rangeFromUtc, $rangeToExclusiveUtc] = $this->businessRangeUtc($from, $to);
        $employees = $this->dashboardEmployeeScope($actor, $workspace);
        $employeeId = $workspace === 'Employee' ? $this->scope->activeEmployeeId($actor) : null;
        if (in_array($workspace, ['Team Leader', 'Manager', 'HR', 'Admin'], true)) {
            $scopedIds = (clone $employees)->limit(1501)->pluck('employees.id')->all();
            if (count($scopedIds) <= 1500) {
                $employees = $scopedIds === []
                    ? Employee::query()->whereRaw('1 = 0')
                    : Employee::query()->whereIn('employees.id', $scopedIds);
            }
        }
        $tcrPermission = match ($workspace) {
            'Employee' => 'tcr.view.own',
            'Manager' => 'tcr.review.direct',
            'Team Leader' => 'tcr.review.team',
            'HR', 'Admin' => 'tcr.view.all',
            default => null,
        };
        $tcrAllowed = $tcrPermission !== null && $this->scope->hasPermission($actor, $tcrPermission);
        $tcrQuery = DB::table('daily_tcr_reports')->whereBetween('work_date', [$from, $to]);
        if ($workspace === 'Employee') {
            $employeeId === null
                ? $tcrQuery->whereRaw('1 = 0')
                : $tcrQuery->where('employee_id', $employeeId);
        } elseif ($tcrAllowed) {
            if (in_array($workspace, ['HR', 'Admin'], true)) {
                $tcrQuery->whereIn('employee_id', (clone $employees)->select('employees.id'));
            } else {
                $tcrScopes = $workspace === 'Manager' ? ['direct_reports', 'indirect_reports'] : ['shared_teams'];
                $tcrQuery->whereIn('employee_id', $this->scope->employees($actor, $tcrPermission, $tcrScopes)->select('employees.id'));
            }
        }
        $leavePermission = $workspace === 'Employee' ? 'leave.applications.view.own'
            : ($workspace === 'Manager' || $workspace === 'Team Leader'
                ? 'leave.applications.review.direct' : 'leave.applications.review.all');
        $leave = $this->scope->hasPermission($actor, $leavePermission)
            ? $this->ready(['status_counts' => $this->groupedCounts(
                DB::table('leave_applications')->whereBetween('starts_on', [$from, $to])
                    ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId),
                        fn ($query) => $query->whereIn('employee_id', (clone $employees)->select('employees.id'))), 'status')],
                $workspace === 'Employee' ? '/api/v1/leave/me/applications' : '/api/v1/approvals?category=leave')
            : $this->unavailable('permission_required');

        $meetingPermission = $workspace === 'Employee' ? 'meetings.view.own'
            : ($workspace === 'Manager' || $workspace === 'Team Leader' ? 'meetings.manage.team' : 'meetings.manage.all');
        $performancePermission = $workspace === 'Employee' ? 'performance.view.own'
            : ($workspace === 'Manager' || $workspace === 'Team Leader' ? 'performance.review.team' : 'performance.review.all');
        $assetPermission = $workspace === 'Employee' ? 'assets.view.own' : 'assets.view.all';

        $needMeetings = $this->scope->hasPermission($actor, $meetingPermission);
        $needPerformance = $this->scope->hasPermission($actor, $performancePermission);
        $needAssets = $this->scope->hasPermission($actor, $assetPermission);

        $depScalars = null;
        if ($needMeetings || $needPerformance || $needAssets) {
            $depScalarQuery = DB::query();
            if ($needMeetings) {
                $meetingBase = DB::table('meeting_participants as participants')
                    ->join('meetings', 'meetings.id', '=', 'participants.meeting_id')
                    ->join('calendar_events as events', 'events.id', '=', 'meetings.calendar_event_id')
                    ->where('events.starts_at_utc', '>=', $rangeFromUtc)
                    ->where('events.starts_at_utc', '<', $rangeToExclusiveUtc)
                    ->where('events.status', '!=', 'cancelled')
                    ->when($employeeId !== null, fn ($query) => $query->where('participants.employee_id', $employeeId),
                        fn ($query) => $query->whereIn('participants.employee_id', (clone $employees)->select('employees.id')));
                $depScalarQuery
                    ->selectSub((clone $meetingBase)->selectRaw('COUNT(*)'), 'meetings_total')
                    ->selectSub((clone $meetingBase)->where('participants.response_status', 'attended')->selectRaw('COUNT(*)'), 'meetings_attended');
            }
            if ($needPerformance) {
                $depScalarQuery->selectSub(
                    DB::table('performance_reviews')->where('created_at', '>=', $rangeFromUtc)->where('created_at', '<', $rangeToExclusiveUtc)
                        ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId),
                            fn ($query) => $query->whereIn('employee_id', (clone $employees)->select('employees.id')))
                        ->selectRaw('COUNT(*)'),
                    'performance_reviews',
                );
            }
            if ($needAssets) {
                $depScalarQuery->selectSub(
                    DB::table('asset_assignments')->whereNull('returned_on')
                        ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId),
                            fn ($query) => $query->whereIn('employee_id', (clone $employees)->select('employees.id')))
                        ->selectRaw('COUNT(*)'),
                    'active_assets',
                );
            }
            $depScalars = $depScalarQuery->first();
        }

        $meetings = $needMeetings
            ? $this->ready([
                'upcoming_or_recent_count' => (int) ($depScalars->meetings_total ?? 0),
                'attended_count' => (int) ($depScalars->meetings_attended ?? 0),
            ], '/api/v1/meetings') : $this->unavailable('permission_required');

        $performance = $needPerformance
            ? $this->ready(['review_count' => (int) ($depScalars->performance_reviews ?? 0)], '/api/v1/performance/reviews')
            : $this->unavailable('permission_required');

        $assets = $needAssets
            ? $this->ready(['active_assignment_count' => (int) ($depScalars->active_assets ?? 0)], '/api/v1/assets')
            : $this->unavailable('permission_required');

        $salaryPermission = $workspace === 'Employee' ? 'salary.records.view.own'
            : (in_array($workspace, ['HR', 'Admin'], true) ? 'salary.records.view.all' : null);
        $fromYear = (int) substr($from, 0, 4);
        $fromMonth = (int) substr($from, 5, 2);
        $toYear = (int) substr($to, 0, 4);
        $toMonth = (int) substr($to, 5, 2);
        $salaryQuery = DB::table('salary_slips')
            ->where(fn ($query) => $query->where('period_year', '>', $fromYear)
                ->orWhere(fn ($sameYear) => $sameYear->where('period_year', $fromYear)->where('period_month', '>=', $fromMonth)))
            ->where(fn ($query) => $query->where('period_year', '<', $toYear)
                ->orWhere(fn ($sameYear) => $sameYear->where('period_year', $toYear)->where('period_month', '<=', $toMonth)));
        if ($employeeId !== null) {
            $salaryQuery->where('employee_id', $employeeId);
        } else {
            $salaryQuery->whereIn('employee_id', (clone $employees)->select('employees.id'));
        }
        if ($salaryPermission !== null && $this->scope->hasPermission($actor, $salaryPermission)) {
            $salaryCounts = $this->groupedCounts($salaryQuery, 'status');
            $salary = $this->ready([
                'slip_status_counts' => $salaryCounts,
                'available_slip_count' => (int) ($salaryCounts['available'] ?? 0),
            ], '/api/v1/salary/history');
        } else {
            $salary = $this->unavailable('permission_required');
        }

        $incentivePermission = match ($workspace) {
            'Manager', 'Team Leader' => 'incentives.request.team',
            'HR' => 'incentives.review',
            'Admin' => 'incentives.approve',
            default => null,
        };
        $incentiveQuery = DB::table('incentive_requests')->where('created_at', '>=', $rangeFromUtc)->where('created_at', '<', $rangeToExclusiveUtc);
        if (in_array($workspace, ['Manager', 'Team Leader'], true)) {
            $incentiveQuery->where('requested_by_user_id', $actor->getKey());
        } else {
            $incentiveQuery->whereIn('employee_id', (clone $employees)->select('employees.id'));
        }
        $incentives = $incentivePermission !== null && $this->scope->hasPermission($actor, $incentivePermission)
            ? $this->ready(['status_counts' => $this->groupedCounts($incentiveQuery, 'status')])
            : $this->unavailable('permission_required');

        $exitQuery = DB::table('employee_exit_records')->where('created_at', '>=', $rangeFromUtc)->where('created_at', '<', $rangeToExclusiveUtc)
            ->whereIn('employee_id', (clone $employees)->select('employees.id'));
        $exits = $this->unavailable('permission_required');
        if (in_array($workspace, ['HR', 'Admin'], true) && $this->scope->hasPermission($actor, 'employee-exits.manage')) {
            $exitGroups = $exitQuery->select('status', 'asset_clearance_status')->selectRaw('COUNT(*) AS total')
                ->groupBy('status', 'asset_clearance_status')->get();
            $exitStatusCounts = [];
            $exitClearanceCounts = [];
            foreach ($exitGroups as $groupRow) {
                $total = (int) $groupRow->total;
                $exitStatusCounts[$groupRow->status] = ($exitStatusCounts[$groupRow->status] ?? 0) + $total;
                $exitClearanceCounts[$groupRow->asset_clearance_status] = ($exitClearanceCounts[$groupRow->asset_clearance_status] ?? 0) + $total;
            }
            $exits = $this->ready([
                'status_counts' => $exitStatusCounts,
                'asset_clearance_counts' => $exitClearanceCounts,
            ]);
        }

        if (in_array($workspace, ['HR', 'Admin'], true) && $this->scope->hasPermission($actor, 'employees.import.confirm')) {
            $importCounts = $this->groupedCounts(
                DB::table('employee_import_batches')->where('created_at', '>=', $rangeFromUtc)->where('created_at', '<', $rangeToExclusiveUtc),
                'status',
            );
            $imports = $this->ready([
                'status_counts' => $importCounts,
                'recent_batch_count' => array_sum($importCounts),
            ], '/api/v1/employee-imports/{batch}');
        } else {
            $imports = $this->unavailable('permission_required');
        }

        $tcrSection = $this->unavailable('permission_required');
        if ($tcrAllowed) {
            $tcrCounts = $this->groupedCounts($tcrQuery, 'status');
            $tcrSection = $this->ready([
                'report_count' => array_sum($tcrCounts),
                'status_counts' => $tcrCounts,
                'pending_review_count' => in_array($workspace, ['Manager', 'Team Leader'], true)
                    ? (int) (($memoizedApprovals !== null ? $memoizedApprovals() : $this->approvals->counts($actor))['by_category']['tcr'] ?? 0)
                    : null,
                'evidence_basis' => 'attendance, approved duty, task timer and submitted work summaries',
            ], '/api/v1/tcr/history');
        }

        return [
            'tcr' => $tcrSection,
            'leave' => $leave, 'meetings' => $meetings, 'performance' => $performance, 'assets' => $assets,
            'salary' => $salary, 'incentives' => $incentives, 'employee_exits' => $exits, 'employee_imports' => $imports,
        ];
    }

    private function dashboardEmployeeScope(User $actor, string $workspace): Builder
    {
        return match ($workspace) {
            'Employee' => $this->scope->employees($actor, 'attendance.history.view-own', ['self']),
            'Manager' => $this->scope->employees($actor, 'attendance.history.view.department', ['direct_reports', 'indirect_reports']),
            'Team Leader' => $this->attendanceAuthorization->viewableEmployees($actor),
            'HR', 'Admin' => $this->scope->employees($actor, 'attendance.history.view.all', ['organization']),
            default => abort(403),
        };
    }

    private function groupedCounts(Builder|\Illuminate\Database\Query\Builder $query, string $column): array
    {
        return (clone $query)->select($column)->selectRaw('COUNT(*) AS total')->groupBy($column)
            ->get()->mapWithKeys(fn ($row) => [$row->{$column} => (int) $row->total])->all();
    }

    /** @return list<string> */
    private function schemaColumns(string $table): array
    {
        $request = app('request');
        $cacheKey = 'workspace_dashboard.schema_columns';
        $columnsByTable = $request->attributes->get($cacheKey, []);

        if (! array_key_exists($table, $columnsByTable)) {
            $columnsByTable[$table] = Schema::getColumnListing($table);
            $request->attributes->set($cacheKey, $columnsByTable);
        }

        return $columnsByTable[$table];
    }

    private function schemaTableExists(string $table): bool
    {
        $request = app('request');
        $cacheKey = 'workspace_dashboard.schema_tables';
        $tables = $request->attributes->get($cacheKey, []);

        if (! array_key_exists($table, $tables)) {
            $tables[$table] = RequestMemo::hasTable($table);
            $request->attributes->set($cacheKey, $tables);
        }

        return $tables[$table];
    }

    /** @return array{availability: string, data: mixed, endpoint: ?string} */
    private function ready(mixed $data, ?string $endpoint = null): array
    {
        return ['availability' => $data === null ? 'link_only' : 'available', 'data' => $data, 'endpoint' => $endpoint];
    }

    /** @return array{availability: string, reason: string} */
    private function unavailable(string $reason): array
    {
        return ['availability' => 'unavailable', 'reason' => $reason];
    }
}
