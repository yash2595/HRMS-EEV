<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AttendanceQueryService
{
    public function __construct(
        private readonly AttendanceAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly WorkScheduleResolver $schedules,
        private readonly AttendanceSummaryCalculator $calculator,
        private readonly OfficialDutyAttendanceCalculator $officialDutyCalculator,
    ) {}

    public function history(
        User $actor,
        int $employeeId,
        string $fromDate,
        string $toDate,
        int $perPage,
    ): LengthAwarePaginator {
        $employee = $this->authorizedEmployee($actor, $employeeId);

        return AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->with(['shift', 'sessions.breakSessions'])
            ->orderByDesc('work_date')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function historyQuery(User $actor, int $employeeId, string $fromDate, string $toDate): Builder
    {
        $employee = $this->authorizedEmployee($actor, $employeeId);

        return AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->orderBy('work_date');
    }

    /** @return array<string, mixed> */
    public function summary(User $actor, int $employeeId, string $workDate): array
    {
        $employee = $this->authorizedEmployee($actor, $employeeId);
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $workDate)
            ->with(['shift', 'sessions.breakSessions'])
            ->first();

        $schedule = $day !== null
            ? $this->scheduleContext->forDay($day)
            : $this->schedules->resolve($employee, $workDate);
        $sessions = $day?->sessions->map(fn ($session): array => [
            'check_in_at_utc' => $session->check_in_at_utc,
            'check_out_at_utc' => $session->check_out_at_utc,
        ])->all() ?? [];
        $breaks = $day?->sessions
            ->flatMap(fn ($session) => $session->breakSessions)
            ->map(fn ($break): array => [
                'started_at_utc' => $break->started_at_utc,
                'ended_at_utc' => $break->ended_at_utc,
            ])->all() ?? [];

        $summary = $this->calculator->calculate($schedule, $sessions, $breaks, CarbonImmutable::now('UTC'));
        $reconciliation = $day === null ? null : DB::table('attendance_reconciliations')
            ->where('attendance_day_id', $day->getKey())
            ->first(['biometric_status', 'system_session_status', 'tcr_status', 'result_status', 'reconciled_at_utc']);

        $duty = DB::table('official_duty_requests as requests')
            ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
            ->where('requests.employee_id', $employee->getKey())->where('requests.duty_date', $workDate)
            ->where('requests.status', 'approved')
            ->orderBy('intervals.starts_at_utc')->get([
                'requests.id as request_id', 'intervals.id as interval_id',
                'intervals.starts_at_utc', 'intervals.ends_at_utc',
            ]);
        $dutyPeriods = $duty->map(fn (object $interval): array => [
            'start' => CarbonImmutable::parse($interval->starts_at_utc, 'UTC'),
            'end' => CarbonImmutable::parse($interval->ends_at_utc, 'UTC'),
        ])->all();
        $sessionPeriods = ($day?->sessions ?? collect())->filter(fn ($session): bool => $session->status === 'active' && $session->check_in_at_utc !== null)
            ->map(fn ($session): array => [
                'start' => CarbonImmutable::parse($session->check_in_at_utc)->utc(),
                'end' => $session->check_out_at_utc === null ? CarbonImmutable::now('UTC')
                    : CarbonImmutable::parse($session->check_out_at_utc)->utc(),
            ])->all();
        $breakPeriods = ($day?->sessions ?? collect())->where('status', 'active')
            ->flatMap(fn ($session) => $session->breakSessions)
            ->map(fn ($break): array => [
                'start' => CarbonImmutable::parse($break->started_at_utc)->utc(),
                'end' => $break->ended_at_utc === null ? CarbonImmutable::now('UTC')
                    : CarbonImmutable::parse($break->ended_at_utc)->utc(),
            ])->all();
        $dutySummary = $this->officialDutyCalculator->calculate($dutyPeriods, $sessionPeriods, $breakPeriods, CarbonImmutable::now('UTC'));
        $declaredWork = $day === null ? null : DB::table('attendance_work_summaries')
            ->where('attendance_day_id', $day->getKey())
            ->first(['id', 'status', 'regular_minutes', 'after_hours_minutes']);
        $approvedLeave = DB::table('leave_applications')->where('employee_id', $employee->getKey())
            ->where('status', 'approved')->where('starts_on', '<=', $workDate)->where('ends_on', '>=', $workDate)->exists();
        if ($approvedLeave && $duty->isNotEmpty()) {
            $dutySummary['recognized_minutes'] = null;
        }

        return [
            'employee_id' => (int) $employee->getKey(),
            'work_date' => $workDate,
            'work_timezone' => $day?->work_timezone ?? ($schedule['work_timezone'] ?? config('app.business_timezone')),
            'attendance_day_status' => $day?->status,
            'schedule' => $schedule,
            'summary' => $summary,
            'evidence' => $reconciliation,
            'official_duty' => [
                'approval_status' => $duty->isEmpty() ? 'none' : 'approved',
                'request_ids' => $duty->pluck('request_id')->unique()->values()->all(),
                'interval_ids' => $duty->pluck('interval_id')->all(),
                'recorded_duty_minutes' => $dutySummary['duty_minutes'],
                'recognized_total_minutes' => $dutySummary['recognized_minutes'],
                'recorded_break_minutes' => $dutySummary['break_minutes'],
                'declared_work_summary_id' => $declaredWork?->id,
                'declared_work_status' => $declaredWork?->status,
                'declared_regular_minutes' => $declaredWork?->regular_minutes === null ? null : (int) $declaredWork->regular_minutes,
                'declared_after_hours_minutes' => $declaredWork?->after_hours_minutes === null ? null : (int) $declaredWork->after_hours_minutes,
                'conflict_requires_review' => $approvedLeave && $duty->isNotEmpty(),
            ],
        ];
    }

    public function exportableEmployee(User $actor, int $employeeId): Employee
    {
        $permissions = [
            'attendance.history.export.all',
            'attendance.history.export.department',
            'attendance.history.export.team',
            'attendance.history.export-own',
        ];
        $allowed = collect($permissions)->contains(fn (string $permission): bool => app(EmployeeScopedAuthorization::class)->hasPermission($actor, $permission));
        abort_unless($allowed, 403);

        return $this->authorizedEmployee($actor, $employeeId);
    }

    private function authorizedEmployee(User $actor, int $employeeId): Employee
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->authorization->assertCanViewEmployee($actor, $employee);

        return $employee;
    }
}
