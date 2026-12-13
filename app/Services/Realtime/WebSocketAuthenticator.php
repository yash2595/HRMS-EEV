<?php

namespace App\Services\Realtime;

use App\Models\User;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Authenticates a WebSocket handshake the same way as the rest of the app:
 * a Sanctum personal access token. Browsers cannot set an Authorization
 * header on a WebSocket upgrade, so the token travels in the `?token=`
 * query parameter (see POST /api/v1/live/websocket-token, which mints a
 * short-lived token with the `live:websocket` ability).
 *
 * Rejects: missing token, unknown token, expired token, a token whose
 * abilities do not include `live:websocket` (unless it is a wildcard `*`
 * token, which Sanctum's `can()` already honours), a token belonging to a
 * non-User tokenable, and tokens for inactive / soft-deleted accounts.
 */
final class WebSocketAuthenticator
{
    public function resolveUserFromRequestTarget(string $requestTarget): ?User
    {
        $query = parse_url($requestTarget, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return null;
        }
        parse_str($query, $params);
        $token = $params[(string) config('realtime.token_param', 'token')] ?? null;

        return is_string($token) ? $this->resolveUser($token) : null;
    }

    public function resolveUser(string $plainTextToken): ?User
    {
        $plainTextToken = trim($plainTextToken);
        if ($plainTextToken === '') {
            return null;
        }
        $accessToken = PersonalAccessToken::findToken($plainTextToken);
        if ($accessToken === null) {
            return null;
        }
        if ($accessToken->expires_at !== null
            && CarbonImmutable::parse($accessToken->expires_at)->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            return null;
        }
        if (! $accessToken->can('live:websocket')) {
            return null;
        }
        $tokenable = $accessToken->tokenable;
        if (! $tokenable instanceof User) {
            return null;
        }
        if ($tokenable->account_status !== 'active' || $tokenable->trashed()) {
            return null;
        }

        return $tokenable;
    }
}
