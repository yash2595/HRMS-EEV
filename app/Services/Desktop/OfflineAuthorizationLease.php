<?php

namespace App\Services\Desktop;

use Illuminate\Support\Str;
use LogicException;

class OfflineAuthorizationLease
{
    /** @param array{device_id: int, employee_id: int, system_access_session_id: int, attendance_session_id: int, attendance_day_id: int, work_mode_interval_id: int, issued_at_utc: string, expires_at_utc: string} $claims
     * @return array{lease_id: string, device_id: int, employee_id: int, system_access_session_id: int, attendance_session_id: int, attendance_day_id: int, work_mode_interval_id: int, issued_at_utc: string, expires_at_utc: string, signature: string}
     */
    public function issue(array $claims, ?string $leaseId = null): array
    {
        $lease = [
            // D1/D2 (2026-12-16): heartbeat re-issues the SAME lease id
            // until near expiry instead of minting a new UUID every 15s
            // (which stopped the desktop interval, leaked seconds into
            // unknown, and rewrote the credential file each heartbeat).
            'lease_id' => $leaseId !== null && Str::isUuid($leaseId) ? $leaseId : (string) Str::uuid(),
            ...$claims,
        ];
        $lease['signature'] = $this->signature($lease);

        return $lease;
    }

    /** @param array<string, mixed> $lease */
    public function verify(array $lease): bool
    {
        try {
            $expected = $this->signature($lease);
        } catch (\Throwable) {
            return false;
        }

        return isset($lease['signature'])
            && is_string($lease['signature'])
            && hash_equals($expected, $lease['signature']);
    }

    /** @param array<string, mixed> $lease */
    private function signature(array $lease): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('The application signing key is unavailable.');
        }
        if (Str::startsWith($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded === false || $decoded === '') {
                throw new LogicException('The application signing key is invalid.');
            }
            $key = $decoded;
        }

        $canonical = [
            'eev-desktop-offline-authorization-v2',
            (string) ($lease['lease_id'] ?? ''),
            (string) (int) ($lease['device_id'] ?? 0),
            (string) (int) ($lease['employee_id'] ?? 0),
            (string) (int) ($lease['system_access_session_id'] ?? 0),
            (string) (int) ($lease['attendance_session_id'] ?? 0),
            (string) (int) ($lease['attendance_day_id'] ?? 0),
            (string) (int) ($lease['work_mode_interval_id'] ?? 0),
            (string) ($lease['issued_at_utc'] ?? ''),
            (string) ($lease['expires_at_utc'] ?? ''),
        ];

        return hash_hmac('sha256', implode("\n", $canonical), $key);
    }
}
