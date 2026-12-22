<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;
use App\Support\HolidayCalendar;

use App\Models\AttendanceDay;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceReconciliationService
{
    private const MANAGED_EXCEPTION_CODES = [
        'BIOMETRIC_missing',
        'BIOMETRIC_partial',
        'SYSTEM_LOGIN_LOGOUT_missing',
        'SYSTEM_LOGIN_LOGOUT_partial',
        'WORK_SESSION_missing',
        'WORK_SESSION_partial',
        'TCR_missing',
        'TCR_pending',
        'RECONCILIATION_exception',
        'RECONCILIATION_tcr_pending',
        'RECONCILIATION_review_required',
    ];

    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly TcrAttendanceEvidenceReader $tcrEvidence,
        private readonly OrganizationAudit $audit,
        private readonly AttendanceReconciliationRuleEngine $rules,
    ) {}

    public function reconcile(User $actor, int $attendanceDayId): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.run'), 403);
        abort_unless($this->authorization->hasPermission($actor, 'attendance.history.view.all'), 403);

        return $this->reconcileDay($actor, $attendanceDayId, false);
    }

    private function reconcileDay(User $actor, int $attendanceDayId, bool $sourceRefresh): object
    {
        return DB::transaction(function () use ($actor, $attendanceDayId, $sourceRefresh): object {
            $identity = AttendanceDay::query()->whereKey($attendanceDayId)->firstOrFail();
            if (DB::table('employees')->where('id', $identity->employee_id)->lockForUpdate()->first(['id']) === null) {
                throw new ConflictHttpException('The attendance employee is no longer available.');
            }
            $day = AttendanceDay::query()->whereKey($attendanceDayId)->lockForUpdate()->firstOrFail();

            if ($sourceRefresh) {
                // Source-change permission and employee scope are verified before this private entry point.
            } elseif (! $this->authorization->containsEmployee($actor, 'attendance.history.view.all',
                (int) $day->employee_id, ['organization'])) {
                throw new ConflictHttpException('The active workspace is not authorized to reconcile this attendance day.');
            }

            $schedule = $this->scheduleContext->forDay($day);
            [$rangeStart, $rangeEnd] = $this->punchRange($day, $schedule);
            $punchQuery = DB::table('biometric_attendance_punches')
                ->where('employee_id', $day->employee_id)
                ->where('occurred_at_utc', '>=', $rangeStart)
                ->where('occurred_at_utc', '<', $rangeEnd);
            $punchCount = (clone $punchQuery)->count();
            $linkedPunchCount = (clone $punchQuery)->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('attendance_sessions')
                    ->where(function ($link): void {
                        $link->whereColumn('attendance_sessions.check_in_punch_id', 'biometric_attendance_punches.id')
                            ->orWhereColumn('attendance_sessions.check_out_punch_id', 'biometric_attendance_punches.id');
                    });
            })->count();

            $biometricStatus = $punchCount === 0
                ? 'missing'
                : ($linkedPunchCount === $punchCount ? 'present' : 'partial');

            $sessions = DB::table('attendance_sessions')
                ->where('attendance_day_id', $day->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['check_in_at_utc', 'check_out_at_utc']);
            $workSessionStatus = $sessions->isEmpty()
                ? 'missing'
                : ($sessions->contains(fn (object $session): bool => $session->check_in_at_utc === null || $session->check_out_at_utc === null)
                    ? 'partial'
                    : 'present');
            $systemSessions = DB::table('system_access_sessions')
                ->where('employee_id', $day->employee_id)
                ->where('logged_in_at_utc', '<', $rangeEnd)
                ->where(fn ($query) => $query->whereNull('logged_out_at_utc')->orWhere('logged_out_at_utc', '>=', $rangeStart))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['logged_out_at_utc', 'status']);
            $systemStatus = $systemSessions->isEmpty()
                ? 'missing'
                : ($systemSessions->contains(fn (object $session): bool => $session->logged_out_at_utc === null)
                    ? 'partial'
                    : 'present');

            $tcr = $this->tcrEvidence->forEmployeeOnWorkDate(
                (int) $day->employee_id,
                $day->work_date->toDateString(),
            );
            $workDate = $day->work_date->toDateString();
            $leaveStatus = (string) ($day->leave_status ?? '');
            $hasApprovedLeave = RequestMemo::hasTable('leave_applications') && DB::table('leave_applications')
                ->where('employee_id', $day->employee_id)->where('status', 'approved')
                ->where('starts_on', '<=', $workDate)->where('ends_on', '>=', $workDate)->exists();
            $approvedLeave = $leaveStatus === 'on_leave' || $hasApprovedLeave;
            $approvedHalfDayLeave = $leaveStatus === 'half_day_leave';
            $isWeeklyOff = (bool) ($schedule['is_weekly_off'] ?? false);
            $holiday = HolidayCalendar::isHolidayForOffice(
                $workDate, $day->office_id === null ? null : (int) $day->office_id);
            $holidayScopeUnknown = ! $holiday && $day->office_id === null && RequestMemo::hasTable('holidays')
                && HolidayCalendar::applyNonWorkingType(
                    DB::table('holidays')->where('holiday_date', $workDate)->where('status', 'active')
                )->whereNotNull('office_id')->exists();
            $isAuthorizedAbsenceDay = $approvedLeave || $holiday || $isWeeklyOff;

            $hasApprovedWfh = RequestMemo::hasTable('employee_wfh_requests') && DB::table('employee_wfh_requests')
                ->where('employee_id', $day->employee_id)->where('status', 'approved')->whereNull('revoked_at_utc')
                ->where('starts_at_utc', '<', $rangeEnd)->where('ends_at_utc', '>', $rangeStart)->exists();
            $hasApprovedDuty = RequestMemo::hasTable('official_duty_requests') && RequestMemo::hasTable('official_duty_intervals')
                && DB::table('official_duty_requests as requests')
                    ->join('official_duty_intervals as intervals', 'intervals.official_duty_request_id', '=', 'requests.id')
                    ->where('requests.employee_id', $day->employee_id)->where('requests.status', 'approved')
                    ->where('intervals.starts_at_utc', '<', $rangeEnd)->where('intervals.ends_at_utc', '>', $rangeStart)->exists();
            $biometricExempt = $isAuthorizedAbsenceDay || $hasApprovedWfh || $hasApprovedDuty;

            $contextFlags = [];
            if ($isWeeklyOff) {
                $contextFlags[] = 'weekly_off';
            }
            if ($holiday) {
                $contextFlags[] = 'holiday';
            } elseif ($holidayScopeUnknown) {
                $contextFlags[] = 'holiday_scope_unknown';
            }
            if ($hasApprovedWfh) {
                $contextFlags[] = 'approved_wfh';
            }
            if ($hasApprovedDuty) {
                $contextFlags[] = 'approved_official_duty';
            }
            if ($workSessionStatus !== 'present') {
                $contextFlags[] = 'work_session_'.$workSessionStatus;
            }
            if ($approvedLeave) {
                $contextFlags[] = 'approved_leave';
            } elseif ($approvedHalfDayLeave) {
                $contextFlags[] = 'approved_half_day_leave';
            }
            $ruleSet = RequestMemo::hasTable('attendance_reconciliation_rule_sets')
                ? DB::table('attendance_reconciliation_rule_sets')->where('status', 'active')
                    ->orderByDesc('version')->first()
                : null;
            if (! $isAuthorizedAbsenceDay && $ruleSet !== null
                && $tcr['status'] === 'submitted'
                && is_string($tcr['submitted_at_utc'])
                && is_string($schedule['end_at_utc'] ?? null)) {
                $tcrDeadline = CarbonImmutable::parse($schedule['end_at_utc'])->utc()
                    ->addMinutes((int) $ruleSet->tcr_late_grace_minutes);
                if (CarbonImmutable::parse($tcr['submitted_at_utc'])->utc()->greaterThan($tcrDeadline)) {
                    $contextFlags[] = 'late_tcr';
                }
            }
            try {
                $decodedRules = $ruleSet === null ? null : json_decode($ruleSet->rules, true, 512, JSON_THROW_ON_ERROR);
                $activeRules = $ruleSet === null
                    ? $this->rules->defaults()
                    : (is_array($decodedRules) ? $this->rules->validate($decodedRules) : []);
            } catch (\Throwable) {
                $activeRules = [];
            }
            $systemLoginRuleStatus = $holidayScopeUnknown ? 'context_review'
                : ($systemStatus === 'present' ? 'completed' : $systemStatus);
            $tcrRuleStatus = $tcr['status'] === 'submitted' ? 'submitted' : 'missing';
            $ruleBiometricStatus = $biometricExempt || ($approvedHalfDayLeave && $biometricStatus === 'partial')
                ? 'present' : $biometricStatus;
            $computedStatus = $approvedLeave ? 'excused' : ($isAuthorizedAbsenceDay ? 'verified' : $this->rules->evaluate(
                $ruleBiometricStatus,
                $systemLoginRuleStatus,
                $tcrRuleStatus,
                $activeRules,
            ));
            if (in_array('late_tcr', $contextFlags, true)) {
                $computedStatus = 'review_required';
            }
            if (! $isAuthorizedAbsenceDay && $computedStatus === 'verified' && $workSessionStatus !== 'present') {
                $computedStatus = 'review_required';
            }
            $reconciliationId = DB::table('attendance_reconciliations')
                ->where('attendance_day_id', $day->getKey())
                ->value('id');
            $values = [
                'employee_id' => $day->employee_id,
                'daily_tcr_report_id' => $tcr['report_id'],
                'biometric_status' => $biometricStatus,
                'system_session_status' => $systemStatus,
                'tcr_status' => $tcr['status'],
                'result_status' => $computedStatus,
                'system_status' => $computedStatus,
                'context_flags' => json_encode($contextFlags, JSON_THROW_ON_ERROR),
                'rules_version' => (int) ($ruleSet->version ?? 1),
                'reconciled_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ];

            if ($reconciliationId === null) {
                $values['attendance_day_id'] = $day->getKey();
                $values['created_at'] = CarbonImmutable::now('UTC');
                $reconciliationId = DB::table('attendance_reconciliations')->insertGetId($values);
            } else {
                DB::table('attendance_reconciliations')->where('id', $reconciliationId)->update($values);
            }

            $this->recordExceptions(
                $actor, $day, (int) $reconciliationId, $biometricStatus, $systemStatus, $workSessionStatus,
                $tcr['status'], $computedStatus, $isAuthorizedAbsenceDay, $biometricExempt, $approvedHalfDayLeave,
            );
            $this->audit->record($actor, 'attendance.reconciled', 'attendance_reconciliation', (int) $reconciliationId, null, [
                'biometric_status' => $biometricStatus,
                'system_session_status' => $systemStatus,
                'work_session_status' => $workSessionStatus,
                'tcr_status' => $tcr['status'],
                'result_status' => $computedStatus,
                'rules_version' => $values['rules_version'],
            ]);

            return DB::table('attendance_reconciliations')->where('id', $reconciliationId)->first();
        }, 3);
    }

    public function refreshFromSource(User $actor, int $employeeId, string $workDate): ?object
    {
        $employeeExists = DB::table('employees')->where('id', $employeeId)
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->exists();
        abort_unless($employeeExists, 404);
        $isOwner = DB::table('employees')->where('id', $employeeId)->where('user_id', $actor->getKey())
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->exists();
        $isReconciliationReviewer = $this->authorization->hasPermission($actor, 'attendance.reconciliation.run')
            && $this->authorization->hasPermission($actor, 'attendance.history.view.all')
            && $this->authorization->containsEmployee($actor, 'attendance.history.view.all', $employeeId, ['organization']);
        $isTcrReviewer = ($this->authorization->hasPermission($actor, 'tcr.review.direct')
                && $this->authorization->containsEmployee($actor, 'tcr.review.direct', $employeeId, ['direct_reports', 'indirect_reports']))
            || ($this->authorization->hasPermission($actor, 'tcr.review.team')
                && $this->authorization->containsEmployee($actor, 'tcr.review.team', $employeeId, ['shared_teams']))
            || ($this->authorization->hasPermission($actor, 'tcr.review.all')
                && $this->authorization->containsEmployee($actor, 'tcr.review.all', $employeeId, ['organization']));
        $isCorrectionReviewer = ($this->authorization->hasPermission($actor, 'attendance.corrections.review.all')
                && $this->authorization->containsEmployee($actor, 'attendance.corrections.review.all', $employeeId, ['organization']))
            || ($this->authorization->hasPermission($actor, 'attendance.corrections.review.department')
                && $this->authorization->containsEmployee($actor, 'attendance.corrections.review.department', $employeeId,
                    ['self', 'direct_reports', 'indirect_reports']))
            || ($this->authorization->hasPermission($actor, 'attendance.corrections.review.team')
                && $this->authorization->hasPermission($actor, 'attendance.history.view.team')
                && $this->authorization->containsEmployee($actor, 'attendance.corrections.review.team', $employeeId, ['shared_teams']));
        abort_unless($isOwner || $isReconciliationReviewer || $isTcrReviewer || $isCorrectionReviewer, 403);
        $dayId = DB::table('attendance_days')->where('employee_id', $employeeId)->where('work_date', $workDate)->value('id');

        return $dayId === null ? null : $this->reconcileDay($actor, (int) $dayId, true);
    }

    /** @param array<string, mixed>|null $schedule
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function punchRange(AttendanceDay $day, ?array $schedule): array
    {
        if (is_string($schedule['start_at_utc'] ?? null) && is_string($schedule['end_at_utc'] ?? null)) {
            return [
                CarbonImmutable::parse($schedule['start_at_utc'])->utc(),
                CarbonImmutable::parse($schedule['end_at_utc'])->utc()->addSecond(),
            ];
        }

        $timezone = new \DateTimeZone($day->work_timezone);
        $start = CarbonImmutable::parse($day->work_date->toDateString(), $timezone)->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    private function recordExceptions(
        User $actor,
        AttendanceDay $day,
        int $reconciliationId,
        string $biometricStatus,
        string $systemStatus,
        string $workSessionStatus,
        string $tcrStatus,
        string $computedStatus,
        bool $isAuthorizedAbsenceDay,
        bool $biometricExempt,
        bool $approvedHalfDayLeave,
    ): void {
        $exceptions = [];
        $halfDayBiometricPartialIsExpected = $approvedHalfDayLeave && $biometricStatus === 'partial';
        if ($biometricStatus !== 'present' && ! $biometricExempt && ! $halfDayBiometricPartialIsExpected) {
            $exceptions[] = ['code' => 'BIOMETRIC_'.$biometricStatus, 'source' => 'biometric'];
        }
        if (! $isAuthorizedAbsenceDay && $systemStatus !== 'present') {
            $exceptions[] = ['code' => 'SYSTEM_LOGIN_LOGOUT_'.$systemStatus, 'source' => 'system_session'];
        }
        if (! $isAuthorizedAbsenceDay && $workSessionStatus !== 'present') {
            $exceptions[] = ['code' => 'WORK_SESSION_'.$workSessionStatus, 'source' => 'policy'];
        }
        if (! $isAuthorizedAbsenceDay && $tcrStatus !== 'submitted') {
            $exceptions[] = ['code' => 'TCR_'.$tcrStatus, 'source' => 'tcr'];
        }
        if (! in_array($computedStatus, ['verified', 'excused'], true) && $exceptions === []) {
            $exceptions[] = ['code' => 'RECONCILIATION_'.$computedStatus, 'source' => 'policy'];
        }

        $now = CarbonImmutable::now('UTC');
        $assigneeId = User::query()->with('employee')->where('account_status', 'active')
            ->whereNotNull('email_verified_at')->where('must_change_password', false)
            ->whereHas('employee', fn ($query) => $query->where('status', 'active')
                ->whereNull('archived_at')->whereNull('employment_ended_at'))
            ->whereHas('roles.permissions', fn ($query) => $query->where('name', 'attendance.reconciliation.review'))
            ->orderBy('id')->first()?->getKey();
        $currentCodes = array_column($exceptions, 'code');
        $existing = DB::table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())
            ->whereIn('exception_code', self::MANAGED_EXCEPTION_CODES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'exception_code', 'status']);

        foreach ($existing as $record) {
            if (in_array($record->exception_code, $currentCodes, true)) {
                if (in_array($record->status, ['resolved', 'waived'], true)) {
                    DB::table('attendance_exceptions')->where('id', $record->id)->update([
                        'status' => 'open',
                        'resolved_by_user_id' => null,
                        'resolved_at_utc' => null,
                        'resolution_notes' => null,
                        'assigned_to_user_id' => $assigneeId,
                        'updated_at' => $now,
                    ]);
                }

                continue;
            }

            if (in_array($record->status, ['open', 'under_review'], true)) {
                DB::table('attendance_exceptions')->where('id', $record->id)->update([
                    'status' => 'resolved',
                    'resolved_by_user_id' => $actor->getKey(),
                    'resolved_at_utc' => $now,
                    'resolution_notes' => 'Source evidence changed during a later reconciliation.',
                    'updated_at' => $now,
                ]);
            }
        }

        $newExceptionCodes = [];
        foreach ($exceptions as $exception) {
            $inserted = DB::table('attendance_exceptions')->insertOrIgnore([
                'attendance_reconciliation_id' => $reconciliationId,
                'attendance_day_id' => $day->getKey(),
                'employee_id' => $day->employee_id,
                'assigned_to_user_id' => $assigneeId,
                'exception_code' => $exception['code'],
                'source' => $exception['source'],
                'severity' => 'warning',
                'status' => 'open',
                'description' => null,
                'raised_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($inserted === 1) {
                $newExceptionCodes[] = $exception['code'];
            }
        }

        if ($newExceptionCodes !== []) {
            // One combined plain notification per recipient for the whole
            // day instead of one generic alert per exception code (which
            // showed as repeated identical "Notification" rows). The
            // occurrence key carries the sorted new codes, so a re-run
            // with the same set never duplicates, while genuinely new
            // issues on the same day still notify once.
            sort($newExceptionCodes);
            $reasons = implode('; ', array_map(fn (string $code): string => self::exceptionReason($code), $newExceptionCodes));
            $workDate = $day->work_date->format('d M Y');
            $occurrenceKey = 'attendance.exception.open:'.$day->getKey().':'.implode(',', $newExceptionCodes);
            // Employee ko exception notification nahi bhejni — ye HR
            // review ka kaam hai, employee ke liye unwanted spam tha.
            // Sirf HR reviewer (assignee) ko ek combined notification.
            if ($assigneeId !== null) {
                app(NotificationPublisher::class)->publish((int) $assigneeId,
                    'attendance.exception.open', 'attendance_exception', 'attendance_day', (int) $day->getKey(),
                    'Attendance reconciliation needs review — '.$workDate,
                    'An attendance record for '.$workDate.' is waiting in the HR review queue: '.$reasons.'.',
                    occurrenceKey: $occurrenceKey,
                    requiredPermission: 'attendance.reconciliation.review');
            }
        }
    }

    private static function exceptionReason(string $code): string
    {
        return match ($code) {
            'BIOMETRIC_missing' => 'biometric punch is missing',
            'BIOMETRIC_partial' => 'biometric punch is incomplete (only one punch found)',
            'SYSTEM_LOGIN_LOGOUT_missing' => 'portal login/logout record is missing',
            'SYSTEM_LOGIN_LOGOUT_partial' => 'portal login/logout record is incomplete',
            'WORK_SESSION_missing' => 'work session (clock-in/out) is missing',
            'WORK_SESSION_partial' => 'work session (clock-in/out) is incomplete',
            'TCR_missing' => 'daily report (TCR) is missing',
            'TCR_pending' => 'daily report (TCR) is still pending',
            default => 'attendance details do not match and need checking',
        };
    }
}
