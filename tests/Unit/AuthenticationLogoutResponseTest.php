<?php

namespace Tests\Unit;

use App\Http\Responses\AuthenticationLogoutResponse;
use Illuminate\Http\Request;
use Tests\TestCase;

class AuthenticationLogoutResponseTest extends TestCase
{
    public function test_logout_response_offers_shutdown_link_only_for_a_valid_server_session_reference(): void
    {
        $request = Request::create('/logout', 'POST');
        $request->attributes->set('desktop.logout_session_ref', str_repeat('a', 64));

        $response = app(AuthenticationLogoutResponse::class)->toResponse($request);

        $this->assertSame([
            'message' => 'Logged out.',
            'desktop_companion' => [
                'status' => 'shutdown_requested',
                'shutdown_url' => 'eevworkforce://session/end?session_ref='.str_repeat('a', 64),
            ],
        ], $response->getData(true));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_logout_response_omits_shutdown_link_without_a_valid_server_session_reference(): void
    {
        $request = Request::create('/logout', 'POST');
        $request->attributes->set('desktop.logout_session_ref', 'invalid');

        $response = app(AuthenticationLogoutResponse::class)->toResponse($request);

        $this->assertSame(['message' => 'Logged out.'], $response->getData(true));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }
}
