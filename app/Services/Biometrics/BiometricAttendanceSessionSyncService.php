<?php

namespace App\Services\Biometrics;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class BiometricAttendanceSessionSyncService
{
    /** @var array<string, array{employee: Employee, work_date: string}> */
    private array $pendingReconciliationRefreshes = [];

    private bool $reconciliationRefreshScheduled = false;

    public function __construct(
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly DesktopSessionHandoffService $desktopHandoffs,
        private readonly OrganizationAudit $audit,
    ) {}

    public function syncAcceptedPunch(
        BiometricAttendancePunch $punch,
        BiometricDevice $device,
        Employee $employee,
        CarbonImmutable $occurredAtUtc,
        ?string $eventType,
    ): void {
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

        if (in_array($day->status, ['finalized', 'void'], true)) {
            return;
        }

        if ($day !== null && DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->where('status', 'submitted')->exists()) {
            return;
        }

        $openSession = $day === null ? null : AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('attendance_day_id', $day->getKey())
            ->where('status', 'active')
            ->whereNull('check_out_at_utc')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $normalizedType = strtolower((string) ($eventType ?? ''));
        $isExplicitCheckOut = in_array($normalizedType, ['check_out', 'checkout', 'out', '1', '5'], true);
        $isExplicitCheckIn = in_array($normalizedType, ['check_in', 'checkin', 'in', '0', '4'], true);

        if ($openSession !== null && ($isExplicitCheckOut || ! $isExplicitCheckIn)) {
            if ($openSession->check_in_at_utc !== null && $occurredAtUtc->greaterThan($openSession->check_in_at_utc)) {
                $openSession->check_out_at_utc = $occurredAtUtc;
                $openSession->check_out_source = 'biometric';
                $openSession->check_out_punch_id = $punch->getKey();
                $openSession->save();
            } elseif (! $isExplicitCheckOut && $openSession->check_in_punch_id === null) {
                // An explicit check-out punch must never be recorded as the session's
                // check-in punch (e.g. an out-of-order import whose punch predates the
                // session's check-in). Only an ambiguous punch may fill a missing
                // check-in link; a check-out punch that cannot close this session is
                // left unlinked instead.
                $openSession->check_in_punch_id = $punch->getKey();
                $openSession->save();
            }

            return;
        }

        if ($openSession !== null) {
            return;
        }

        $hasOverlap = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->where('check_in_at_utc', '<=', $occurredAtUtc->format('Y-m-d H:i:s.u'))
            ->where(function ($query) use ($occurredAtUtc): void {
                $query->whereNull('check_out_at_utc')
                    ->orWhere('check_out_at_utc', '>', $occurredAtUtc->format('Y-m-d H:i:s.u'));
            })
            ->exists();

        if ($hasOverlap) {
            return;
        }

        $pairedDevice = $this->desktopHandoffs->freshPairedDeviceForEmployee((int) $employee->getKey(), $occurredAtUtc);
        $exemption = $this->desktopHandoffs->activeDesktopClockInExemption((int) $employee->getKey(), $occurredAtUtc);
        if ($pairedDevice === null && $exemption === null) {
            $this->audit->recordSystem('attendance.biometric.checkin_blocked_unpaired', 'biometric_attendance_punch',
                (int) $punch->getKey(), [
                    'employee_id' => (int) $employee->getKey(),
                    'reason' => 'DESKTOP_NOT_PAIRED',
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
                    app(\App\Services\Attendance\AttendanceReconciliationService::class)->refreshFromSource(
                        $user, (int) $employee->getKey(), $refresh['work_date']);
                }
            }
        });
    }
}
