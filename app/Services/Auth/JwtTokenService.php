<?php

namespace App\Services\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Additive JWT API-token path (Group 5, Dec 2026). Sanctum stays the
 * login/session auth and NO existing login flow changes: a JWT is issued
 * only to a user who is already Sanctum-authenticated, and it guards the
 * clearly-marked /api/v1/auth/jwt/* route(s) only.
 *
 * Implementation: RFC 7519 HS256 (header.payload.signature) with
 * hash_hmac('sha256') and constant-time comparison — no new dependency
 * (no composer binary in this VM, no JWT package in vendor). Any
 * standards-compliant JWT library can verify these tokens.
 *
 * - Signing key: JWT_SECRET when set, else HMAC-derived from APP_KEY.
 * - Claims: iss, sub (user id), iat, exp, jti, abilities.
 * - Expiry: default 1h, capped at 24h.
 * - Revocation: jti deny-list in `jwt_revoked_tokens`; verify() rejects
 *   listed jtis, and expired tokens are rejected by exp.
 * - Does NOT replace Sanctum, does NOT issue tokens from username/
 *   password, does NOT cover the portal web session or desktop pairing.
 */
class JwtTokenService
{
    public function issue(User $user, array $abilities = [], ?int $ttlSeconds = null): array
    {
        $allowed = (array) config('auth-security.jwt.allowed_abilities', ['read:me']);
        $abilities = array_values(array_unique(array_map('strval', $abilities)));
        if (array_diff($abilities, $allowed) !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'abilities' => 'Only these JWT abilities may be requested: '.implode(', ', $allowed).'.',
            ]);
        }
        $ttl = $ttlSeconds ?? (int) config('auth-security.jwt.ttl_seconds', 3600);
        $ttl = min(max(60, $ttl), (int) config('auth-security.jwt.max_ttl_seconds', 86400));
        $now = CarbonImmutable::now('UTC');
        $jti = Str::uuid()->toString();

        $payload = [
            'iss' => (string) config('auth-security.jwt.issuer', 'eev-workforce'),
            'sub' => (string) $user->getKey(),
            'iat' => $now->getTimestamp(),
            'exp' => $now->addSeconds($ttl)->getTimestamp(),
            'jti' => $jti,
            'abilities' => array_values(array_unique($abilities)),
        ];

        return [
            'token' => $this->encode($payload),
            'jti' => $jti,
            'expires_at_utc' => $now->addSeconds($ttl)->toIso8601String(),
            'expires_in_seconds' => $ttl,
        ];
    }

    /** @return array<string, mixed> Decoded claims. @throws JwtVerificationException */
    public function verify(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new JwtVerificationException('Malformed token.');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $header = $this->decodeJson($encodedHeader, 'header');
        if (($header['alg'] ?? null) !== 'HS256' || ($header['typ'] ?? null) !== 'JWT') {
            throw new JwtVerificationException('Unsupported token header.');
        }

        $expected = $this->sign($encodedHeader.'.'.$encodedPayload);
        if (! hash_equals($expected, $encodedSignature)) {
            throw new JwtVerificationException('Invalid signature.');
        }

        $payload = $this->decodeJson($encodedPayload, 'payload');
        $now = CarbonImmutable::now('UTC')->getTimestamp();

        if (($payload['iss'] ?? null) !== (string) config('auth-security.jwt.issuer', 'eev-workforce')) {
            throw new JwtVerificationException('Invalid issuer.');
        }
        if (! isset($payload['sub']) || ! isset($payload['exp']) || ! isset($payload['jti'])) {
            throw new JwtVerificationException('Missing required claims.');
        }
        if ((int) $payload['exp'] <= $now) {
            throw new JwtVerificationException('Token has expired.');
        }
        if (isset($payload['nbf']) && (int) $payload['nbf'] > $now) {
            throw new JwtVerificationException('Token is not yet valid.');
        }

        $revoked = DB::table('jwt_revoked_tokens')->where('jti', (string) $payload['jti'])->exists();
        if ($revoked) {
            throw new JwtVerificationException('Token has been revoked.');
        }

        return $payload;
    }

    /** Revoke a token by its jti (deny-list until its expiry). */
    public function revoke(string $jti, int $userId, CarbonImmutable $expiresAt): void
    {
        DB::table('jwt_revoked_tokens')->updateOrInsert(
            ['jti' => $jti],
            [
                'user_id' => $userId,
                'expires_at_utc' => $expiresAt,
                'revoked_at_utc' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
                'created_at' => CarbonImmutable::now('UTC'),
            ],
        );
    }

    /** Revoke using a decoded payload (as returned by verify()). */
    public function revokePayload(array $payload): void
    {
        $this->revoke(
            (string) $payload['jti'],
            (int) $payload['sub'],
            CarbonImmutable::createFromTimestampUTC((int) $payload['exp']),
        );
    }

    private function encode(array $payload): string
    {
        $header = $this->base64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $body = $this->base64Url(json_encode($payload, JSON_THROW_ON_ERROR));

        return $header.'.'.$body.'.'.$this->sign($header.'.'.$body);
    }

    private function sign(string $data): string
    {
        return $this->base64Url(hash_hmac('sha256', $data, $this->secret(), true));
    }

    private function secret(): string
    {
        $configured = (string) config('auth-security.jwt.secret', '');
        if ($configured !== '') {
            return $configured;
        }

        // No JWT_SECRET configured: derive a stable key from APP_KEY so
        // tokens verify across requests without storing a second secret.
        return hash_hmac('sha256', 'eev-workforce-jwt', (string) config('app.key'));
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $encoded, string $part): array
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($decoded === false) {
            throw new JwtVerificationException("Malformed token {$part}.");
        }
        $data = json_decode($decoded, true);
        if (! is_array($data)) {
            throw new JwtVerificationException("Malformed token {$part}.");
        }

        return $data;
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
