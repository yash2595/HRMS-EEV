<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Per-device shared secret for ADMS iclock ingestion (H3 fix, Dec 2026).
 *
 * The secret is a 256-bit random value stored encrypted with the
 * application key (Crypt::encryptString). Reversible storage is deliberate:
 * HMAC verification must recompute HMAC(secret, payload) server-side, which
 * a one-way hash cannot do. The database alone reveals no secret; the
 * plaintext is shown once to the admin at issue time and never stored or
 * returned again.
 *
 * Verification accepts, in order:
 *  - a socket peer in `adms.ip_allowlist` (interim control for hardware
 *    that cannot sign — office egress IPs only);
 *  - a valid Sanctum token with the `biometric:ingest` ability issued to
 *    this device (the pre-existing credential path);
 *  - `Authorization: Bearer <secret>` (constant-time comparison);
 *  - `X-ADMS-Signature: HMAC-SHA256(secret, canonical_payload)` where the
 *    canonical payload is the raw POST body, or the raw query string for
 *    GET requests (constant-time comparison).
 */
class AdmsDeviceSecretService
{
    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly OrganizationAudit $audit,
    ) {}

    /**
     * Issue (or rotate) the device secret. Returns the plaintext secret —
     * it is shown ONCE to the admin and never stored or returned again.
     *
     * @return array{secret: string, configured_at: string}
     */
    public function issue(User $actor, int $deviceId): array
    {
        return DB::transaction(function () use ($actor, $deviceId): array {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'biometric.devices.manage', $device);
            if ($device->status !== 'active' || $device->archived_at !== null) {
                throw ValidationException::withMessages(['device' => 'A device secret can only be issued to an active device.']);
            }

            $secret = bin2hex(random_bytes(32));
            $now = CarbonImmutable::now('UTC');
            $device->forceFill([
                'api_secret_encrypted' => Crypt::encryptString($secret),
                'api_secret_rotated_at' => $now->format('Y-m-d H:i:s.u'),
            ])->save();

            $this->audit->record($currentActor, 'biometric.device_adms_secret_issued', 'biometric_device', $device->id, null, [
                'configured_at_utc' => $now->toISOString(),
            ]);

            return ['secret' => $secret, 'configured_at' => $now->toISOString()];
        }, 3);
    }

    /**
     * Verify an iclock request for a device. A device with no secret
     * configured can only pass via the IP allowlist — never by serial
     * number alone.
     */
    public function verify(BiometricDevice $device, Request $request): bool
    {
        if ($this->isAllowlistedPeer($request)) {
            Log::info('ADMS request accepted via IP allowlist.', [
                'device_id' => $device->getKey(),
                'peer' => $request->server->get('REMOTE_ADDR'),
            ]);

            return true;
        }

        if ($this->verifySanctumToken($device, $request)) {
            return true;
        }

        $secret = $this->decryptSecret($device);
        if ($secret === null) {
            return false;
        }

        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '' && ! str_contains($bearer, '|')) {
            return hash_equals($secret, $bearer);
        }

        $signature = $request->headers->get((string) config('adms.signature_header', 'X-ADMS-Signature'));
        if (! is_string($signature) || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $this->canonicalPayload($request), $secret);

        return hash_equals($expected, strtolower(trim($signature)));
    }

    /**
     * The canonical payload a device signs: the raw POST body, or the raw
     * query string for GETs (handshake / command poll carry no body).
     */
    public function canonicalPayload(Request $request): string
    {
        if ($request->isMethodCacheable()) {
            return (string) ($request->server->get('QUERY_STRING') ?? '');
        }

        return (string) $request->getContent();
    }

    /** Whether the device has a secret configured (admin UI + 401 reason). */
    public function hasSecret(BiometricDevice $device): bool
    {
        return is_string($device->api_secret_encrypted) && $device->api_secret_encrypted !== '';
    }

    private function decryptSecret(BiometricDevice $device): ?string
    {
        if (! $this->hasSecret($device)) {
            return null;
        }

        try {
            $secret = Crypt::decryptString($device->api_secret_encrypted);
        } catch (\Throwable) {
            Log::warning('ADMS device secret could not be decrypted.', ['device_id' => $device->getKey()]);

            return null;
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private function isAllowlistedPeer(Request $request): bool
    {
        $peer = $request->server->get('REMOTE_ADDR');
        if (! is_string($peer) || $peer === '') {
            return false;
        }

        foreach ((array) config('adms.ip_allowlist', []) as $allowed) {
            if (! is_string($allowed) || $allowed === '') {
                continue;
            }
            if ($this->ipMatches($peer, $allowed)) {
                return true;
            }
        }

        return false;
    }

    private function verifySanctumToken(BiometricDevice $device, Request $request): bool
    {
        $bearer = $request->bearerToken();
        if (! is_string($bearer) || ! str_contains($bearer, '|')) {
            return false;
        }

        [$id, $token] = explode('|', $bearer, 2);
        if (! ctype_digit($id) || $token === '') {
            return false;
        }

        $accessToken = PersonalAccessToken::query()->whereKey((int) $id)->first();
        if ($accessToken === null || $accessToken->tokenable_type !== BiometricDevice::class
            || (int) $accessToken->tokenable_id !== (int) $device->getKey()) {
            return false;
        }
        if ($accessToken->expires_at !== null && $accessToken->expires_at->isPast()) {
            return false;
        }
        if (! $accessToken->can('biometric:ingest')) {
            return false;
        }

        return hash_equals($accessToken->token, hash('sha256', $token));
    }

    private function ipMatches(string $ip, string $allowed): bool
    {
        if (str_contains($allowed, '/')) {
            [$network, $prefix] = explode('/', $allowed, 2);
            $prefix = (int) $prefix;
            $ipPacked = @inet_pton($ip);
            $networkPacked = @inet_pton($network);
            if ($ipPacked === false || $networkPacked === false || strlen($ipPacked) !== strlen($networkPacked)) {
                return false;
            }
            $bits = strlen($ipPacked) * 8;
            if ($prefix < 0 || $prefix > $bits) {
                return false;
            }
            $fullBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;
            if (substr($ipPacked, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
                return false;
            }
            if ($remainingBits === 0) {
                return true;
            }
            $mask = (0xff << (8 - $remainingBits)) & 0xff;

            return (ord($ipPacked[$fullBytes]) & $mask) === (ord($networkPacked[$fullBytes]) & $mask);
        }

        $a = @inet_pton($ip);
        $b = @inet_pton($allowed);

        return $a !== false && $b !== false && $a === $b;
    }
}
