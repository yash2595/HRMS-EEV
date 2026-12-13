<?php

namespace Tests\Unit;

use Tests\TestCase;

class LocalBrowserSessionConfigTest extends TestCase
{
    public function test_active_vite_ports_are_trusted_for_stateful_api_requests_and_cors(): void
    {
        foreach (['localhost:5173', '127.0.0.1:5173', 'localhost:5174', '127.0.0.1:5174', 'localhost:5175', '127.0.0.1:5175'] as $domain) {
            $this->assertContains($domain, config('sanctum.stateful'));
        }

        foreach (['http://localhost:5173', 'http://127.0.0.1:5173', 'http://localhost:5174', 'http://127.0.0.1:5174', 'http://localhost:5175', 'http://127.0.0.1:5175'] as $origin) {
            $this->assertContains($origin, config('cors.allowed_origins'));
        }

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->assertContains($method, config('cors.allowed_methods'));
        }
    }
}
