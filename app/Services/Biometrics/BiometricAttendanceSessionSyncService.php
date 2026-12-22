<?php

namespace App\Services\Biometrics;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceReconciliationService;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Attendance\WorkModeService;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OrganizationAudit;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Applies accepted biometric punches to attendance sessions using punch
 * pairing (see BiometricPunchPairingService): the device only shows a
 * clock-in punch, so punches pair by order — first = in, second = out,
 * third = in, fourth = out. An odd punch leaves its pair open; the
 * system never auto-closes it.
 */
class BiometricAttendanceSessionSyncService
{
    /** @var array<string, array{employee: Employee, work_date: string}> */
    private array $pendingReconciliationRefreshes = [];

    private bool $reconciliationRefreshScheduled = false;

    private readonly BiometricPunchPairingService $pairing;

    public function __construct(
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly DesktopSessionHandoffService $desktopHandoffs,
        private readonly OrganizationAudit $audit,
        ?BiometricPunchPairingService $pairing = null,
    ) {
        $this->pairing = $pairing ?? BiometricPunchPairingService::fromConfig();
    }

    public function syncAcceptedPunch(
        BiometricAttendancePunch $punch,
        BiometricDevice $device,
        Employee $employee,
        CarbonImmutable $occurredAtUtc,
        ?string $eventType,
        bool $manualExcelImport = false,
    ): void {
        // Future punch: never open/close a session in the future.
        // Ingestion rejects these records outright; this guard covers
        // any direct caller. Skew is configurable, default zero.
        $futureSkewSeconds = max(0, (int) config('biometric.future_punch_skew_seconds', 0));
        if ($occurredAtUtc->greaterThan(CarbonImmutable::now('UTC')->addSeconds($futureSkewSeconds))) {
            $this->audit->recordSystem('attendance.biometric.future_punch_rejected', 'biometric_attendance_punch',
                (int) $punch->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'FUTURE_PUNCH',
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                ]);

            return;
        }

        try {
            $context = $this->scheduleContext->forInstant($employee, $occurredAtUtc);
            $timezone = (string) ($context['schedule']['timezone'] ?? $device->source_timezone ?? config('app.business_timezone', 'Asia/Kolkata'));
            $workDate = (string) ($context['work_date'] ?? $occurredAtUtc->setTimezone($timezone)->toDateString());
            $shiftId = $context['shift']['id'] ?? null;
        } catch (Throwable) {
            $timezone = (string) ($device->source_timezone ?: config('app.business_timezone', 'Asia/Kolkata'));
            $workDate = $occurredAtUtc->setTimezone($timezone)->toDateString();
            $shiftId = null;
        }

        // Lock order (round-2 load sweep): employee row first, exactly
        // like portal clock-in (AttendanceService::lockedActiveEmployee).
        // Without it, a biometric punch racing a portal clock-in for the
        // same employee could both pass the open-session check and one
        // would die on the attendance_days / session_number unique
        // constraint, rolling back the whole ingestion batch. Callers
        // run inside a transaction (BiometricIngestionService), so the
        // lock is held until commit.
        Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

        // The open pair is employee-wide, not scoped to the punch's work
        // date: a punch after midnight (or next morning within the cap)
        // is still the OUT for yesterday's open pair.
        $openSession = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->whereNull('check_out_at_utc')
            ->orderByDesc('check_in_at_utc')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $decision = $this->pairing->decide(
            $openSession?->check_in_at_utc === null ? null : CarbonImmutable::instance($openSession->check_in_at_utc),
            $this->lastEffectivePunchAtUtc($employee, $occurredAtUtc),
            $occurredAtUtc,
            $eventType,
            // Unknown source is not a biometric pair: treat as portal.
            $openSession === null ? null : (string) ($openSession->check_in_source ?? ''),
        );

        if ($decision === BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE
            || $decision === BiometricPunchPairingService::IGNORE_NON_PAIRING_EVENT) {
            // Raw punch stays stored as evidence; it just does not toggle
            // a pair. Audited so a missing toggle is explainable.
            $this->audit->recordSystem('attendance.biometric.punch_not_paired', 'biometric_attendance_punch',
                (int) $punch->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => $decision === BiometricPunchPairingService::IGNORE_RAPID_DUPLICATE
                        ? 'RAPID_DUPLICATE_WITHIN_GRACE'
                        : 'NON_PAIRING_EVENT_TYPE',
                    'duplicate_grace_seconds' => $this->pairing->duplicateGraceSeconds(),
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                ]);

            return;
        }

        if ($decision === BiometricPunchPairingService::MISSING_CHECK_IN) {
            // Explicit clock-out, nothing open: missing check-in flag.
            // No attendance day/session is created at the out time; the
            // raw punch stays as evidence for correction.
            $this->audit->recordSystem('attendance.biometric.missing_check_in', 'biometric_attendance_punch',
                (int) $punch->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'MISSING_CHECK_IN',
                    'event_type' => $eventType,
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                    'work_date' => $workDate,
                ]);
            $this->scheduleReconciliationRefresh($employee, $workDate);

            return;
        }

        if ($decision === BiometricPunchPairingService::PORTAL_SESSION_CONFLICT && $openSession !== null) {
            // Portal-opened session: biometric punch must not close it
            // (user-only clock-out) and must not open a second session.
            // Link punch + session in the conflict flag for correction.
            $this->audit->recordSystem('attendance.biometric.portal_session_conflict', 'attendance_session',
                (int) $openSession->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'PORTAL_SESSION_OPEN',
                    'punch_id' => (int) $punch->getKey(),
                    'check_in_source' => $openSession->check_in_source,
                    'open_check_in_at_utc' => $openSession->check_in_at_utc?->toIso8601String(),
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                    'event_type' => $eventType,
                ]);
            $this->scheduleRefreshForSessionDay($employee, $openSession);

            return;
        }

        if ($decision === BiometricPunchPairingService::OPEN_PAIR_LEAVING_STALE_OPEN && $openSession !== null) {
            // Stale (>18h) open pair: never auto-close it and never open
            // a second session beside it. Flag for correction; the next
            // punch after correction pairs normally.
            $this->audit->recordSystem('attendance.biometric.stale_open_pair_left_open', 'attendance_session',
                (int) $openSession->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'STALE_OPEN_PAIR',
                    'open_check_in_at_utc' => $openSession->check_in_at_utc?->toIso8601String(),
                    'next_punch_at_utc' => $occurredAtUtc->toIso8601String(),
                    'punch_id' => (int) $punch->getKey(),
                    'event_type' => $eventType,
                ]);
            $this->scheduleRefreshForSessionDay($employee, $openSession);

            return;
        }

        if ($decision === BiometricPunchPairingService::BEFORE_OPEN_PAIR) {
            // Out-of-order punch predating the open pair's check-in: it
            // cannot close the pair. An explicit check-out punch must
            // never be recorded as the session's check-in punch; only an
            // ambiguous / check-in-labelled punch may fill a missing
            // check-in link.
            $isExplicitCheckOut = BiometricPunchPairingService::isExplicitCheckOut($eventType);
            if (! $isExplicitCheckOut && $openSession !== null && $openSession->check_in_punch_id === null) {
                $openSession->check_in_punch_id = $punch->getKey();
                $openSession->save();
                $this->scheduleRefreshForSessionDay($employee, $openSession);
            }

            return;
        }

        if ($decision === BiometricPunchPairingService::CLOSE_PAIR && $openSession !== null) {
            $openDay = AttendanceDay::query()->whereKey($openSession->attendance_day_id)->lockForUpdate()->first();
            if ($openDay !== null && $this->dayBlocksPairing($openDay)) {
                return;
            }

            // Second punch of the pair = clock-out, whatever label the
            // device gave it. Exact punch instant is the boundary, so
            // worked seconds are check_out - check_in with no rounding.
            // Open break / work-mode / task timer close at the SAME
            // boundary, exactly like portal clock-out, in this
            // transaction — nothing keeps running past the punch.
            $this->closeBreakModeAndTaskTimer($employee, $openSession, $occurredAtUtc);
            $openSession->check_out_at_utc = $occurredAtUtc;
            $openSession->check_out_source = 'biometric';
            $openSession->check_out_punch_id = $punch->getKey();
            $openSession->save();

            if ($openDay !== null) {
                $this->scheduleReconciliationRefresh($employee, (string) $openDay->work_date->toDateString());
            }

            return;
        }

        // OPEN_PAIR only (stale/portal/missing-in returned above): IN.
        $day = AttendanceDay::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('work_date', $workDate)
            ->lockForUpdate()
            ->first();

        if ($day === null) {
            $day = AttendanceDay::query()->create([
                'employee_id' => $employee->getKey(),
                'shift_id' => $shiftId,
                'office_id' => $this->officeAssignments->officeIdAt($employee, $occurredAtUtc) ?? $device->office_id,
                'work_date' => $workDate,
                'work_timezone' => $timezone,
            ]);
        }

        $this->scheduleReconciliationRefresh($employee, $workDate);

        if ($this->dayBlocksPairing($day)) {
            return;
        }

        // A punch landing inside an already-closed pair (late/out-of-order
        // import) must not open a second, overlapping pair. Open pairs are
        // handled by the pairing decision above, not here.
        $insideClosedPair = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->whereNotNull('check_out_at_utc')
            ->where('check_in_at_utc', '<=', $occurredAtUtc->format('Y-m-d H:i:s.u'))
            ->where('check_out_at_utc', '>=', $occurredAtUtc->format('Y-m-d H:i:s.u'))
            ->exists();

        if ($insideClosedPair) {
            return;
        }

        $pairedDevice = $this->desktopHandoffs->freshPairedDeviceForEmployee((int) $employee->getKey(), $occurredAtUtc);
        $exemption = $this->desktopHandoffs->activeDesktopClockInExemption((int) $employee->getKey(), $occurredAtUtc);
        // Manager Excel upload is the attendance record itself: a missing
        // desktop pairing must not swallow the actual clock-in/out data.
        // Desktop pairing still gates portal clock-in/tracking, and the
        // automatic device path keeps its existing gate.
        if (! $manualExcelImport && $pairedDevice === null && $exemption === null) {
            $this->audit->recordSystem('attendance.biometric.checkin_blocked_unpaired', 'biometric_attendance_punch',
                (int) $punch->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'DESKTOP_NOT_PAIRED',
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                ]);

            return;
        }

        // Hard invariant: never a second open session for one employee.
        if ($openSession !== null) {
            $this->audit->recordSystem('attendance.biometric.second_open_session_blocked', 'attendance_session',
                (int) $openSession->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'OPEN_SESSION_EXISTS',
                    'punch_id' => (int) $punch->getKey(),
                    'occurred_at_utc' => $occurredAtUtc->toIso8601String(),
                ]);

            return;
        }

        $sessionNumber = (int) AttendanceSession::query()
            ->where('attendance_day_id', $day->getKey())
            ->max('session_number') + 1;

        $sessionAttributes = [
            'attendance_day_id' => $day->getKey(),
            'employee_id' => $employee->getKey(),
            'session_number' => $sessionNumber,
            'check_in_at_utc' => $occurredAtUtc,
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $punch->getKey(),
            'work_mode' => 'office',
            'office_id' => $device->office_id ?? $day->office_id,
            'desktop_device_id' => $pairedDevice['device_id'] ?? null,
        ];
        if ($pairedDevice !== null) {
            $sessionAttributes['desktop_pairing_enforced'] = true;
        }
        AttendanceSession::query()->create($sessionAttributes);
    }

    /**
     * Biometric pair close = clock-out boundary: any open break,
     * work-mode interval and task timer for this session end at the
     * exact punch instant (same as portal clock-out), inside the
     * caller's transaction. Tables are guarded so minimal-schema
     * callers/tests without them keep working. The employee's own
     * user is the closing actor (DB end-state checks require one for
     * break / session_ended mode rows); without a user row those two
     * are flagged instead of violating the constraint.
     */
    private function closeBreakModeAndTaskTimer(Employee $employee, AttendanceSession $session, CarbonImmutable $boundary): void
    {
        $actor = $employee->user_id === null ? null : User::query()->find($employee->user_id);

        if (Schema::hasTable('attendance_break_sessions')) {
            $openBreaks = AttendanceBreakSession::query()
                ->where('attendance_session_id', $session->getKey())
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();
            foreach ($openBreaks as $break) {
                if ($actor === null || $boundary->lessThanOrEqualTo(CarbonImmutable::instance($break->started_at_utc))) {
                    $this->audit->recordSystem('attendance.biometric.break_close_flagged', 'attendance_break_session',
                        (int) $break->getKey(), [
                            'employee_id' => (int) $employee->getKey(),
                            'attendance_session_id' => (int) $session->getKey(),
                            'reason' => $actor === null ? 'NO_EMPLOYEE_USER' : 'BOUNDARY_NOT_AFTER_BREAK_START',
                            'boundary_at_utc' => $boundary->toIso8601String(),
                        ]);
                    continue;
                }
                $break->ended_at_utc = $boundary;
                $break->ended_by_user_id = $actor->getKey();
                $break->status = 'ended';
                $break->save();
            }
        }

        if (Schema::hasTable('attendance_work_mode_intervals')) {
            if ($actor !== null) {
                app(WorkModeService::class)->closeActiveForSession($session, $actor, 'session_ended', $boundary);
            } elseif (DB::table('attendance_work_mode_intervals')
                ->where('attendance_session_id', $session->getKey())->whereNull('ended_at_utc')->exists()) {
                $this->audit->recordSystem('attendance.biometric.work_mode_close_flagged', 'attendance_session',
                    (int) $session->getKey(), [
                        'employee_id' => (int) $employee->getKey(),
                        'reason' => 'NO_EMPLOYEE_USER',
                        'boundary_at_utc' => $boundary->toIso8601String(),
                    ]);
            }
        }

        if (Schema::hasTable('employee_task_time_intervals')) {
            app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                (int) $employee->getKey(),
                $boundary,
                'attendance_session_ended',
                $actor?->getKey() === null ? null : (int) $actor->getKey(),
                attendanceSessionId: (int) $session->getKey(),
            );
        }
    }

    public function refreshAfterSourceChange(Employee $employee, CarbonImmutable $occurredAtUtc): void
    {
        try {
            $workDate = (string) $this->scheduleContext->forInstant($employee, $occurredAtUtc)['work_date'];
        } catch (Throwable) {
            $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
            $workDate = $occurredAtUtc->setTimezone($timezone)->toDateString();
        }

        $this->scheduleReconciliationRefresh($employee, $workDate);
    }

    /**
     * Latest instant at/before this punch that a biometric punch actually
     * opened or closed a pair. Ignored duplicates are not linked to any
     * session, so they never extend the duplicate-grace window.
     */
    private function lastEffectivePunchAtUtc(Employee $employee, CarbonImmutable $occurredAtUtc): ?CarbonImmutable
    {
        $atOrBefore = $occurredAtUtc->format('Y-m-d H:i:s.u');
        $lastCheckIn = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('check_in_punch_id')
            ->where('check_in_at_utc', '<=', $atOrBefore)
            ->max('check_in_at_utc');
        $lastCheckOut = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('check_out_punch_id')
            ->where('check_out_at_utc', '<=', $atOrBefore)
            ->max('check_out_at_utc');

        $candidates = array_filter([$lastCheckIn, $lastCheckOut], static fn ($value): bool => $value !== null);
        $last = $candidates === [] ? null : max($candidates);

        return $last === null ? null : CarbonImmutable::parse((string) $last, 'UTC');
    }

    private function dayBlocksPairing(AttendanceDay $day): bool
    {
        if (in_array($day->status, ['finalized', 'void'], true)) {
            return true;
        }

        return DB::table('attendance_work_summaries')
            ->where('attendance_day_id', $day->getKey())
            ->where('status', 'submitted')
            ->exists();
    }

    private function scheduleRefreshForSessionDay(Employee $employee, AttendanceSession $session): void
    {
        $workDate = AttendanceDay::query()->whereKey($session->attendance_day_id)->value('work_date');
        if ($workDate !== null) {
            $this->scheduleReconciliationRefresh($employee, CarbonImmutable::parse((string) $workDate)->toDateString());
        }
    }

    private function scheduleReconciliationRefresh(Employee $employee, string $workDate): void
    {
        $key = $employee->getKey().'|'.$workDate;
        $this->pendingReconciliationRefreshes[$key] = ['employee' => $employee, 'work_date' => $workDate];
        if ($this->reconciliationRefreshScheduled) {
            return;
        }

        $this->reconciliationRefreshScheduled = true;
        DB::afterCommit(function (): void {
            $refreshes = $this->pendingReconciliationRefreshes;
            $this->pendingReconciliationRefreshes = [];
            $this->reconciliationRefreshScheduled = false;
            foreach ($refreshes as $refresh) {
                $employee = $refresh['employee'];
                $user = User::query()->find($employee->user_id);
                if ($user?->canCompleteAuthentication()) {
                    app(AttendanceReconciliationService::class)->refreshFromSource(
                        $user, (int) $employee->getKey(), $refresh['work_date']);
                }
            }
        });
    }
}
