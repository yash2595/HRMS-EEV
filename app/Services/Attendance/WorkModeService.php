<?php

namespace App\Services\Attendance;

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
        $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_work_mode:'.$mode);
        return DB::transaction(function () use ($actor, $employee, $sessionId, $mode, $category, $description, $request): AttendanceWorkModeInterval {
            $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_work_mode:'.$mode);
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
            if ($current !== null && $current->mode === $mode) {
                throw new ConflictHttpException('The requested work mode is already active.');
            }
            if ($current !== null) {
                $this->closeActiveForSession($session, $actor, 'switched', $now);
            }
            $latestEnd = AttendanceWorkModeInterval::query()->where('attendance_session_id', $sessionId)
                ->orderByDesc('started_at_utc')->value('ended_at_utc');
            if ($now->lessThan($session->check_in_at_utc)
                || ($latestEnd !== null && $now->lessThan(CarbonImmutable::parse($latestEnd)->utc()))) {
                throw new ConflictHttpException('The work-mode timeline has conflicting boundaries.');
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

    public function closeAllStaleSystemWorkOnHeartbeatLoss(): int
    {
        if (! Schema::hasColumn('attendance_sessions', 'desktop_device_id')) {
            return 0;
        }

        $cutoff = $this->pairingEnforcementCutoff();
        if ($cutoff === null && ! Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            return 0;
        }

        $closed = 0;
        $sessionsQuery = AttendanceSession::query()
            ->where('status', 'active')
            ->whereNull('check_out_at_utc')
            ->whereNotNull('desktop_device_id');
        if (Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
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

    public function closeStaleSystemWorkOnHeartbeatLoss(int $sessionId, int $employeeId, ?User $actor = null): bool
    {
        if (! Schema::hasColumn('attendance_sessions', 'desktop_device_id')) {
            return false;
        }
        $cutoff = $this->pairingEnforcementCutoff();
        if ($cutoff === null && ! Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            return false;
        }
        $now = CarbonImmutable::now('UTC');
        $maxAge = $this->desktopHandoffs->heartbeatMaxAgeSeconds();
        $grace = max(0, app(PolicySettings::class)->desktopMidSessionHeartbeatGraceSeconds());
        $countGrace = app(PolicySettings::class)->desktopCountGraceAsTracked();
        $identityColumns = ['id', 'employee_id', 'desktop_device_id', 'check_in_at_utc', 'check_in_source'];
        if (Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            $identityColumns[] = 'desktop_pairing_enforced';
        }
        $identity = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employeeId)
            ->where('status', 'active')->whereNull('check_out_at_utc')
            ->whereNotNull('desktop_device_id')
            ->first($identityColumns);
        if ($identity !== null && Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
            && ! (bool) $identity->desktop_pairing_enforced) {
            return false;
        }
        if ($identity !== null && ! Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
            && ($cutoff === null || CarbonImmutable::parse($identity->check_in_at_utc, 'UTC')->lessThan($cutoff))) {
            return false;
        }
        $allowlist = config('desktop.pairing_employee_allowlist', []);
        if (is_array($allowlist) && $allowlist !== [] && ! in_array($employeeId, array_map('intval', $allowlist), true)) {
            return false;
        }
        if ($identity === null || ! Schema::hasTable('desktop_devices')) {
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
        $heartbeatExpired = $latestHb === null || $latestHb->addSeconds($maxAge + $grace)->lessThanOrEqualTo($now);
        if (! $deviceRevoked && ! $heartbeatExpired) {
            return false;
        }

        return DB::transaction(function () use ($identity, $actor, $maxAge, $grace, $countGrace, $now, $cutoff): bool {
            Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($identity->getKey())->lockForUpdate()->first();
            if ($session === null || $session->check_out_at_utc !== null || $session->status !== 'active'
                || $session->desktop_device_id === null
                || (Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')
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

            $checkInAt = CarbonImmutable::parse($session->check_in_at_utc, 'UTC');
            // A session without an associated desktop has no verified activity
            // interval to credit. A revoked device stops at revocation; a stale
            // one stops at its last verified heartbeat (plus grace only when the
            // organization explicitly counts that grace as tracked time).
            $pauseAt = $deviceRevoked
                ? ($revokedAt ?? $latestHb ?? $checkInAt->addSecond())
                : ($latestHb === null ? $checkInAt->addSecond() : ($countGrace ? $latestHb->addSeconds($grace) : $latestHb));
            if ($pauseAt->lessThanOrEqualTo($checkInAt)) {
                $pauseAt = $checkInAt->addSecond();
            }
            if ($pauseAt->greaterThan($now)) {
                $pauseAt = $now;
            }

            $activeBreak = AttendanceBreakSession::query()->where('attendance_session_id', $session->getKey())
                ->where('status', 'active')->whereNull('ended_at_utc')->lockForUpdate()->first();
            $openMode = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
                ->whereNull('ended_at_utc')->lockForUpdate()->first();
            $activeTask = Schema::hasTable('employee_task_time_intervals')
                ? DB::table('employee_task_time_intervals')->where('attendance_session_id', $session->getKey())
                    ->whereNull('ended_at_utc')->lockForUpdate()->first(['id', 'started_at_utc'])
                : null;

            foreach ([$activeBreak?->started_at_utc, $openMode?->started_at_utc, $activeTask?->started_at_utc] as $boundary) {
                if ($boundary !== null) {
                    $afterBoundary = CarbonImmutable::parse($boundary, 'UTC')->addSecond();
                    if ($afterBoundary->greaterThan($pauseAt) && $afterBoundary->lessThanOrEqualTo($now)) {
                        $pauseAt = $afterBoundary;
                    }
                }
            }

            if ($openMode !== null) {
                $openMode->forceFill([
                    'ended_at_utc' => $pauseAt->format('Y-m-d H:i:s.u'),
                    'ended_by_user_id' => null,
                    'ended_reason' => 'heartbeat_lost',
                ])->save();
            }
            if ($activeBreak !== null) {
                $activeBreak->ended_at_utc = $pauseAt;
                $activeBreak->ended_by_user_id = $activeBreak->started_by_user_id;
                $activeBreak->status = 'ended';
                $activeBreak->save();
            }
            if ($activeTask !== null && Schema::hasTable('employee_task_time_intervals')) {
                app(\App\Services\Projects\EmployeeTaskTimeTrackingService::class)
                    ->closeEmployeeWithinTransaction((int) $session->employee_id, $pauseAt, 'heartbeat_lost', null,
                        attendanceSessionId: (int) $session->getKey());
            }
            $session->check_out_at_utc = $pauseAt;
            $session->check_out_source = 'system';
            $session->check_out_reason = 'heartbeat_lost';
            $session->save();

            if ($actor !== null) {
                $this->audit->record($actor, 'attendance.work_mode.paused_heartbeat_lost', 'attendance_session', (int) $session->getKey(),
                    ['check_out_at_utc' => null],
                    ['check_out_at_utc' => $pauseAt->toIso8601String(), 'check_out_reason' => 'heartbeat_lost']);
            } elseif (Schema::hasTable('audit_logs')) {
                $this->audit->recordSystem('attendance.session.closed_heartbeat_lost', 'attendance_session', (int) $session->getKey(), [
                    'employee_id' => (int) $session->employee_id,
                    'desktop_device_id' => (int) $session->desktop_device_id,
                    'check_out_at_utc' => $pauseAt->toIso8601String(),
                    'check_out_reason' => 'heartbeat_lost',
                ]);
            }

            $this->notifyHeartbeatLoss((int) $session->employee_id, (int) $session->getKey(), $pauseAt);

            return true;
        }, 3);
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
        if (! Schema::hasTable('notifications') || ! Schema::hasTable('notification_rules')) {
            Log::warning('attendance.session.heartbeat_lost.notification_tables_unavailable', ['session_id' => $sessionId]);

            return;
        }
        $employee = Employee::query()->with('user')->find($employeeId);
        $publisher = app(NotificationPublisher::class);
        $recipients = array_filter([
            $employee?->user_id === null ? null : (int) $employee->user_id,
            $publisher->assignedReviewer($employeeId, 'attendance.corrections.review.team'),
        ]);
        if (count($recipients) < 2) {
            $hrIds = User::query()->whereHas('roles', fn ($query) => $query->whereIn('roles.name', ['HR', 'Admin']))
                ->orderBy('id')->limit(5)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $recipients = array_unique([...$recipients, ...$hrIds]);
        }
        foreach (array_unique($recipients) as $recipientId) {
            $publisher->publish((int) $recipientId, 'attendance.desktop.heartbeat_lost', 'attendance', 'attendance_session', $sessionId,
                'Work session paused', 'The desktop companion heartbeat was lost. The work session was closed at '.
                $closedAt->utc()->toIso8601String().'. Sign in again after reconnecting the companion.',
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

        // Resumption follows the same device-or-approved-exemption policy as any
        // other work start; ending a break never creates an unverified interval.
        try {
            $this->desktopHandoffs->assertWorkStartAllowed($actor, $request, 'attendance_break_resume:'.$previous->mode);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException) {
            return null;
        }

        if ($now->lessThanOrEqualTo($previous->ended_at_utc) || $now->lessThanOrEqualTo($session->check_in_at_utc)) {
            throw new ConflictHttpException('The server time must follow the break and previous work-mode interval.');
        }

        $interval = new AttendanceWorkModeInterval;
        $interval->forceFill([
            'attendance_day_id' => $session->attendance_day_id,
            'attendance_session_id' => $session->getKey(),
            'employee_id' => $session->employee_id,
            'started_by_user_id' => $actor->getKey(),
            'mode' => $previous->mode,
            'non_system_category' => $previous->non_system_category,
            'description' => $previous->description,
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ])->save();

        $this->audit->record($actor, 'attendance.work_mode.started', 'attendance_work_mode_interval', (int) $interval->getKey(), null, [
            'attendance_session_id' => (int) $session->getKey(),
            'mode' => $interval->mode,
            'category' => $interval->non_system_category,
            'resumed_after_break' => true,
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
        // Approved idle exclusions (PDF §8), fetched once per employee.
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

        $page->setCollection($days->map(function (AttendanceDay $day) use ($employeeId, $sessions, $breaks, $modes, $computer, $approved, $workSummaryStatuses, $idleExclusionRows, $idleExclusionRanges): array {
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
            $idleAdjustment = app(\App\Services\Employees\IdleControlSetting::class)
                ->getAdjustment($employeeId, $day->work_date->toDateString())['seconds'];
            $activity = $this->summaryCalculator->calculateActivity(
                $sessionRanges, $breakRanges, $modeRanges, $activityRanges,
                is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
                is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
                (int) ($approved->get($day->getKey()) ?? 0),
                app(\App\Services\Employees\IdleControlSetting::class)->effectiveThresholdSeconds(),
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
        }));

        return $page;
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
        if ($now->lessThanOrEqualTo($interval->started_at_utc)) {
            throw new ConflictHttpException('The server time must follow the work-mode start.');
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
        if (! Schema::hasTable('attendance_work_mode_intervals')) {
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
