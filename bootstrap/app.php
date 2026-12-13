<?php

use App\Http\Middleware\AuthenticateBiometricDevice;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnsureAccountIsEligible;
use App\Http\Middleware\EnsureWorkspaceContext;
use App\Http\Middleware\ForceJsonApiResponses;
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
        // the header. Only the proxies in TRUSTED_PROXIES (default loopback
        // only; see config/trustedproxy.php) are trusted. Parsed from env
        // here because config() is not available yet inside this closure.
        $trustedProxies = array_values(array_filter(array_map(
            'trim', explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1')),
        ), static fn (string $proxy): bool => $proxy !== ''));
        $middleware->trustProxies(at: $trustedProxies !== [] ? $trustedProxies : ['127.0.0.1', '::1']);
        $middleware->validateCsrfTokens(except: [
            'iclock/cdata',
            'iclock/cdata.aspx',
            'iclock/devicecmd',
            'iclock/devicecmd.aspx',
        ]);
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') || $request->expectsJson() ? null : '/');
        $middleware->api(prepend: [ForceJsonApiResponses::class]);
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
            fn (Request $request, Throwable $exception): bool => $request->is('api/*', 'login', 'logout', 'forgot-password', 'reset-password')
                || $request->expectsJson(),
        );
    })->create();
