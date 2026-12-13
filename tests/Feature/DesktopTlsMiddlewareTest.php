<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireDesktopTls;
use Illuminate\Http\Request;
use Tests\TestCase;

class DesktopTlsMiddlewareTest extends TestCase
{
    public function test_http_is_allowed_only_for_explicit_local_loopback_review_requests(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);
        $middleware = new RequireDesktopTls;

        foreach ([
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '127.0.0.1'],
            ['http://localhost/api/v1/desktop/heartbeat', '127.0.0.1'],
            ['http://[::1]/api/v1/desktop/heartbeat', '::1'],
        ] as [$url, $peer]) {
            $request = Request::create($url, 'POST', [], [], [], ['REMOTE_ADDR' => $peer]);
            $response = $middleware->handle($request, static fn () => response()->noContent());
            $this->assertSame(204, $response->getStatusCode());
        }
    }

    public function test_http_remains_blocked_for_remote_peers_non_loopback_hosts_and_non_local_environments(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);
        $middleware = new RequireDesktopTls;

        foreach ([
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '192.0.2.10'],
            // A private (RFC 1918) peer is NOT loopback: the Docker bridge
            // gateway used to be accepted, but a private peer is not proof
            // the request came from this machine.
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '172.17.0.1'],
            ['http://127.0.0.1/api/v1/desktop/heartbeat', '10.0.0.5'],
        ] as [$url, $peer]) {
            $request = Request::create($url, 'POST', [], [], [], ['REMOTE_ADDR' => $peer]);
            $response = $middleware->handle($request, static fn () => response()->noContent());
            $this->assertSame(426, $response->getStatusCode());
        }

        config(['app.env' => 'production']);
        $request = Request::create('http://127.0.0.1/api/v1/desktop/heartbeat', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $response = $middleware->handle($request, static fn () => response()->noContent());
        $this->assertSame(426, $response->getStatusCode());
    }

    /**
     * H2 fix: the loopback decision uses ONLY the socket peer. The Host
     * header is client-controlled and is never consulted — a request whose
     * peer really is 127.0.0.1 is local whatever Host it carries, and a
     * request whose peer is remote stays blocked whatever Host/XFF it
     * claims. These cases pin that down.
     */
    public function test_host_header_and_forwarded_for_never_decide_loopback(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);
        $middleware = new RequireDesktopTls;

        // Remote peer spoofing Host: 127.0.0.1 + X-Forwarded-For: 127.0.0.1
        // — the exact H2 bypass — must still be 426.
        $request = Request::create('http://127.0.0.1/api/v1/desktop/heartbeat', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_HOST' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ]);
        $response = $middleware->handle($request, static fn () => response()->noContent());
        $this->assertSame(426, $response->getStatusCode());

        // And a request with a spoofed XFF but a loopback peer is local
        // because the PEER is loopback — XFF plays no part either way.
        $request = Request::create('http://hrms.example.test/api/v1/desktop/heartbeat', 'POST', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]);
        $response = $middleware->handle($request, static fn () => response()->noContent());
        $this->assertSame(204, $response->getStatusCode());
    }

    public function test_server_side_allowlist_admits_a_listed_non_loopback_peer(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true, 'desktop.loopback_peers' => ['172.17.0.1', '10.0.0.0/8']]);
        $middleware = new RequireDesktopTls;

        foreach (['172.17.0.1', '10.0.0.5'] as $peer) {
            $request = Request::create('http://127.0.0.1/api/v1/desktop/heartbeat', 'POST', [], [], [], ['REMOTE_ADDR' => $peer]);
            $response = $middleware->handle($request, static fn () => response()->noContent());
            $this->assertSame(204, $response->getStatusCode(), "peer {$peer} should be allowlisted");
        }

        // A peer outside the allowlist is still blocked.
        $request = Request::create('http://127.0.0.1/api/v1/desktop/heartbeat', 'POST', [], [], [], ['REMOTE_ADDR' => '192.168.1.9']);
        $response = $middleware->handle($request, static fn () => response()->noContent());
        $this->assertSame(426, $response->getStatusCode());
    }

    public function test_https_is_still_accepted_when_loopback_review_mode_is_disabled(): void
    {
        config(['app.env' => 'production', 'desktop.allow_loopback_http' => false]);
        $request = Request::create('https://hrms.example.test/api/v1/desktop/heartbeat', 'POST');
        $response = (new RequireDesktopTls)->handle($request, static fn () => response()->noContent());

        $this->assertSame(204, $response->getStatusCode());
    }
}
