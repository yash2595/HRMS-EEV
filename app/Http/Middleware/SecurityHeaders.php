<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA 2026-12-17 D2: the live portal sent no security headers and leaked
 * `X-Powered-By: PHP/x.y.z`. Laravel sets the headers here for every
 * web/api response; deploy/nginx-eev.conf, public/.htaccess and
 * docker/apache-hrms.conf mirror the same set for static files (SPA
 * shell, hashed bundles, installer) that never reach Laravel. Keep the
 * three copies in sync — scripts/qa-all greps for drift.
 *
 * Rules:
 * - HSTS only when the request itself is HTTPS, so local plain-HTTP
 *   rehearsal / loopback demo can never pin a browser to HTTPS.
 * - A header a controller already set (e.g. document downloads send
 *   `Content-Security-Policy: default-src 'none'; sandbox`) is never
 *   overwritten.
 * - X-Powered-By is stripped here, but PHP only stops emitting it for
 *   static/non-Laravel responses with `expose_php = Off` in php.ini
 *   (runbook section 1/5; Dockerfile sets it for the Render image).
 */
class SecurityHeaders
{
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; "
        ."script-src 'self' https://www.youtube.com; "
        ."style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        ."font-src 'self' data: https://fonts.gstatic.com; "
        ."img-src 'self' data: blob:; "
        ."media-src 'self' blob:; "
        ."connect-src 'self'; "
        .'frame-src https://www.youtube.com https://www.youtube-nocookie.com; '
        ."object-src 'none'; base-uri 'self'; form-action 'self'; "
        ."frame-ancestors 'none'";

    public const PERMISSIONS_POLICY = 'geolocation=(self), camera=(), '
        .'microphone=(), payment=(), usb=(), fullscreen=(self)';

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $headers = [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
        $response->headers->remove('X-Powered-By');

        return $response;
    }
}
