<?php

namespace App\Services\Desktop;

use App\Support\BrowserIdentity;
use App\Support\RequestMemo;

use App\Models\DesktopDevice;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeOnboardingService;
use App\Services\Employees\MfaSessionVerifier;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class DesktopSessionHandoffService
{
    public function __construct(
        private readonly SystemAccessSessionService $accessSessions,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return array<string, mixed>|null */
    public function issueForAuthenticatedSession(User $actor, Request $request): ?array
    {
        if (! $this->isEligibleForDesktopAccess($actor, CarbonImmutable::now('UTC'))) {
            return null;
        }

        $employee = Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first();
        if ($employee === null) {
            return null;
        }

        $hasPairedDevice = DesktopDevice::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'))
            ->exists();

        return $hasPairedDevice ? $this->issue($actor, $request) : null;
    }

    public function heartbeatMaxAgeSeconds(): int
    {
        // Admin Policy Settings own this value now (policy.desktop.
        // heartbeat_freshness_seconds); PolicySettings keeps the legacy
        // system_settings key as a fallback so a previously stored value
        // keeps working, then the config default. The effective window is
        // floored at 180s regardless of a stored legacy/admin value: the
        // companion heartbeats ~every 15-30s but one heartbeat request can
        // take 40-90s on a slow DB, and the old 90s window flipped a
        // connected desktop to stale/not-connected at clock-in
        // (2026-12-14). A larger admin value is still honoured.
        return max(180, app(PolicySettings::class)->desktopHeartbeatFreshnessSeconds());
    }

    /** Pending handoff lifetime: at least 600s, whatever config says. */
    private function handoffTtlSeconds(): int
    {
        return max(600, (int) config('desktop.session_handoff_ttl_seconds', 600));
    }

    /**
     * Portal-facing desktop status. last_heartbeat_at_utc / device_id /
     * app_version / heartbeat_age_seconds always describe the SELECTED
     * device (the one bound to this browser session when connected,
     * otherwise the freshest credential-valid device) — never a
     * different ghost device's heartbeat, which made the portal claim
     * "connected" for a companion that was not paired to it.
     *
     * @return array{connected: bool, state: string, code: ?string, message: string, last_heartbeat_at_utc: ?string, max_age_seconds: int, device_id: ?int, app_version: ?string, heartbeat_age_seconds: ?int, bound_to_current_session: bool}
     */
    public function desktopReadinessStatus(User $actor, Request $request): array
    {
        $maxAge = $this->heartbeatMaxAgeSeconds();
        $employee = Employee::query()->where('user_id', $actor->getKey())
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')
            ->first(['id']);
        if ($employee === null) {
            return [
                'connected' => false,
                'state' => 'not_registered',
                'code' => 'DESKTOP_NOT_PAIRED',
                'message' => 'Your employee profile is not active yet, so E2V Desktop cannot connect. Ask Admin/HR for help.',
                'last_heartbeat_at_utc' => null,
                'max_age_seconds' => $maxAge,
                'device_id' => null,
                'app_version' => null,
                'heartbeat_age_seconds' => null,
                'bound_to_current_session' => false,
                'another_device_connected' => false,
            ];
        }

        $now = CarbonImmutable::now('UTC');
        $devices = DesktopDevice::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->orderByDesc('last_heartbeat_at_utc')
            ->get(['id', 'employee_id', 'app_version', 'last_heartbeat_at_utc',
                ...(RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')
                    ? ['last_confirmed_browser_fingerprint_hash'] : [])]);

        if ($devices->isEmpty()) {
            $previousDevice = DesktopDevice::query()->where('employee_id', $employee->getKey())
                ->orderByDesc('id')->first(['id', 'app_version', 'last_heartbeat_at_utc']);
            $wasPreviouslyPaired = $previousDevice !== null;

            return [
                'connected' => false,
                'state' => $wasPreviouslyPaired ? 'not_connected' : 'not_registered',
                'code' => $wasPreviouslyPaired ? 'DESKTOP_NOT_CONNECTED' : 'DESKTOP_NOT_PAIRED',
                'message' => $wasPreviouslyPaired
                    ? 'E2V Desktop is not connected anymore. Keep it open on this computer and click Connect E2V Desktop in the portal banner before clocking in.'
                    : 'E2V Desktop is needed to clock in. Install it, keep it open, and click Connect E2V Desktop in the portal banner.',
                'last_heartbeat_at_utc' => null,
                'max_age_seconds' => $maxAge,
                'device_id' => $previousDevice === null ? null : (int) $previousDevice->getKey(),
                'app_version' => $previousDevice?->app_version,
                'heartbeat_age_seconds' => null,
                'bound_to_current_session' => false,
                'another_device_connected' => false,
            ];
        }

        $heartbeatCutoff = $now->subSeconds($maxAge);
        $futureBound = $now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30)));
        $freshDevices = $devices->filter(fn (DesktopDevice $d): bool =>
            $d->last_heartbeat_at_utc !== null
            && $d->last_heartbeat_at_utc->greaterThanOrEqualTo($heartbeatCutoff)
            && $d->last_heartbeat_at_utc->lessThanOrEqualTo($futureBound));

        $describe = static fn (DesktopDevice $device, bool $bound): array => [
            'last_heartbeat_at_utc' => $device->last_heartbeat_at_utc?->utc()->toIso8601String(),
            'max_age_seconds' => $maxAge,
            'device_id' => (int) $device->getKey(),
            'app_version' => $device->app_version,
            'heartbeat_age_seconds' => $device->last_heartbeat_at_utc === null
                ? null
                : $now->getTimestamp() - $device->last_heartbeat_at_utc->getTimestamp(),
            'bound_to_current_session' => $bound,
            'another_device_connected' => false,
        ];

        if ($freshDevices->isEmpty()) {
            return [
                'connected' => false,
                'state' => 'stale',
                'code' => 'DESKTOP_HEARTBEAT_STALE',
                'message' => 'E2V Desktop has not responded for a while. Open it on this computer, wait a few seconds, then try again.',
                ...$describe($devices->first(), false),
            ];
        }

        $accessSessionId = $request->hasSession()
            ? $this->accessSessions->activeSessionIdForEmployee((int) $employee->getKey(), $request)
            : null;
        $boundDevice = $accessSessionId === null ? null : $freshDevices->first(fn (DesktopDevice $device): bool =>
            $this->activeSystemAccessSessionId($device, $actor, $now, $request) === $accessSessionId);

        if ($boundDevice === null) {
            // Cross-machine truth (2026-12-14): a fresh device whose
            // last confirmed browser identity is not THIS browser is
            // another machine's companion. It must never read as
            // Connected here, and clock-in blocks with the precise
            // DESKTOP_OTHER_DEVICE_CONNECTED code + Pair action. A
            // legacy device with no confirmed hash is unproven
            // locality, so it also lands here until it pairs/connects
            // from this browser once (deep-link consume confirms it).
            $fresh = $freshDevices->first();
            $anotherDevice = RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')
                && ! $this->browserIdentityMatchesDevice($fresh, $this->currentBrowserFingerprintHash($request, (int) $employee->getKey()));
            if ($anotherDevice) {
                return [
                    'connected' => false,
                    'state' => 'another_device_connected',
                    'code' => 'DESKTOP_OTHER_DEVICE_CONNECTED',
                    'message' => 'Another device is connected to this account. This computer is not paired — pair this device to clock in here.',
                    ...$describe($fresh, false),
                    'another_device_connected' => true,
                ];
            }

            return [
                'connected' => false,
                'state' => 'not_connected',
                'code' => 'DESKTOP_NOT_CONNECTED',
                'message' => 'E2V Desktop is open but not connected to this portal yet. Click Connect E2V Desktop in the portal banner, then try again.',
                ...$describe($fresh, false),
            ];
        }

        return [
            'connected' => true,
            'state' => 'connected',
            'code' => null,
            'message' => 'E2V Desktop is connected.',
            ...$describe($boundDevice, true),
        ];
    }

    /** @return array{connected: bool, state: string, code: ?string, message: string, last_heartbeat_at_utc: ?string, max_age_seconds: int} */
    public function assertDesktopReadyForSystemWork(User $actor, Request $request, string $context = 'system_work'): array
    {
        return $this->assertDesktopReady($actor, $request, $context, 'attendance.system_work.blocked');
    }

    public function assertDesktopReadyForAttendance(User $actor, Request $request, string $context = 'attendance_check_in'): array
    {
        return $this->assertDesktopReady($actor, $request, $context, 'attendance.desktop_required.blocked');
    }

    /** @return array{device_id: ?int, exemption_id: ?int} */
    public function assertWorkStartAllowed(User $actor, Request $request, string $context): array
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first(['id']);
        abort_unless($employee !== null, 403, 'An active employee profile is required to start work.');

        $claimedDeviceId = $request->input('desktop_device_id');
        if (is_numeric($claimedDeviceId)) {
            $claimedDevice = DesktopDevice::query()->whereKey((int) $claimedDeviceId)->first(['id', 'employee_id']);
            if ($claimedDevice !== null && (int) $claimedDevice->employee_id !== (int) $employee->getKey()) {
                if (RequestMemo::hasTable('audit_logs')) {
                    $this->audit->record($actor, 'attendance.desktop_required.blocked', 'attendance_session', null, null, [
                        'context' => $context,
                        'error_code' => 'DESKTOP_USER_MISMATCH',
                        'desktop_device_id' => (int) $claimedDevice->getKey(),
                    ], $request->ip());
                }
                throw new HttpResponseException(response()->json([
                    'message' => 'E2V Desktop on this computer is set up for a different employee. Click Connect E2V Desktop to connect it to your account, or sign in with the account it was set up for.',
                    'error_code' => 'DESKTOP_USER_MISMATCH',
                    'desktop_state' => 'user_mismatch',
                ], 409));
            }
        }

        $now = CarbonImmutable::now('UTC');
        $exemption = $this->activeDesktopClockInExemption((int) $employee->getKey(), $now);

        if ($exemption !== null) {
            if (RequestMemo::hasTable('desktop_clock_in_exemption_audit')) {
                DB::table('desktop_clock_in_exemption_audit')->insert([
                    'exemption_id' => $exemption->id,
                    'actor_user_id' => $actor->getKey(),
                    'actor_role' => (string) ($actor->getRoleNames()->first() ?? ''),
                    'action' => 'used',
                    'old_value' => null,
                    'new_value' => json_encode(['context' => $context], JSON_THROW_ON_ERROR),
                    'reason' => 'approved HR desktop pairing exemption',
                    'ip_address' => $request->ip(),
                    'occurred_at_utc' => $now,
                ]);
            }

            return ['device_id' => null, 'exemption_id' => (int) $exemption->id, 'heartbeat_age_seconds' => null, 'last_heartbeat_at_utc' => null];
        }

        $device = $request->attributes->get('desktop.device');
        $ready = $device instanceof DesktopDevice
            ? $this->assertDesktopDeviceReadyForAttendance($actor, $device, $request, $context)
            : $this->assertDesktopReadyForAttendance($actor, $request, $context);

        return [
            'device_id' => (int) $ready['device_id'],
            'exemption_id' => null,
            'heartbeat_age_seconds' => $ready['heartbeat_age_seconds'] ?? null,
            'last_heartbeat_at_utc' => $ready['last_heartbeat_at_utc'] ?? null,
        ];
    }

    public function activeDesktopClockInExemption(int $employeeId, ?CarbonImmutable $at = null): ?object
    {
        if (! RequestMemo::hasTable('desktop_clock_in_exemptions')) {
            return null;
        }
        $instant = ($at ?? CarbonImmutable::now('UTC'))->utc();

        return DB::table('desktop_clock_in_exemptions')->where('employee_id', $employeeId)
            ->where('status', 'approved')->whereNull('revoked_at_utc')
            ->whereNotNull('approved_by_user_id')
            ->where('valid_from_utc', '<=', $instant->format('Y-m-d H:i:s.u'))
            ->where('valid_to_utc', '>', $instant->format('Y-m-d H:i:s.u'))
            ->orderByDesc('id')->first();
    }

    /** @return array{device_id: ?int, heartbeat_at_utc: ?string} */
    public function freshPairedDeviceForEmployee(int $employeeId, ?CarbonImmutable $at = null): ?array
    {
        if (! RequestMemo::hasTable('desktop_devices')) {
            return null;
        }
        $instant = ($at ?? CarbonImmutable::now('UTC'))->utc();
        $device = DesktopDevice::query()->where('employee_id', $employeeId)->where('status', 'active')
            ->whereNotNull('access_token_id')->whereNotNull('credential_expires_at_utc')
            ->where('credential_expires_at_utc', '>', $instant->format('Y-m-d H:i:s.u'))
            ->whereNotNull('last_heartbeat_at_utc')
            ->where('last_heartbeat_at_utc', '>=', $instant->subSeconds($this->heartbeatMaxAgeSeconds())->format('Y-m-d H:i:s.u'))
            ->where('last_heartbeat_at_utc', '<=', $instant->format('Y-m-d H:i:s.u'))
            ->orderByDesc('last_heartbeat_at_utc')->first(['id', 'last_heartbeat_at_utc']);

        return $device === null ? null : [
            'device_id' => (int) $device->getKey(),
            'heartbeat_at_utc' => $device->last_heartbeat_at_utc?->utc()->toIso8601String(),
        ];
    }

    public function pairingRequiredForClockIn(User $actor): bool
    {
        return true;
    }

    /** @return array{connected: bool, state: string, code: ?string, message: string, last_heartbeat_at_utc: ?string, max_age_seconds: int, device_id: int} */
    public function assertDesktopDeviceReadyForAttendance(User $actor, DesktopDevice $device, Request $request, string $context): array
    {
        $now = CarbonImmutable::now('UTC');
        $employee = Employee::query()->where('user_id', $actor->getKey())
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')->first(['id']);
        $code = null;
        $state = 'connected';
        $message = 'E2V Desktop is connected.';
        if ($employee === null || (int) $device->employee_id !== (int) $employee->getKey()) {
            $code = 'DESKTOP_USER_MISMATCH';
            $state = 'user_mismatch';
            $message = 'E2V Desktop on this computer is set up for a different employee. Click Connect E2V Desktop to connect it to your account, or sign in with the account it was set up for.';
        } elseif ($device->status !== 'active' || $device->credential_expires_at_utc === null
            || $device->credential_expires_at_utc->lessThanOrEqualTo($now)) {
            $code = 'DESKTOP_NOT_CONNECTED';
            $state = 'not_connected';
            $message = 'E2V Desktop is not connected anymore. Keep it open and click Connect E2V Desktop in the portal banner, then try again.';
        } elseif ($device->last_heartbeat_at_utc === null
            || $device->last_heartbeat_at_utc->lessThan($now->subSeconds($this->heartbeatMaxAgeSeconds()))
            || $device->last_heartbeat_at_utc->greaterThan($now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30))))) {
            $code = 'DESKTOP_HEARTBEAT_STALE';
            $state = 'stale';
            $message = 'E2V Desktop has not responded for a while. Open it on this computer, wait a few seconds, then try again.';
        }

        if ($code !== null) {
            if (RequestMemo::hasTable('audit_logs')) {
                $this->audit->record($actor, 'attendance.desktop_required.blocked', 'attendance_session', null, null, [
                    'context' => $context,
                    'error_code' => $code,
                    'desktop_state' => $state,
                    'desktop_device_id' => (int) $device->getKey(),
                ], $request->ip());
            }

            throw new HttpResponseException(response()->json([
                'message' => $message,
                'error_code' => $code,
                'desktop_state' => $state,
            ], 409));
        }

        return [
            'connected' => true,
            'state' => 'connected',
            'code' => null,
            'message' => $message,
            'last_heartbeat_at_utc' => $device->last_heartbeat_at_utc?->utc()->toIso8601String(),
            'max_age_seconds' => $this->heartbeatMaxAgeSeconds(),
            'device_id' => (int) $device->getKey(),
            'app_version' => $device->app_version,
            'heartbeat_age_seconds' => $device->last_heartbeat_at_utc === null
                ? null
                : $now->getTimestamp() - $device->last_heartbeat_at_utc->getTimestamp(),
            'bound_to_current_session' => true,
            'another_device_connected' => false,
        ];
    }

    /** @return array{connected: bool, state: string, code: ?string, message: string, last_heartbeat_at_utc: ?string, max_age_seconds: int} */
    private function assertDesktopReady(User $actor, Request $request, string $context, string $auditAction): array
    {
        $status = $this->desktopReadinessStatus($actor, $request);
        if (! $status['connected']) {
            if (RequestMemo::hasTable('audit_logs')) {
                $this->audit->record($actor, $auditAction, 'attendance_session', null, null, [
                    'context' => $context,
                    'error_code' => $status['code'],
                    'desktop_state' => $status['state'],
                ], $request->ip());
            }

            throw new HttpResponseException(response()->json([
                'message' => $status['message'],
                'error_code' => $status['code'],
                'desktop_state' => $status['state'],
            ], 409));
        }

        return $status;
    }

    public function hasLiveDesktopBoundToBrowserSession(User $actor, Request $request): bool
    {
        return $this->desktopReadinessStatus($actor, $request)['connected'];
    }

    /** Browser identity hash for this request/session, if known. */
    private function currentBrowserFingerprintHash(Request $request, ?int $employeeId = null): ?string
    {
        $hash = BrowserIdentity::hashFromRequest($request);
        if ($hash !== null || $employeeId === null || ! $request->hasSession()
            || ! RequestMemo::hasColumn('system_access_sessions', 'browser_fingerprint_hash')) {
            return $hash;
        }
        $stored = DB::table('system_access_sessions')
            ->where('employee_id', $employeeId)
            ->where('session_fingerprint', hash('sha256', $request->session()->getId()))
            ->where('status', 'active')->whereNull('logged_out_at_utc')
            ->value('browser_fingerprint_hash');

        return BrowserIdentity::isHash($stored) ? $stored : null;
    }

    private function browserIdentityMatchesDevice(DesktopDevice $device, ?string $browserFingerprintHash): bool
    {
        $confirmed = $device->getAttribute('last_confirmed_browser_fingerprint_hash');

        return BrowserIdentity::isHash($confirmed)
            && BrowserIdentity::isHash($browserFingerprintHash)
            && hash_equals($confirmed, $browserFingerprintHash);
    }

    /**
     * Locality gate for heartbeat-delivered binding (self-heal and
     * pending-handoff return). Once the locality columns exist, the
     * portal session's browser identity must match the device's last
     * confirmed browser identity; null/mismatch fails closed and the
     * user pairs/connects from that browser (deep-link consume is the
     * locality proof). Pre-migration schemas keep legacy behaviour —
     * the deploy entrypoint migrates before serving.
     */
    private function localityAllowsHeartbeatBinding(DesktopDevice $device, ?string $browserFingerprintHash): bool
    {
        if (! RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')) {
            return true;
        }

        return $this->browserIdentityMatchesDevice($device, $browserFingerprintHash);
    }

    public function pendingHandoffForDevice(DesktopDevice $device): ?string
    {
        $cache = Cache::store('database');
        $encryptedCode = $cache->get($this->pendingHandoffKey((int) $device->getKey()));
        try {
            $code = is_string($encryptedCode) ? Crypt::decryptString($encryptedCode) : null;
        } catch (\Throwable) {
            return null;
        }
        if (! is_string($code) || preg_match('/\A[a-f0-9]{64}\z/D', $code) !== 1) {
            return null;
        }
        $hash = hash('sha256', $code);
        $current = $cache->get($this->currentHandoffKey((int) $device->getKey()));
        $handoff = $cache->get($this->handoffKey($hash));
        try {
            $expiresAt = is_array($handoff) && is_string($handoff['expires_at_utc'] ?? null)
                ? CarbonImmutable::parse($handoff['expires_at_utc'], 'UTC')
                : null;
        } catch (\Throwable) {
            $expiresAt = null;
        }

        if (! (is_string($current) && hash_equals($current, $hash)
            && is_array($handoff)
            && (int) ($handoff['device_id'] ?? 0) === (int) $device->getKey()
            && (int) ($handoff['employee_id'] ?? 0) === (int) $device->employee_id
            && $expiresAt !== null && $expiresAt->greaterThan(CarbonImmutable::now('UTC')))) {
            return null;
        }
        // A handoff issued by browser B must not be delivered via
        // heartbeat to device A on another machine (that was the
        // cross-machine bind). It may only be consumed through the
        // deep link opened on B. Handoffs without a browser hash are
        // pre-locality legacy (expire within the TTL).
        $handoffBrowserHash = $handoff['browser_fingerprint_hash'] ?? null;
        if (BrowserIdentity::isHash($handoffBrowserHash)
            && ! $this->localityAllowsHeartbeatBinding($device, $handoffBrowserHash)) {
            return null;
        }

        return $code;
    }

    /**
     * Self-heal: a paired device heartbeating without a valid binding gets a
     * fresh pending handoff for the employee's active portal session, so the
     * companion re-links on this cycle with no user click. The code only ever
     * travels in the authenticated heartbeat response to the paired device —
     * the same trust as a portal-issued pending handoff. Returns the code to
     * hand to the companion, or null when there is no live portal session to
     * link to. (2026-12-13: a dropped binding previously left the user
     * disconnected until a manual Connect click or the frontend retry.)
     */
    public function ensurePendingHandoffForDevice(DesktopDevice $device, User $actor, CarbonImmutable $now): ?string
    {
        $existing = $this->pendingHandoffForDevice($device);
        if ($existing !== null) {
            return $existing;
        }
        if (! $actor->canCompleteAuthentication() || ! $this->isEligibleForDesktopAccess($actor, $now)) {
            return null;
        }
        $employee = Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first();
        if ($employee === null || (int) $device->employee_id !== (int) $employee->getKey()) {
            return null;
        }

        $lifetimeSeconds = max(60, (int) config('session.lifetime', 120) * 60);
        $accessSession = DB::table('system_access_sessions')
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->where('updated_at', '>=', $now->subSeconds($lifetimeSeconds)->format('Y-m-d H:i:s.u'))
            ->orderByDesc('updated_at')
            ->first(['id', 'logged_in_at_utc', 'session_fingerprint',
                ...(RequestMemo::hasColumn('system_access_sessions', 'browser_fingerprint_hash')
                    ? ['browser_fingerprint_hash'] : [])]);
        if ($accessSession === null
            || ! $this->withinMaximumSessionDuration($accessSession->logged_in_at_utc, $now)
            || ! $this->isLiveBrowserSession((int) $actor->getKey(), (string) $accessSession->session_fingerprint, $now)) {
            return null;
        }

        // Locality gate (2026-12-14 cross-machine incident): self-heal
        // must NOT bind this device to a portal session from a
        // different browser/machine. Same-browser re-login (identity
        // hash matches the device's last confirmed hash) self-heals;
        // anything else stays pending until the user pairs/connects
        // from that browser and the deep link is consumed there.
        $browserFingerprintHash = $accessSession->browser_fingerprint_hash ?? null;
        if (! $this->localityAllowsHeartbeatBinding($device, is_string($browserFingerprintHash) ? $browserFingerprintHash : null)) {
            Log::info('desktop.session_handoff.self_heal_blocked_cross_browser', [
                'device_id' => (int) $device->getKey(),
                'employee_id' => (int) $employee->getKey(),
                'system_access_session_id' => (int) $accessSession->id,
            ]);

            return null;
        }

        $cache = Cache::store('database');
        $previousBinding = $cache->get($this->activeSessionKey((int) $device->getKey()));
        if (is_array($previousBinding) && ($previousBinding['confirmed'] ?? false) === true
            && (int) ($previousBinding['employee_id'] ?? 0) === (int) $employee->getKey()) {
            // A confirmed binding exists but this heartbeat could not
            // validate it (transient liveness/eligibility/DB failure under
            // load). Overwriting it with an unconfirmed self-heal binding
            // turned that transient flip into a real disconnect until the
            // companion consumed the new handoff — and if that consume
            // also raced the slow DB, browser_session_active stayed false
            // with a valid portal session (2026-12-14). Preserve the
            // confirmed binding while its portal session is still active;
            // the next heartbeat revalidates it. Only a binding whose
            // session is actually closed may be replaced by self-heal.
            $boundSessionStillActive = DB::table('system_access_sessions')
                ->where('id', (int) ($previousBinding['system_access_session_id'] ?? 0))
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNull('logged_out_at_utc')
                ->exists();
            if ($boundSessionStillActive) {
                return null;
            }
        }
        $workspaceRoleId = is_array($previousBinding) ? (int) ($previousBinding['workspace_role_id'] ?? 0) : 0;
        if ($workspaceRoleId < 1
            || ! $actor->roles()->whereKey($workspaceRoleId)->where('roles.guard_name', 'web')->exists()) {
            $workspaceRoleId = (int) ($actor->roles()->where('roles.guard_name', 'web')->orderBy('roles.id')->value('roles.id') ?? 0);
        }
        if ($workspaceRoleId < 1) {
            return null;
        }

        $mfaConfirmedAt = $actor->two_factor_confirmed_at?->utc()->format('Y-m-d H:i:s.u');
        $mfaSecretDigest = $mfaConfirmedAt !== null
            ? hash('sha256', (string) $actor->two_factor_secret)
            : null;
        $ttl = $this->handoffTtlSeconds();
        $expiresAt = $now->addSeconds($ttl);
        $handoffCode = bin2hex(random_bytes(32));
        $handoffHash = hash('sha256', $handoffCode);
        $sessionRef = $this->accessSessions->sessionReference((int) $employee->getKey(), (int) $accessSession->id);

        $issued = $cache->lock($this->deviceLockKey((int) $device->getKey()), 5)->block(3, function () use (
            $cache, $device, $employee, $accessSession, $handoffCode, $handoffHash,
            $sessionRef, $workspaceRoleId, $mfaConfirmedAt, $mfaSecretDigest, $expiresAt, $ttl,
            $browserFingerprintHash,
        ): ?string {
            // Another heartbeat may have issued (or linked) while we waited.
            $pending = $this->pendingHandoffForDevice($device);
            if ($pending !== null) {
                return $pending;
            }
            $binding = $cache->get($this->activeSessionKey((int) $device->getKey()));
            if (is_array($binding) && ($binding['confirmed'] ?? false) === true
                && (int) ($binding['system_access_session_id'] ?? 0) === (int) $accessSession->id) {
                return null; // Already linked to this session; nothing to heal.
            }
            $cache->put($this->handoffKey($handoffHash), [
                'device_id' => (int) $device->getKey(),
                'employee_id' => (int) $employee->getKey(),
                'system_access_session_id' => (int) $accessSession->id,
                'session_ref' => $sessionRef,
                'workspace_role_id' => $workspaceRoleId,
                'mfa_confirmed_at_utc' => $mfaConfirmedAt,
                'mfa_secret_digest' => $mfaSecretDigest,
                'browser_fingerprint_hash' => $browserFingerprintHash,
                'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            ], $ttl);
            $cache->put($this->currentHandoffKey((int) $device->getKey()), $handoffHash, $ttl);
            $cache->put($this->pendingHandoffKey((int) $device->getKey()), Crypt::encryptString($handoffCode), $ttl);
            $cache->put($this->activeSessionKey((int) $device->getKey()), [
                'system_access_session_id' => (int) $accessSession->id,
                'employee_id' => (int) $employee->getKey(),
                'user_id' => (int) $employee->user_id,
                'workspace_role_id' => $workspaceRoleId,
                'mfa_confirmed_at_utc' => $mfaConfirmedAt,
                'mfa_secret_digest' => $mfaSecretDigest,
                'browser_fingerprint_hash' => $browserFingerprintHash,
                'confirmed' => false,
            ], $this->sessionBindingTtl($accessSession->logged_in_at_utc));

            return $handoffCode;
        });

        if (is_string($issued) && $issued === $handoffCode) {
            try {
                $this->audit->record($actor, 'desktop.session_handoff.auto_issued', 'desktop_device', (int) $device->getKey(), null, [
                    'employee_id' => (int) $employee->getKey(),
                    'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
                ]);
            } catch (\Throwable) {
                // Handoff security does not depend on audit storage availability.
            }
        }

        return $issued;
    }

    /** @return array<string, mixed> */
    public function issue(User $actor, Request $request, ?int $deviceId = null): array
    {
        abort_unless($actor->canCompleteAuthentication(), 401);
        abort_unless($this->isEligibleForDesktopAccess($actor, CarbonImmutable::now('UTC')), 403);
        $mfaConfirmedAt = $actor->two_factor_confirmed_at?->utc()->format('Y-m-d H:i:s.u');
        if ($mfaConfirmedAt !== null && (! $request->hasSession()
            || ! app(MfaSessionVerifier::class)->matches($actor, $request->session()->get('auth.mfa_verified')))) {
            abort(401);
        }
        $workspaces = app(WorkspaceContext::class);
        $workspace = $workspaces->activeWorkspace($request, $actor);
        if ($workspace === null && ! $workspaces->hasInvalidatedWorkspace($request, $actor)) {
            $workspaces->initialize($request, $actor);
            $workspace = $workspaces->activeWorkspace($request, $actor);
        }
        $workspaceRoleId = $workspace['id'] ?? null;
        abort_if($workspaceRoleId === null || ! $actor->roles()->whereKey($workspaceRoleId)
            ->where('roles.guard_name', 'web')->exists(), 409, 'Choose your workspace first, then click Connect E2V Desktop again.');
        $employee = Employee::query()
            ->where('user_id', $actor->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first();
        abort_if($employee === null, 403);

        $accessSession = $this->accessSessions->touchActiveSession($actor, $request);
        if ($accessSession === null) {
            throw new ConflictHttpException('Your portal sign-in is no longer active. Sign in again, then click Connect E2V Desktop.');
        }

        $now = CarbonImmutable::now('UTC');
        $devices = DesktopDevice::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->orderBy('id')
            ->get(['id', 'device_name']);

        if ($devices->isEmpty()) {
            return ['status' => 'not_paired', 'devices' => []];
        }
        $readiness = $this->desktopReadinessStatus($actor, $request);
        if ($readiness['connected']
            && ($deviceId === null || (int) ($readiness['device_id'] ?? 0) === $deviceId)) {
            return ['status' => 'connected', 'device_id' => (int) $readiness['device_id'], 'devices' => []];
        }
        if ($deviceId === null && $devices->count() > 1) {
            return [
                'status' => 'device_selection_required',
                'devices' => $devices->map(static fn (DesktopDevice $device): array => [
                    'id' => (int) $device->getKey(),
                    'name' => $device->device_name.' (Device '.$device->getKey().')',
                ])->all(),
            ];
        }

        $device = $deviceId === null ? $devices->first() : $devices->firstWhere('id', $deviceId);
        if ($device === null) {
            // A browser may remember a device that has since been revoked. Treat
            // that stale selection as a recovery state instead of returning 404
            // and leaving the portal stuck in an endless reconnect loop. Looking
            // up a stale selection must not revoke a different live binding.

            return [
                'status' => 'device_selection_required',
                'devices' => $devices->map(static fn (DesktopDevice $activeDevice): array => [
                    'id' => (int) $activeDevice->getKey(),
                    'name' => $activeDevice->device_name.' (Device '.$activeDevice->getKey().')',
                ])->all(),
            ];
        }

        // A confirmed link to THIS browser session already exists: never
        // destroy it to issue a redundant handoff. Readiness can read false
        // transiently (a heartbeat a few seconds stale); clearing here used
        // to disconnect a working companion (2026-12-13).
        $existingBinding = Cache::store('database')->get($this->activeSessionKey((int) $device->getKey()));
        if (is_array($existingBinding)
            && ($existingBinding['confirmed'] ?? false) === true
            && (int) ($existingBinding['system_access_session_id'] ?? 0) === (int) $accessSession['system_access_session_id']
            && (int) ($existingBinding['employee_id'] ?? 0) === (int) $employee->getKey()) {
            return ['status' => 'connected', 'device_id' => (int) $device->getKey(), 'devices' => []];
        }

        $ttl = $this->handoffTtlSeconds();
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $now->addSeconds($ttl);
        $handoffCode = bin2hex(random_bytes(32));
        $handoffHash = hash('sha256', $handoffCode);
        $sessionRef = $this->accessSessions->sessionReference((int) $employee->getKey(), $accessSession['system_access_session_id']);
        $systemSession = DB::table('system_access_sessions')
            ->where('id', $accessSession['system_access_session_id'])
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->first(['logged_in_at_utc']);
        if ($systemSession === null || ! $this->withinMaximumSessionDuration($systemSession->logged_in_at_utc, $now)) {
            throw new ConflictHttpException('Your portal sign-in has expired. Sign in again, then click Connect E2V Desktop.');
        }

        // Browser identity of the issuing browser: consuming this
        // handoff via the deep link on that machine confirms it as
        // the device's last confirmed browser (locality proof).
        $browserFingerprintHash = $this->currentBrowserFingerprintHash($request, (int) $employee->getKey());
        $mfaProof = $request->session()->get('auth.mfa_verified');
        $mfaSecretDigest = $mfaConfirmedAt !== null && is_array($mfaProof) && is_string($mfaProof['secret_digest'] ?? null)
            ? $mfaProof['secret_digest']
            : null;
        $cache = Cache::store('database');

        $cache->lock($this->employeeLockKey((int) $employee->getKey()), 30)->block(5, function () use (
            $cache,
            $device,
            $employee,
            $accessSession,
            $handoffCode,
            $handoffHash,
            $sessionRef,
            $workspaceRoleId,
            $mfaConfirmedAt,
            $mfaSecretDigest,
            $systemSession,
            $expiresAt,
            $ttl,
            $actor,
            $request,
            $browserFingerprintHash,
        ): void {
            $activeSessionId = $this->accessSessions->activeSessionIdForEmployee((int) $employee->getKey(), $request);
            if ($activeSessionId === null
                || $activeSessionId !== (int) $accessSession['system_access_session_id']) {
                throw new ConflictHttpException('You signed in again in another browser, so this sign-in was replaced. Sign in again here, then click Connect E2V Desktop.');
            }

            $currentSystemSession = DB::table('system_access_sessions')
                ->where('id', $activeSessionId)
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNull('logged_out_at_utc')
                ->first(['logged_in_at_utc']);
            $currentDevice = DesktopDevice::query()
                ->whereKey($device->getKey())
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNotNull('access_token_id')
                ->where('credential_expires_at_utc', '>', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'))
                ->exists();
            $lockedAt = CarbonImmutable::now('UTC');
            if ($currentSystemSession === null
                || ! $currentDevice
                || ! $this->withinMaximumSessionDuration($currentSystemSession->logged_in_at_utc, $lockedAt)) {
                throw new ConflictHttpException('This connection is no longer active. Refresh the page, sign in again if asked, then click Connect E2V Desktop.');
            }

            $this->clearEmployeeHandoffs((int) $employee->getKey());
            $cache->lock($this->deviceLockKey((int) $device->getKey()), 5)->block(3, function () use (
                $cache,
                $device,
                $employee,
                $accessSession,
                $handoffCode,
                $handoffHash,
                $sessionRef,
                $workspaceRoleId,
                $mfaConfirmedAt,
                $mfaSecretDigest,
                $systemSession,
                $expiresAt,
                $ttl,
                $browserFingerprintHash,
            ): void {
                $cache->put($this->handoffKey($handoffHash), [
                    'device_id' => (int) $device->getKey(),
                    'employee_id' => (int) $employee->getKey(),
                    'system_access_session_id' => $accessSession['system_access_session_id'],
                    'session_ref' => $sessionRef,
                    'workspace_role_id' => (int) $workspaceRoleId,
                    'mfa_confirmed_at_utc' => $mfaConfirmedAt,
                    'mfa_secret_digest' => $mfaSecretDigest,
                    'browser_fingerprint_hash' => $browserFingerprintHash,
                    'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
                ], $ttl);
                $cache->put($this->currentHandoffKey((int) $device->getKey()), $handoffHash, $ttl);
                $cache->put($this->pendingHandoffKey((int) $device->getKey()), Crypt::encryptString($handoffCode), $ttl);
                $cache->put(
                    $this->activeSessionKey((int) $device->getKey()),
                    [
                        'system_access_session_id' => $accessSession['system_access_session_id'],
                        'employee_id' => (int) $employee->getKey(),
                        'user_id' => (int) $employee->user_id,
                        'workspace_role_id' => (int) $workspaceRoleId,
                        'mfa_confirmed_at_utc' => $mfaConfirmedAt,
                        'mfa_secret_digest' => $mfaSecretDigest,
                        'browser_fingerprint_hash' => $browserFingerprintHash,
                        'confirmed' => false,
                    ],
                    $this->sessionBindingTtl($systemSession->logged_in_at_utc),
                );
            });
        });

        try {
            $this->audit->record($actor, 'desktop.session_handoff.issued', 'desktop_device', (int) $device->getKey(), null, [
                'employee_id' => (int) $employee->getKey(),
                'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            ]);
        } catch (\Throwable) {
            // Handoff security does not depend on audit storage availability.
        }

        return [
            'status' => 'launch_ready',
            'device_id' => (int) $device->getKey(),
            'launch_url' => 'eevworkforce://session/start?handoff='.$handoffCode,
            'session_ref' => $sessionRef,
            'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /** @param array{handoff_code: string} $data
     * @return array{device_id: int, employee_id: int, system_access_session_id: int, session_ref: string, workspace_role_id: int, server_now_utc: string}
     */
    public function consume(User $actor, DesktopDevice $device, array $data, int $accessTokenId): array
    {
        $handoffCode = strtolower($data['handoff_code']);
        $handoffHash = hash('sha256', $handoffCode);
        $cache = Cache::store('database');
        $result = $cache->lock($this->deviceLockKey((int) $device->getKey()), 5)->block(3, function () use (
            $cache,
            $actor,
            $device,
            $accessTokenId,
            $handoffHash,
        ): ?array {
            $receipt = $cache->get($this->consumedHandoffKey($handoffHash));
            $receiptResult = is_array($receipt) ? ($receipt['result'] ?? null) : null;
            if (is_array($receiptResult)
                && (int) ($receipt['device_id'] ?? 0) === (int) $device->getKey()
                && (int) ($receipt['employee_id'] ?? 0) === (int) $device->employee_id
                && (int) ($receipt['access_token_id'] ?? 0) === $accessTokenId
                && (int) ($device->employee?->user_id ?? 0) === (int) $actor->getKey()
                && $this->isBoundSessionActive(
                    (int) $device->getKey(),
                    (int) $device->employee_id,
                    (int) ($receiptResult['system_access_session_id'] ?? 0),
                    CarbonImmutable::now('UTC'),
                )) {
                return $receiptResult;
            }

            $handoff = $cache->get($this->handoffKey($handoffHash));
            $currentHash = $cache->get($this->currentHandoffKey((int) $device->getKey()));

            if (! is_array($handoff)
                || ! is_string($currentHash)
                || ! hash_equals($currentHash, $handoffHash)
                || (int) ($handoff['device_id'] ?? 0) !== (int) $device->getKey()
                || (int) ($handoff['employee_id'] ?? 0) !== (int) $device->employee_id
                || (int) ($handoff['employee_id'] ?? 0) !== (int) $device->employee?->getKey()
                || (int) ($device->employee?->user_id ?? 0) !== (int) $actor->getKey()
                || (int) $device->access_token_id !== $accessTokenId
                || $device->status !== 'active'
                || ! $actor->canCompleteAuthentication()
                || ! $this->isEligibleForDesktopAccess($actor, CarbonImmutable::now('UTC'))
                || CarbonImmutable::parse((string) ($handoff['expires_at_utc'] ?? ''), 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))
            ) {
                Log::warning('desktop.session_handoff.rejected', [
                    'stage' => 'token',
                    'handoff_missing' => ! is_array($handoff),
                    'current_hash_missing' => ! is_string($currentHash),
                    'current_hash_mismatch' => is_string($currentHash) && ! hash_equals($currentHash, $handoffHash),
                    'device_mismatch' => is_array($handoff) && (int) ($handoff['device_id'] ?? 0) !== (int) $device->getKey(),
                    'token_mismatch' => (int) $device->access_token_id !== $accessTokenId,
                ]);
                return null;
            }

            $employee = Employee::query()
                ->whereKey((int) $handoff['employee_id'])
                ->where('status', 'active')
                ->whereNull('archived_at')
                ->whereNull('employment_ended_at')
                ->first();
            $currentUser = User::query()->find((int) $actor->getKey());
            $accessSessionId = (int) ($handoff['system_access_session_id'] ?? 0);
            $accessSession = DB::table('system_access_sessions')
                ->where('id', $accessSessionId)
                ->where('employee_id', (int) $handoff['employee_id'])
                ->where('status', 'active')
                ->whereNull('logged_out_at_utc')
                ->first(['logged_in_at_utc', 'session_fingerprint']);

            $currentMfaConfirmedAt = $currentUser?->two_factor_confirmed_at?->utc()->format('Y-m-d H:i:s.u');
            $workspaceRoleId = (int) ($handoff['workspace_role_id'] ?? 0);
            $activeBinding = $cache->get($this->activeSessionKey((int) $device->getKey()));
            if ($employee === null || $currentUser === null || ! $currentUser->canCompleteAuthentication()
                || ! $this->isEligibleForDesktopAccess($currentUser, CarbonImmutable::now('UTC'))
                || $currentMfaConfirmedAt !== ($handoff['mfa_confirmed_at_utc'] ?? null)
                || ! $this->mfaSnapshotMatches($currentUser, $handoff['mfa_secret_digest'] ?? null)
                || $accessSession === null
                || ! is_array($activeBinding)
                || (int) ($activeBinding['system_access_session_id'] ?? 0) !== $accessSessionId
                || (int) ($activeBinding['employee_id'] ?? 0) !== (int) $employee->getKey()
                || (int) ($activeBinding['user_id'] ?? 0) !== (int) $currentUser->getKey()
                || (int) ($activeBinding['workspace_role_id'] ?? 0) !== $workspaceRoleId
                || ! $currentUser->roles()->whereKey($workspaceRoleId)->where('roles.guard_name', 'web')->exists()
                || ($activeBinding['mfa_confirmed_at_utc'] ?? null) !== $currentMfaConfirmedAt
                || ($activeBinding['mfa_secret_digest'] ?? null) !== ($handoff['mfa_secret_digest'] ?? null)
                || ! $this->isLiveBrowserSession((int) $currentUser->getKey(), (string) $accessSession->session_fingerprint, CarbonImmutable::now('UTC'))
                || ! $this->withinMaximumSessionDuration($accessSession->logged_in_at_utc, CarbonImmutable::now('UTC'))
                || ! is_string($handoff['session_ref'] ?? null)
                || ! hash_equals(
                    $this->accessSessions->sessionReference((int) $employee->getKey(), $accessSessionId),
                    $handoff['session_ref'],
                )) {
                Log::warning('desktop.session_handoff.rejected', [
                    'stage' => 'session',
                    'employee_missing' => $employee === null,
                    'access_session_missing' => $accessSession === null,
                    'binding_missing' => ! is_array($activeBinding),
                    'binding_session_mismatch' => is_array($activeBinding) && (int) ($activeBinding['system_access_session_id'] ?? 0) !== $accessSessionId,
                    'mfa_mismatch' => $currentMfaConfirmedAt !== ($handoff['mfa_confirmed_at_utc'] ?? null),
                    'browser_session_inactive' => $accessSession !== null && ! $this->isLiveBrowserSession((int) ($currentUser?->getKey() ?? 0), (string) $accessSession->session_fingerprint, CarbonImmutable::now('UTC')),
                    'max_session_duration' => $accessSession !== null && ! $this->withinMaximumSessionDuration($accessSession->logged_in_at_utc, CarbonImmutable::now('UTC')),
                ]);
                return null;
            }

            $cache->forget($this->handoffKey($handoffHash));
            $cache->forget($this->currentHandoffKey((int) $device->getKey()));
            $cache->forget($this->pendingHandoffKey((int) $device->getKey()));
            $cache->put($this->activeSessionKey((int) $device->getKey()), [
                ...$activeBinding,
                'confirmed' => true,
            ], $this->sessionBindingTtl($accessSession->logged_in_at_utc));

            // Locality proof: the companion consumed a code issued by
            // this browser (deep link opened on this machine, or a
            // same-browser self-heal). Confirm that browser identity
            // as the device's home browser for future self-heal.
            $confirmedBrowserHash = $handoff['browser_fingerprint_hash']
                ?? $activeBinding['browser_fingerprint_hash'] ?? null;
            if (BrowserIdentity::isHash($confirmedBrowserHash)
                && RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')) {
                DesktopDevice::query()->whereKey($device->getKey())->update([
                    'last_confirmed_browser_fingerprint_hash' => $confirmedBrowserHash,
                ]);
            }

            $consumeResult = [
                'device_id' => (int) $device->getKey(),
                'employee_id' => (int) $employee->getKey(),
                'system_access_session_id' => $accessSessionId,
                'session_ref' => $handoff['session_ref'],
                'workspace_role_id' => $workspaceRoleId,
                'server_now_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            ];
            $cache->put($this->consumedHandoffKey($handoffHash), [
                'device_id' => (int) $device->getKey(),
                'employee_id' => (int) $employee->getKey(),
                'access_token_id' => $accessTokenId,
                'result' => $consumeResult,
            ], 120);

            return $consumeResult;
        });

        if ($result === null) {
            throw ValidationException::withMessages(['handoff_code' => 'This connect link is no longer valid or was already used. Click Connect E2V Desktop in the portal again — a fresh link is created automatically.']);
        }

        try {
            $this->audit->record($actor, 'desktop.session_handoff.consumed', 'desktop_device', (int) $device->getKey(), null, [
                'employee_id' => $result['employee_id'],
            ]);
        } catch (\Throwable) {
            // Handoff security does not depend on audit storage availability.
        }

        return $result;
    }

    public function isBoundSessionActive(int $deviceId, int $employeeId, int $accessSessionId, CarbonImmutable $now): bool
    {
        $cache = Cache::store('database');
        $binding = $cache->get($this->activeSessionKey($deviceId));
        if (! is_array($binding)
            || ($binding['confirmed'] ?? true) !== true
            || (int) ($binding['system_access_session_id'] ?? 0) !== $accessSessionId
            || (int) ($binding['employee_id'] ?? 0) !== $employeeId) {
            return false;
        }

        $accessSession = DB::table('system_access_sessions')
            ->where('id', $accessSessionId)
            ->where('employee_id', $employeeId)
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->first(['logged_in_at_utc', 'session_fingerprint']);
        $employee = Employee::query()->whereKey($employeeId)->where('status', 'active')
            ->whereNull('archived_at')->whereNull('employment_ended_at')->first(['id', 'user_id']);
        $user = $employee === null ? null : User::query()->find((int) $employee->user_id);
        if ($accessSession === null || $employee === null || $user === null
            || ! $user->canCompleteAuthentication()
            || ! $this->isEligibleForDesktopAccess($user, $now)
            || (int) ($binding['user_id'] ?? 0) !== (int) $user->getKey()
            || ! $this->mfaSnapshotMatches($user, $binding['mfa_secret_digest'] ?? null)
            || ($binding['mfa_confirmed_at_utc'] ?? null) !== $user->two_factor_confirmed_at?->utc()->format('Y-m-d H:i:s.u')
            || ! $this->withinMaximumSessionDuration($accessSession->logged_in_at_utc, $now)
            || ! $user->roles()->whereKey((int) ($binding['workspace_role_id'] ?? 0))
                ->where('roles.guard_name', 'web')->exists()
            || ! $this->isLiveBrowserSession((int) $user->getKey(), (string) $accessSession->session_fingerprint, $now)) {
            // Pure read: a validation check must NEVER destroy the binding.
            // Deleting it here turned every transient failure (stale pulse,
            // clock skew, a race with re-login) into a permanent disconnect
            // with no recovery (2026-12-13). The binding is only replaced
            // by a fresh issue/consume or cleared on logout/revoke.
            return false;
        }

        return true;
    }

    public function isEligibleForDesktopAccess(User $actor, CarbonImmutable $now): bool
    {
        $user = User::query()->with('employee')->find((int) $actor->getKey());
        if ($user === null || ! $user->canCompleteAuthentication() || $user->employee === null) {
            return false;
        }

        $stage = app(EmployeeOnboardingService::class)->stage($user);
        if (! in_array($stage, ['not_required', 'approved'], true)) {
            return false;
        }

        $joiningDate = $user->employee->employment_started_at?->toDateString();
        $businessDate = $now->setTimezone((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();

        return $joiningDate === null || $joiningDate <= $businessDate;
    }

    public function activeSystemAccessSessionId(DesktopDevice $device, User $actor, CarbonImmutable $now, ?Request $request = null): ?int
    {
        $request ??= request();
        $binding = Cache::store('database')->get($this->activeSessionKey((int) $device->getKey()));
        // The binding is tied to the person + browser session, not to the
        // dashboard view: session, employee, user, MFA snapshot, role
        // membership, eligibility and liveness are all validated by
        // isBoundSessionActive above. The workspace role is only a view
        // preference, so a dual-role user (Employee + Team Leader) must
        // stay connected when they switch views. (2026-12-13: the old
        // workspace_role_id equality check here made the portal loop
        // "Connecting..." forever for dual-role users.)
        if (! is_array($binding)
            || (int) ($binding['employee_id'] ?? 0) !== (int) $device->employee_id
            || (int) ($binding['user_id'] ?? 0) !== (int) $actor->getKey()) {
            return null;
        }
        $sessionId = (int) ($binding['system_access_session_id'] ?? 0);

        return $sessionId > 0 && $this->isBoundSessionActive(
            (int) $device->getKey(), (int) $device->employee_id, $sessionId, $now,
        ) ? $sessionId : null;
    }

    public function activeWorkspaceRoleIdForDevice(DesktopDevice $device, User $actor, CarbonImmutable $now): ?int
    {
        $binding = Cache::store('database')->get($this->activeSessionKey((int) $device->getKey()));
        if (! is_array($binding)
            || (int) ($binding['employee_id'] ?? 0) !== (int) $device->employee_id
            || (int) ($binding['user_id'] ?? 0) !== (int) $actor->getKey()) {
            return null;
        }
        $roleId = (int) ($binding['workspace_role_id'] ?? 0);
        $sessionId = (int) ($binding['system_access_session_id'] ?? 0);

        return $roleId > 0 && $sessionId > 0 && $this->isBoundSessionActive(
            (int) $device->getKey(), (int) $device->employee_id, $sessionId, $now,
        ) ? $roleId : null;
    }

    public function clearBindingsForAccessSession(int $employeeId, int $accessSessionId): void
    {
        if (! RequestMemo::hasTable('desktop_devices')) {
            return;
        }

        DesktopDevice::query()->where('employee_id', $employeeId)->orderBy('id')->pluck('id')
            ->each(fn ($deviceId) => $this->clearDeviceBinding((int) $deviceId, $accessSessionId));
    }

    /** @param list<int>|null $onlyAccessSessionIds */
    public function revokeEmployeeHandoffs(int $employeeId, ?array $onlyAccessSessionIds = null): void
    {
        $cache = Cache::store('database');
        $cache->lock($this->employeeLockKey($employeeId), 30)->block(5, function () use ($employeeId, $onlyAccessSessionIds): void {
            $this->clearEmployeeHandoffs($employeeId, $onlyAccessSessionIds);
        });
    }

    /** @param list<int>|null $onlyAccessSessionIds */
    private function clearEmployeeHandoffs(int $employeeId, ?array $onlyAccessSessionIds = null): void
    {
        $cache = Cache::store('database');
        DesktopDevice::query()->where('employee_id', $employeeId)->where('status', 'active')->orderBy('id')->pluck('id')
            ->each(function ($deviceId) use ($cache, $employeeId, $onlyAccessSessionIds): void {
                $deviceId = (int) $deviceId;
                $cache->lock($this->deviceLockKey($deviceId), 5)->block(3, function () use ($cache, $deviceId, $employeeId, $onlyAccessSessionIds): void {
                    $bindingKey = $this->activeSessionKey($deviceId);
                    $binding = $cache->get($bindingKey);
                    if ($onlyAccessSessionIds !== null
                        && (! is_array($binding)
                            || ! in_array((int) ($binding['system_access_session_id'] ?? 0), $onlyAccessSessionIds, true))) {
                        return;
                    }
                    if ($onlyAccessSessionIds === null
                        && is_array($binding) && ($binding['confirmed'] ?? false) === true) {
                        // Issuing a handoff for one device must not destroy a
                        // confirmed binding on another device (or a confirmed
                        // binding that merely read stale a moment ago). The
                        // target device's binding is replaced explicitly by
                        // issue() under the device lock; session-scoped
                        // revocation (logout/replaced login) passes
                        // $onlyAccessSessionIds and still clears.
                        $currentKey = $this->currentHandoffKey($deviceId);
                        $currentHash = $cache->get($currentKey);
                        if (is_string($currentHash) && preg_match('/\A[a-f0-9]{64}\z/D', $currentHash) === 1) {
                            $cache->forget($this->handoffKey($currentHash));
                        }
                        $cache->forget($currentKey);
                        $cache->forget($this->pendingHandoffKey($deviceId));

                        return;
                    }

                    $currentKey = $this->currentHandoffKey($deviceId);
                    $currentHash = $cache->get($currentKey);
                    if (is_string($currentHash) && preg_match('/\A[a-f0-9]{64}\z/D', $currentHash) === 1) {
                        $cache->forget($this->handoffKey($currentHash));
                    }
                    $cache->forget($currentKey);
                    $cache->forget($this->pendingHandoffKey($deviceId));
                    if (is_array($binding)) {
                        // Every binding deletion is logged with its context so
                        // a disconnect is never a mystery again (2026-12-13).
                        Log::info('desktop.binding.cleared', [
                            'via' => 'clear_employee_handoffs',
                            'device_id' => $deviceId,
                            'employee_id' => $employeeId,
                            'system_access_session_id' => (int) ($binding['system_access_session_id'] ?? 0),
                            'confirmed' => ($binding['confirmed'] ?? false) === true,
                        ]);
                    }
                    $cache->forget($bindingKey);
                });
            });
    }

    public function clearDeviceBinding(int $deviceId, int $accessSessionId): void
    {
        $cache = Cache::store('database');
        $key = $this->activeSessionKey($deviceId);
        $binding = $cache->get($key);
        if (is_array($binding) && (int) ($binding['system_access_session_id'] ?? 0) === $accessSessionId) {
            Log::info('desktop.binding.cleared', [
                'via' => 'clear_device_binding',
                'device_id' => $deviceId,
                'system_access_session_id' => $accessSessionId,
                'confirmed' => ($binding['confirmed'] ?? false) === true,
            ]);
            $cache->forget($key);
        }
    }

    public function clearDeviceBindingForDevice(int $deviceId): void
    {
        $cache = Cache::store('database');
        $key = $this->activeSessionKey($deviceId);
        $binding = $cache->get($key);
        if (is_array($binding)) {
            Log::info('desktop.binding.cleared', [
                'via' => 'clear_device_binding_for_device',
                'device_id' => $deviceId,
                'system_access_session_id' => (int) ($binding['system_access_session_id'] ?? 0),
                'confirmed' => ($binding['confirmed'] ?? false) === true,
            ]);
        }
        $cache->forget($key);
    }

    public function clearConfirmedDeviceBindingForDevice(int $deviceId): void
    {
        $cache = Cache::store('database');
        $cache->lock($this->deviceLockKey($deviceId), 5)->block(3, function () use ($cache, $deviceId): void {
            $key = $this->activeSessionKey($deviceId);
            $binding = $cache->get($key);
            if (is_array($binding) && ($binding['confirmed'] ?? false) === true) {
                Log::info('desktop.binding.cleared', [
                    'via' => 'clear_confirmed_device_binding',
                    'device_id' => $deviceId,
                    'system_access_session_id' => (int) ($binding['system_access_session_id'] ?? 0),
                    'confirmed' => true,
                ]);
                $cache->forget($key);
            }
        });
    }

    private function isLiveBrowserSession(int $userId, string $fingerprint, CarbonImmutable $now): bool
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $fingerprint)) {
            return false;
        }

        // Liveness is read from the app's own system_access_sessions row, whose
        // updated_at is refreshed by the portal's session-pulse (~every 60s
        // while the portal is open). Do NOT read the Laravel `sessions` table
        // here: with SESSION_DRIVER=file (Render, since 2026-12-13 12:26 IST)
        // that table is never written, so its last_activity froze at
        // 06:56:16 UTC and every handoff consume failed with
        // browser_session_inactive even while the portal was open and pulsing.
        $lifetimeSeconds = max(60, (int) config('session.lifetime', 120) * 60);
        $nowSeconds = $now->getTimestamp();
        $minimumActivity = $nowSeconds - $lifetimeSeconds;
        $maximumActivity = $nowSeconds + max(0, (int) config('desktop.maximum_future_skew_seconds', 30));

        try {
            $row = DB::table('system_access_sessions')
                ->join('employees', 'employees.id', '=', 'system_access_sessions.employee_id')
                ->where('employees.user_id', $userId)
                ->where('system_access_sessions.session_fingerprint', $fingerprint)
                ->where('system_access_sessions.status', 'active')
                ->whereNull('system_access_sessions.logged_out_at_utc')
                ->first(['system_access_sessions.updated_at']);
        } catch (\Throwable) {
            return false;
        }

        if ($row === null || $row->updated_at === null) {
            return false;
        }

        try {
            $activitySeconds = CarbonImmutable::parse($row->updated_at, 'UTC')->getTimestamp();
        } catch (\Throwable) {
            return false;
        }

        return $activitySeconds >= $minimumActivity && $activitySeconds <= $maximumActivity;
    }

    private function withinMaximumSessionDuration(mixed $loggedInAt, CarbonImmutable $now): bool
    {
        try {
            $startedAt = CarbonImmutable::parse($loggedInAt, 'UTC')->utc();
        } catch (\Throwable) {
            return false;
        }

        $maximumSeconds = max(3600, min(86400, (int) config('desktop.maximum_browser_session_hours', 12) * 3600));

        return ! $startedAt->greaterThan($now) && $now->getTimestamp() - $startedAt->getTimestamp() < $maximumSeconds;
    }

    private function mfaSnapshotMatches(User $user, ?string $secretDigest): bool
    {
        if ($user->two_factor_confirmed_at === null) {
            return $secretDigest === null;
        }

        return is_string($secretDigest)
            && hash_equals($secretDigest, hash('sha256', (string) $user->two_factor_secret));
    }

    private function sessionBindingTtl(mixed $loggedInAt): int
    {
        $startedAt = CarbonImmutable::parse($loggedInAt, 'UTC');
        $maximumSeconds = max(3600, min(86400, (int) config('desktop.maximum_browser_session_hours', 12) * 3600));

        return max(1, $startedAt->getTimestamp() + $maximumSeconds - CarbonImmutable::now('UTC')->getTimestamp());
    }

    private function deviceLockKey(int $deviceId): string
    {
        return 'desktop:session-handoff:device-lock:'.$deviceId;
    }

    private function handoffKey(string $handoffHash): string
    {
        return 'desktop:session-handoff:code:'.$handoffHash;
    }

    private function consumedHandoffKey(string $handoffHash): string
    {
        return 'desktop:session-handoff:consumed:'.$handoffHash;
    }

    private function currentHandoffKey(int $deviceId): string
    {
        return 'desktop:session-handoff:current:'.$deviceId;
    }

    private function pendingHandoffKey(int $deviceId): string
    {
        return 'desktop:session-handoff:pending:'.$deviceId;
    }

    private function activeSessionKey(int $deviceId): string
    {
        return 'desktop:session-handoff:active-session:'.$deviceId;
    }

    private function employeeLockKey(int $employeeId): string
    {
        return 'desktop:session-handoff:employee-lock:'.$employeeId;
    }
}
