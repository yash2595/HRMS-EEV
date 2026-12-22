<?php

use App\Http\Middleware\AuthenticateBiometricDevice;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnsureAccountIsEligible;
use App\Http\Middleware\EnsureBrowserIdentity;
use App\Http\Middleware\EnsureWorkspaceContext;
use App\Http\Middleware\ForceJsonApiResponses;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security fix (Dec 2026 — Worker C H1): never trust every proxy.
        // `trustProxies(at: '*')` made $request->ip() client-controlled via
        // X-Forwarded-For, so the login throttle could be reset by rotating
        // the header. Only the loopback addresses plus the proxies in
        // TRUSTED_PROXIES (see config/trustedproxy.php) are trusted.
        // Loopback is ALWAYS merged in: on Render the edge router reaches
        // the container over ::1, so a TRUSTED_PROXIES value without
        // loopback (e.g. `10.0.0.0/8`) left no proxy trusted, the
        // X-Forwarded-Proto header was ignored, $request->isSecure()
        // was false, and RequireDesktopTls 426d every desktop endpoint
        // on live (2026-12-13). Parsed from env here because config()
        // is not available yet inside this closure. `*` is rejected.
        $trustedProxies = array_values(array_unique(array_merge(
            ['127.0.0.1', '::1'],
            array_filter(array_map(
                'trim', explode(',', (string) env('TRUSTED_PROXIES', '')),
            ), static fn (string $proxy): bool => $proxy !== '' && $proxy !== '*'),
        )));
        $middleware->trustProxies(at: $trustedProxies);
        $middleware->validateCsrfTokens(except: [
        ]);
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') || $request->expectsJson() ? null : '/');
        $middleware->api(prepend: [ForceJsonApiResponses::class]);
        // Stable per-browser identity cookie for desktop locality
        // binding (2026-12-14 cross-machine incident).
        $middleware->api(append: [EnsureBrowserIdentity::class]);
        $middleware->web(append: [EnsureBrowserIdentity::class]);
        // QA D2 (2026-12-17): security headers on every response
        // (HSTS on HTTPS only) — global, because the /up health route
        // bypasses the web group; web-server configs mirror them for
        // static files. Controller-set headers still win (middleware
        // never overwrites an existing header).
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'account.eligible' => EnsureAccountIsEligible::class,
            'workspace.context' => EnsureWorkspaceContext::class,
            'permission' => PermissionMiddleware::class,
            // M1 (Worker C; admin slice fixed Dec 2026, Worker J):
            // role middleware for routes whose inline check is
            // role-based, not permission-based (Admin/HR exemption
            // review). The inline checks stay as defence-in-depth.
            'role' => RoleMiddleware::class,
            'biometric.device' => AuthenticateBiometricDevice::class,
            'auth.jwt' => AuthenticateJwt::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api', 'api/*', 'login', 'logout', 'forgot-password', 'reset-password')
                || $request->expectsJson(),
        );
    })->create();
