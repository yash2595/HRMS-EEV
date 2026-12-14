<?php

namespace App\Http\Middleware;

use App\Support\BrowserIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issues the stable per-browser identity cookie (see BrowserIdentity)
 * on browser requests that do not carry one yet, and injects the new
 * value into the current request so login/handoff code in the same
 * request already sees it. Bearer-token companion requests are
 * skipped — the companion is not a browser and must never mint a
 * browser identity.
 */
class EnsureBrowserIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        if (BrowserIdentity::valueFromRequest($request) !== null
            || $request->bearerToken() !== null) {
            return $next($request);
        }

        $value = bin2hex(random_bytes(32));
        $request->cookies->set(BrowserIdentity::COOKIE, $value);

        $response = $next($request);
        $response->headers->setCookie(cookie(
            BrowserIdentity::COOKIE,
            $value,
            60 * 24 * 365,
            '/',
            null,
            $request->isSecure() || app()->environment('production'),
            true,
            false,
            'lax',
        ));

        return $response;
    }
}
