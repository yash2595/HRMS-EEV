<?php

namespace App\Services\Desktop;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopActivityInterval;
use App\Models\DesktopDevice;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use App\Support\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

class DesktopActivitySyncService
{
    public function __construct(private readonly OfflineAuthorizationLease $leaseSigner) {}

    /** @param array<string, mixed> $data
     * @return array{accepted_event_uuids: list<string>, duplicate_event_uuids: list<string>, reclassified_event_uuids: list<string>}
     */
    public function sync(User $actor, DesktopDevice $device, array $data, int $accessTokenId): array
    {
        try {
            $result = $this->syncInternal($actor, $device, $data, $accessTokenId);
            $this->evaluateIdleAlertAfterSync($device, $data);

            return $result;
        } catch (ValidationException|HttpResponseException $exception) {
            // Server visibility: record every interval in the rejected
            // batch (a singleton batch is just a batch of one) so
            // Admin/HR can see why the companion retained it. The sync
            // response itself is unchanged, and there is no requeue —
            // corrections go through attendance correction.
            $this->recordRejections($device, $data, $exception);
            throw $exception;
        }
    }

    /**
     * Near-real-time idle alert (2026-12-14): after a batch carrying
     * idle slices (fresh or retroactive reclassifications) commits,
     * evaluate this employee's idle episodes immediately so the alert
     * fires within seconds of crossing the threshold instead of
     * waiting for the 5-minute scheduler (which does not run at all
     * on the Render free plan). Runs after the sync transaction, is
     * idempotent (duplicate syncs create no duplicate alert), and must
     * never fail the sync response itself.
     *
     * @param array<string, mixed> $data
     */
    private function evaluateIdleAlertAfterSync(DesktopDevice $device, array $data): void
    {
        $carriesIdle = false;
        foreach (['intervals', 'reclassifications'] as $key) {
            foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $raw) {
                if (is_array($raw) && ($raw['activity_state'] ?? null) === 'system_idle') {
                    $carriesIdle = true;
                    break 2;
                }
            }
        }
        if (! $carriesIdle || $device->employee_id === null) {
            return;
        }
        try {
            app(\App\Services\Employees\AttendanceAlertService::class)
                ->evaluateIdleForEmployee((int) $device->employee_id);
        } catch (\Throwable $evaluationFailure) {
            Log::warning('desktop.idle_alert_evaluation_failed', [
                'device_id' => (int) $device->getKey(),
                'exception_class' => $evaluationFailure::class,
            ]);
        }
    }

    /** @param array<string, mixed> $data */
    private function recordRejections(DesktopDevice $device, array $data, ValidationException|HttpResponseException $exception): void
    {
        try {
            if (! RequestMemo::hasTable('desktop_sync_rejections')) {
                return;
            }
            $payload = [];
            $response = $exception instanceof ValidationException ? $exception->response : $exception->getResponse();
            if ($response !== null) {
                $decoded = json_decode((string) $response->getContent(), true);
                $payload = is_array($decoded) ? $decoded : [];
            }
            $errorCode = is_string($payload['error_code'] ?? null) ? $payload['error_code'] : 'SYNC_REJECTED';
            $message = is_string($payload['message'] ?? null) ? mb_substr($payload['message'], 0, 500) : null;
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $rawIntervals = array_merge(
                is_array($data['intervals'] ?? null) ? $data['intervals'] : [],
                is_array($data['reclassifications'] ?? null) ? $data['reclassifications'] : [],
            );
            if ($rawIntervals === []) {
                $rawIntervals = [[]];
            }
            $rows = [];
            foreach (array_slice($rawIntervals, 0, 200) as $raw) {
                $raw = is_array($raw) ? $raw : [];
                $rows[] = [
                    'employee_id' => $device->employee_id,
                    'desktop_device_id' => $device->getKey(),
                    'client_event_uuid' => isset($raw['client_event_uuid']) ? mb_substr((string) $raw['client_event_uuid'], 0, 64) : null,
                    'error_code' => mb_substr($errorCode, 0, 64),
                    'message' => $message,
                    'interval_started_at_utc' => $this->rejectionTimestamp($raw['started_at_utc'] ?? null),
                    'interval_ended_at_utc' => $this->rejectionTimestamp($raw['ended_at_utc'] ?? null),
                    'created_at' => $now,
                ];
            }
            DB::table('desktop_sync_rejections')->insert($rows);
        } catch (\Throwable $recordingFailure) {
            Log::warning('desktop.sync_rejection_record_failed', [
                'device_id' => (int) $device->getKey(),
                'exception_class' => $recordingFailure::class,
            ]);
        }
    }

    private function rejectionTimestamp(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            return null;
        }
    }

    private function syncInternal(User $actor, DesktopDevice $device, array $data, int $accessTokenId): array
    {
        $now = CarbonImmutable::now('UTC');
        $lease = $data['offline_lease'] ?? null;
        if (! is_array($lease) || ! $this->leaseSigner->verify($lease)) {
            throw $this->reject('offline_lease', 'OFFLINE_LEASE_INVALID', 'The offline authorization is invalid.');
        }

        $leaseIssuedAt = $this->parseUtc($lease['issued_at_utc'] ?? null, 'offline_lease');
        $leaseExpiresAt = $this->parseUtc($lease['expires_at_utc'] ?? null, 'offline_lease');
        $maximumLeaseSeconds = (int) config('desktop.offline_authorization_minutes', 5) * 60;
        $maximumSkew = (int) config('desktop.maximum_future_skew_seconds', 30);
        $maximumAge = (int) config('desktop.maximum_sync_age_hours', 24) * 3600;

        if (
            (int) ($lease['device_id'] ?? 0) !== (int) $device->getKey()
            || (int) ($lease['employee_id'] ?? 0) !== (int) $device->employee_id
            || (int) ($lease['system_access_session_id'] ?? 0) < 1
            || (int) ($lease['attendance_session_id'] ?? 0) !== (int) $data['attendance_session_id']
            || $leaseExpiresAt->lessThanOrEqualTo($leaseIssuedAt)
            || ($leaseExpiresAt->getPreciseTimestamp(6) - $leaseIssuedAt->getPreciseTimestamp(6)) > $maximumLeaseSeconds * 1_000_000
            || $leaseIssuedAt->greaterThan($now->addSeconds($maximumSkew))
        ) {
            throw $this->reject('offline_lease', 'OFFLINE_LEASE_INVALID', 'The offline authorization is invalid.');
        }

        // Retroactive idle (Dec 2026): explicit `reclassifications` are
        // normalized exactly like fresh intervals (same lease, age and
        // duration bounds) and tagged, then merged. A batch may carry only
        // fresh intervals, only reclassifications, or both; an event UUID
        // must not appear in both lists.
        $intervals = $this->normalizeIntervals($data['intervals'] ?? [], $lease, $leaseIssuedAt, $leaseExpiresAt, $now, $maximumAge, $maximumSkew);
        $reclassifications = $this->normalizeIntervals($data['reclassifications'] ?? [], $lease, $leaseIssuedAt, $leaseExpiresAt, $now, $maximumAge, $maximumSkew, true);
        foreach ($reclassifications as $reclassification) {
            if ($reclassification['activity_state'] !== 'system_idle') {
                throw $this->reject('reclassifications', 'RECLASSIFY_NOT_IDLE', 'Only idle reclassifications are accepted.');
            }
        }
        $intervals = array_merge($intervals, $reclassifications);
        usort($intervals, static fn (array $left, array $right): int => $left['started_at_utc']->getTimestamp() <=> $right['started_at_utc']->getTimestamp());
        $mergedEventIds = array_column($intervals, 'client_event_uuid');
        if (count($mergedEventIds) !== count(array_unique($mergedEventIds))) {
            throw $this->reject('intervals', 'INTERVAL_DUPLICATE_EVENT', 'Duplicate event identifiers are not allowed in one batch.');
        }
        $this->assertNoBatchOverlap($intervals);

        return DB::transaction(function () use ($actor, $device, $data, $accessTokenId, $lease, $leaseIssuedAt, $leaseExpiresAt, $intervals, $now): array {
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($actor->getKey());
            $employee = Employee::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            $lockedDevice = DesktopDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();

            $user->setRelation('employee', $employee);
            abort_unless(
                $employee->status === 'active'
                    && $employee->archived_at === null
                    && $employee->employment_ended_at === null
                    && $user->canCompleteAuthentication()
                    && (int) $lockedDevice->employee_id === (int) $employee->getKey()
                    && $lockedDevice->status === 'active'
                    && (int) $lockedDevice->access_token_id === $accessTokenId,
                401,
            );

            $systemAccessSession = DB::table('system_access_sessions')
                ->where('id', (int) $lease['system_access_session_id'])
                ->where('employee_id', $employee->getKey())
                ->first(['logged_in_at_utc', 'logged_out_at_utc']);
            if ($systemAccessSession === null
                || $leaseIssuedAt->lessThan(CarbonImmutable::parse($systemAccessSession->logged_in_at_utc)->utc())) {
                throw $this->reject('offline_lease', 'OFFLINE_LEASE_BROWSER_SESSION_MISMATCH', 'The offline authorization is not linked to this employee browser session.');
            }
            // D7 (2026-12-16): a slice crossing the browser-logout
            // boundary is clipped to the pre-logout portion below
            // instead of rejected whole; only a slice with NO
            // pre-logout portion is rejected.
            $browserLoggedOutAt = $systemAccessSession->logged_out_at_utc !== null
                ? CarbonImmutable::parse($systemAccessSession->logged_out_at_utc)->utc()
                : null;

            $day = AttendanceDay::query()->whereKey((int) $lease['attendance_day_id'])->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()
                ->whereKey((int) $data['attendance_session_id'])
                ->where('attendance_day_id', $day->getKey())
                ->where('employee_id', $employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $mode = AttendanceWorkModeInterval::query()
                ->whereKey((int) $lease['work_mode_interval_id'])
                ->where('attendance_session_id', $session->getKey())
                ->where('attendance_day_id', $day->getKey())
                ->where('employee_id', $employee->getKey())
                ->where('mode', 'SYSTEM_WORK')
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->status !== 'active' || $session->check_in_at_utc === null
                || $leaseIssuedAt->lessThan(CarbonImmutable::parse($mode->started_at_utc)->utc())
                || ($mode->ended_at_utc !== null && $leaseIssuedAt->greaterThan(CarbonImmutable::parse($mode->ended_at_utc)->utc()))
                || ($session->check_out_at_utc !== null && $leaseIssuedAt->greaterThan(CarbonImmutable::parse($session->check_out_at_utc)->utc()))) {
                throw $this->reject('attendance_session_id', 'SESSION_NOT_ELIGIBLE_FOR_SYNC', 'The recorded attendance session is no longer eligible for synchronization (session closed, or its System Work segment had already ended when the lease was issued).');
            }

            $eventIds = array_column($intervals, 'client_event_uuid');
            $existing = DesktopActivityInterval::query()
                ->where('desktop_device_id', $lockedDevice->getKey())
                ->whereIn('client_event_uuid', $eventIds)
                ->get(['id', 'client_event_uuid', 'payload_hash', 'client_end_reason', 'activity_state', 'connectivity_state', 'offline_lease_id', 'attendance_session_id', 'started_at_utc', 'ended_at_utc'])
                ->keyBy('client_event_uuid');

            $accepted = [];
            $duplicates = [];
            $reclassified = [];
            $newIntervals = [];
            $reclassifyTargets = [];
            foreach ($intervals as $interval) {
                $prior = $existing->get($interval['client_event_uuid']);
                if ($prior === null) {
                    if ($interval['reclassify']) {
                        throw $this->reject('reclassifications', 'RECLASSIFY_NEVER_ACCEPTED', 'A reclassified activity interval was never accepted by the server.');
                    }
                    $newIntervals[] = $interval;

                    continue;
                }
                $matchesLegacyConnectivity = $interval['legacy_payload_hash'] !== null
                    && hash_equals((string) $prior->payload_hash, $interval['legacy_payload_hash']);
                $matchesLegacyEndReason = $prior->client_end_reason === null
                    && hash_equals((string) $prior->payload_hash, $interval['legacy_no_end_reason_payload_hash']);
                if (! hash_equals((string) $prior->payload_hash, $interval['payload_hash'])
                    && ! $matchesLegacyConnectivity && ! $matchesLegacyEndReason) {
                    // Retroactive idle (Dec 2026): the desktop re-sends an
                    // already-synced active interval with the same lease,
                    // boundaries and end reason but activity_state flipped
                    // to system_idle — but ONLY when it arrives under the
                    // explicit `reclassifications` key. An unflagged flip
                    // in `intervals` is still a tampered replay (409),
                    // which is what the single-use sync test asserts.
                    if ($interval['reclassify'] && $this->isRetroactiveIdleReclassify($prior, $interval, $lease, $session)) {
                        $reclassifyTargets[] = ['interval' => $interval, 'row' => $prior];

                        continue;
                    }
                    throw $this->conflict('EVENT_CONTENT_CONFLICT', 'A previously used event identifier has different content.');
                }
                $duplicates[] = $interval['client_event_uuid'];
            }

            // Policy evaluation needs location samples for new and
            // reclassified intervals alike (the reclassified interval gets a
            // fresh decision row; readers use the latest decision).
            // C6: a MIXED batch must include both — previously the
            // reclassified intervals were dropped from the sample window,
            // so an earlier reclassified idle interval found no location
            // sample and landed in unknown instead of idle.
            $policyIntervals = [
                ...$newIntervals,
                ...array_map(static fn (array $target): array => $target['interval'], $reclassifyTargets),
            ];
            usort($policyIntervals, static fn (array $left, array $right): int => $left['started_at_utc']->getTimestamp() <=> $right['started_at_utc']->getTimestamp());
            $locationSamples = $policyIntervals === [] ? [] : $this->locationSamples($employee, $session, $policyIntervals, $now);
            // Throughput (remote 79c8b2e): pre-fetch the break / activity /
            // WFH rows once per batch instead of one query per interval.
            $overlappingBreaks = [];
            $overlappingActivityIntervals = [];
            $authorizedModeRanges = [];
            $wfhCandidates = [];
            if ($newIntervals !== []) {
                $batchStart = $newIntervals[0]['started_at_utc'];
                $batchEnd = $newIntervals[array_key_last($newIntervals)]['ended_at_utc'];
                $batchStartSql = $batchStart->format('Y-m-d H:i:s.u');
                $batchEndSql = $batchEnd->format('Y-m-d H:i:s.u');

                $overlappingBreaks = AttendanceBreakSession::query()
                    ->where('attendance_session_id', $session->getKey())
                    ->whereIn('status', ['active', 'ended'])
                    ->where('started_at_utc', '<', $batchEndSql)
                    ->where(fn ($query) => $query->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $batchStartSql))
                    ->get(['started_at_utc', 'ended_at_utc'])
                    ->map(static fn (AttendanceBreakSession $break): array => [
                        'started_at_utc' => CarbonImmutable::parse($break->started_at_utc)->utc(),
                        'ended_at_utc' => $break->ended_at_utc === null
                            ? null
                            : CarbonImmutable::parse($break->ended_at_utc)->utc(),
                    ])->all();

                $overlappingActivityIntervals = DesktopActivityInterval::query()
                    ->where('attendance_session_id', $session->getKey())
                    ->where('started_at_utc', '<', $batchEndSql)
                    ->where('ended_at_utc', '>', $batchStartSql)
                    ->get(['started_at_utc', 'ended_at_utc'])
                    ->map(static fn (DesktopActivityInterval $activity): array => [
                        'started_at_utc' => CarbonImmutable::parse($activity->started_at_utc)->utc(),
                        'ended_at_utc' => CarbonImmutable::parse($activity->ended_at_utc)->utc(),
                    ])->all();

                // Authorized mode timeline for late sync: SYSTEM_WORK
                // segments plus desktop-disconnected gaps (which buffered
                // intervals reconcile back to SYSTEM_WORK). User-chosen
                // Non System Work is never authorized collection time.
                $authorizedModeRanges = AttendanceWorkModeInterval::query()
                    ->where('attendance_session_id', $session->getKey())
                    ->where(fn ($query) => $query
                        ->where('mode', 'SYSTEM_WORK')
                        ->orWhere(fn ($gap) => $gap
                            ->where('mode', 'NON_SYSTEM_WORK')
                            ->where('non_system_category', WorkModeService::DESKTOP_DISCONNECTED_CATEGORY)))
                    ->where('started_at_utc', '<', $batchEndSql)
                    ->where(fn ($query) => $query->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $batchStartSql))
                    ->orderBy('started_at_utc')
                    ->lockForUpdate()
                    ->get(['started_at_utc', 'ended_at_utc'])
                    ->map(static fn (AttendanceWorkModeInterval $modeInterval): array => [
                        'started_at_utc' => CarbonImmutable::parse($modeInterval->started_at_utc)->utc(),
                        'ended_at_utc' => $modeInterval->ended_at_utc === null
                            ? null
                            : CarbonImmutable::parse($modeInterval->ended_at_utc)->utc(),
                    ])->all();

                if ($session->work_mode === 'remote') {
                    $wfhCandidates = $employee->wfhRequests()
                        ->whereIn('status', ['approved', 'revoked'])
                        ->where('starts_at_utc', '<=', $batchEndSql)
                        ->where('ends_at_utc', '>=', $batchStartSql)
                        ->where(fn ($query) => $query->whereNull('revoked_at_utc')->orWhere('revoked_at_utc', '>=', $batchStartSql))
                        ->orderBy('starts_at_utc')->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id', 'starts_at_utc', 'ends_at_utc', 'revoked_at_utc']);
                }
            }
            $officeCheckInVerified = $session->work_mode === 'office'
                && DB::table('attendance_location_records')
                    ->where('employee_id', $employee->getKey())
                    ->where('attendance_session_id', $session->getKey())
                    ->where('event_type', 'attendance_checkin')
                    ->where('verification_status', 'verified')
                    ->exists();
            // C6: policy context is PER INTERVAL, not one shared context
            // from the first interval — a buffered batch spanning
            // midnight / a holiday / shift end must classify each
            // interval against its own work date and shift instance.
            // Contexts are cached per local work date for pre/in-shift
            // intervals (shift instance + holiday/leave flags are
            // date-scoped); post-shift and non-working-day intervals
            // always resolve fresh so countable base minutes include
            // this batch's already-recorded in-shift decisions.
            $policyContextCache = [];
            $policyInputFor = function (CarbonImmutable $intervalStart) use ($employee, &$policyContextCache): array {
                $resolver = app(\App\Services\Attendance\AttendancePolicyContextResolver::class);
                $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
                $workDate = $intervalStart->setTimezone($timezone)->toDateString();
                $cached = $policyContextCache[$workDate] ?? null;
                if ($cached !== null) {
                    $shiftEnd = $cached['shift_instance']['end_at_utc'] ?? null;
                    $workingDay = ($cached['working_day_info']['is_working_day'] ?? false) === true;
                    $postShift = is_string($shiftEnd)
                        && $intervalStart->greaterThanOrEqualTo(CarbonImmutable::parse($shiftEnd)->utc());
                    if ($workingDay && ! $postShift) {
                        return $cached;
                    }
                }
                $context = $resolver->forLogin($employee, $intervalStart, 'UNVERIFIABLE');
                $policyContextCache[$workDate] = $context;

                return $context;
            };

            // A reclassified interval must never be extended into a break.
            // Validate this before any new interval is inserted so a bad
            // reclassify rejects the whole batch, like any other bad row.
            foreach ($reclassifyTargets as $target) {
                // Stored boundaries (possibly clipped at acceptance, D7)
                // are what must not sit inside a break.
                $this->assertNoBreakOverlap(
                    (int) $session->getKey(),
                    CarbonImmutable::parse($target['row']->started_at_utc)->utc(),
                    CarbonImmutable::parse($target['row']->ended_at_utc)->utc(),
                );
            }

            $acceptedRanges = [];
            foreach ($newIntervals as $interval) {
                $sessionStart = CarbonImmutable::parse($session->check_in_at_utc)->utc();
                $sessionEnd = $session->check_out_at_utc === null ? $now : CarbonImmutable::parse($session->check_out_at_utc)->utc();
                if ($browserLoggedOutAt !== null && $browserLoggedOutAt->lessThan($sessionEnd)) {
                    $sessionEnd = $browserLoggedOutAt;
                }

                // Tracking continuity (2026-12-13) + D7 clipping
                // (2026-12-16): intervals may fall outside the 5-minute
                // lease window (buffered offline work). A slice that
                // crosses a boundary the desktop learned about late
                // (check-out, browser logout, break start, NSW switch)
                // is CLIPPED to its authorized portion instead of
                // rejected whole — the pre-boundary seconds are real
                // active/idle time, not unknown. Only a slice with no
                // authorized portion at all is rejected. The stored
                // row carries the clipped boundaries; payload_hash
                // stays the client's original so an exact replay is a
                // duplicate, never a conflict.
                $clip = $this->clipToAuthorized(
                    $interval['started_at_utc'],
                    $interval['ended_at_utc'],
                    $sessionStart,
                    $sessionEnd,
                    $authorizedModeRanges,
                    $overlappingBreaks,
                    $now,
                );
                if ($clip['pieces'] === []) {
                    if ($browserLoggedOutAt !== null
                        && $interval['started_at_utc']->greaterThanOrEqualTo($browserLoggedOutAt)) {
                        throw $this->reject('intervals', 'INTERVAL_AFTER_BROWSER_LOGOUT', 'Activity cannot be recorded after the linked browser session ended.');
                    }
                    if ($clip['reason'] === 'break') {
                        throw $this->reject('intervals', 'INTERVAL_OVERLAPS_BREAK', 'An activity interval overlaps a break.');
                    }
                    throw $this->reject('intervals', 'INTERVAL_OUTSIDE_SYSTEM_WORK', 'An activity interval falls outside its authorized System Work session (before check-in, after check-out, or during Non-System Work / break time).');
                }
                // Batch A2: store EVERY authorized piece, never just the
                // largest (accept-and-drop lost real seconds: a 0-300s
                // slice over a 120-150s break stored 150s, not 270s).
                // The first piece keeps the client's UUID + payload hash
                // so an exact replay is a duplicate; later pieces get a
                // deterministic derived UUID + hash from the original
                // UUID and their exact boundaries.
                foreach ($clip['pieces'] as $pieceIndex => [$start, $end]) {
                    $pieceInterval = $interval;
                    $pieceInterval['started_at_utc'] = $start;
                    $pieceInterval['ended_at_utc'] = $end;

                    $wfhApproval = null;
                    if ($session->work_mode === 'remote') {
                        foreach ($wfhCandidates as $candidate) {
                            $candidateStart = CarbonImmutable::parse($candidate->starts_at_utc)->utc();
                            $candidateEnd = CarbonImmutable::parse($candidate->ends_at_utc)->utc();
                            $candidateRevokedAt = $candidate->revoked_at_utc === null
                                ? null
                                : CarbonImmutable::parse($candidate->revoked_at_utc)->utc();
                            if ($candidateStart->lessThanOrEqualTo($start)
                                && $candidateEnd->greaterThanOrEqualTo($end)
                                && ($candidateRevokedAt === null || $candidateRevokedAt->greaterThanOrEqualTo($end))) {
                                $wfhApproval = $candidate;
                                break;
                            }
                        }
                    }

                    foreach ($overlappingActivityIntervals as $activity) {
                        if ($this->overlapsInterval($start, $end, $activity['started_at_utc'], $activity['ended_at_utc'])) {
                            throw $this->conflict('INTERVAL_OVERLAP_CONFLICT', 'Activity intervals cannot overlap within an attendance session.');
                        }
                    }

                    $row = new DesktopActivityInterval;
                    $row->forceFill([
                        'desktop_device_id' => $lockedDevice->getKey(),
                        'employee_id' => $employee->getKey(),
                        'attendance_session_id' => $session->getKey(),
                        'attendance_day_id' => $day->getKey(),
                        'work_mode_interval_id' => $mode->getKey(),
                        'offline_lease_id' => $lease['lease_id'],
                        'client_event_uuid' => $pieceIndex === 0
                            ? $interval['client_event_uuid']
                            : self::derivedPieceUuid($interval['client_event_uuid'], $start, $end),
                        'activity_state' => $interval['activity_state'],
                        'connectivity_state' => $interval['connectivity_state'],
                        'client_end_reason' => $interval['client_end_reason'],
                        'started_at_utc' => $start->format('Y-m-d H:i:s.u'),
                        'ended_at_utc' => $end->format('Y-m-d H:i:s.u'),
                        'payload_hash' => $pieceIndex === 0
                            ? $interval['payload_hash']
                            : hash('sha256', $interval['payload_hash'].'|'.$start->format('Y-m-d H:i:s.u').'|'.$end->format('Y-m-d H:i:s.u')),
                        'received_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    ])->save();
                    $this->recordIntervalPolicy(
                        $policyInputFor($start),
                        $employee,
                        $session,
                        $locationSamples,
                        $officeCheckInVerified,
                        $pieceInterval,
                        (int) $row->getKey(),
                        $wfhApproval,
                        true,
                    );
                    $acceptedRanges[] = ['started_at_utc' => $start, 'ended_at_utc' => $end];
                    // Later pieces in this batch must not overlap earlier
                    // stored pieces of another interval either.
                    $overlappingActivityIntervals[] = ['started_at_utc' => $start, 'ended_at_utc' => $end];
                }
                $accepted[] = $interval['client_event_uuid'];
            }

            // Buffered intervals that cover a desktop-disconnected gap
            // are the truth for that window: reconcile the gap back to
            // SYSTEM_WORK so the time is classified once, as tracked
            // active/idle, never also as Non System Work.
            if ($acceptedRanges !== []) {
                app(WorkModeService::class)->reconcileDesktopDisconnectedGaps($session, $acceptedRanges, $actor);
            }

            // Retroactive idle: flip already-synced active intervals to idle
            // in place (same client_event_uuid, same boundaries — no
            // duplicate row) and record a fresh policy decision for each.
            // Readers use the latest decision per interval, so the
            // reclassified idle flows into work-mode summaries. The update
            // uses the query builder deliberately: the Eloquent model guards
            // accepted evidence as immutable, and reclassify is the one
            // sanctioned correction path; the original receipt time and
            // boundaries are preserved and the payload hash is recomputed
            // for the new state.
            //
            // Backfill double-count fix (Dec 2026, spec-gaps §1 FLAG): the
            // flip is also PERSISTED on the row (`reclassified_from_active`
            // + `reclassified_at_utc`). The server knows at this moment —
            // and only at this moment — that this idle interval starts at
            // the last input rather than at a threshold crossing, and the
            // summary needs that fact to skip the retroactive-idle backfill
            // for it (see WorkModeSummaryCalculator::isBackdatedIdleShape).
            // Without the flag the row would be indistinguishable from a
            // threshold-crossing slice.
            foreach ($reclassifyTargets as $target) {
                $interval = $target['interval'];
                $prior = $target['row'];
                DB::table('desktop_activity_intervals')
                    ->where('id', (int) $prior->getKey())
                    ->where('activity_state', 'system_active')
                    ->update([
                        'activity_state' => 'system_idle',
                        'payload_hash' => $interval['payload_hash'],
                        'reclassified_from_active' => true,
                        'reclassified_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    ]);
                $this->recordIntervalPolicy(
                    $policyInputFor($interval['started_at_utc']),
                    $employee,
                    $session,
                    $locationSamples,
                    $officeCheckInVerified,
                    $interval,
                    (int) $prior->getKey(),
                );
                // Batch A2 split pieces: derived-UUID rows of this same
                // original event flip too, or part of the slice would
                // stay active while the rest became idle. A row belongs
                // to this event iff its UUID re-derives exactly.
                $splitPieces = DesktopActivityInterval::query()
                    ->where('desktop_device_id', $lockedDevice->getKey())
                    ->where('attendance_session_id', $session->getKey())
                    ->where('activity_state', 'system_active')
                    ->where('client_event_uuid', '!=', $interval['client_event_uuid'])
                    ->where('started_at_utc', '>=', $interval['started_at_utc']->format('Y-m-d H:i:s.u'))
                    ->where('ended_at_utc', '<=', $interval['ended_at_utc']->format('Y-m-d H:i:s.u'))
                    ->get(['id', 'client_event_uuid', 'started_at_utc', 'ended_at_utc']);
                foreach ($splitPieces as $pieceRow) {
                    $pieceStart = CarbonImmutable::parse($pieceRow->started_at_utc)->utc();
                    $pieceEnd = CarbonImmutable::parse($pieceRow->ended_at_utc)->utc();
                    if (! hash_equals(
                        self::derivedPieceUuid($interval['client_event_uuid'], $pieceStart, $pieceEnd),
                        (string) $pieceRow->client_event_uuid,
                    )) {
                        continue;
                    }
                    DB::table('desktop_activity_intervals')
                        ->where('id', (int) $pieceRow->getKey())
                        ->where('activity_state', 'system_active')
                        ->update([
                            'activity_state' => 'system_idle',
                            'payload_hash' => hash('sha256', $interval['payload_hash'].'|'
                                .$pieceStart->format('Y-m-d H:i:s.u').'|'.$pieceEnd->format('Y-m-d H:i:s.u')),
                            'reclassified_from_active' => true,
                            'reclassified_at_utc' => $now->format('Y-m-d H:i:s.u'),
                        ]);
                    $pieceInterval = $interval;
                    $pieceInterval['started_at_utc'] = $pieceStart;
                    $pieceInterval['ended_at_utc'] = $pieceEnd;
                    $this->recordIntervalPolicy(
                        $policyInputFor($pieceStart),
                        $employee,
                        $session,
                        $locationSamples,
                        $officeCheckInVerified,
                        $pieceInterval,
                        (int) $pieceRow->getKey(),
                    );
                }
                $reclassified[] = $interval['client_event_uuid'];
            }

            return [
                'accepted_event_uuids' => $accepted,
                'duplicate_event_uuids' => $duplicates,
                'reclassified_event_uuids' => $reclassified,
            ];
        }, 3);
    }

    /**
     * ALL authorized sub-ranges of [start, end] (batch A2): intersected
     * with [sessionStart, sessionEnd] and the authorized mode ranges,
     * with break ranges subtracted. Adjacent pieces merge (SYSTEM_WORK
     * ending where a disconnected gap begins is seamless); disjoint
     * pieces (e.g. either side of a break) are ALL returned so no
     * authorized second is accept-and-dropped. Returns pieces=[] with
     * reason 'break' when authorized coverage existed but breaks
     * consumed all of it, else 'outside'.
     *
     * @param  list<array{started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable|null}>  $modeRanges
     * @param  list<array{started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable|null}>  $breaks
     * @return array{pieces: list<array{0: CarbonImmutable, 1: CarbonImmutable}>, reason: string}
     */
    private function clipToAuthorized(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $sessionStart, CarbonImmutable $sessionEnd, array $modeRanges, array $breaks, CarbonImmutable $now): array
    {
        $boundStart = $start->greaterThan($sessionStart) ? $start : $sessionStart;
        $boundEnd = $end->lessThan($sessionEnd) ? $end : $sessionEnd;
        if ($boundEnd->lessThanOrEqualTo($boundStart)) {
            return ['pieces' => [], 'reason' => 'outside'];
        }
        $pieces = [];
        foreach ($modeRanges as $range) {
            $rangeEnd = $range['ended_at_utc'] ?? $now;
            $pieceStart = $boundStart->greaterThan($range['started_at_utc']) ? $boundStart : $range['started_at_utc'];
            $pieceEnd = $boundEnd->lessThan($rangeEnd) ? $boundEnd : $rangeEnd;
            if ($pieceEnd->greaterThan($pieceStart)) {
                $pieces[] = [$pieceStart, $pieceEnd];
            }
        }
        if ($pieces === []) {
            return ['pieces' => [], 'reason' => 'outside'];
        }
        usort($pieces, static fn (array $a, array $b): int => $a[0]->getPreciseTimestamp(6) <=> $b[0]->getPreciseTimestamp(6));
        $merged = [];
        foreach ($pieces as $piece) {
            $last = $merged === [] ? null : $merged[array_key_last($merged)];
            if ($last !== null && $piece[0]->lessThanOrEqualTo($last[1])) {
                if ($piece[1]->greaterThan($last[1])) {
                    $merged[array_key_last($merged)][1] = $piece[1];
                }
            } else {
                $merged[] = $piece;
            }
        }
        foreach ($breaks as $break) {
            $breakEnd = $break['ended_at_utc'] ?? $now;
            $remaining = [];
            foreach ($merged as [$pieceStart, $pieceEnd]) {
                if ($breakEnd->lessThanOrEqualTo($pieceStart) || $break['started_at_utc']->greaterThanOrEqualTo($pieceEnd)) {
                    $remaining[] = [$pieceStart, $pieceEnd];
                    continue;
                }
                if ($break['started_at_utc']->greaterThan($pieceStart)) {
                    $remaining[] = [$pieceStart, $break['started_at_utc']];
                }
                if ($breakEnd->lessThan($pieceEnd)) {
                    $remaining[] = [$breakEnd, $pieceEnd];
                }
            }
            $merged = $remaining;
            if ($merged === []) {
                return ['pieces' => [], 'reason' => 'break'];
            }
        }
        // Server minimum interval is 1s; sub-second authorized slivers
        // are not countable evidence. Every remaining piece is stored.
        $countable = array_values(array_filter($merged, static fn (array $piece): bool => $piece[1]->getPreciseTimestamp(6) - $piece[0]->getPreciseTimestamp(6) >= 1_000_000));
        if ($countable === []) {
            return ['pieces' => [], 'reason' => 'outside'];
        }

        return ['pieces' => $countable, 'reason' => 'clipped'];
    }

    /**
     * Deterministic UUID for a split-off authorized piece: same
     * original event + same exact boundaries always derive the same
     * UUID (UUIDv5-shaped), so retries/replays can never mint a
     * second identity for the same piece.
     */
    private static function derivedPieceUuid(string $originalUuid, CarbonImmutable $start, CarbonImmutable $end): string
    {
        $hex = substr(hash('sha256', "desktop-activity-piece\n".strtolower($originalUuid)."\n"
            .$start->format('Y-m-d H:i:s.u')."\n".$end->format('Y-m-d H:i:s.u')), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'
            .substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function overlapsInterval(
        CarbonImmutable $start,
        CarbonImmutable $end,
        CarbonImmutable $otherStart,
        ?CarbonImmutable $otherEnd,
    ): bool {
        return $otherStart->lessThan($end)
            && ($otherEnd === null || $otherEnd->greaterThan($start));
    }

    /**
     * A stored interval qualifies for retroactive-idle reclassify only when
     * the re-sent row is identical except for the activity state flipping
     * from system_active to system_idle: same session, same lease, same
     * boundaries and same end reason. Connectivity is deliberately not
     * compared — rows recorded before connectivity was stored must still
     * be reclassifiable. Anything else stays a conflicting duplicate.
     *
     * @param array<string, mixed> $lease
     * @param array{client_event_uuid: string, activity_state: string, connectivity_state: string, client_end_reason: string|null, started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable, payload_hash: string, legacy_payload_hash: string|null, legacy_no_end_reason_payload_hash: string, reclassify: bool} $interval
     */
    private function isRetroactiveIdleReclassify(DesktopActivityInterval $prior, array $interval, array $lease, AttendanceSession $session): bool
    {
        return $prior->activity_state === 'system_active'
            && $interval['activity_state'] === 'system_idle'
            && (int) $prior->attendance_session_id === (int) $session->getKey()
            && (string) $prior->offline_lease_id === (string) ($lease['lease_id'] ?? '')
            && $prior->started_at_utc instanceof CarbonImmutable
            && $prior->ended_at_utc instanceof CarbonImmutable
            // D7: the stored row may have been clipped at acceptance;
            // its boundaries then sit inside the re-sent slice.
            && $prior->started_at_utc->greaterThanOrEqualTo($interval['started_at_utc'])
            && $prior->ended_at_utc->lessThanOrEqualTo($interval['ended_at_utc'])
            && ($prior->client_end_reason ?? null) === ($interval['client_end_reason'] ?? null);
    }

    private function assertNoBreakOverlap(int $attendanceSessionId, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $breakOverlap = AttendanceBreakSession::query()
            ->where('attendance_session_id', $attendanceSessionId)
            ->whereIn('status', ['active', 'ended'])
            ->where('started_at_utc', '<', $end->format('Y-m-d H:i:s.u'))
            ->where(fn ($query) => $query->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $start->format('Y-m-d H:i:s.u')))
            ->exists();
        if ($breakOverlap) {
            throw $this->reject('intervals', 'INTERVAL_OVERLAPS_BREAK', 'An activity interval overlaps a break.');
        }
    }

    /**
     * Evaluate and record the attendance policy decision for one activity
     * interval (new or reclassified). The policy engine itself is
     * untouched: a demo employee with an assigned shift and a verified
     * office location (or an approved WFH for remote work) gets
     * countable=true here; otherwise the decision row records
     * countable=false with its count_reason, and the interval lands in
     * unknown_or_unverified_seconds downstream instead of idle/active.
     *
     * @param array<string, mixed> $sharedPolicyInput Per-interval policy
     *             context resolved at this interval's start (C6); the
     *             name is kept for the existing parameter position.
     * @param list<array{verification_status: string, captured_at_utc: string}> $locationSamples
     * @param array{client_event_uuid: string, activity_state: string, connectivity_state: string, client_end_reason: string|null, started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable, payload_hash: string, legacy_payload_hash: string|null, legacy_no_end_reason_payload_hash: string, reclassify: bool} $interval
     * @param object|null $prefetchedWfhApproval  WFH row resolved from the batch-prefetched
     *             candidates (remote 79c8b2e); only honoured when $usePrefetchedWfh is true.
     *             Reclassify calls pass neither, so they keep the per-interval lookup.
     */
    private function recordIntervalPolicy(array $sharedPolicyInput, Employee $employee, AttendanceSession $session, array $locationSamples, bool $officeCheckInVerified, array $interval, int $desktopActivityIntervalId, mixed $prefetchedWfhApproval = null, bool $usePrefetchedWfh = false): void
    {
        $start = $interval['started_at_utc'];
        $end = $interval['ended_at_utc'];
        $policyInput = $sharedPolicyInput;
        $policyInput['server_time_utc'] = $start->toIso8601String();
        $policyInput['interval_start_at_utc'] = $start->toIso8601String();
        $policyInput['interval_end_at_utc'] = $end->toIso8601String();
        $policyInput['interval_policy_boundary_crossed'] = false;
        if ($session->work_mode === 'office') {
            if ($officeCheckInVerified && $locationSamples === []) {
                $locationStatus = 'INSIDE';
                $outsideConfirmed = false;
            } else {
                [$locationStatus, $outsideConfirmed] = $this->locationState($locationSamples, $start);
                $policyInput['interval_policy_boundary_crossed'] = $this->locationPolicyChangedWithin($locationSamples, $start, $end);
            }
        } elseif ($session->work_mode === 'remote') {
            $wfhApproval = $usePrefetchedWfh ? $prefetchedWfhApproval : $employee->wfhRequests()
                ->whereIn('status', ['approved', 'revoked'])
                ->where('starts_at_utc', '<=', $start->format('Y-m-d H:i:s.u'))
                ->where('ends_at_utc', '>=', $end->format('Y-m-d H:i:s.u'))
                ->where(fn ($query) => $query->whereNull('revoked_at_utc')
                    ->orWhere('revoked_at_utc', '>=', $end->format('Y-m-d H:i:s.u')))
                ->lockForUpdate()
                ->first(['id']);
            $locationStatus = $wfhApproval === null ? 'UNVERIFIABLE' : 'OUTSIDE';
            $outsideConfirmed = false;
            $policyInput['wfh_active'] = $wfhApproval !== null;
            $policyInput['wfh_approval_id'] = $wfhApproval?->id === null ? null : (int) $wfhApproval->id;
        } else {
            $fromDuty = app(\App\Services\Employees\OfficialDutyEligibilityResolver::class)
                ->approvedFieldAccessId($employee, $start);
            $toDuty = app(\App\Services\Employees\OfficialDutyEligibilityResolver::class)
                ->approvedFieldAccessId($employee, $end->subMicrosecond());
            $outingId = $fromDuty !== null && $fromDuty === $toDuty ? $fromDuty : null;
            $locationStatus = 'OUTSIDE';
            $outsideConfirmed = false;
            $policyInput['outing_active'] = $outingId !== null;
            $policyInput['outing_approval_id'] = $outingId;
        }
        $policyInput['evidence']['location_status'] = $locationStatus;
        $policyInput['device_info']['session_active'] = true;
        $policyInput['session_state']['outside_confirmation_complete'] = $outsideConfirmed;
        $policyInput['active_minutes'] = $interval['activity_state'] === 'system_active'
            ? intdiv(max(0, $end->getTimestamp() - $start->getTimestamp()), 60) : 0;
        app(\App\Services\Attendance\AttendancePolicyDecisionService::class)->evaluateAndRecord(
            $policyInput,
            (int) $employee->getKey(),
            'activity_interval',
            (int) $session->getKey(),
            $desktopActivityIntervalId,
        );
    }

    /** @param list<array<string, mixed>> $intervals
     *  @return list<array{verification_status: string, captured_at_utc: string}>
     */
    private function locationSamples(Employee $employee, AttendanceSession $session, array $intervals, CarbonImmutable $now): array
    {
        $maxAge = max(1, app(PolicySettings::class)->attendanceLocationMaxAgeSeconds());
        // Earliest interval in the batch (mixed new + reclassify batches
        // are sorted by the caller; min() keeps this correct regardless).
        $earliestStart = min(array_map(static fn (array $interval): int => $interval['started_at_utc']->getTimestamp(), $intervals));
        $earliest = CarbonImmutable::createFromTimestampUTC($earliestStart)->subSeconds($maxAge * 2)->format('Y-m-d H:i:s.u');

        return DB::table('attendance_location_records')
            ->where('employee_id', $employee->getKey())
            ->where('attendance_session_id', $session->getKey())
            ->where('event_type', 'continuous_sample')
            ->where('captured_at_utc', '>=', $earliest)
            ->where('captured_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->orderBy('captured_at_utc')->orderBy('id')
            ->get(['verification_status', 'captured_at_utc'])
            ->map(static fn (object $sample): array => [
                'verification_status' => (string) $sample->verification_status,
                'captured_at_utc' => (string) $sample->captured_at_utc,
            ])->all();
    }

    /** @param list<array{verification_status: string, captured_at_utc: string}> $samples
     *  @return array{0: string, 1: bool}
     */
    private function locationState(array $samples, CarbonImmutable $at): array
    {
        $maxAge = max(1, app(PolicySettings::class)->attendanceLocationMaxAgeSeconds());
        $confirmationCount = max(1, app(PolicySettings::class)->attendanceOutsideConfirmationSamples());
        $sampleInterval = max(1, app(PolicySettings::class)->attendanceLocationSampleIntervalSeconds());
        $latestIndex = null;
        foreach ($samples as $index => $sample) {
            if (CarbonImmutable::parse($sample['captured_at_utc'])->utc()->lessThanOrEqualTo($at)) {
                $latestIndex = $index;
            } else {
                break;
            }
        }
        if ($latestIndex === null) {
            return ['UNVERIFIABLE', false];
        }
        $latest = $samples[$latestIndex];
        $latestAt = CarbonImmutable::parse($latest['captured_at_utc'])->utc();
        if ($at->utc()->getTimestamp() - $latestAt->getTimestamp() > $maxAge) {
            return ['UNVERIFIABLE', false];
        }
        if ($latest['verification_status'] === 'verified') {
            return ['INSIDE', false];
        }
        if ($latest['verification_status'] !== 'outside_geofence') {
            return ['UNVERIFIABLE', false];
        }

        $confirmed = 1;
        $laterAt = $latestAt;
        for ($index = $latestIndex - 1; $index >= 0; $index--) {
            $sample = $samples[$index];
            if ($sample['verification_status'] !== 'outside_geofence') {
                break;
            }
            $sampleAt = CarbonImmutable::parse($sample['captured_at_utc'])->utc();
            if ($laterAt->getTimestamp() - $sampleAt->getTimestamp() > $sampleInterval * 2) {
                break;
            }
            $confirmed++;
            $laterAt = $sampleAt;
        }

        return ['OUTSIDE', $confirmed >= $confirmationCount];
    }

    /**
     * Keep a raw interval non-countable if verified office status changed inside
     * it. The immutable source interval is retained; partial credit needs a
     * separately bounded policy decision and is not inferred from the raw row.
     *
     * @param list<array{verification_status: string, captured_at_utc: string}> $samples
     */
    private function locationPolicyChangedWithin(array $samples, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        [$initialState, $initialOutsideConfirmed] = $this->locationState($samples, $start);
        $previousState = $initialState === 'OUTSIDE' && ! $initialOutsideConfirmed
            ? 'OUTSIDE_PENDING_CONFIRMATION'
            : $initialState;
        foreach ($samples as $sample) {
            $sampleAt = CarbonImmutable::parse($sample['captured_at_utc'])->utc();
            if ($sampleAt <= $start || $sampleAt >= $end) {
                continue;
            }

            [$state, $outsideConfirmed] = $this->locationState($samples, $sampleAt);
            if ($state === 'OUTSIDE' && ! $outsideConfirmed) {
                continue;
            }
            if ($state !== $previousState) {
                return true;
            }
            $previousState = $state;
        }

        return false;
    }

    /** @param list<array<string, mixed>> $rawIntervals
     * @param  array<string, mixed>  $lease
     * @param bool $reclassify Whether these rows arrived under the explicit
     *             `reclassifications` key (retroactive idle), as opposed to
     *             fresh `intervals`.
     * @return list<array{client_event_uuid: string, activity_state: string, connectivity_state: string, client_end_reason: string|null, started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable, payload_hash: string, legacy_payload_hash: string|null, legacy_no_end_reason_payload_hash: string, reclassify: bool}>
     */
    private function normalizeIntervals(array $rawIntervals, array $lease, CarbonImmutable $leaseIssuedAt, CarbonImmutable $leaseExpiresAt, CarbonImmutable $now, int $maximumAge, int $maximumSkew, bool $reclassify = false): array
    {
        $normalized = [];
        $seen = [];
        // Retroactive idle (Dec 2026): a single idle interval may run past
        // the 300s active cap (301s of no input = 301s idle). The idle cap
        // is therefore higher. Interval timestamps are deliberately NOT
        // bound to the lease window: after an outage the companion syncs
        // buffered intervals recorded while its 5-minute lease was lapsed
        // (tracking continuity, 2026-12-13). The lease signature/identity
        // is still verified, and the transaction below bounds every new
        // interval to the attendance session, the authorized mode
        // timeline, breaks, and check-out; the 24h max age here bounds
        // how late evidence may arrive. Active intervals keep the strict
        // 300s cap.
        $maxActiveDuration = (int) config('desktop.maximum_interval_seconds', 300);
        $maxIdleDuration = (int) config('desktop.maximum_idle_interval_seconds', 3600);

        foreach ($rawIntervals as $raw) {
            $eventId = (string) $raw['client_event_uuid'];
            if (isset($seen[$eventId])) {
                throw $this->reject('intervals', 'INTERVAL_DUPLICATE_EVENT', 'Duplicate event identifiers are not allowed in one batch.');
            }
            $seen[$eventId] = true;
            $activityState = (string) ($raw['activity_state'] ?? '');
            if (! in_array($activityState, ['system_active', 'system_idle'], true)) {
                throw $this->reject('intervals', 'INTERVAL_UNSUPPORTED_STATE', 'An activity interval has an unsupported activity state.');
            }
            $maxDuration = $activityState === 'system_idle' ? $maxIdleDuration : $maxActiveDuration;
            $start = $this->parseUtc($raw['started_at_utc'], 'intervals');
            $end = $this->parseUtc($raw['ended_at_utc'], 'intervals');
            $connectivityState = (string) ($raw['connection_state'] ?? 'unknown');
            $duration = $end->getPreciseTimestamp(6) - $start->getPreciseTimestamp(6);

            if (
                $end->lessThanOrEqualTo($start)
                || $duration < 1_000_000
                || $duration > $maxDuration * 1_000_000
                || $end->greaterThan($now->addSeconds($maximumSkew))
                || $now->getTimestamp() - $start->getTimestamp() > $maximumAge
            ) {
                throw $this->reject('intervals', 'INTERVAL_INVALID_BOUNDARIES', 'An activity interval has invalid or stale UTC boundaries.');
            }

            $canonical = [
                'lease_id' => (string) $lease['lease_id'],
                'attendance_session_id' => (int) $lease['attendance_session_id'],
                'client_event_uuid' => $eventId,
                'activity_state' => (string) $raw['activity_state'],
                'connectivity_state' => $connectivityState,
                ... (array_key_exists('end_reason', $raw) ? ['end_reason' => $raw['end_reason']] : []),
                'started_at_utc' => $start->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => $end->format('Y-m-d H:i:s.u'),
            ];
            $legacyCanonical = $canonical;
            unset($legacyCanonical['connectivity_state']);
            $legacyNoEndReasonCanonical = $canonical;
            unset($legacyNoEndReasonCanonical['end_reason']);
            $normalized[] = [
                'client_event_uuid' => $eventId,
                'activity_state' => (string) $raw['activity_state'],
                'connectivity_state' => $connectivityState,
                'client_end_reason' => isset($raw['end_reason']) ? (string) $raw['end_reason'] : null,
                'started_at_utc' => $start,
                'ended_at_utc' => $end,
                'payload_hash' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'legacy_payload_hash' => array_key_exists('connection_state', $raw)
                    ? null
                    : hash('sha256', json_encode($legacyCanonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'legacy_no_end_reason_payload_hash' => hash('sha256', json_encode($legacyNoEndReasonCanonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
                'reclassify' => $reclassify,
            ];
        }

        usort($normalized, static fn (array $left, array $right): int => $left['started_at_utc']->getTimestamp() <=> $right['started_at_utc']->getTimestamp());

        return $normalized;
    }

    /** @param list<array{started_at_utc: CarbonImmutable, ended_at_utc: CarbonImmutable}> $intervals */
    private function assertNoBatchOverlap(array $intervals): void
    {
        $previousEnd = null;
        foreach ($intervals as $interval) {
            if ($previousEnd !== null && $interval['started_at_utc']->lessThan($previousEnd)) {
                throw $this->reject('intervals', 'INTERVAL_BATCH_OVERLAP', 'Activity intervals in a batch cannot overlap.');
            }
            $previousEnd = $interval['ended_at_utc'];
        }
    }

    private function parseUtc(mixed $value, string $field): CarbonImmutable
    {
        if (! is_string($value)) {
            throw $this->reject($field, 'TIMESTAMP_INVALID', 'A valid UTC timestamp is required.');
        }
        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            throw $this->reject($field, 'TIMESTAMP_INVALID', 'A valid UTC timestamp is required.');
        }
    }

    /**
     * 422 rejection carrying a machine-readable error_code alongside the
     * standard Laravel validation shape, so the companion can store and
     * show the exact reason a retained interval was rejected instead of
     * an unexplained count (2026-12-14: "4 rejected retained", no reason
     * visible anywhere). Exception type stays ValidationException.
     */
    private function reject(string $field, string $errorCode, string $message): ValidationException
    {
        $exception = ValidationException::withMessages([$field => $message]);
        $exception->response = response()->json([
            'message' => $message,
            'error_code' => $errorCode,
            'errors' => [$field => [$message]],
        ], 422);

        return $exception;
    }

    private function conflict(string $errorCode, string $message): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'message' => $message,
            'error_code' => $errorCode,
        ], 409));
    }
}
