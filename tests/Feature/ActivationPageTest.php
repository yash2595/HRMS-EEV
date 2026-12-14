<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * GET /activate-invitation (standalone Blade page from the emailed link).
 * The 6-digit email OTP step is switchable (PolicySettings
 * `auth.activation_otp_required`, default OFF per Yash 2026-12-14):
 * while OFF the page must not ask for an OTP and activation works with
 * activation code + email; while ON the page offers the OTP request +
 * field and submit without OTP 422s.
 * Browser click-through is NOT covered here (no live browser in tests).
 */
class ActivationPageTest extends TestCase
{
    public function test_activation_page_hides_otp_when_step_disabled(): void
    {
        config(['auth-security.otp.required' => false]);

        $response = $this->get('/activate-invitation?email=emp%40example.test&token='.str_repeat('a', 64));

        $response->assertOk()
            ->assertDontSee('id="invite-otp"', false)
            ->assertDontSee('id="send-otp-btn"', false)
            ->assertSee('/api/v1/invitations/activate', false)
            ->assertSee('value="emp@example.test"', false);
    }

    public function test_activation_page_offers_otp_request_field_and_payload_when_enabled(): void
    {
        config(['auth-security.otp.required' => true]);

        $response = $this->get('/activate-invitation?email=emp%40example.test&token='.str_repeat('a', 64));

        $response->assertOk()
            ->assertSee('id="invite-otp"', false)
            ->assertSee('id="send-otp-btn"', false)
            ->assertSee('/api/v1/invitations/otp/request', false)
            ->assertSee('/api/v1/invitations/activate', false)
            ->assertSee("payload.otp = otpInput.value.trim()", false)
            ->assertSee('value="emp@example.test"', false);
    }

    public function test_activation_submit_without_otp_is_422_when_enabled(): void
    {
        config(['auth-security.otp.required' => true]);

        $this->postJson('/api/v1/invitations/activate', [
            'token' => str_repeat('a', 64),
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
    }
}
