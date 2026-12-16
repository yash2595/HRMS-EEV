<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Support\HolidayCalendar;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\WfhEligibilityResolver;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Builds policy inputs from the server's existing shift, leave and office records. */
class AttendancePolicyContextResolver
{
    public function __construct(
        private readonly AttendanceScheduleContextResolver $attendanceSchedules,
        private readonly WorkScheduleResolver $schedules,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly WfhEligibilityResolver $wfhEligibility,
    ) {}

    /** @return array<string, mixed> */
    public function forLogin(Employee $employee, CarbonImmutable $serverTimeUtc, string $locationStatus, ?int $outingApprovalId = null,
        ?int $knownCountableBaseMinutes = null): array
    {
        $now = $serverTimeUtc->utc();
        $context = $this->attendanceSchedules->forInstant($employee, $now);
        $workDate = (string) ($context['work_date'] ?? $now->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->toDateString());
        $officeId = $this->officeAssignments->officeIdAt($employee, $now);
        // C2: scope_office_id is COALESCE(office_id,0) — global is 0,
        // never NULL, so the old whereNull() never matched a global
        // holiday. C3: public/company only (HolidayCalendar).
        $holiday = HolidayCalendar::isHolidayForOffice($workDate, $officeId);
        $leaveStatus = DB::table('attendance_days')->where('employee_id', $employee->getKey())
            ->where('work_date', $workDate)->value('leave_status');
        $approvedLeave = $leaveStatus === 'on_leave';
        $approvedHalfDayLeave = $leaveStatus === 'half_day_leave';
        $weeklyOff = ($context['is_weekly_off'] ?? false) === true;
        $workingDay = ! $weeklyOff && ! $holiday && ! $approvedLeave;
        $shift = $context['shift'] ?? null;
        $start = $context['start_at_utc'] ?? null;
        $end = $context['end_at_utc'] ?? null;
        $timeZone = (string) ($context['work_timezone'] ?? $context['schedule']['timezone'] ?? config('app.business_timezone', 'Asia/Kolkata'));
        // The policy engine returns NO_SHIFT_ASSIGNED immediately for a working day
        // without complete shift bounds. Resolving next/previous shifts, WFH and
        // overtime totals in that case only adds many database round trips to every
        // desktop activity upload and cannot change the decision.
        if ($workingDay && (! is_string($start) || ! is_string($end))) {
            return [
                'server_time_utc' => $now->toIso8601String(),
                'shift_instance' => [
                    'start_at_utc' => null,
                    'end_at_utc' => null,
                    'previous_shift_start_at_utc' => null,
                    'previous_shift_end_at_utc' => null,
                    'previous_overtime_cutoff_at_utc' => null,
                    'overtime_cutoff_at_utc' => null,
                ],
                'working_day_info' => [
                    'is_working_day' => true,
                    'is_holiday' => false,
                    'approved_leave' => false,
                    'approved_half_day_leave' => $approvedHalfDayLeave,
                ],
                'evidence' => ['location_status' => $locationStatus],
                'wfh_active' => false,
                'outing_active' => $outingApprovalId !== null,
                'outing_approval_id' => $outingApprovalId,
                'base_shift_status' => [
                    'required_minutes' => 0,
                    'countable_minutes' => 0,
                    'approved_leave' => false,
                    'approved_half_day_leave' => $approvedHalfDayLeave,
                ],
                'overtime_standing' => ['approved' => false],
                'device_info' => ['session_active' => false],
                'session_state' => ['outside_confirmation_complete' => false],
                'wfh_approval_id' => null,
            ];
        }

        // Local policy-settings build: admin-configurable value (falls back to the
        // same config key/default 60 the remote side read directly).
        $minutesBeforeNextShift = app(PolicySettings::class)->attendanceOtAutocloseMinutes();
        $nextShiftStart = $this->nextShiftStart($employee, $workDate, $timeZone);
        $overtimeCutoff = $nextShiftStart?->subMinutes($minutesBeforeNextShift)->toIso8601String();
        $previous = $this->schedules->resolve($employee, CarbonImmutable::parse($workDate, $timeZone)->subDay()->toDateString());
        $previousStart = $previous['start_at_utc'] ?? null;
        $previousEnd = $previous['end_at_utc'] ?? null;
        $previousCutoff = $start === null ? null : CarbonImmutable::parse($start)->utc()->subMinutes($minutesBeforeNextShift)->toIso8601String();
        $wfhActive = $this->wfhEligibility->isEligible($employee, $now);
        $wfhApprovalId = $wfhActive ? $employee->wfhRequests()->where('status', 'approved')
            ->whereNull('revoked_at_utc')->where('starts_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->where('ends_at_utc', '>', $now->format('Y-m-d H:i:s.u'))->orderByDesc('starts_at_utc')->value('id') : null;
        $requiredMinutes = is_array($shift) ? (int) ($shift['expected_working_minutes'] ?? 0) : 0;
        if ($approvedHalfDayLeave) {
            $requiredMinutes = (int) ceil($requiredMinutes / 2);
        }
        $countableBaseMinutes = $knownCountableBaseMinutes ?? (is_string($start) && is_string($end)
            ? $this->countableBaseMinutes((int) $employee->getKey(), $start, $end, $now)
            : 0);

        return [
            'server_time_utc' => $now->toIso8601String(),
            'shift_instance' => [
                'start_at_utc' => $start,
                'end_at_utc' => $end,
                'previous_shift_start_at_utc' => $previousStart,
                'previous_shift_end_at_utc' => $previousEnd,
                'previous_overtime_cutoff_at_utc' => $previousCutoff,
                'overtime_cutoff_at_utc' => $overtimeCutoff,
                'arrival_grace_minutes' => is_array($shift) ? (int) ($shift['arrival_grace_minutes'] ?? 0) : 0,
                'departure_grace_minutes' => is_array($shift) ? (int) ($shift['departure_grace_minutes'] ?? 0) : 0,
            ],
            'working_day_info' => [
                'is_working_day' => $workingDay,
                'is_holiday' => $holiday,
                'approved_leave' => $approvedLeave,
                'approved_half_day_leave' => $approvedHalfDayLeave,
            ],
            'evidence' => ['location_status' => $locationStatus],
            'wfh_active' => $wfhActive,
            'outing_active' => $outingApprovalId !== null,
            'outing_approval_id' => $outingApprovalId,
            'base_shift_status' => [
                // Until the base shift can be proven by countable policy decisions, overtime stays uncredited.
                'required_minutes' => $requiredMinutes,
                'countable_minutes' => $countableBaseMinutes,
                'approved_leave' => $approvedLeave,
                'approved_half_day_leave' => $approvedHalfDayLeave,
            ],
            'overtime_standing' => ['approved' => false],
            'device_info' => ['session_active' => false],
            'session_state' => ['outside_confirmation_complete' => false],
            'wfh_approval_id' => $wfhApprovalId === null ? null : (int) $wfhApprovalId,
        ];
    }

    private function nextShiftStart(Employee $employee, string $workDate, string $timeZone): ?CarbonImmutable
    {
        $date = CarbonImmutable::parse($workDate, $timeZone);
        for ($days = 1; $days <= 7; $days++) {
            $next = $this->schedules->resolve($employee, $date->addDays($days)->toDateString());
            if (is_string($next['start_at_utc'] ?? null)) {
                return CarbonImmutable::parse($next['start_at_utc'])->utc();
            }
        }

        return null;
    }

    private function countableBaseMinutes(int $employeeId, string $startAtUtc, string $endAtUtc, CarbonImmutable $nowUtc): int
    {
        $start = CarbonImmutable::parse($startAtUtc)->utc();
        $end = CarbonImmutable::parse($endAtUtc)->utc()->min($nowUtc->utc());
        if ($end <= $start) {
            return 0;
        }

        $intervals = DB::table('desktop_activity_intervals')
            ->where('employee_id', $employeeId)
            ->where('started_at_utc', '<', $end->format('Y-m-d H:i:s.u'))
            ->where('ended_at_utc', '>', $start->format('Y-m-d H:i:s.u'))
            ->orderBy('started_at_utc')->orderBy('id')
            ->get(['id', 'started_at_utc', 'ended_at_utc']);
        if ($intervals->isEmpty()) {
            return 0;
        }

        $latestDecisions = DB::table('attendance_policy_decisions')
            ->whereIn('desktop_activity_interval_id', $intervals->pluck('id')->all())
            ->orderByDesc('evaluated_at_utc')->orderByDesc('id')
            ->get(['desktop_activity_interval_id', 'window_type', 'countable'])
            ->unique('desktop_activity_interval_id')->keyBy('desktop_activity_interval_id');
        $seconds = 0;
        foreach ($intervals as $interval) {
            $decision = $latestDecisions->get($interval->id);
            if ($decision === null || ! (bool) $decision->countable || $decision->window_type !== 'IN_SHIFT') {
                continue;
            }
            $intervalStart = CarbonImmutable::parse($interval->started_at_utc)->utc()->max($start);
            $intervalEnd = CarbonImmutable::parse($interval->ended_at_utc)->utc()->min($end);
            if ($intervalEnd > $intervalStart) {
                $seconds += $intervalEnd->getTimestamp() - $intervalStart->getTimestamp();
            }
        }

        return intdiv($seconds, 60);
    }
}
