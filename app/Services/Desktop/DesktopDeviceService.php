<?php

namespace App\Services\Desktop;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopDevice;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\IdleControlSetting;
use App\Services\Employees\OfficeGeofenceService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\WfhEligibilityResolver;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class DesktopDeviceService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly OrganizationAudit $audit,
        private readonly WfhEligibilityResolver $wfhEligibility,
        private readonly OfflineAuthorizationLease $leaseSigner,
        private readonly DesktopSessionHandoffService $sessionHandoffs,
        private readonly BusinessDayWindow $businessDayWindow,
    ) {}

    /** @param array{client_device_uuid: string, device_name: string, platform: string, app_version?: string|null, replace_existing?: bool} $data
     * @return array{device_id: int, pairing_code: string, expires_at_utc: string}
     */
    public function createEnrollment(User $actor, array $data): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'desktop.devices.manage-own'), 403);

        try {
            return DB::transaction(function () use ($actor, $data): array {
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($actor->getKey());
            $employee = Employee::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEligibleIdentity($user, $employee);

            $now = CarbonImmutable::now('UTC');
            $samePhysicalDevice = DesktopDevice::query()
                ->where('client_device_uuid', $data['client_device_uuid'])
                ->whereIn('status', ['pending', 'active'])
                ->lockForUpdate()
                ->first();

            if ($samePhysicalDevice?->status === 'pending'
                && $samePhysicalDevice->enrollment_expires_at_utc?->lessThanOrEqualTo($now)) {
                $samePhysicalDevice->forceFill([
                    'status' => 'revoked',
                    'enrollment_token_hash' => null,
                    'enrollment_expires_at_utc' => null,
                    'revoked_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'revoked_by_user_id' => null,
                    'revocation_reason' => 'expired_enrollment',
                ])->save();
                $samePhysicalDevice = null;
            }

            if ($samePhysicalDevice !== null && (int) $samePhysicalDevice->employee_id !== (int) $employee->getKey()) {
                throw new ConflictHttpException('This computer is already set up for another account. Sign in with that account, or ask Admin/HR to disconnect it before using your account here.');
            }

            $existing = $samePhysicalDevice;
            $replaceExisting = ($data['replace_existing'] ?? false) === true;

            if ($existing?->status === 'active') {
                if (! $replaceExisting) {
                    throw new ConflictHttpException('E2V Desktop is already set up on this computer. If it is not connecting, click Connect E2V Desktop in the portal banner; to set it up again, disconnect it first in Sessions & devices.');
                }
                // Explicit user-clicked Connect on a companion that shows
                // unpaired while this (same-UUID) device row is still
                // active: revoke it fully and pair fresh instead of a
                // permanent 409 the user can never clear from the portal.
                $this->revokeDeviceForReplacement($existing, $user, $now, 'replaced_by_new_pairing');
                $this->audit->record($user, 'desktop.device.replaced', 'desktop_device', (int) $existing->getKey(), ['status' => 'active'], [
                    'status' => 'revoked',
                    'revocation_reason' => 'replaced_by_new_pairing',
                    'employee_id' => (int) $employee->getKey(),
                    'revoked_by_user_id' => (int) $user->getKey(),
                ]);
                $existing = null;
            }

            // A half-finished earlier attempt on THIS computer must never
            // block a fresh Connect click (Yash, 2026-12-21: repeated
            // testing connects left the account unable to pair at all).
            // The pending row is reused below with a brand-new pairing
            // code, which replaces the old attempt — the old code stops
            // working the moment its hash is overwritten.

            // Any half-finished earlier attempt (pending, expired or not)
            // is replaced by this new Connect click, never a blocker
            // (Yash, 2026-12-21). Revoke every pending row for this
            // employee on another UUID so its pairing code dies with it;
            // only a genuinely active device below can still conflict.
            $stalePendingDevices = DesktopDevice::query()
                ->where('employee_id', $employee->getKey())
                ->where('client_device_uuid', '!=', $data['client_device_uuid'])
                ->where('status', 'pending')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();
            foreach ($stalePendingDevices as $stalePendingDevice) {
                $this->revokeDeviceForReplacement($stalePendingDevice, $user, $now, 'pending_replaced_by_new_pairing');
                $this->audit->record($user, 'desktop.device.pending_replaced', 'desktop_device', (int) $stalePendingDevice->getKey(), ['status' => 'pending'], [
                    'status' => 'revoked',
                    'revocation_reason' => 'pending_replaced_by_new_pairing',
                    'employee_id' => (int) $employee->getKey(),
                    'revoked_by_user_id' => (int) $user->getKey(),
                ]);
            }

            $otherEmployeeDevice = DesktopDevice::query()
                ->where('employee_id', $employee->getKey())
                ->where('client_device_uuid', '!=', $data['client_device_uuid'])
                ->where('status', 'active')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if ($otherEmployeeDevice?->status === 'active') {
                // Stale-device auto-replace: an 'active' device whose last
                // heartbeat is older than 10 minutes (or that never
                // heartbeated at all) is treated as abandoned — e.g. the
                // companion was quit before a reinstall — and is revoked in
                // place so the replacement pairing can proceed. A device
                // with a fresh heartbeat keeps the 409 below.
                $lastHeartbeat = $otherEmployeeDevice->last_heartbeat_at_utc;
                $isStale = $lastHeartbeat === null || $lastHeartbeat->lessThanOrEqualTo($now->subMinutes(10));
                if ($isStale || $replaceExisting) {
                    // Stale auto-replace, or explicit force-replace: the
                    // portal sends replace_existing=true after the user
                    // clicks Connect while not connected, so a fresh-
                    // heartbeating ghost (old profile/install still
                    // running) no longer blocks re-pairing the visible
                    // companion forever. Without the flag a fresh device
                    // still 409s below. Either way the old device gets
                    // the FULL revoke cleanup (token expired, lease and
                    // handoff binding cleared), not just a status flip.
                    $reason = $isStale ? 'stale_device_replaced' : 'replaced_by_new_pairing';
                    $replacedDeviceId = (int) $otherEmployeeDevice->getKey();
                    $replacedLastHeartbeat = $lastHeartbeat?->format('Y-m-d\TH:i:s.u\Z');
                    $this->revokeDeviceForReplacement($otherEmployeeDevice, $user, $now, $reason);
                    $this->audit->record($user, $isStale ? 'desktop.device.stale_revoked' : 'desktop.device.replaced', 'desktop_device', $replacedDeviceId, ['status' => 'active'], [
                        'status' => 'revoked',
                        'revocation_reason' => $reason,
                        'employee_id' => (int) $employee->getKey(),
                        'last_heartbeat_at_utc' => $replacedLastHeartbeat,
                        'revoked_by_user_id' => (int) $user->getKey(),
                    ]);
                    $otherEmployeeDevice = null;
                }
            }
            if ($otherEmployeeDevice?->status === 'active') {
                throw new ConflictHttpException('Your account is already set up on another computer. To use this computer instead, click Pair this device or Connect E2V Desktop in the portal banner, or disconnect the other computer in Sessions & devices.');
            }
            $pairingCode = bin2hex(random_bytes(32));
            $expiresAt = $now->addMinutes((int) config('desktop.enrollment_ttl_minutes', 5));

            if ($existing === null) {
                $device = new DesktopDevice;
                $device->forceFill([
                    'employee_id' => $employee->getKey(),
                    'registered_by_user_id' => $user->getKey(),
                    'client_device_uuid' => $data['client_device_uuid'],
                    'device_name' => trim($data['device_name']),
                    'platform' => $data['platform'],
                    'app_version' => $data['app_version'] ?? null,
                    'status' => 'pending',
                    // Browser that initiated pairing; confirmed as the
                    // device's home browser when the companion consumes
                    // the pairing deep link on that machine.
                    ...(\App\Support\BrowserIdentity::isHash($data['browser_fingerprint_hash'] ?? null)
                        && \App\Support\RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')
                        ? ['last_confirmed_browser_fingerprint_hash' => $data['browser_fingerprint_hash']] : []),
                    'enrollment_token_hash' => hash('sha256', $pairingCode),
                    'enrollment_expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                ])->save();
            } else {
                $device = $existing;
                $device->forceFill([
                    'registered_by_user_id' => $user->getKey(),
                    'device_name' => trim($data['device_name']),
                    'platform' => $data['platform'],
                    'app_version' => $data['app_version'] ?? null,
                    ...(\App\Support\BrowserIdentity::isHash($data['browser_fingerprint_hash'] ?? null)
                        && \App\Support\RequestMemo::hasColumn('desktop_devices', 'last_confirmed_browser_fingerprint_hash')
                        ? ['last_confirmed_browser_fingerprint_hash' => $data['browser_fingerprint_hash']] : []),
                    'enrollment_token_hash' => hash('sha256', $pairingCode),
                    'enrollment_expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                ])->save();
            }

            $this->audit->record($user, 'desktop.device.enrollment_issued', 'desktop_device', (int) $device->getKey(), null, [
                'employee_id' => (int) $employee->getKey(),
                'platform' => $device->platform,
                'status' => 'pending',
                'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            ]);

            return [
                'device_id' => (int) $device->getKey(),
                'pairing_code' => $pairingCode,
                'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            ];
            }, 3);
        } catch (QueryException $exception) {
            $physicalDeviceClaimed = DesktopDevice::query()
                ->where('active_client_device_uuid', $data['client_device_uuid'])->exists();
            $employeeId = Employee::query()->where('user_id', $actor->getKey())->value('id');
            $employeeDeviceClaimed = $employeeId !== null && DesktopDevice::query()
                ->where('active_employee_id', $employeeId)->exists();
            if ($physicalDeviceClaimed || $employeeDeviceClaimed) {
                throw new ConflictHttpException('Your account or this computer is already connected or connecting. Wait a few seconds and click Connect again; if it keeps happening, disconnect the old computer in Sessions & devices or ask Admin/HR for help.');
            }
            throw $exception;
        }
    }

    /**
     * Auto-pair enrollment for portal login: a server-generated device UUID
     * (the portal does not know the desktop's UUID yet) + launch URL.
     * Reuses createEnrollment, so the one-active-device rule, eligibility
     * checks and audit trail are identical to manual pairing.
     *
     * @param array{device_name?: string, platform?: string, app_version?: string|null, replace_existing?: bool} $data
     * @return array{device_id: int, pairing_code: string, client_device_uuid: string, expires_at_utc: string, launch_url: string}
     */
    public function autoPairEnrollment(User $actor, array $data): array
    {
        $platform = in_array($data['platform'] ?? null, ['windows', 'macos', 'linux'], true) ? $data['platform'] : 'windows';
        $deviceName = trim((string) ($data['device_name'] ?? ''));
        $clientDeviceUuid = (string) Str::uuid();
        $enrollment = $this->createEnrollment($actor, [
            'client_device_uuid' => $clientDeviceUuid,
            'device_name' => $deviceName !== '' ? mb_substr($deviceName, 0, 120) : 'E2V Workforce Desktop',
            'platform' => $platform,
            'app_version' => $data['app_version'] ?? null,
            'replace_existing' => ($data['replace_existing'] ?? false) === true,
            'browser_fingerprint_hash' => $data['browser_fingerprint_hash'] ?? null,
        ]);

        return $enrollment + [
            'client_device_uuid' => $clientDeviceUuid,
            'launch_url' => 'eevworkforce://device/pair?pairing_code='.rawurlencode($enrollment['pairing_code'])
                .'&client_device_uuid='.rawurlencode($clientDeviceUuid),
        ];
    }

    /** @return array{device_id: int, access_token: string, expires_at_utc: string, server_now_utc: string} */
    public function consumeEnrollment(string $pairingCode, string $clientDeviceUuid): array
    {
        $tokenHash = hash('sha256', $pairingCode);
        $candidate = DesktopDevice::query()->where('enrollment_token_hash', $tokenHash)->first();
        if ($candidate === null) {
            throw ValidationException::withMessages(['pairing_code' => 'This connect link is no longer valid. Click Connect E2V Desktop in the portal again — a fresh link is created automatically.']);
        }

        return DB::transaction(function () use ($tokenHash, $candidate, $clientDeviceUuid): array {
            $candidateEmployee = Employee::query()->findOrFail($candidate->employee_id);
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($candidateEmployee->user_id);
            $employee = Employee::query()->whereKey($candidateEmployee->getKey())->lockForUpdate()->firstOrFail();
            $device = DesktopDevice::query()->whereKey($candidate->getKey())->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');

            if (
                $device->status !== 'pending'
                || ! is_string($device->enrollment_token_hash)
                || ! hash_equals($device->enrollment_token_hash, $tokenHash)
                || ! hash_equals(Str::lower((string) $device->client_device_uuid), Str::lower($clientDeviceUuid))
                || $device->enrollment_expires_at_utc === null
                || $device->enrollment_expires_at_utc->lessThanOrEqualTo($now)
            ) {
                throw ValidationException::withMessages(['pairing_code' => 'This connect link is no longer valid. Click Connect E2V Desktop in the portal again — a fresh link is created automatically.']);
            }
            $this->assertEligibleIdentity($user, $employee);

            $expiresAt = $now->addDays((int) config('desktop.credential_ttl_days', 7));
            $issued = $user->createToken(
                'desktop-device-'.$device->getKey(),
                ['desktop:companion'],
                $expiresAt,
            );

            $device->forceFill([
                'status' => 'active',
                'enrollment_token_hash' => null,
                'enrollment_expires_at_utc' => null,
                'enrolled_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'access_token_id' => $issued->accessToken->getKey(),
                'credential_expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
                'credential_rotated_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();

            $this->audit->record($user, 'desktop.device.enrolled', 'desktop_device', (int) $device->getKey(),
                ['status' => 'pending'], ['status' => 'active', 'platform' => $device->platform]);

            return [
                'device_id' => (int) $device->getKey(),
                'access_token' => $issued->plainTextToken,
                'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
                'server_now_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
            ];
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function ownDevices(User $actor): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'desktop.devices.manage-own'), 403);
        $employeeId = $this->authorization->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DesktopDevice::query()->where('employee_id', $employeeId)
            ->orderByDesc('id')
            ->get(['id', 'client_device_uuid', 'device_name', 'platform', 'app_version', 'status', 'enrollment_expires_at_utc', 'enrolled_at_utc', 'credential_expires_at_utc', 'revoked_at_utc', 'revocation_reason', 'last_heartbeat_at_utc'])
            ->map(static fn (DesktopDevice $device): array => [
                'id' => (int) $device->getKey(),
                'client_device_uuid' => $device->client_device_uuid,
                'device_name' => $device->device_name,
                'platform' => $device->platform,
                'app_version' => $device->app_version,
                'status' => $device->status,
                'enrollment_expires_at_utc' => $device->enrollment_expires_at_utc?->toIso8601String(),
                'enrolled_at_utc' => $device->enrolled_at_utc?->toIso8601String(),
                'credential_expires_at_utc' => $device->credential_expires_at_utc?->toIso8601String(),
                'revoked_at_utc' => $device->revoked_at_utc?->toIso8601String(),
                'revocation_reason' => $device->revocation_reason,
                'last_heartbeat_at_utc' => $device->last_heartbeat_at_utc?->toIso8601String(),
            ])->all();
    }

    public function revokeManagedDevice(User $actor, int $deviceId): void
    {
        $candidate = DesktopDevice::query()->with('employee')->whereKey($deviceId)->firstOrFail();
        abort_if($candidate->employee === null, 404);
        $this->assertCanManageEmployee($actor, $candidate->employee);
        $this->revoke($actor, $candidate);
    }

    /** @return array{access_token: string, expires_at_utc: string} */
    public function rotateCurrentCredential(User $actor, DesktopDevice $device, int $accessTokenId): array
    {
        return DB::transaction(function () use ($actor, $device, $accessTokenId): array {
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($actor->getKey());
            $employee = Employee::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            $locked = DesktopDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEligibleIdentity($user, $employee);
            abort_unless(
                (int) $locked->employee_id === (int) $employee->getKey()
                    && $locked->status === 'active'
                    && (int) $locked->access_token_id === $accessTokenId,
                401,
            );

            return $this->rotateToken($user, $locked, CarbonImmutable::now('UTC'));
        }, 3);
    }

    public function revokeCurrentDevice(User $actor, DesktopDevice $device, int $accessTokenId): void
    {
        $this->revoke($actor, $device, $accessTokenId);
    }

    /** @param array{activity_state: string, client_time_utc: string, system_access_session_id?: int|null} $data
     * @return array<string, mixed>
     */
    public function heartbeat(User $actor, DesktopDevice $device, array $data, ?int $accessTokenId): array
    {
        $previousActivityState = (string) ($device->last_activity_state ?? 'unknown');
        $result = DB::transaction(function () use ($actor, $device, $data, $accessTokenId): array {
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($actor->getKey());
            $employee = Employee::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            $locked = DesktopDevice::query()->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEligibleIdentity($user, $employee);
            abort_unless(
                (int) $locked->employee_id === (int) $employee->getKey()
                    && $locked->status === 'active'
                    && (int) $locked->access_token_id === (int) $accessTokenId,
                401,
            );

            $now = CarbonImmutable::now('UTC');
            $businessTimezone = (string) config('app.business_timezone', 'Asia/Kolkata');
            $businessDayBounds = $this->businessDayWindow->for($now, $businessTimezone);
            // The server binding is the authority on the link, not the
            // session id the companion happened to send. A stale or zero id
            // (race right after linking, restart, a response that predates
            // the link) must never destroy a confirmed binding — that used
            // to disconnect a working companion with no recovery until a
            // manual Connect click (2026-12-13). If a valid binding exists,
            // honour it and tell the companion which session it is bound to
            // so it can sync its credentials.
            $boundSessionId = $this->sessionHandoffs->activeSystemAccessSessionId($locked, $user, $now);
            if ($boundSessionId === null) {
                // No valid binding. Keep whatever binding exists (it may be
                // unconfirmed or point at a closed session; the next issue
                // replaces it), clear only the lease, and self-heal: hand
                // the companion a pending handoff for the employee's active
                // portal session so it re-links on this cycle.
                $this->clearLease($locked);
                $locked->forceFill([
                    'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'last_activity_state' => 'unknown',
                    'last_work_state' => 'unknown',
                    ...$this->appVersionFill($data),
                ])->save();

                return [
                    ...$businessDayBounds,
                    'device_id' => (int) $locked->getKey(),
                    'server_now_utc' => $now->format('Y-m-d\\TH:i:s.u\\Z'),
                    'connection_state' => 'online',
                    'browser_session_active' => false,
                    'pending_handoff_code' => $this->sessionHandoffs->ensurePendingHandoffForDevice($locked, $user, $now),
                    'work_state' => 'unknown',
                    'activity_state' => 'unknown',
                    'idle_threshold_seconds' => app(IdleControlSetting::class)->effectiveThresholdSeconds(),
                    'authorized_for_collection' => false,
                    // One collecting device per attendance session: if
                    // the open session belongs to another device, say
                    // so instead of a generic no-session reason.
                    ...$this->authorizationPresentation(
                        AttendanceSession::query()
                            ->where('employee_id', $employee->getKey())
                            ->where('status', 'active')
                            ->whereNotNull('check_in_at_utc')
                            ->whereNull('check_out_at_utc')
                            ->whereNotNull('desktop_device_id')
                            ->where('desktop_device_id', '!=', $locked->getKey())
                            ->exists()
                            ? 'OTHER_DEVICE_CONNECTED'
                            : 'NO_PORTAL_SESSION'
                    ),
                    'attendance_session_id' => null,
                    'work_state_since_utc' => null,
                    'session_work_mode' => null,
                    'activity_mode' => null,
                    'non_system_category' => null,
                    'location_sample_required' => false,
                    'location_sharing_enabled' => false,
                    'location_status' => 'not_required',
                    'offline_authorization' => null,
                ];
            }

            $systemAccessSessionId = $boundSessionId;
            // Reconnect (2026-12-13): a heartbeat with a valid binding
            // closes any open desktop-disconnected NON_SYSTEM_WORK gap and
            // resumes SYSTEM_WORK before the work context is read, so this
            // very heartbeat can authorize collection again. The gap time
            // stays classified Non System Work unless buffered intervals
            // later sync over it and reconcile it.
            // Re-pair mid-session: a bound heartbeat from a DIFFERENT
            // active device than the one recorded at clock-in moves the
            // open session onto the new device, so the heartbeat-loss
            // gap check stops watching the revoked ghost and flapping
            // the session into desktop-disconnected gaps.
            AttendanceSession::query()
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNotNull('check_in_at_utc')
                ->whereNull('check_out_at_utc')
                ->whereNotNull('desktop_device_id')
                ->where('desktop_device_id', '!=', $locked->getKey())
                ->update(['desktop_device_id' => $locked->getKey()]);
            app(\App\Services\Attendance\WorkModeService::class)
                ->resumeSystemWorkAfterDesktopReconnect($employee, $user, $now);
            $context = $this->currentWorkContext($employee, $now);
            $officeCheckInVerified = $context['session'] instanceof AttendanceSession
                && $context['session']->work_mode === 'office'
                && DB::table('attendance_location_records')
                    ->where('employee_id', $employee->getKey())
                    ->where('attendance_session_id', $context['session']->getKey())
                    ->where('event_type', 'attendance_checkin')
                    ->where('verification_status', 'verified')
                    ->exists();
            // Outside the shift (after hours, weekend, Admin holiday) no
            // location may be demanded at all — the same rule login and
            // clock-in already apply. Without this, an after-hours
            // office-mode session clocked in fine but the collection lease
            // was withheld pending location verification, so Electron
            // tracked nothing (2026-12-13). The check must cover BOTH the
            // current moment and the session's check-in moment: an overtime
            // session that started Sunday night is still overtime at 00:03
            // Monday (pre-shift for Monday), and demanding location then
            // stopped tracking at midnight (2026-12-14).
            $locationVerifier = app(\App\Services\Attendance\AttendanceLocationVerifier::class);
            $checkInAt = $context['session'] instanceof AttendanceSession && $context['session']->check_in_at_utc !== null
                ? CarbonImmutable::instance($context['session']->check_in_at_utc)->utc()
                : null;
            $locationSampleRequired = $context['work_state'] === 'system_work'
                && $context['session'] instanceof AttendanceSession
                && $context['session']->work_mode === 'office'
                && ! $officeCheckInVerified
                && ! $locationVerifier->isOutsideShiftNow($employee, $now)
                && ($checkInAt === null || ! $locationVerifier->isOutsideShiftNow($employee, $checkInAt));
            $locationSharingEnabled = $locationSampleRequired && ($data['location_sharing_enabled'] ?? false) === true;
            $locationStatus = $officeCheckInVerified ? 'verified' : 'not_required';
            if ($locationSampleRequired) {
                $locationStatus = $locationSharingEnabled
                    ? $this->recordOfficeLocationSample(
                        $employee,
                        $context['session'],
                        $systemAccessSessionId,
                        is_array($data['location_sample'] ?? null) ? $data['location_sample'] : null,
                        $now,
                    )
                    : 'not_provided';
                if ($locationStatus === 'outside_geofence') {
                    $locationStatus = $this->outsideSamplesConfirmed($employee, $context['session'], $now)
                        ? 'outside_geofence'
                        : 'outside_pending_confirmation';
                }
            }
            $clientTime = $this->tryUtc($data['client_time_utc']);
            $clockValid = $clientTime !== null
                && abs($clientTime->getTimestamp() - $now->getTimestamp()) <= (int) config('desktop.maximum_client_clock_skew_seconds', 120);
            $activityState = $context['work_state'] === 'system_work' && $clockValid
                ? $data['activity_state']
                : 'unknown';

            $locked->forceFill([
                'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'last_activity_state' => $activityState,
                'last_work_state' => $context['work_state'],
                ...$this->appVersionFill($data),
            ]);

            $lease = null;
            if ($context['work_state'] === 'system_work' && $clockValid && $context['session'] instanceof AttendanceSession
                && $context['day'] instanceof AttendanceDay && $context['mode'] instanceof AttendanceWorkModeInterval
                && (! $locationSampleRequired || ($locationSharingEnabled
                    && in_array($locationStatus, ['verified', 'outside_pending_confirmation'], true)))) {
                $from = $now;
                $leaseMinutes = (int) config('desktop.offline_authorization_minutes', 5);
                if ($locationSampleRequired) {
                    $leaseMinutes = min($leaseMinutes, max(1, (int) ceil(app(PolicySettings::class)->attendanceLocationMaxAgeSeconds() / 60)));
                }
                $until = $now->addMinutes($leaseMinutes);
                if ($context['session']->work_mode === 'remote') {
                    $approval = $employee->wfhRequests()
                        ->where('status', 'approved')
                        ->whereNull('revoked_at_utc')
                        ->where('starts_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
                        ->where('ends_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
                        ->orderBy('ends_at_utc')
                        ->lockForUpdate()
                        ->first(['id', 'ends_at_utc']);
                    if ($approval === null && ! $this->remoteLeaseExemptFromWfh($employee, $context['session'], $now)) {
                        // Inside office hours a Remote/WFH session needs an
                        // approved WFH period covering now. Outside the
                        // shift (after hours / Sunday / Admin holiday) no
                        // WFH approval may be demanded either — the same
                        // rule login/clock-in/location already apply —
                        // otherwise after-hours overtime clocked in as
                        // Remote from home never got a collection lease
                        // and tracked nothing (2026-12-14).
                        $this->clearLease($locked);
                        $locked->forceFill([
                            'last_activity_state' => 'unknown',
                            'last_work_state' => 'unknown',
                        ]);
                        $locked->save();

                        return [
                            ...$businessDayBounds,
                            'device_id' => (int) $locked->getKey(),
                            'server_now_utc' => $now->format('Y-m-d\\TH:i:s.u\\Z'),
                            'connection_state' => 'online',
                            'browser_session_active' => true,
                            'system_access_session_id' => $boundSessionId,
                            'work_state' => 'unknown',
                            'activity_state' => 'unknown',
                            'idle_threshold_seconds' => app(IdleControlSetting::class)->effectiveThresholdSeconds(),
                            'authorized_for_collection' => false,
                            ...$this->authorizationPresentation('WFH_APPROVAL_MISSING'),
                            'attendance_session_id' => $context['session']->getKey(),
                            'work_state_since_utc' => $context['since_utc'] ?? null,
                            'session_work_mode' => $context['session']->work_mode,
                            'activity_mode' => 'SYSTEM_WORK',
                            'non_system_category' => null,
                            'location_sample_required' => $locationSampleRequired,
                            'location_sharing_enabled' => $locationSharingEnabled,
                            'location_status' => $locationStatus,
                            'offline_authorization' => null,
                        ];
                    }
                    if ($approval !== null) {
                        $until = CarbonImmutable::instance($approval->ends_at_utc)->utc()->min($until);
                    }
                }

                if ($until->greaterThan($now)) {
                    // Stable lease (D1/D2): reuse the stored lease
                    // identity + window while it still matches this
                    // session/day/mode, has >90s left, and does not
                    // outlive the currently-allowed until (WFH/location
                    // caps). The desktop then sees an unchanged lease:
                    // no interval stop, no credential rewrite. A fresh
                    // lease is minted near expiry or on any claim
                    // change; the desktop bridges that renewal gapless.
                    $storedFrom = $locked->offline_lease_from_utc !== null
                        ? CarbonImmutable::instance($locked->offline_lease_from_utc)->utc() : null;
                    $storedUntil = $locked->offline_lease_until_utc !== null
                        ? CarbonImmutable::instance($locked->offline_lease_until_utc)->utc() : null;
                    $browserLoggedInAt = DB::table('system_access_sessions')
                        ->where('id', $systemAccessSessionId)
                        ->value('logged_in_at_utc');
                    $reuseLease = $locked->offline_lease_id !== null
                        && $storedFrom !== null && $storedUntil !== null
                        && (int) $locked->offline_attendance_session_id === (int) $context['session']->getKey()
                        && (int) $locked->offline_attendance_day_id === (int) $context['day']->getKey()
                        && (int) $locked->offline_work_mode_interval_id === (int) $context['mode']->getKey()
                        && $storedFrom->lessThanOrEqualTo($now)
                        && $storedUntil->greaterThan($now->addSeconds(90))
                        && $storedUntil->lessThanOrEqualTo($until)
                        && $browserLoggedInAt !== null
                        && $storedFrom->greaterThanOrEqualTo(CarbonImmutable::parse($browserLoggedInAt)->utc());
                    if ($reuseLease) {
                        $from = $storedFrom;
                        $until = $storedUntil;
                    }
                    $lease = $this->leaseSigner->issue([
                        'device_id' => (int) $locked->getKey(),
                        'employee_id' => (int) $employee->getKey(),
                        'system_access_session_id' => $systemAccessSessionId,
                        'attendance_session_id' => (int) $context['session']->getKey(),
                        'attendance_day_id' => (int) $context['day']->getKey(),
                        'work_mode_interval_id' => (int) $context['mode']->getKey(),
                        'issued_at_utc' => $from->format('Y-m-d\TH:i:s.u\Z'),
                        'expires_at_utc' => $until->format('Y-m-d\TH:i:s.u\Z'),
                    ], $reuseLease ? (string) $locked->offline_lease_id : null);
                    $locked->forceFill([
                        'offline_lease_id' => $lease['lease_id'],
                        'offline_lease_from_utc' => $from->format('Y-m-d H:i:s.u'),
                        'offline_lease_until_utc' => $until->format('Y-m-d H:i:s.u'),
                        'offline_attendance_session_id' => $context['session']->getKey(),
                        'offline_attendance_day_id' => $context['day']->getKey(),
                        'offline_work_mode_interval_id' => $context['mode']->getKey(),
                    ]);
                } else {
                    $this->clearLease($locked);
                }
            } else {
                $this->clearLease($locked);
            }

            $locked->save();

            $reasonCode = $lease !== null
                ? 'AUTHORIZED'
                : ($context['work_state'] !== 'system_work'
                    ? (string) ($context['reason_code'] ?? 'SESSION_NOT_OPEN')
                    : (! $clockValid
                        ? 'CLIENT_CLOCK_SKEW'
                        : ($locationSampleRequired
                            ? ($locationStatus === 'outside_geofence' ? 'LOCATION_OUTSIDE_GEOFENCE' : 'LOCATION_VERIFICATION_REQUIRED')
                            : 'SESSION_NOT_OPEN')));

            return [
                ...$businessDayBounds,
                'device_id' => (int) $locked->getKey(),
                'server_now_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
                'connection_state' => 'online',
                'browser_session_active' => true,
                'system_access_session_id' => $boundSessionId,
                'work_state' => $context['work_state'],
                'activity_state' => $activityState,
                'idle_threshold_seconds' => app(IdleControlSetting::class)->effectiveThresholdSeconds(),
                'authorized_for_collection' => $lease !== null,
                ...$this->authorizationPresentation($reasonCode),
                'attendance_session_id' => $context['session']?->getKey(),
                'work_state_since_utc' => $context['since_utc'] ?? null,
                'session_work_mode' => $context['session']?->work_mode,
                'activity_mode' => $context['mode']?->mode,
                'non_system_category' => $context['mode']?->non_system_category,
                'location_sample_required' => $locationSampleRequired,
                'location_sharing_enabled' => $locationSharingEnabled,
                'location_status' => $locationStatus,
                'offline_authorization' => $lease,
            ];
        }, 3);

        // Near-real-time idle alert (2026-12-14): the companion only
        // reports system_idle after the no-input threshold is crossed,
        // so the transition into system_idle is the crossing moment.
        // Evaluate this employee's idle episodes right away (after the
        // heartbeat transaction commits) instead of relying on the
        // 5-minute scheduler, which does not run on Render free. The
        // interval-sync path evaluates too, and evaluation is
        // idempotent, so whichever lands second creates nothing. Only
        // the transition evaluates — idle→idle heartbeats every ~15s
        // must not re-run the episode scan.
        if ($previousActivityState !== 'system_idle'
            && ($result['activity_state'] ?? null) === 'system_idle'
            && $device->employee_id !== null) {
            // Deferred AFTER the response is sent: idle evaluation must
            // never slow the heartbeat itself (2026-12-14 connection-lost
            // video — heartbeat timeouts on a slow free-tier server).
            // Evaluation stays idempotent; the sync path also evaluates.
            $employeeId = (int) $device->employee_id;
            $deviceId = (int) $device->getKey();
            defer(function () use ($employeeId, $deviceId): void {
                try {
                    app(\App\Services\Employees\AttendanceAlertService::class)
                        ->evaluateIdleForEmployee($employeeId);
                } catch (\Throwable $evaluationFailure) {
                    \Illuminate\Support\Facades\Log::warning('desktop.idle_alert_evaluation_failed', [
                        'device_id' => $deviceId,
                        'exception_class' => $evaluationFailure::class,
                    ]);
                }
            });
        }

        return $result;
    }

    /**
     * @return array{session: ?AttendanceSession, day: ?AttendanceDay, mode: ?AttendanceWorkModeInterval, work_state: string, reason_code: string, since_utc: ?string}
     *
     * since_utc is when the current work state began (break start,
     * mode-interval start, or check-in). The companion backdates its
     * paused-segment accounting to it, so companion break/non-system/
     * unknown totals match the dashboard exactly instead of starting
     * at the next 5s heartbeat poll (2026-12-14 paused-idle video:
     * paused time was invisible and figures diverged).
     */
    private function currentWorkContext(Employee $employee, CarbonImmutable $now): array
    {
        $sessions = AttendanceSession::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->whereNull('check_out_at_utc')
            ->orderByDesc('check_in_at_utc')
            ->limit(2)
            ->get();

        if ($sessions->count() !== 1) {
            // Zero open sessions is the common, by-design pause (portal
            // linked but not clocked in — Yash 2026-12-14: session 16
            // clocked out 12:13 IST, no new clock-in, companion showed a
            // generic "server has not authorized" with no next step).
            // More than one is a data problem HR must resolve. The two
            // must never share one opaque 'unknown'.
            return ['session' => null, 'day' => null, 'mode' => null, 'work_state' => 'unknown', 'since_utc' => null,
                'reason_code' => $sessions->count() === 0 ? 'NO_ACTIVE_SESSION' : 'MULTIPLE_ACTIVE_SESSIONS'];
        }

        $identity = $sessions->first();
        $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->first();
        $session = AttendanceSession::query()->whereKey($identity->getKey())->lockForUpdate()->first();
        if ($day === null || $session === null || ! in_array($day->status, ['open', 'review_required'], true) || $session->status !== 'active'
            || $session->check_in_at_utc === null || $session->check_out_at_utc !== null) {
            return ['session' => null, 'day' => null, 'mode' => null, 'work_state' => 'unknown', 'reason_code' => 'SESSION_NOT_OPEN', 'since_utc' => null];
        }

        $activeBreak = AttendanceBreakSession::query()
            ->where('attendance_session_id', $session->getKey())
            ->where('status', 'active')
            ->orderByDesc('started_at_utc')
            ->first();
        if ($activeBreak !== null) {
            return ['session' => $session, 'day' => $day, 'mode' => null, 'work_state' => 'break', 'reason_code' => 'ON_BREAK',
                'since_utc' => $activeBreak->started_at_utc?->format('Y-m-d\TH:i:s.u\Z')];
        }

        $mode = AttendanceWorkModeInterval::query()
            ->where('attendance_session_id', $session->getKey())
            ->whereNull('ended_at_utc')
            ->lockForUpdate()
            ->first();
        if ($mode === null) {
            return ['session' => $session, 'day' => $day, 'mode' => null, 'work_state' => 'unknown', 'reason_code' => 'WORK_MODE_NOT_SET',
                'since_utc' => $session->check_in_at_utc?->format('Y-m-d\TH:i:s.u\Z')];
        }
        if ($mode->mode !== 'SYSTEM_WORK') {
            return ['session' => $session, 'day' => $day, 'mode' => $mode, 'work_state' => 'non_system_work', 'reason_code' => 'NON_SYSTEM_WORK',
                'since_utc' => $mode->started_at_utc?->format('Y-m-d\TH:i:s.u\Z')];
        }
        if ($session->work_mode === 'remote' && ! $this->wfhEligibility->isEligible($employee, $now)
            && ! $this->remoteLeaseExemptFromWfh($employee, $session, $now)) {
            return ['session' => $session, 'day' => $day, 'mode' => $mode, 'work_state' => 'unknown', 'reason_code' => 'WFH_APPROVAL_MISSING',
                'since_utc' => $mode->started_at_utc?->format('Y-m-d\TH:i:s.u\Z')];
        }

        return ['session' => $session, 'day' => $day, 'mode' => $mode, 'work_state' => 'system_work', 'reason_code' => 'AUTHORIZED',
            'since_utc' => $mode->started_at_utc?->format('Y-m-d\TH:i:s.u\Z')];
    }

    /**
     * Machine-readable + human-clear lease decision for every heartbeat.
     * The companion/portal must show the exact reason and next action
     * instead of one generic "server has not authorized" line, which
     * left employees unable to tell "not clocked in" from a fault.
     *
     * @return array{authorization_reason_code: string, authorization_message: string, authorization_next_action: string}
     */
    private function authorizationPresentation(string $reasonCode): array
    {
        [$message, $nextAction] = match ($reasonCode) {
            'AUTHORIZED' => ['System Work collection is authorized.', 'No action needed; tracking is running.'],
            'NO_PORTAL_SESSION' => ['E2V is paired but no portal session is linked yet.', 'Sign in to the portal on THIS computer with the same employee account and click Connect E2V Desktop; then clock in.'],
            'OTHER_DEVICE_CONNECTED' => ['Another device is connected for this account, so this computer is not collecting.', 'Pair/connect E2V on the computer you are working on from the portal banner; only one device collects at a time.'],
            'NO_ACTIVE_SESSION' => ['Portal is linked, but you are not clocked in, so tracking is paused.', 'In the portal select System Work and Office or Remote/WFH, then click Clock in; tracking starts within about 10 seconds.'],
            'MULTIPLE_ACTIVE_SESSIONS' => ['More than one open work session exists, so tracking cannot start safely.', 'Contact HR to close the extra session, then clock in again.'],
            'SESSION_NOT_OPEN' => ['Your work session is not open for tracking.', 'Clock out if a session is shown, then clock in again with System Work selected.'],
            'ON_BREAK' => ['Tracking is paused during your recorded break.', 'Click End Break in the portal; tracking resumes automatically.'],
            'WORK_MODE_NOT_SET' => ['You are clocked in but no work activity mode is set.', 'Select System Work in the portal to start tracking.'],
            'NON_SYSTEM_WORK' => ['Portal session is in Non-System Work mode, so E2V tracking is off by that mode choice.', 'Switch Work Activity Mode to System Work in the portal to start tracking.'],
            'WFH_APPROVAL_MISSING' => ['Remote/WFH System Work needs an approved WFH period covering right now.', 'Ask your Team Lead/Manager to approve WFH for today, or clock in as Office from inside the office geofence.'],
            'CLIENT_CLOCK_SKEW' => ['This computer clock differs from server time, so tracking is paused.', 'Turn on automatic date/time in Windows settings, then wait a few seconds.'],
            'LOCATION_VERIFICATION_REQUIRED' => ['Office System Work needs a verified office location before tracking starts.', 'Enable location sharing in E2V and stay inside the office geofence; tracking starts once location verifies.'],
            'LOCATION_OUTSIDE_GEOFENCE' => ['Your verified location is outside the office geofence for an Office session.', 'Move inside the office area, or clock in as Remote/WFH with approved WFH.'],
            default => ['System Work collection is not authorized yet.', 'Check you are clocked in with System Work selected in the portal.'],
        };

        return [
            'authorization_reason_code' => $reasonCode,
            'authorization_message' => $message,
            'authorization_next_action' => $nextAction,
        ];
    }

    /**
     * Outside the shift (after hours / Sunday / Admin holiday, at either
     * the check-in moment or now) a Remote session needs no WFH approval
     * for its collection lease — mirroring the location rule. Inside the
     * shift the approval requirement stands.
     */
    private function remoteLeaseExemptFromWfh(Employee $employee, AttendanceSession $session, CarbonImmutable $now): bool
    {
        $verifier = app(\App\Services\Attendance\AttendanceLocationVerifier::class);
        if ($verifier->isOutsideShiftNow($employee, $now)) {
            return true;
        }
        $checkInAt = $session->check_in_at_utc !== null
            ? CarbonImmutable::instance($session->check_in_at_utc)->utc()
            : null;

        return $checkInAt !== null && $verifier->isOutsideShiftNow($employee, $checkInAt);
    }

    /** @param array<string, mixed> $data @return array<string, string> */
    private function appVersionFill(array $data): array
    {
        $version = $data['app_version'] ?? null;

        return is_string($version) && trim($version) !== ''
            ? ['app_version' => mb_substr(trim($version), 0, 32)]
            : [];
    }

    private function rotateToken(User $user, DesktopDevice $device, CarbonImmutable $now): array
    {
        $oldToken = $device->accessToken()->lockForUpdate()->first();
        if ($oldToken !== null) {
            $oldToken->expires_at = $now;
            $oldToken->save();
        }

        $expiresAt = $now->addDays((int) config('desktop.credential_ttl_days', 7));
        $issued = $user->createToken('desktop-device-'.$device->getKey(), ['desktop:companion'], $expiresAt);
        $device->forceFill([
            'access_token_id' => $issued->accessToken->getKey(),
            'credential_expires_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
            'credential_rotated_at_utc' => $now->format('Y-m-d H:i:s.u'),
        ])->save();
        $this->audit->record($user, 'desktop.device.credential_rotated', 'desktop_device', (int) $device->getKey(), null, [
            'credential_expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
        ]);

        return [
            'access_token' => $issued->plainTextToken,
            'expires_at_utc' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    /**
     * Full revoke cleanup for a device being replaced by a new pairing:
     * expire its access token, clear lease fields and the cached handoff
     * binding, and mark it revoked with the given reason. Caller holds
     * the enrollment transaction locks and writes the audit row.
     */
    private function revokeDeviceForReplacement(DesktopDevice $device, User $user, CarbonImmutable $now, string $reason): void
    {
        // A pending attempt never received a credential; only query the
        // token table when the device actually holds one.
        $token = $device->access_token_id !== null
            ? $device->accessToken()->lockForUpdate()->first()
            : null;
        if ($token !== null) {
            $token->expires_at = $now;
            $token->save();
            $device->credential_expires_at_utc = $now->format('Y-m-d H:i:s.u');
        }
        $device->forceFill([
            'status' => 'revoked',
            'enrollment_token_hash' => null,
            'enrollment_expires_at_utc' => null,
            'revoked_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'revoked_by_user_id' => $user->getKey(),
            'revocation_reason' => $reason,
        ]);
        $this->clearLease($device);
        // Only an active device can hold a browser-session binding; a
        // replaced pending attempt never got one.
        if ($device->getOriginal('status') === 'active') {
            $this->sessionHandoffs->clearDeviceBindingForDevice((int) $device->getKey());
        }
        $device->save();
    }

    private function revoke(User $actor, DesktopDevice $device, ?int $expectedTokenId = null): void
    {
        DB::transaction(function () use ($actor, $device, $expectedTokenId): void {
            $user = User::query()->with('employee')->lockForUpdate()->findOrFail($actor->getKey());
            $candidate = DesktopDevice::query()->whereKey($device->getKey())->firstOrFail();
            $employee = Employee::query()->whereKey($candidate->employee_id)->lockForUpdate()->firstOrFail();
            $locked = DesktopDevice::query()->whereKey($candidate->getKey())->lockForUpdate()->firstOrFail();
            if ($expectedTokenId === null) {
                $this->assertCanManageEmployee($user, $employee);
            } else {
                abort_unless((int) $employee->user_id === (int) $user->getKey()
                    && (int) $locked->access_token_id === $expectedTokenId, 401);
            }

            if ($locked->status === 'revoked') {
                return;
            }

            $before = ['status' => $locked->status];
            $now = CarbonImmutable::now('UTC');
            $token = $locked->accessToken()->lockForUpdate()->first();
            if ($token !== null) {
                $token->expires_at = $now;
                $token->save();
                $locked->credential_expires_at_utc = $now->format('Y-m-d H:i:s.u');
            }

            $locked->forceFill([
                'status' => 'revoked',
                'enrollment_token_hash' => null,
                'enrollment_expires_at_utc' => null,
                'revoked_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'revoked_by_user_id' => $user->getKey(),
                'revocation_reason' => 'user_revoked',
            ]);
            $this->clearLease($locked);
            // M3 (Worker C): revoking a device must also clear its cached
            // handoff binding immediately — otherwise the portal keeps
            // reporting the revoked device as live/bound until the binding
            // TTL expires or a heartbeat notices.
            $this->sessionHandoffs->clearDeviceBindingForDevice((int) $locked->getKey());
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction(
                    (int) $employee->getKey(), $now, 'device_revoked', (int) $user->getKey(),
                    deviceId: (int) $locked->getKey(),
                );
            $locked->save();

            $this->audit->record($user, 'desktop.device.revoked', 'desktop_device', (int) $locked->getKey(), $before, [
                'status' => 'revoked',
                'revoked_at_utc' => $now->format('Y-m-d\TH:i:s.u\Z'),
            ]);
        }, 3);
    }

    private function assertCanManageEmployee(User $actor, Employee $employee): void
    {
        if ((int) $employee->user_id === (int) $actor->getKey()) {
            abort_unless($this->authorization->hasPermission($actor, 'desktop.devices.manage-own'), 403);

            return;
        }

        $scopes = [
            ['desktop.devices.manage.team', ['shared_teams']],
            ['desktop.devices.manage.department', ['direct_reports', 'indirect_reports']],
            ['desktop.devices.manage.all', ['organization']],
        ];
        foreach ($scopes as [$permission, $employeeScopes]) {
            if ($this->authorization->containsEmployee($actor, $permission, (int) $employee->getKey(), $employeeScopes)) {
                return;
            }
        }
        abort(404);
    }

    private function assertEligibleIdentity(User $user, Employee $employee): void
    {
        $user->setRelation('employee', $employee);
        abort_unless(
            (int) $employee->user_id === (int) $user->getKey()
                && $employee->status === 'active'
                && $employee->archived_at === null
                && $employee->employment_ended_at === null
                && $user->canCompleteAuthentication(),
            401,
        );
    }

    private function clearLease(DesktopDevice $device): void
    {
        $device->forceFill([
            'offline_lease_id' => null,
            'offline_lease_from_utc' => null,
            'offline_lease_until_utc' => null,
            'offline_attendance_session_id' => null,
            'offline_attendance_day_id' => null,
            'offline_work_mode_interval_id' => null,
        ]);
    }

    private function tryUtc(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Validate and persist only opt-in office samples. Remote/home coordinates are never stored.
     * @param array{latitude: int|float|string, longitude: int|float|string, accuracy_meters: int|float|string, captured_at_utc: string}|null $sample
     */
    private function recordOfficeLocationSample(
        Employee $employee,
        AttendanceSession $session,
        int $systemAccessSessionId,
        ?array $sample,
        CarbonImmutable $now,
    ): string {
        if ($sample === null) {
            return 'not_provided';
        }

        $capturedAt = $this->strictUtcInstant((string) ($sample['captured_at_utc'] ?? ''));
        $maxAge = max(1, app(PolicySettings::class)->attendanceLocationMaxAgeSeconds());
        if ($capturedAt === null || $capturedAt->lessThan($now->subSeconds($maxAge))
            || $capturedAt->greaterThan($now->addSeconds((int) config('desktop.maximum_client_clock_skew_seconds', 120)))) {
            return 'unavailable';
        }

        $accuracy = (float) ($sample['accuracy_meters'] ?? 0);
        $maximumAccuracy = min(
            app(PolicySettings::class)->attendanceLocationMaxAccuracyMeters(),
            app(PolicySettings::class)->loginLocationMaxAccuracyMeters(),
        );
        if (! is_finite($accuracy) || $accuracy <= 0 || $maximumAccuracy <= 0 || $accuracy > $maximumAccuracy) {
            return 'inaccurate';
        }

        $location = [
            'latitude' => (float) $sample['latitude'],
            'longitude' => (float) $sample['longitude'],
            'accuracy_meters' => $accuracy,
            'captured_at' => $capturedAt->toIso8601String(),
        ];
        try {
            $classification = app(OfficeGeofenceService::class)->classify($employee, $location, $capturedAt);
        } catch (ValidationException) {
            return 'unavailable';
        }

        $verificationStatus = $classification['location_status'] === 'INSIDE' ? 'verified' : 'outside_geofence';
        $capturedValue = $capturedAt->format('Y-m-d H:i:s.u');
        $existing = DB::table('attendance_location_records')
            ->where('employee_id', $employee->getKey())
            ->where('attendance_session_id', $session->getKey())
            ->where('event_type', 'continuous_sample')
            ->where('captured_at_utc', $capturedValue)
            ->lockForUpdate()
            ->value('verification_status');
        if ($existing === null) {
            DB::table('attendance_location_records')->insert([
                'employee_id' => $employee->getKey(),
                'system_access_session_id' => $systemAccessSessionId,
                'attendance_session_id' => $session->getKey(),
                'approved_work_location_id' => null,
                'event_type' => 'continuous_sample',
                'latitude' => $location['latitude'],
                'longitude' => $location['longitude'],
                'accuracy_meters' => $accuracy,
                'captured_at_utc' => $capturedValue,
                'verification_status' => $verificationStatus,
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        } else {
            $verificationStatus = (string) $existing;
        }

        return $verificationStatus;
    }

    private function strictUtcInstant(string $value): ?CarbonImmutable
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?Z\z/D', $value, $matches) !== 1) {
            return null;
        }
        $fraction = str_pad((string) ($matches[2] ?? ''), 6, '0');
        $normalized = $matches[1].'.'.$fraction.'+00:00';
        $instant = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $normalized);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($instant === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return CarbonImmutable::instance($instant)->utc();
    }

    private function outsideSamplesConfirmed(Employee $employee, AttendanceSession $session, CarbonImmutable $now): bool
    {
        $required = max(1, app(PolicySettings::class)->attendanceOutsideConfirmationSamples());
        $sampleInterval = max(1, app(PolicySettings::class)->attendanceLocationSampleIntervalSeconds());
        $maxAge = max(1, app(PolicySettings::class)->attendanceLocationMaxAgeSeconds());
        $samples = DB::table('attendance_location_records')
            ->where('employee_id', $employee->getKey())
            ->where('attendance_session_id', $session->getKey())
            ->where('event_type', 'continuous_sample')
            ->where('captured_at_utc', '>=', $now->subSeconds($maxAge)->format('Y-m-d H:i:s.u'))
            ->where('captured_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->orderByDesc('captured_at_utc')->orderByDesc('id')
            ->limit($required)->get(['verification_status', 'captured_at_utc']);
        if ($samples->count() < $required) {
            return false;
        }

        $previous = null;
        foreach ($samples as $sample) {
            if ($sample->verification_status !== 'outside_geofence') {
                return false;
            }
            $at = CarbonImmutable::parse($sample->captured_at_utc)->utc();
            if ($previous !== null && $previous->getTimestamp() - $at->getTimestamp() > $sampleInterval * 2) {
                return false;
            }
            $previous = $at;
        }

        return true;
    }
}
