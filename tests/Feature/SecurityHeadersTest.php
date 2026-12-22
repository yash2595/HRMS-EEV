<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * QA 2026-12-17 D2: no security response headers anywhere and
 * X-Powered-By leaked the PHP version live. Laravel now sets the
 * headers for every web/api response (web-server configs mirror them
 * for static files); HSTS only on HTTPS so local HTTP rehearsal and
 * the loopback demo are never pinned to HTTPS.
 */
class SecurityHeadersTest extends TestCase
{
    public function test_https_response_carries_security_headers(): void
    {
        $response = $this->get('https://localhost/up');

        $response->assertOk();
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        // The SPA needs Google Fonts + the YouTube orientation player.
        self::assertStringContainsString('https://fonts.googleapis.com', $csp);
        self::assertStringContainsString('https://www.youtube.com', $csp);
        $permissions = (string) $response->headers->get('Permissions-Policy');
        // Geofence login needs geolocation on this origin; camera/mic off.
        self::assertStringContainsString('geolocation=(self)', $permissions);
        self::assertStringContainsString('camera=()', $permissions);
        self::assertStringContainsString('microphone=()', $permissions);
        self::assertStringContainsString('fullscreen=(self)', $permissions);
    }

    public function test_plain_http_response_has_no_hsts_but_keeps_other_headers(): void
    {
        $response = $this->get('http://localhost/up');

        $response->assertOk();
        $response->assertHeaderMissing('Strict-Transport-Security');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_api_response_carries_security_headers(): void
    {
        $response = $this->getJson('https://localhost/api/v1/invitations/activation-config');

        $response->assertOk();
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
