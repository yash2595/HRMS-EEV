<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\JwtTokenService;
use App\Services\Auth\JwtVerificationException;
use App\Services\Employees\MfaSessionVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Additive JWT API-token endpoints (Group 5, Dec 2026).
 *
 * - POST /api/v1/auth/jwt/token (auth:sanctum): an already-authenticated
 *   API client exchanges its Sanctum session for a short-lived JWT.
 * - GET  /api/v1/auth/jwt/me (auth:jwt): proves the JWT authenticates —
 *   returns the token subject and its claims.
 * - POST /api/v1/auth/jwt/revoke (auth:sanctum): deny-lists the supplied
 *   JWT by jti; afterwards the token gets 401 everywhere.
 *
 * This does NOT replace Sanctum and does NOT accept username/password:
 * there is no password-grant JWT endpoint by design.
 */
class JwtTokenController extends Controller
{
    public function issue(Request $request, JwtTokenService $jwt): JsonResponse
    {
        $user = $request->user();
        // Same MFA pattern as MySessionsController: an MFA-enrolled user
        // with a verified MFA web session is fully signed in even though
        // canAuthenticate() is false for them by design.
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $data = $request->validate([
            'abilities' => ['sometimes', 'array', 'max:20'],
            'abilities.*' => ['string', 'max:64', \Illuminate\Validation\Rule::in((array) config('auth-security.jwt.allowed_abilities', ['read:me']))],
            'expires_in_seconds' => ['sometimes', 'integer', 'min:60', 'max:86400'],
        ]);

        $issued = $jwt->issue($user, $data['abilities'] ?? [], $data['expires_in_seconds'] ?? null);

        return response()->json(['data' => [
            'token' => $issued['token'],
            'token_type' => 'Bearer',
            'jti' => $issued['jti'],
            'expires_at_utc' => $issued['expires_at_utc'],
            'expires_in_seconds' => $issued['expires_in_seconds'],
        ]], 201)->header('Cache-Control', 'no-store, private');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $claims = $request->attributes->get('jwt.claims', []);

        return response()->json(['data' => [
            'user_id' => (int) $user->getKey(),
            'email' => $user->email,
            'name' => $user->name,
            'auth' => 'jwt',
            'jti' => $claims['jti'] ?? null,
            'abilities' => $claims['abilities'] ?? [],
            'expires_at_utc' => isset($claims['exp'])
                ? \Carbon\CarbonImmutable::createFromTimestampUTC((int) $claims['exp'])->toIso8601String()
                : null,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function revoke(Request $request, JwtTokenService $jwt): JsonResponse
    {
        $user = $request->user();
        // Same MFA pattern as MySessionsController: an MFA-enrolled user
        // with a verified MFA web session is fully signed in even though
        // canAuthenticate() is false for them by design.
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
        ]);

        try {
            $claims = $jwt->verify($data['token']);
        } catch (JwtVerificationException $exception) {
            return response()->json(['code' => 'jwt_invalid', 'message' => $exception->getMessage()], 422)
                ->header('Cache-Control', 'no-store, private');
        }

        if ((int) $claims['sub'] !== (int) $user->getKey()) {
            return response()->json(['code' => 'jwt_forbidden', 'message' => 'You can only revoke your own tokens.'], 403)
                ->header('Cache-Control', 'no-store, private');
        }

        $jwt->revokePayload($claims);

        return response()->json(['message' => 'JWT revoked.'])->header('Cache-Control', 'no-store, private');
    }
}
