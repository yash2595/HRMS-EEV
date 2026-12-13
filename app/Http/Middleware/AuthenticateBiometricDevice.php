<?php

namespace App\Http\Middleware;

use App\Models\BiometricDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateBiometricDevice
{
    private const ABILITY = 'biometric:ingest';

    private const RATE_LIMIT = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS is required for device ingestion.'], 400);
        }

        $plainTextToken = $request->bearerToken();
        $accessToken = is_string($plainTextToken) && $plainTextToken !== ''
            ? PersonalAccessToken::findToken($plainTextToken)
            : null;

        if ($accessToken === null
            || ! is_array($accessToken->abilities)
            || ! in_array(self::ABILITY, $accessToken->abilities, true)
            || ($accessToken->expires_at !== null && $accessToken->expires_at->isPast())) {
            return response()->json(['message' => 'Device authentication failed.'], 401);
        }

        $device = $accessToken->tokenable;
        if (! $device instanceof BiometricDevice || $device->status !== 'active' || $device->archived_at !== null) {
            return response()->json(['message' => 'Device authentication failed.'], 401);
        }

        $rateLimitKey = 'biometric-device-ingestion:'.(int) $device->getKey();
        if (RateLimiter::tooManyAttempts($rateLimitKey, self::RATE_LIMIT)) {
            return response()->json(['message' => 'Device ingestion rate limit exceeded.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($rateLimitKey));
        }
        RateLimiter::hit($rateLimitKey, 60);

        $accessToken->forceFill(['last_used_at' => now('UTC')])->save();
        $request->attributes->set('biometric.device', $device);

        return $next($request);
    }
}
