<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\JwtTokenService;
use App\Services\Auth\JwtVerificationException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the additive JWT API-token routes (Group 5, Dec 2026).
 * Verifies the Bearer JWT (signature, issuer, expiry, deny-list) and
 * resolves the user. Sanctum routes are untouched — this middleware is
 * only attached to the /api/v1/auth/jwt/* routes.
 */
class AuthenticateJwt
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            return response()->json(['code' => 'jwt_missing', 'message' => 'A JWT bearer token is required.'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        try {
            $claims = app(JwtTokenService::class)->verify($token);
        } catch (JwtVerificationException $exception) {
            return response()->json(['code' => 'jwt_invalid', 'message' => $exception->getMessage()], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        $user = User::query()->whereKey((int) $claims['sub'])->first();
        if ($user === null || ! $user->canAuthenticate()) {
            return response()->json(['code' => 'jwt_invalid', 'message' => 'The token subject is not an eligible account.'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        // Resolve the user for THIS request only. Deliberately do NOT
        // call Auth::guard('web')->setUser(): the web guard is shared
        // session state, and a JWT must never log anyone into the web
        // session (nor leave auth residue for the next request).
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set('jwt.claims', $claims);

        return $next($request);
    }
}
