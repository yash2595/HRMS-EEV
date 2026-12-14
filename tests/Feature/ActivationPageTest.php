<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * GET /activate-invitation (standalone Blade page from the emailed link)
 * must be able to complete the submit path: POST /api/v1/invitations/activate
 * requires the 6-digit first-login OTP, so the page must offer the OTP
 * request + field and include `otp` in its payload. Regression: the page
 * previously sent only token/email/password, so every submit 422'd.
 * Browser click-through is NOT covered here (no live browser in tests).
 */
class ActivationPageTest extends TestCase
{
    public function test_activation_page_offers_otp_request_field_and_payload(): void
    {
        $response = $this->get('/activate-invitation?email=emp%40example.test&token='.str_repeat('a', 64));

        $response->assertOk()
            ->assertSee('id="invite-otp"', false)
            ->assertSee('id="send-otp-btn"', false)
            ->assertSee('/api/v1/invitations/otp/request', false)
            ->assertSee('/api/v1/invitations/activate', false)
            ->assertSee("otp: document.getElementById('invite-otp').value.trim()", false)
            ->assertSee('value="emp@example.test"', false);
    }

    public function test_activation_submit_without_otp_is_422(): void
    {
        $this->postJson('/api/v1/invitations/activate', [
            'token' => str_repeat('a', 64),
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
    }
}
