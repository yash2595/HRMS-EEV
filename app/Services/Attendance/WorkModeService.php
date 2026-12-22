<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopActivityInterval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class WorkModeService
{
    // Disconnect-gap classification (Yash, 2026-12-13 23:08 IST): when the
    // desktop disconnects mid-session, the session stays open and the
    // disconnected time is NON_SYSTEM_WORK with this category — never
    // idle, never unproductive — so Admin sees the employee worked while
    // the desktop was disconnected. Buffered activity that later syncs
    // covering the gap reconciles it back to SYSTEM_WORK (the synced
    // intervals are the truth for that window).
    public const DESKTOP_DISCONNECTED_CATEGORY = 'desktop_disconnected';

    public const DESKTOP_DISCONNECTED_DESCRIPTION = 'Desktop disconnected — work session stayed open; reconnect the companion to resume System Work tracking.';

    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly OrganizationAudit $audit,
        private readonly WorkModeSummaryCalculator $summaryCalculator,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly DesktopSessionHandoffService $desktopHandoffs,
    ) {}

    public function assertSystemWorkCanStart(User $actor, Request $request): void
    {
        $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');
        $this->desktopHandoffs->assertDesktopReadyForSystemWork($actor, $request, 'system_work_start');
    }

    /** @param array{mode: string, non_system_category?: string|null, description?: string|null} $data */
    public function switch(User $actor, int $sessionId, array $data, Request $request): AttendanceWorkModeInterval
    {
        $mode = (string) ($data['mode'] ?? '');
        $category = isset($data['non_system_category']) ? trim((string) $data['non_system_category']) : null;
        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        if ($mode === 'SYSTEM_WORK') {
            if ($category !== null || $description !== null) {
                throw ValidationException::withMessages(['mode' => 'System work cannot carry a non-system category or description.']);
            }
        } elseif ($mode === 'NON_SYSTEM_WORK') {
            if (! in_array($category, config('work_modes.non_system_categories', []), true)
                || $description === null || mb_strlen($description) < 3 || mb_strlen($description) > 500) {
                throw ValidationException::withMessages(['description' => 'A supported category and a brief non-system work description are required.']);
            }
        } else {
            throw ValidationException::withMessages(['mode' => 'A supported work mode is required.']);
        }
        $employee = $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');
        // Only SYSTEM_WORK needs a fresh desktop: NON_SYSTEM_WORK is
        // exactly the mode for work away from the computer, so a stale
        // or disconnected companion must never trap the employee out
        // of choosing it (break-end disconnect trap).
        if ($mode === 'SYSTEM_WORK') {
            $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_work_mode:'.$mode);
        }
        return DB::transaction(function () use ($actor, $employee, $sessionId, $mode, $category, $description, $request): AttendanceWorkModeInterval {
            $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            if ($mode === 'SYSTEM_WORK') {
                $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_work_mode:'.$mode);
            }
            abort_unless($lockedEmployee->status === 'active' && $lockedEmployee->archived_at === null
                && $lockedEmployee->employment_ended_at === null
                && $this->authorization->hasPermission($actor, 'attendance.sessions.manage-own'), 403);
            $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->firstOrFail();
            $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())
                ->lockForUpdate()->firstOrFail();
            if ($session->status !== 'active' || $session->check_in_at_utc === null || $session->check_out_at_utc !== null
                || in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('Work mode can change only during an open attendance session.');
            }
            if (AttendanceBreakSession::query()->where('attendance_session_id', $sessionId)->where('status', 'active')->exists()) {
                throw new ConflictHttpException('End the active break before choosing a work mode.');
            }
            $now = CarbonImmutable::now('UTC');
            $current = AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
                ->whereNull('ended_at_utc')->lockForUpdate()->first();
            // NSW -> NSW with a different category/description is a real
            // switch (e.g. desktop_disconnected gap -> meeting), not a
            // no-op; only an identical mode+category conflicts.
            if ($current !== null && $current->mode === $mode
                && ! ($mode === 'NON_SYSTEM_WORK'
                    && ($current->non_system_category !== $category
                        || $current->description !== $description))) {
                throw new ConflictHttpException('The requested work mode is already active.');
            }
            if ($current !== null) {
                $this->closeActiveForSession($session, $actor, 'switched', $now);
            }
            $latestEnd = AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
                ->orderByDesc('started_at_utc')->value('ended_at_utc');
            // C12: same-instant switch normalizes past prior boundaries
            // instead of conflicting.
            if ($now->lessThanOrEqualTo($session->check_in_at_utc)) {
                $now = CarbonImmutable::parse($session->check_in_at_utc, 'UTC')->addMicrosecond();
            }
            if ($latestEnd !== null && $now->lessThanOrEqualTo(CarbonImmutable::parse($latestEnd)->utc())) {
                $now = CarbonImmutable::parse($latestEnd)->utc()->addMicrosecond();
            }
            $interval = new AttendanceWorkModeInterval;
            $interval->forceFill([
                'attendance_day_id' => $day->getKey(),
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $employee->getKey(),
                'started_by_user_id' => $actor->getKey(),
                'mode' => $mode,
                'non_system_category' => $category,
                'description' => $description,
                'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $this->audit->record($actor, 'attendance.work_mode.started', 'attendance_work_mode_interval', (int) $interval->getKey(), null,
                ['attendance_session_id' => (int) $session->getKey(), 'mode' => $mode, 'category' => $category]);

            return $interval;
        }, 3);
    }

    public function current(User $actor, int $sessionId): ?AttendanceWorkModeInterval
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.sessions.manage-own');
        AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())->firstOrFail();
        $this->closeStaleSystemWorkOnHeartbeatLoss($sessionId, (int) $employee->getKey(), $actor);

        return AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
            ->whereNull('ended_at_utc')->first();
    }

    // Flags every open session whose desktop heartbeat is stale (see
    // closeStaleSystemWorkOnHeartbeatLoss). Returns how many sessions were
    // newly flagged or transitioned into the desktop-disconnected gap.
    // Attendance sessions are never closed here: they stay open until the
    // employee clocks out.
    public function closeAllStaleSystemWorkOnHeartbeatLoss(): int
    {
        if (! RequestMemo::hasColumn('attendance_sessions', 'desktop_device_id')) {
            return 0;
        }

        $cutoff = $this->pairingEnforcementCutoff();
        if ($cutoff === null && ! RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            return 0;
        }

        $closed = 0;
        $sessionsQuery = AttendanceSession::query()
            ->where('status', 'active')
            ->whereNull('check_out_at_utc')
            ->whereNotNull('desktop_device_id');
        if (RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            $sessionsQuery->where('desktop_pairing_enforced', true);
        } else {
            $sessionsQuery->where('check_in_at_utc', '>=', $cutoff->format('Y-m-d H:i:s.u'));
        }
        $allowlist = config('desktop.pairing_employee_allowlist', []);
        if (is_array($allowlist) && $allowlist !== []) {
            $sessionsQuery->whereIn('employee_id', array_map('intval', $allowlist));
        }
        $sessions = $sessionsQuery->get();

        foreach ($sessions as $session) {
            if ($this->closeStaleSystemWorkOnHeartbeatLoss((int) $session->getKey(), (int) $session->employee_id)) {
                $closed++;
            }
        }

        return $closed;
    }

    // Heartbeat loss NEVER closes a work session (Yash's rule, 2026-12-13:
    // only the employee clocks out). The open SYSTEM_WORK interval ends at
    // the last heartbeat (+ the configured grace when policy counts grace
    // as tracked) and a NON_SYSTEM_WORK desktop-disconnected gap opens in
    // its place; reconnecting resumes SYSTEM_WORK, and buffered activity
    // that later syncs over the gap reconciles it. The loss is also
    // flagged once per session (audit + notification). Returns true when
    // it newly flagged or transitioned a session. The name is kept so
    // existing callers (the scheduler, the work-mode read) keep working.
    public function closeStaleSystemWorkOnHeartbeatLoss(int $sessionId, int $employeeId, ?User $actor = null): bool
    {
        if (! RequestMemo::hasColumn('attendance_sessions', 'desktop_device_id')) {
            return false;
        }
        $cutoff = $this->pairingEnforcementCutoff();
        if ($cutoff === null && ! RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            return false;
        }
        $now = CarbonImmutable::now('UTC');
        $maxAge = $this->desktopHandoffs->heartbeatMaxAgeSeconds();
        $grace = max(0, app(PolicySettings::class)->desktopMidSessionHeartbeatGraceSeconds());
        $countGrace = app(PolicySettings::class)->desktopCountGraceAsTracked();
        $identityColumns = ['id', 'employee_id', 'desktop_device_id', 'check_in_at_utc', 'check_in_source'];
        if (RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            $identityColumns[] = 'desktop_pairing_enforced';
        }
        $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employeeId)
            ->where('status', 'active')->whereNull('check_out_at_utc')
            ->whereNotNull('desktop_device_id')
            ->first($identityColumns);
        if ($identity !== null && RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
            && ! (bool) $identity->desktop_pairing_enforced) {
            return false;
        }
        if ($identity !== null && ! RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
            && ($cutoff === null || CarbonImmutable::parse($identity->check_in_at_utc, 'UTC')->lessThan($cutoff))) {
            return false;
        }
        $allowlist = config('desktop.pairing_employee_allowlist', []);
        if (is_array($allowlist) && $allowlist !== [] && ! in_array($employeeId, array_map('intval', $allowlist), true)) {
            return false;
        }
        if ($identity === null || ! RequestMemo::hasTable('desktop_devices')) {
            return false;
        }

        // Re-pair mid-session: if the employee now has a DIFFERENT
        // credential-valid device with a fresh heartbeat, the session
        // has effectively moved to it (revoke + re-pair while clocked
        // in). Adopt it and do not flap the session into a
        // desktop-disconnected gap for the revoked ghost. The bound
        // heartbeat path also updates desktop_device_id; this covers
        // the scheduler/read path racing ahead of that heartbeat.
        $replacementDeviceId = DB::table('desktop_devices')
            ->where('employee_id', $employeeId)
            ->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->where('id', '!=', (int) $identity->desktop_device_id)
            ->whereNotNull('last_heartbeat_at_utc')
            ->where('last_heartbeat_at_utc', '>=', $now->subSeconds($maxAge)->format('Y-m-d H:i:s.u'))
            ->where('last_heartbeat_at_utc', '<=', $now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30)))->format('Y-m-d H:i:s.u'))
            ->orderByDesc('last_heartbeat_at_utc')
            ->value('id');
        if ($replacementDeviceId !== null) {
            AttendanceSession::query()->whereKey($identity->getKey())
                ->where('desktop_device_id', $identity->desktop_device_id)
                ->update(['desktop_device_id' => (int) $replacementDeviceId]);

            return false;
        }

        $device = $identity->desktop_device_id === null ? null : DB::table('desktop_devices')
            ->where('id', $identity->desktop_device_id)
            ->first(['status', 'last_heartbeat_at_utc', 'credential_expires_at_utc', 'revoked_at_utc']);
        $checkInAt = CarbonImmutable::parse($identity->check_in_at_utc, 'UTC');
        if ($device === null && $identity->desktop_device_id === null) {
            return false;
        }

        $latestHb = $device?->last_heartbeat_at_utc === null
            ? null
            : CarbonImmutable::parse((string) $device->last_heartbeat_at_utc, 'UTC');
        $revokedAt = $device?->revoked_at_utc === null
            ? null
            : CarbonImmutable::parse((string) $device->revoked_at_utc, 'UTC');
        $deviceRevoked = ($device === null && $identity->desktop_device_id !== null) || ($device !== null && ($device->status !== 'active'
            || $device->credential_expires_at_utc === null
            || CarbonImmutable::parse((string) $device->credential_expires_at_utc, 'UTC')->lessThanOrEqualTo($now)));
        $heartbeatExpired = $latestHb === null
            || $latestHb->addSeconds($maxAge + $grace)->lessThanOrEqualTo($now)
            || $latestHb->greaterThan($now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30))));
        if (! $deviceRevoked && ! $heartbeatExpired) {
            return false;
        }

        return DB::transaction(function () use ($identity, $actor, $maxAge, $grace, $countGrace, $now, $cutoff): bool {
            Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($identity->getKey())->lockForUpdate()->first();
            if ($session === null || $session->check_out_at_utc !== null || $session->status !== 'active'
                || $session->desktop_device_id === null
                || (RequestMemo::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
                    ? ! (bool) $session->desktop_pairing_enforced
                    : ($cutoff === null || CarbonImmutable::parse($session->check_in_at_utc, 'UTC')->lessThan($cutoff)))) {
                return false;
            }

            $device = $session->desktop_device_id === null ? null : DB::table('desktop_devices')
                ->where('id', $session->desktop_device_id)->lockForUpdate()
                ->first(['status', 'last_heartbeat_at_utc', 'credential_expires_at_utc', 'revoked_at_utc']);
            if ($device === null && $session->desktop_device_id === null) {
                return false;
            }

            $latestHb = $device?->last_heartbeat_at_utc === null
                ? null
                : CarbonImmutable::parse((string) $device->last_heartbeat_at_utc, 'UTC');
            $revokedAt = $device?->revoked_at_utc === null
                ? null
                : CarbonImmutable::parse((string) $device->revoked_at_utc, 'UTC');
            $deviceRevoked = ($device === null && $session->desktop_device_id !== null) || ($device !== null && ($device->status !== 'active'
                || $device->credential_expires_at_utc === null
                || CarbonImmutable::parse((string) $device->credential_expires_at_utc, 'UTC')->lessThanOrEqualTo($now)));
            if (! $deviceRevoked
                && ($latestHb === null || $latestHb->addSeconds($maxAge + $grace)->greaterThan($now))) {
                return false;
            }

            // Yash's rules (2026-12-13): heartbeat loss NEVER closes the
            // attendance session — only the employee clocks out — and the
            // disconnected time is NON_SYSTEM_WORK (desktop_disconnected),
            // not idle and not unproductive. End SYSTEM_WORK at the last
            // heartbeat (plus freshness+grace when policy counts the grace
            // period as tracked) and open the gap interval there. A break
            // in progress is left alone: break time is already its own
            // bucket. The flag audit + notification fire once per session
            // as before; the gap transition itself runs every episode.
            $flaggedAt = $latestHb ?? CarbonImmutable::parse($session->check_in_at_utc, 'UTC');
            $transitioned = $this->openDesktopDisconnectedGap($session, $latestHb, $maxAge, $grace, $countGrace, $now);
            $alreadyFlagged = RequestMemo::hasTable('audit_logs') && DB::table('audit_logs')
                ->where('action', 'attendance.session.heartbeat_lost_flagged')
                ->where('entity_type', 'attendance_session')
                ->where('entity_id', (int) $session->getKey())
                ->exists();
            if (! $alreadyFlagged) {
                if ($actor !== null) {
                    $this->audit->record($actor, 'attendance.session.heartbeat_lost_flagged', 'attendance_session', (int) $session->getKey(),
                        ['check_out_at_utc' => null],
                        ['check_out_at_utc' => null, 'check_out_reason' => 'heartbeat_lost', 'last_heartbeat_at_utc' => $flaggedAt->toIso8601String()]);
                } elseif (RequestMemo::hasTable('audit_logs')) {
                    $this->audit->recordSystem('attendance.session.heartbeat_lost_flagged', 'attendance_session', (int) $session->getKey(), [
                        'employee_id' => (int) $session->employee_id,
                        'desktop_device_id' => (int) $session->desktop_device_id,
                        'last_heartbeat_at_utc' => $flaggedAt->toIso8601String(),
                        'check_out_reason' => 'heartbeat_lost',
                    ]);
                }

                $this->notifyHeartbeatLoss((int) $session->employee_id, (int) $session->getKey(), $flaggedAt);
            }

            return $transitioned || ! $alreadyFlagged;

        }, 3);
    }

    /**
     * Transition an open SYSTEM_WORK interval into the desktop-disconnected
     * NON_SYSTEM_WORK gap. Caller holds the employee/session locks inside a
     * transaction. Returns true when a gap was opened (or an immediate
     * disconnect converted the just-started interval in place).
     */
    private function openDesktopDisconnectedGap(
        AttendanceSession $session,
        ?CarbonImmutable $latestHeartbeatAt,
        int $maxAge,
        int $grace,
        bool $countGrace,
        CarbonImmutable $now,
    ): bool {
        if (! RequestMemo::hasTable('attendance_work_mode_intervals')) {
            return false;
        }
        $open = AttendanceWorkModeInterval::query()
            ->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')
            ->lockForUpdate()
            ->first();
        if ($open === null || $open->mode !== 'SYSTEM_WORK') {
            return false;
        }
        if (RequestMemo::hasTable('attendance_break_sessions')
            && AttendanceBreakSession::query()
                ->where('attendance_session_id', $session->getKey())
                ->where('status', 'active')
                ->exists()) {
            return false;
        }

        $employee = Employee::query()->whereKey($session->employee_id)->first(['id', 'user_id']);
        $gapStart = $latestHeartbeatAt === null
            ? CarbonImmutable::parse($session->check_in_at_utc, 'UTC')
            : ($countGrace ? $latestHeartbeatAt->addSeconds($maxAge + $grace) : $latestHeartbeatAt);
        if ($gapStart->greaterThan($now)) {
            $gapStart = $now;
        }
        $modeStartedAt = CarbonImmutable::parse($open->started_at_utc, 'UTC');

        if ($gapStart->lessThanOrEqualTo($modeStartedAt)) {
            // Disconnected immediately: the whole interval is gap time.
            // Convert in place so the timeline has no zero-length segment.
            $open->forceFill([
                'mode' => 'NON_SYSTEM_WORK',
                'non_system_category' => self::DESKTOP_DISCONNECTED_CATEGORY,
                'description' => self::DESKTOP_DISCONNECTED_DESCRIPTION,
            ])->save();
            $gap = $open;
        } else {
            $open->forceFill([
                'ended_at_utc' => $gapStart->format('Y-m-d H:i:s.u'),
                'ended_by_user_id' => null,
                'ended_reason' => 'heartbeat_lost',
            ])->save();
            $gap = new AttendanceWorkModeInterval;
            $gap->forceFill([
                'attendance_day_id' => $session->attendance_day_id,
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $session->employee_id,
                'started_by_user_id' => $employee?->user_id,
                'mode' => 'NON_SYSTEM_WORK',
                'non_system_category' => self::DESKTOP_DISCONNECTED_CATEGORY,
                'description' => self::DESKTOP_DISCONNECTED_DESCRIPTION,
                'started_at_utc' => $gapStart->format('Y-m-d H:i:s.u'),
            ])->save();
        }

        if (RequestMemo::hasTable('audit_logs')) {
            $this->audit->recordSystem('attendance.work_mode.desktop_disconnected_gap_started', 'attendance_work_mode_interval', (int) $gap->getKey(), [
                'employee_id' => (int) $session->employee_id,
                'attendance_session_id' => (int) $session->getKey(),
                'desktop_device_id' => $session->desktop_device_id === null ? null : (int) $session->desktop_device_id,
                'gap_started_at_utc' => $gap->started_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'last_heartbeat_at_utc' => $latestHeartbeatAt?->format('Y-m-d\TH:i:s.u\Z'),
            ]);
        }

        return true;
    }

    public static function isDesktopDisconnectedGap(AttendanceWorkModeInterval $interval): bool
    {
        return $interval->mode === 'NON_SYSTEM_WORK'
            && $interval->non_system_category === self::DESKTOP_DISCONNECTED_CATEGORY;
    }

    /**
     * Reconnect: a heartbeat with a valid binding closes the open
     * desktop-disconnected gap and resumes SYSTEM_WORK. The attendance
     * session itself was never closed. Returns the resumed interval, or
     * null when there is no open gap (normal heartbeat, user-chosen
     * Non System Work, or a break in progress).
     */
    public function resumeSystemWorkAfterDesktopReconnect(Employee $employee, User $actor, CarbonImmutable $now): ?AttendanceWorkModeInterval
    {
        if (! RequestMemo::hasTable('attendance_work_mode_intervals')) {
            return null;
        }

        return DB::transaction(function () use ($employee, $actor, $now): ?AttendanceWorkModeInterval {
            $gap = AttendanceWorkModeInterval::query()
                ->where('employee_id', $employee->getKey())
                ->where('mode', 'NON_SYSTEM_WORK')
                ->where('non_system_category', self::DESKTOP_DISCONNECTED_CATEGORY)
                ->whereNull('ended_at_utc')
                ->orderByDesc('started_at_utc')
                ->lockForUpdate()
                ->first();
            if ($gap === null) {
                return null;
            }
            $session = AttendanceSession::query()
                ->whereKey($gap->attendance_session_id)
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNull('check_out_at_utc')
                ->lockForUpdate()
                ->first();
            if ($session === null) {
                return null;
            }
            if (RequestMemo::hasTable('attendance_break_sessions')
                && AttendanceBreakSession::query()
                    ->where('attendance_session_id', $session->getKey())
                    ->where('status', 'active')
                    ->exists()) {
                return null;
            }

            $gapStartedAt = CarbonImmutable::parse($gap->started_at_utc, 'UTC');
            if ($now->lessThanOrEqualTo($gapStartedAt)) {
                // Reconnected before the gap boundary (grace accounting):
                // remove the gap and reopen the SYSTEM_WORK interval it
                // had closed, restoring the original timeline.
                $previous = AttendanceWorkModeInterval::query()
                    ->where('attendance_session_id', $session->getKey())
                    ->where('mode', 'SYSTEM_WORK')
                    ->where('ended_reason', 'heartbeat_lost')
                    ->where('ended_at_utc', $gap->started_at_utc)
                    ->lockForUpdate()
                    ->first();
                $gap->delete();
                if ($previous !== null) {
                    $previous->forceFill([
                        'ended_at_utc' => null,
                        'ended_by_user_id' => null,
                        'ended_reason' => null,
                    ])->save();

                    return $previous;
                }

                return null;
            }

            $gap->forceFill([
                'ended_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'ended_by_user_id' => $actor->getKey(),
                'ended_reason' => 'switched',
            ])->save();
            $resumed = new AttendanceWorkModeInterval;
            $resumed->forceFill([
                'attendance_day_id' => $session->attendance_day_id,
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $session->employee_id,
                'started_by_user_id' => $actor->getKey(),
                'mode' => 'SYSTEM_WORK',
                'non_system_category' => null,
                'description' => null,
                'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $this->audit->record($actor, 'attendance.work_mode.desktop_reconnected', 'attendance_work_mode_interval', (int) $resumed->getKey(), null, [
                'attendance_session_id' => (int) $session->getKey(),
                'gap_interval_id' => (int) $gap->getKey(),
                'gap_started_at_utc' => $gapStartedAt->format('Y-m-d\TH:i:s.u\Z'),
                'resumed_at_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
            ]);

            return $resumed;
        }, 3);
    }

    /**
     * Reconcile desktop-disconnected gaps against activity intervals that
     * synced late: covered time becomes SYSTEM_WORK again (the synced
     * intervals are the truth), uncovered time stays NON_SYSTEM_WORK.
     * The timeline is rewritten segment-by-segment with no overlaps and
     * no holes, so day classification never double-counts. Caller holds
     * the sync transaction.
     *
     * @param  list<array{started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable}>  $acceptedRanges
     */
    public function reconcileDesktopDisconnectedGaps(AttendanceSession $session, array $acceptedRanges, User $actor): int
    {
        if ($acceptedRanges === [] || ! RequestMemo::hasTable('attendance_work_mode_intervals')) {
            return 0;
        }
        $coverage = $this->mergeRanges($acceptedRanges);
        $gaps = AttendanceWorkModeInterval::query()
            ->where('attendance_session_id', $session->getKey())
            ->where('mode', 'NON_SYSTEM_WORK')
            ->where('non_system_category', self::DESKTOP_DISCONNECTED_CATEGORY)
            ->orderBy('started_at_utc')
            ->lockForUpdate()
            ->get();

        $reconciled = 0;
        foreach ($gaps as $gap) {
            $gapStart = CarbonImmutable::parse($gap->started_at_utc, 'UTC');
            $gapEnd = $gap->ended_at_utc === null ? null : CarbonImmutable::parse($gap->ended_at_utc, 'UTC');
            $overlaps = array_values(array_filter($coverage, static fn (array $range): bool => $range[1]->greaterThan($gapStart)
                && ($gapEnd === null || $range[0]->lessThan($gapEnd))));
            if ($overlaps === []) {
                continue;
            }
            // For an open gap, reconcile only up to the last covered
            // second; the uncovered tail stays an open gap.
            $effectiveEnd = $gapEnd;
            if ($effectiveEnd === null) {
                foreach ($overlaps as $range) {
                    if ($effectiveEnd === null || $range[1]->greaterThan($effectiveEnd)) {
                        $effectiveEnd = $range[1];
                    }
                }
            }
            if ($effectiveEnd->lessThanOrEqualTo($gapStart)) {
                continue;
            }
            $segments = $this->gapSegments($gapStart, $effectiveEnd, $overlaps);
            if ($gapEnd === null) {
                $segments[] = ['mode' => 'NON_SYSTEM_WORK', 'start' => $effectiveEnd, 'end' => null];
            }
            $segments = $this->mergeAdjacentSegments($segments);
            if (count($segments) === 1 && $segments[0]['mode'] === 'NON_SYSTEM_WORK') {
                continue;
            }
            $this->applyGapSegments($session, $gap, $segments, $actor);
            $reconciled++;
        }

        return $reconciled;
    }

    /**
     * @param  list<array{started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable}>  $ranges
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function mergeRanges(array $ranges): array
    {
        $sorted = array_map(
            static fn (array $range): array => [$range['started_at_utc'], $range['ended_at_utc']],
            $ranges,
        );
        usort($sorted, static fn (array $a, array $b): int => $a[0]->getPreciseTimestamp(6) <=> $b[0]->getPreciseTimestamp(6));
        $merged = [];
        foreach ($sorted as [$start, $end]) {
            $last = array_key_last($merged);
            if ($last !== null && $start->lessThanOrEqualTo($merged[$last][1])) {
                if ($end->greaterThan($merged[$last][1])) {
                    $merged[$last][1] = $end;
                }
                continue;
            }
            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $coverage
     * @return list<array{mode: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    private function gapSegments(CarbonImmutable $gapStart, CarbonImmutable $gapEnd, array $coverage): array
    {
        $segments = [];
        $cursor = $gapStart;
        foreach ($coverage as [$coverStart, $coverEnd]) {
            $start = $coverStart->greaterThan($gapStart) ? $coverStart : $gapStart;
            $end = $coverEnd->lessThan($gapEnd) ? $coverEnd : $gapEnd;
            if ($end->lessThanOrEqualTo($start) || $end->lessThanOrEqualTo($cursor)) {
                continue;
            }
            if ($start->greaterThan($cursor)) {
                $segments[] = ['mode' => 'NON_SYSTEM_WORK', 'start' => $cursor, 'end' => $start];
            }
            $segments[] = ['mode' => 'SYSTEM_WORK', 'start' => $start->greaterThan($cursor) ? $start : $cursor, 'end' => $end];
            $cursor = $end;
            if ($cursor->greaterThanOrEqualTo($gapEnd)) {
                break;
            }
        }
        if ($cursor->lessThan($gapEnd)) {
            $segments[] = ['mode' => 'NON_SYSTEM_WORK', 'start' => $cursor, 'end' => $gapEnd];
        }

        return $segments;
    }

    /**
     * @param  list<array{mode: string, start: CarbonImmutable, end: CarbonImmutable|null}>  $segments
     * @return list<array{mode: string, start: CarbonImmutable, end: CarbonImmutable|null}>
     */
    private function mergeAdjacentSegments(array $segments): array
    {
        $merged = [];
        foreach ($segments as $segment) {
            if ($segment['end'] !== null && $segment['end']->lessThanOrEqualTo($segment['start'])) {
                continue;
            }
            $last = array_key_last($merged);
            if ($last !== null && $merged[$last]['mode'] === $segment['mode']
                && $merged[$last]['end'] !== null && $merged[$last]['end']->equalTo($segment['start'])) {
                $merged[$last]['end'] = $segment['end'];
                continue;
            }
            $merged[] = $segment;
        }

        return $merged;
    }

    /** @param list<array{mode: string, start: CarbonImmutable, end: CarbonImmutable|null}> $segments */
    private function applyGapSegments(AttendanceSession $session, AttendanceWorkModeInterval $gap, array $segments, User $actor): void
    {
        $originalEndedBy = $gap->ended_by_user_id;
        $originalEndedReason = $gap->ended_reason;
        $wasOpen = $gap->ended_at_utc === null;
        $lastIndex = array_key_last($segments);

        foreach ($segments as $index => $segment) {
            $isLast = $index === $lastIndex;
            if ($segment['end'] === null) {
                $endedBy = null;
                $endedReason = null;
            } elseif ($isLast && ! $wasOpen) {
                $endedBy = $originalEndedBy;
                $endedReason = $originalEndedReason;
            } elseif ($segment['mode'] === 'SYSTEM_WORK') {
                $endedBy = null;
                $endedReason = 'heartbeat_lost';
            } else {
                $endedBy = $actor->getKey();
                $endedReason = 'switched';
            }
            $fields = [
                'attendance_day_id' => $session->attendance_day_id,
                'attendance_session_id' => $session->getKey(),
                'employee_id' => $session->employee_id,
                'started_by_user_id' => $gap->started_by_user_id,
                'mode' => $segment['mode'],
                'non_system_category' => $segment['mode'] === 'NON_SYSTEM_WORK' ? self::DESKTOP_DISCONNECTED_CATEGORY : null,
                'description' => $segment['mode'] === 'NON_SYSTEM_WORK' ? self::DESKTOP_DISCONNECTED_DESCRIPTION : null,
                'started_at_utc' => $segment['start']->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $segment['end']?->format('Y-m-d H:i:s.u'),
                'ended_by_user_id' => $endedBy,
                'ended_reason' => $endedReason,
            ];
            if ($index === 0) {
                $gap->forceFill($fields)->save();
            } else {
                $interval = new AttendanceWorkModeInterval;
                $interval->forceFill($fields)->save();
            }
        }

        if (RequestMemo::hasTable('audit_logs')) {
            $this->audit->recordSystem('attendance.work_mode.desktop_disconnected_gap_reconciled', 'attendance_work_mode_interval', (int) $gap->getKey(), [
                'employee_id' => (int) $session->employee_id,
                'attendance_session_id' => (int) $session->getKey(),
                'segments' => array_map(static fn (array $segment): array => [
                    'mode' => $segment['mode'],
                    'started_at_utc' => $segment['start']->format('Y-m-d\TH:i:s.u\Z'),
                    'ended_at_utc' => $segment['end']?->format('Y-m-d\TH:i:s.u\Z'),
                ], $segments),
            ]);
        }
    }

    private function pairingEnforcementCutoff(): ?CarbonImmutable
    {
        $cutoff = config('desktop.pairing_enforced_after_utc');
        if (! is_string($cutoff) || trim($cutoff) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($cutoff, 'UTC')->utc();
        } catch (\Throwable $exception) {
            Log::warning('attendance.desktop.pairing_cutoff_invalid', ['message' => $exception->getMessage()]);

            return null;
        }
    }

    private function notifyHeartbeatLoss(int $employeeId, int $sessionId, CarbonImmutable $closedAt): void
    {
        if (! RequestMemo::hasTable('notifications') || ! RequestMemo::hasTable('notification_rules')) {
            Log::warning('attendance.session.heartbeat_lost.notification_tables_unavailable', ['session_id' => $sessionId]);

            return;
        }
        $employee = Employee::query()->with('user')->find($employeeId);
        $publisher = app(NotificationPublisher::class);
        $recipients = array_filter([
            $employee?->user_id === null ? null : (int) $employee->user_id,
            $publisher->assignedCorrectionReviewer($employeeId)['user_id'] ?? null,
        ]);
        if (count($recipients) < 2) {
            $hrIds = User::query()->whereHas('roles', fn ($query) => $query->whereIn('roles.name', ['HR', 'Admin']))
                ->orderBy('id')->limit(5)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $recipients = array_unique([...$recipients, ...$hrIds]);
        }
        foreach (array_unique($recipients) as $recipientId) {
            $publisher->publish((int) $recipientId, 'attendance.desktop.heartbeat_lost', 'attendance', 'attendance_session', $sessionId,
                'Work session paused', 'The desktop companion heartbeat was lost at '.
                $closedAt->utc()->toIso8601String().'. Your work session stays open — only you can clock out. Reconnect the companion to resume tracking.',
                'desktop-heartbeat-lost:'.$sessionId);
        }
    }

    public function resumeAfterBreak(User $actor, Request $request, AttendanceSession $session, CarbonImmutable $now): ?AttendanceWorkModeInterval
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-mode resumption must share the attendance transaction.');
        }

        $current = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')->lockForUpdate()->first();
        if ($current !== null) {
            return null;
        }

        $previous = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->orderByDesc('started_at_utc')->orderByDesc('id')->lockForUpdate()->first();
        if ($previous === null || $previous->ended_reason !== 'break_started') {
            return null;
        }

        // Resuming SYSTEM_WORK follows the same device-or-approved-
        // exemption policy as any other work start. But ending a break
        // must never leave the session with NO open interval (the
        // break-end disconnect trap): when the desktop is stale the
        // desktop_disconnected NON_SYSTEM_WORK gap auto-opens at the
        // break-end boundary instead, and reconnecting resumes
        // SYSTEM_WORK through the normal gap-reconnect path.
        // Resuming NON_SYSTEM_WORK never needs the desktop.
        $mode = $previous->mode;
        $category = $previous->non_system_category;
        $description = $previous->description;
        $desktopDisconnected = false;
        if ($mode === 'SYSTEM_WORK') {
            try {
                $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_break_resume:'.$previous->mode);
            } catch (\Illuminate\Http\Exceptions\HttpResponseException) {
                $mode = 'NON_SYSTEM_WORK';
                $category = self::DESKTOP_DISCONNECTED_CATEGORY;
                $description = self::DESKTOP_DISCONNECTED_DESCRIPTION;
                $desktopDisconnected = true;
            }
        }

        // C12: same-instant resume normalizes past the previous end.
        foreach ([$previous->ended_at_utc, $session->check_in_at_utc] as $boundary) {
            if ($boundary !== null && $now->lessThanOrEqualTo($boundary)) {
                $now = CarbonImmutable::parse((string) $boundary, 'UTC')->addMicrosecond();
            }
        }

        $interval = new AttendanceWorkModeInterval;
        $interval->forceFill([
            'attendance_day_id' => $session->attendance_day_id,
            'attendance_session_id' => $session->getKey(),
            'employee_id' => $session->employee_id,
            'started_by_user_id' => $actor->getKey(),
            'mode' => $mode,
            'non_system_category' => $category,
            'description' => $description,
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ])->save();

        $this->audit->record($actor, 'attendance.work_mode.started', 'attendance_work_mode_interval', (int) $interval->getKey(), null, [
            'attendance_session_id' => (int) $session->getKey(),
            'mode' => $interval->mode,
            'category' => $interval->non_system_category,
            'resumed_after_break' => true,
            'desktop_disconnected_gap' => $desktopDisconnected,
        ]);

        return $interval;
    }

    public function history(User $actor, int $employeeId, ?int $sessionId, int $perPage): LengthAwarePaginator
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewEmployee($actor, $employee);

        return AttendanceWorkModeInterval::query()->where('employee_id', $employeeId)
            ->when($sessionId !== null, fn ($query) => $query->where('attendance_session_id', $sessionId))
            ->orderByDesc('started_at_utc')->orderByDesc('id')->paginate(min(max($perPage, 1), 100));
    }

    /** @return array<string, mixed> */
    public function dailySummary(User $actor, int $employeeId, string $workDate): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $day = AttendanceDay::query()->where('employee_id', $employeeId)->whereDate('work_date', $workDate)->first();
        $sessions = $day === null ? collect() : AttendanceSession::query()
            ->where('attendance_day_id', $day->getKey())->where('status', 'active')
            ->whereNotNull('check_in_at_utc')->whereNotNull('check_out_at_utc')->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        $ids = $sessions->pluck('id')->all();
        $breaks = $ids === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $ids)->where('status', 'ended')->get(['started_at_utc', 'ended_at_utc']);
        $intervals = $ids === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $ids)->whereNotNull('ended_at_utc')
            ->get(['mode', 'started_at_utc', 'ended_at_utc']);
        $activity = $ids === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $ids)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->addSelect(['policy_count_reason' => DB::table('attendance_policy_decisions as decisions')
                ->select('count_reason')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['activity_state', 'connectivity_state', 'client_end_reason', 'reclassified_from_active', 'started_at_utc', 'ended_at_utc']);
        $sessionRanges = $sessions->map(fn ($row) => ['started_at_utc' => $row->check_in_at_utc, 'ended_at_utc' => $row->check_out_at_utc])->all();
        $breakRanges = $breaks->map(fn ($row) => ['started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all();
        $modeRanges = $intervals->map(fn ($row) => ['mode' => $row->mode, 'started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all();
        $totals = $this->summaryCalculator->calculate(
            $sessionRanges,
            $breakRanges,
            $modeRanges,
        );
        $schedule = $day === null ? null : $this->scheduleContext->forDay($day);
        $approvedMinutes = $day === null ? 0 : (int) DB::table('overtime_requests')
            ->where('attendance_day_id', $day->getKey())->where('status', 'approved')->sum('approved_minutes');
        $workSummaryStatus = $day === null ? null : DB::table('attendance_work_summaries')
            ->where('attendance_day_id', $day->getKey())->value('status');
        // Approved idle exclusions (PDF §8): the calculator removes these
        // windows from counted idle / productivity deduction, into their own
        // bucket. Fetched once per employee — the calculator only counts
        // overlap with the day's own idle segments.
        $idleExclusionRows = app(IdleExceptionService::class)->exclusionsForEmployee($employeeId);
        $idleExclusionRanges = array_map(fn ($row): array => [
            'id' => (int) $row->getKey(),
            // Microsecond-preserving format: toIso8601String() drops the
            // fraction, and the calculator floors microsecond overlaps to
            // whole seconds — a 300.000s window ending at ...19.997189
            // read back as ...19.000000 and excluded only 299s (Dec 2026).
            'started_at_utc' => $row->started_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'ended_at_utc' => $row->ended_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], $idleExclusionRows);
        $activityTotals = $this->summaryCalculator->calculateActivity(
            $sessionRanges,
            $breakRanges,
            $modeRanges,
            $activity->map(fn ($row) => [
                'activity_state' => $row->activity_state,
                'connection_state' => $row->connectivity_state,
                'client_end_reason' => $row->client_end_reason,
                'reclassified_from_active' => (bool) ($row->reclassified_from_active ?? false),
                'policy_countable' => $row->policy_countable !== null && (bool) $row->policy_countable,
                'policy_count_reason' => $row->policy_count_reason,
                'started_at_utc' => $row->started_at_utc,
                'ended_at_utc' => $row->ended_at_utc,
                'client_end_reason' => $row->client_end_reason,
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            $approvedMinutes,
            // Merged signature: admin-configured idle threshold (local
            // IdleControlSetting, falls back to config 300) drives the remote
            // retroactive backfill; admin manual idle correction (audit #26)
            // stays as the 9th argument; approved idle exclusions (PDF §8)
            // are the 10th.
            app(\App\Services\Employees\IdleControlSetting::class)->effectiveThresholdSeconds(),
            app(\App\Services\Employees\IdleControlSetting::class)->getAdjustment($employeeId, $workDate)['seconds'],
            $idleExclusionRanges,
        );

        $nowUtc = CarbonImmutable::now('UTC');
        $liveSessions = $day === null ? collect() : AttendanceSession::query()
            ->where('attendance_day_id', $day->getKey())->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->get(['id', 'check_in_at_utc', 'check_out_at_utc']);
        $liveIds = $liveSessions->pluck('id')->all();
        $liveSessionRanges = $liveSessions->map(fn ($row) => [
            'started_at_utc' => $row->check_in_at_utc,
            'ended_at_utc' => $row->check_out_at_utc ?? $nowUtc,
        ])->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all();
        $liveBreaks = $liveIds === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $liveIds)->whereIn('status', ['active', 'ended'])->get(['started_at_utc', 'ended_at_utc']);
        $liveModes = $liveIds === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $liveIds)->get(['mode', 'started_at_utc', 'ended_at_utc']);
        $liveIntervalRows = $liveIds === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $liveIds)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->addSelect(['policy_count_reason' => DB::table('attendance_policy_decisions as decisions')
                ->select('count_reason')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['activity_state', 'connectivity_state', 'client_end_reason', 'reclassified_from_active', 'started_at_utc', 'ended_at_utc']);
        $liveActivityTotals = $liveSessionRanges === [] ? [
            'gross_recorded_seconds' => 0, 'net_recorded_seconds' => 0, 'break_seconds' => 0,
            'system_work_seconds' => 0, 'system_active_seconds' => 0, 'system_idle_seconds' => 0,
            'system_idle_seconds_before_adjustment' => 0, 'idle_adjustment_seconds' => 0,
            'approved_excluded_idle_seconds' => 0, 'gross_idle_seconds' => 0,
            'idle_exclusion_breakdown' => [], 'productivity_percent' => null,
            'system_lock_seconds' => 0, 'offline_seconds' => 0,
            'observed_system_active_seconds' => 0, 'observed_system_idle_seconds' => 0,
            'observed_offline_seconds' => 0, 'observed_unclassified_seconds' => 0, 'policy_unverified_seconds' => 0,
            'policy_exclusion_reasons' => [], 'declared_non_system_seconds' => 0, 'unknown_or_unverified_seconds' => 0,
            'productive_hours_seconds' => 0, 'productive_hours' => '00:00',
            'verified_productive_seconds' => 0,
        ] : $this->summaryCalculator->calculateActivity(
            $liveSessionRanges,
            $liveBreaks->map(fn ($r) => ['started_at_utc' => $r->started_at_utc, 'ended_at_utc' => $r->ended_at_utc ?? $nowUtc])
                ->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all(),
            $liveModes->map(fn ($r) => ['mode' => $r->mode, 'started_at_utc' => $r->started_at_utc, 'ended_at_utc' => $r->ended_at_utc ?? $nowUtc])
                ->filter(fn ($r) => CarbonImmutable::parse($r['ended_at_utc'])->gt(CarbonImmutable::parse($r['started_at_utc'])))->values()->all(),
            $liveIntervalRows->map(fn ($r) => [
                'activity_state' => $r->activity_state,
                'connection_state' => $r->connectivity_state,
                'client_end_reason' => $r->client_end_reason,
                'reclassified_from_active' => (bool) ($r->reclassified_from_active ?? false),
                'policy_countable' => $r->policy_countable !== null && (bool) $r->policy_countable,
                'policy_count_reason' => $r->policy_count_reason,
                'started_at_utc' => $r->started_at_utc,
                'ended_at_utc' => $r->ended_at_utc,
                'client_end_reason' => $r->client_end_reason,
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            $approvedMinutes,
            app(\App\Services\Employees\IdleControlSetting::class)->effectiveThresholdSeconds(),
            app(\App\Services\Employees\IdleControlSetting::class)->getAdjustment($employeeId, $workDate)['seconds'],
            $idleExclusionRanges,
        );
        $liveActiveSec = (int) ($liveActivityTotals['observed_system_active_seconds'] ?? $liveActivityTotals['system_active_seconds'] ?? 0);
        $liveIdleSec = (int) ($liveActivityTotals['observed_system_idle_seconds'] ?? $liveActivityTotals['system_idle_seconds'] ?? 0);
        $liveProductivityPct = ($liveActiveSec + $liveIdleSec) > 0
            ? (int) round(($liveActiveSec / ($liveActiveSec + $liveIdleSec)) * 100)
            : null;

        return [
            'employee_id' => $employeeId,
            'attendance_day_id' => $day?->getKey(),
            'work_date' => $workDate,
            'work_timezone' => $day?->work_timezone,
            'completed_session_count' => $sessions->count(),
            'classification' => $totals,
            'activity' => $activityTotals,
            // Admin idle report (PDF §8): the day's approved exclusions with
            // the seconds each one removed from counted idle, so
            // gross idle = counted idle + excluded idle reconciles.
            'idle_exclusions' => $this->idleExclusionPayload($idleExclusionRows, $activityTotals['idle_exclusion_breakdown'] ?? []),
            'live_activity' => $liveActivityTotals + [
                'productivity_percent' => $liveProductivityPct,
                'synced_interval_count' => $liveIntervalRows->count(),
                'active_session_open' => $liveSessions->contains(fn ($s) => $s->check_out_at_utc === null),
            ],
            'work_summary_status' => $workSummaryStatus ?? 'not_ready',
            'pending_summary_exception' => $workSummaryStatus === 'pending',
        ];
    }

    /**
     * Admin idle report rows (PDF §8 item 3): every active exclusion for the
     * employee, with the seconds it removed from THIS day's counted idle
     * (from the calculator's per-window breakdown), so the day reconciles
     * as gross idle = counted idle + excluded idle. A window that does not
     * overlap this day's idle segments shows 0 applied seconds for the day.
     *
     * @param  list<\App\Models\IdleSessionExclusion>  $rows
     * @param  list<array{id: int|string|null, seconds: int}>  $breakdown
     * @return list<array<string, mixed>>
     */
    private function idleExclusionPayload(array $rows, array $breakdown): array
    {
        $secondsById = [];
        foreach ($breakdown as $entry) {
            $secondsById[$entry['id']] = (int) $entry['seconds'];
        }

        return array_map(fn ($row): array => [
            'id' => (int) $row->getKey(),
            'idle_exception_id' => $row->idle_exception_id === null ? null : (int) $row->idle_exception_id,
            'started_at_utc' => $row->started_at_utc->utc()->toIso8601String(),
            'ended_at_utc' => $row->ended_at_utc->utc()->toIso8601String(),
            'approved_by_user_id' => (int) $row->approved_by_user_id,
            'reason' => $row->reason,
            'applied_seconds' => $secondsById[(int) $row->getKey()] ?? 0,
        ], $rows);
    }

    public function activityReport(User $actor, int $employeeId, string $fromDate, string $toDate, int $perPage): LengthAwarePaginator
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $page = AttendanceDay::query()->where('employee_id', $employeeId)
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->with(['employee', 'shift'])
            ->orderByDesc('work_date')->paginate(min(max($perPage, 1), 31));
        $days = $page->getCollection();
        if ($days->isEmpty()) {
            return $page;
        }

        $context = $this->activityContext($days, [$employeeId => app(IdleExceptionService::class)->exclusionsForEmployee($employeeId)]);
        $idle = app(\App\Services\Employees\IdleControlSetting::class);
        $page->setCollection($days->map(fn (AttendanceDay $day): array => $this->activityDayRow(
            $day,
            $employeeId,
            $context,
            $idle->getAdjustment($employeeId, $day->work_date->toDateString())['seconds'],
        )));

        return $page;
    }

    /**
     * Batch form of activityReport() for analytics over many employees
     * (Dec 2026 performance pass): identical per-day rows, but the whole
     * employee set is loaded with a fixed handful of queries instead of
     * ~10 queries per employee. Per employee the same latest-31-days cap
     * as activityReport(..., 31) applies, so totals reconcile exactly
     * with the per-employee report.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, list<array<string, mixed>>> Rows keyed by employee id.
     */
    public function activityReportBatch(User $actor, array $employeeIds, string $fromDate, string $toDate): array
    {
        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        $rowsByEmployee = array_fill_keys($employeeIds, []);
        if ($employeeIds === []) {
            return $rowsByEmployee;
        }
        $this->attendance->assertCanViewActivityEmployees($actor, $employeeIds);

        $days = AttendanceDay::query()->whereIn('employee_id', $employeeIds)
            ->whereBetween('work_date', [$fromDate, $toDate])
            ->with(['employee', 'shift'])
            ->orderByDesc('work_date')->get()
            ->groupBy('employee_id')
            // Same cap as activityReport's paginate(31): latest 31 days.
            ->map(fn ($employeeDays) => $employeeDays->take(31));
        $allDays = $days->flatten();
        if ($allDays->isEmpty()) {
            return $rowsByEmployee;
        }

        $context = $this->activityContext(
            $allDays,
            app(IdleExceptionService::class)->exclusionsForEmployees($employeeIds),
        );
        $pairs = $allDays->map(static fn (AttendanceDay $day): array => [
            'employee_id' => (int) $day->employee_id,
            'work_date' => $day->work_date->toDateString(),
        ])->all();
        $adjustments = app(\App\Services\Employees\IdleControlSetting::class)
            ->adjustmentSecondsForPairs($pairs);

        foreach ($days as $employeeId => $employeeDays) {
            foreach ($employeeDays as $day) {
                $rowsByEmployee[(int) $employeeId][] = $this->activityDayRow(
                    $day,
                    (int) $employeeId,
                    $context,
                    $adjustments[$employeeId.'|'.$day->work_date->toDateString()] ?? 0,
                );
            }
        }

        return $rowsByEmployee;
    }

    /**
     * Shared preload for activity rows: sessions/breaks/modes/desktop
     * intervals/overtime/work-summaries for the given days, grouped for
     * O(1) lookup while building rows. One query per relation regardless
     * of how many employees/days are in the set.
     *
     * @param  \Illuminate\Support\Collection<int, AttendanceDay>  $days
     * @param  array<int, list<\App\Models\IdleSessionExclusion>>  $exclusionsByEmployee
     * @return array<string, mixed>
     */
    private function activityContext($days, array $exclusionsByEmployee): array
    {
        $dayIds = $days->pluck('id')->all();
        $sessions = AttendanceSession::query()->whereIn('attendance_day_id', $dayIds)
            ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNotNull('check_out_at_utc')
            ->get(['id', 'attendance_day_id', 'check_in_at_utc', 'check_out_at_utc'])->groupBy('attendance_day_id');
        $sessionIds = $sessions->flatten()->pluck('id')->all();
        $breaks = $sessionIds === [] ? collect() : AttendanceBreakSession::query()
            ->whereIn('attendance_session_id', $sessionIds)->where('status', 'ended')
            ->get(['attendance_session_id', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $modes = $sessionIds === [] ? collect() : AttendanceWorkModeInterval::query()
            ->whereIn('attendance_session_id', $sessionIds)->whereNotNull('ended_at_utc')
            ->get(['attendance_session_id', 'mode', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $computer = $sessionIds === [] ? collect() : DesktopActivityInterval::query()
            ->whereIn('attendance_session_id', $sessionIds)
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->addSelect(['policy_count_reason' => DB::table('attendance_policy_decisions as decisions')
                ->select('count_reason')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get(['attendance_session_id', 'activity_state', 'connectivity_state', 'client_end_reason', 'reclassified_from_active', 'started_at_utc', 'ended_at_utc'])->groupBy('attendance_session_id');
        $approved = DB::table('overtime_requests')->whereIn('attendance_day_id', $dayIds)->where('status', 'approved')
            ->groupBy('attendance_day_id')->select('attendance_day_id')->selectRaw('SUM(approved_minutes) AS minutes')
            ->pluck('minutes', 'attendance_day_id');
        $workSummaryStatuses = DB::table('attendance_work_summaries')->whereIn('attendance_day_id', $dayIds)
            ->pluck('status', 'attendance_day_id');
        // Approved idle exclusions (PDF §8), fetched once per employee set.
        $exclusionRangesByEmployee = [];
        foreach ($exclusionsByEmployee as $employeeId => $rows) {
            $exclusionRangesByEmployee[$employeeId] = array_map(fn ($row): array => [
                'id' => (int) $row->getKey(),
                // Microsecond-preserving format: toIso8601String() drops the
                // fraction, and the calculator floors microsecond overlaps to
                // whole seconds — a 300.000s window ending at ...19.997189
                // read back as ...19.000000 and excluded only 299s (Dec 2026).
                'started_at_utc' => $row->started_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'ended_at_utc' => $row->ended_at_utc->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ], $rows);
        }

        return [
            'sessions' => $sessions,
            'breaks' => $breaks,
            'modes' => $modes,
            'computer' => $computer,
            'approved' => $approved,
            'work_summary_statuses' => $workSummaryStatuses,
            'exclusions' => $exclusionsByEmployee,
            'exclusion_ranges' => $exclusionRangesByEmployee,
            'idle_threshold_seconds' => app(\App\Services\Employees\IdleControlSetting::class)
                ->effectiveThresholdSeconds(),
        ];
    }

    /**
     * One activity-report day row. Shared verbatim by activityReport()
     * and activityReportBatch() so the two can never drift.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function activityDayRow(AttendanceDay $day, int $employeeId, array $context, int $idleAdjustment): array
    {
        $sessions = $context['sessions'];
        $breaks = $context['breaks'];
        $modes = $context['modes'];
        $computer = $context['computer'];
        $approved = $context['approved'];
        $workSummaryStatuses = $context['work_summary_statuses'];
        $idleExclusionRows = $context['exclusions'][$employeeId] ?? [];
        $idleExclusionRanges = $context['exclusion_ranges'][$employeeId] ?? [];

        $daySessions = $sessions->get($day->getKey(), collect());
        $sessionRanges = $daySessions->map(fn (AttendanceSession $session): array => [
            'started_at_utc' => $session->check_in_at_utc, 'ended_at_utc' => $session->check_out_at_utc,
        ])->all();
        $sessionIds = $daySessions->pluck('id');
        $dayBreaks = $sessionIds->flatMap(fn ($id) => $breaks->get($id, collect()));
        $breakRanges = $dayBreaks->map(fn (AttendanceBreakSession $break): array => [
            'started_at_utc' => $break->started_at_utc, 'ended_at_utc' => $break->ended_at_utc,
        ])->all();
        $dayModes = $sessionIds->flatMap(fn ($id) => $modes->get($id, collect()));
        $modeRanges = $dayModes->map(fn (AttendanceWorkModeInterval $mode): array => [
            'mode' => $mode->mode, 'started_at_utc' => $mode->started_at_utc, 'ended_at_utc' => $mode->ended_at_utc,
        ])->all();
        $activityRanges = $sessionIds->flatMap(fn ($id) => $computer->get($id, collect()))
            ->map(fn (DesktopActivityInterval $interval): array => [
                'activity_state' => $interval->activity_state,
                'connection_state' => $interval->connectivity_state,
                'client_end_reason' => $interval->client_end_reason,
                'reclassified_from_active' => (bool) ($interval->reclassified_from_active ?? false),
                'policy_countable' => $interval->policy_countable !== null && (bool) $interval->policy_countable,
                'policy_count_reason' => $interval->policy_count_reason,
                'started_at_utc' => $interval->started_at_utc,
                'ended_at_utc' => $interval->ended_at_utc,
            ])->all();
        $schedule = $this->scheduleContext->forDay($day);
        $status = $workSummaryStatuses->get($day->getKey());
        $activity = $this->summaryCalculator->calculateActivity(
            $sessionRanges, $breakRanges, $modeRanges, $activityRanges,
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            (int) ($approved->get($day->getKey()) ?? 0),
            $context['idle_threshold_seconds'],
            $idleAdjustment,
            $idleExclusionRanges,
        );

        return [
            'employee_id' => $employeeId,
            'attendance_day_id' => (int) $day->getKey(),
            'work_date' => $day->work_date->toDateString(),
            'work_timezone' => $day->work_timezone,
            'completed_session_count' => $daySessions->count(),
            'classification' => $this->summaryCalculator->calculate($sessionRanges, $breakRanges, $modeRanges),
            'activity' => $activity,
            'idle_exclusions' => $this->idleExclusionPayload($idleExclusionRows, $activity['idle_exclusion_breakdown'] ?? []),
            'work_summary_status' => $status ?? 'not_ready',
            'pending_summary_exception' => $status === 'pending',
        ];
    }

    public function closeActiveForSession(AttendanceSession $session, ?User $actor, string $reason, CarbonImmutable $now): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-mode closure must share the attendance transaction.');
        }
        if (! in_array($reason, ['switched', 'break_started', 'session_ended', 'logout', 'access_revoked', 'account_inactive', 'wfh_expired'], true)) {
            throw new LogicException('Unsupported work-mode closure reason.');
        }
        $interval = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')->lockForUpdate()->first();
        if ($interval === null) {
            return;
        }
        // C12: same-instant close normalizes to start + 1 microsecond.
        if ($now->lessThanOrEqualTo($interval->started_at_utc)) {
            $now = CarbonImmutable::parse($interval->started_at_utc, 'UTC')->addMicrosecond();
        }
        $endedByUserId = in_array($reason, ['account_inactive', 'wfh_expired'], true)
            ? null
            : $actor?->getKey();
        $interval->forceFill([
            'ended_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'ended_by_user_id' => $endedByUserId,
            'ended_reason' => $reason,
        ])->save();
        if ($actor !== null) {
            $this->audit->record($actor, 'attendance.work_mode.ended', 'attendance_work_mode_interval', (int) $interval->getKey(),
                ['mode' => $interval->mode], ['mode' => $interval->mode, 'reason' => $reason]);
        }
    }

    public function closeForUser(User $actor, string $reason): void
    {
        if (! in_array($reason, ['logout', 'access_revoked', 'account_inactive'], true)) {
            throw new LogicException('Unsupported access closure reason.');
        }
        if (! RequestMemo::hasTable('attendance_work_mode_intervals')) {
            return;
        }
        DB::transaction(function () use ($actor, $reason): void {
            $employee = Employee::query()->where('user_id', $actor->getKey())->lockForUpdate()->first();
            if ($employee === null) {
                return;
            }
            $sessions = AttendanceSession::query()->where('employee_id', $employee->getKey())
                ->where('status', 'active')->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')
                ->orderBy('attendance_day_id')->orderBy('id')->get(['id', 'attendance_day_id']);
            $now = CarbonImmutable::now('UTC');
            foreach ($sessions as $candidate) {
                AttendanceDay::query()->whereKey($candidate->attendance_day_id)->lockForUpdate()->firstOrFail();
                $session = AttendanceSession::query()->whereKey($candidate->getKey())->lockForUpdate()->firstOrFail();
                $this->closeActiveForSession($session, $actor, $reason, $now);
            }
        }, 3);
    }
}
