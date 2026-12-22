<?php

namespace Tests\Unit;

use App\Http\Middleware\RequireDesktopTls;
use App\Support\TrustedPortalUrl;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Origin simulation for the Hostinger production domain
 * (https://hrms.e2vllp.com, not live yet at 2026-12-16).
 *
 * The production .env template is the contract the senior deploys with;
 * this test feeds those exact values through the real config files and
 * the desktop TLS gate, so a template/config drift that would break
 * portal login, CORS, Sanctum stateful auth or desktop pairing on the
 * new domain fails here instead of on employees' first clock-in.
 */
class ProductionOriginConfigTest extends TestCase
{
    /** @return array<string, string> */
    private function productionEnvTemplate(): array
    {
        $values = [];
        foreach (file(base_path('.env.production.example'), FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value, " \t\"'");
        }

        return $values;
    }

    public function test_production_template_targets_hrms_e2vllp_origin_everywhere(): void
    {
        $env = $this->productionEnvTemplate();

        $this->assertSame('https://hrms.e2vllp.com', $env['APP_URL'] ?? null);
        $this->assertSame('hrms.e2vllp.com', $env['SANCTUM_STATEFUL_DOMAINS'] ?? null);
        $this->assertSame('https://hrms.e2vllp.com', $env['CORS_ALLOWED_ORIGINS'] ?? null);
        $this->assertSame('/downloads/E2V-Workforce-Setup.exe', $env['VITE_EEV_DESKTOP_DOWNLOAD_URL'] ?? null);
        $this->assertSame('false', $env['EEV_DESKTOP_ALLOW_LOOPBACK_HTTP'] ?? null);
    }

    public function test_cors_and_sanctum_configs_accept_the_production_origin(): void
    {
        $env = $this->productionEnvTemplate();
        $keys = ['CORS_ALLOWED_ORIGINS', 'SANCTUM_STATEFUL_DOMAINS'];
        $previous = [];
        foreach ($keys as $key) {
            $previous[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $env[$key];
            $_ENV[$key] = $env[$key];
            putenv($key.'='.$env[$key]);
        }

        try {
            $cors = require base_path('config/cors.php');
            $sanctum = require base_path('config/sanctum.php');
        } finally {
            foreach ($keys as $key) {
                [$server, $environment, $putenv] = $previous[$key];
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
                if ($environment === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $environment;
                }
                if ($putenv === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$putenv);
                }
            }
        }

        $this->assertContains('https://hrms.e2vllp.com', $cors['allowed_origins']);
        $this->assertNotContains('*', $cors['allowed_origins']);
        $this->assertTrue($cors['supports_credentials']);
        $this->assertContains('hrms.e2vllp.com', $sanctum['stateful']);
        $this->assertNotContains('localhost', $sanctum['stateful']);
    }

    public function test_trusted_portal_urls_derive_from_production_app_url(): void
    {
        $env = $this->productionEnvTemplate();

        $this->assertSame(
            'https://hrms.e2vllp.com/reset-password',
            TrustedPortalUrl::derive(null, $env['APP_URL'], '/reset-password'),
        );
        $this->assertSame(
            'https://hrms.e2vllp.com/activate-invitation',
            TrustedPortalUrl::derive(null, $env['APP_URL'], '/activate-invitation'),
        );
    }

    public function test_desktop_tls_gate_accepts_https_production_origin_and_rejects_http(): void
    {
        $middleware = new RequireDesktopTls;
        $next = static fn (Request $request) => response()->json(['ok' => true]);

        $https = Request::create('https://hrms.e2vllp.com/api/v1/desktop/enrollments/auto-pair', 'POST');
        $this->assertSame(200, $middleware->handle($https, $next)->getStatusCode());

        $http = Request::create('http://hrms.e2vllp.com/api/v1/desktop/enrollments/auto-pair', 'POST');
        $response = $middleware->handle($http, $next);
        $this->assertSame(426, $response->getStatusCode());
    }
}
