<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BiometricDeviceCredentialService
{
    private const TOKEN_NAME = 'biometric-ingestion';

    private const TOKEN_ABILITY = 'biometric:ingest';

    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return array{credential_id: int, token: string, expires_at: string} */
    public function rotate(User $actor, int $deviceId): array
    {
        return DB::transaction(function () use ($actor, $deviceId): array {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);
            if ($device->status !== 'active' || $device->archived_at !== null) {
                throw ValidationException::withMessages(['device' => 'Credentials can only be issued to an active device.']);
            }

            $previousCount = $device->tokens()->where('name', self::TOKEN_NAME)->count();
            // L3 (Dec 2026): 90d -> 30d, config-driven (adms.credential_ttl_days).
            $expiresAt = CarbonImmutable::now('UTC')->addDays((int) config('adms.credential_ttl_days', 30));
            $newToken = $device->createToken(self::TOKEN_NAME, [self::TOKEN_ABILITY], $expiresAt);
            $device->tokens()->where('name', self::TOKEN_NAME)->where('id', '<>', $newToken->accessToken->getKey())->delete();
            $this->audit->record($currentActor, 'biometric.device_credential_rotated', 'biometric_device', $device->id, [
                'active_credential_count' => $previousCount,
            ], [
                'credential_id' => (int) $newToken->accessToken->getKey(),
                'expires_at_utc' => $expiresAt->toISOString(),
            ]);

            return [
                'credential_id' => (int) $newToken->accessToken->getKey(),
                'token' => $newToken->plainTextToken,
                'expires_at' => $expiresAt->toISOString(),
            ];
        }, 3);
    }

    public function revoke(User $actor, int $deviceId): int
    {
        return DB::transaction(function () use ($actor, $deviceId): int {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);
            $count = $device->tokens()->where('name', self::TOKEN_NAME)->count();
            $device->tokens()->where('name', self::TOKEN_NAME)->delete();
            $this->audit->record($currentActor, 'biometric.device_credentials_revoked', 'biometric_device', $device->id, [
                'active_credential_count' => $count,
            ], [
                'active_credential_count' => 0,
            ]);

            return $count;
        }, 3);
    }
}
