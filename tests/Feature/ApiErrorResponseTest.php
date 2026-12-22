<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiErrorResponseTest extends TestCase
{
    public function test_unauthenticated_api_requests_return_json_without_requiring_an_accept_header(): void
    {
        $this->call('GET', '/api/v1/me/workspaces', server: ['HTTP_ACCEPT' => ''])
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_api_requests_return_json_even_when_the_client_prefers_html(): void
    {
        $this->withHeader('Accept', 'text/html')
            ->get('/api/v1/me/workspaces')
            ->assertUnauthorized()
            ->assertHeader('content-type', 'application/json')
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_bare_api_path_returns_json_404_not_the_html_error_page(): void
    {
        // Fresh recheck 2026-12-16: live GET /api returned the HTML
        // "Not Found" page while /api/v1 returned JSON, because the
        // shouldRenderJsonWhen predicate only matched 'api/*'.
        $this->withHeader('Accept', 'text/html')
            ->get('/api')
            ->assertNotFound()
            ->assertHeader('content-type', 'application/json');
    }
}
