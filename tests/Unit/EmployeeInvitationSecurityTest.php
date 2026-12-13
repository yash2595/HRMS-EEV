<?php

namespace Tests\Unit;

use App\Events\EmployeeInvitationIssued;
use App\Mail\EmployeeInvitationMail;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Services\Employees\EmployeeInvitationDelivery;
use App\Services\Employees\EmployeeInvitationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmployeeInvitationSecurityTest extends TestCase
{
    public function test_invitation_email_shows_manual_activation_credentials_without_exposing_them_in_debug_output(): void
    {
        $code = str_repeat('a', 64);
        $mail = new EmployeeInvitationMail('EEV-123', 'employee@example.test', $code,
            'https://portal.example.test/activate-invitation?token='.$code.'&email=employee%40example.test',
            CarbonImmutable::now('UTC')->addDay());

        $body = $mail->render();
        $this->assertStringContainsString('employee@example.test', $body);
        $this->assertStringContainsString($code, $body);
        $this->assertStringContainsString('Your employee ID is not the activation code', $body);
        $this->assertSame('[REDACTED]', $mail->__debugInfo()['activationCode']);
    }

    public function test_raw_token_hash_is_hidden_from_invitation_serialization(): void
    {
        $invitation = new EmployeeInvitation([
            'employee_id' => 1,
            'user_id' => 2,
            'issued_by_user_id' => 3,
            'recipient_email' => 'employee@example.test',
            'token_hash' => str_repeat('a', 64),
            'expires_at' => now('UTC')->addDay(),
        ]);
        $invitation->status = 'pending';

        $this->assertArrayNotHasKey('token_hash', $invitation->toArray());
        $this->assertSame('pending', $invitation->toArray()['status']);
    }

    public function test_failed_email_delivery_returns_the_one_time_code_without_caching_it(): void
    {
        $code = str_repeat('b', 64);
        config(['app.invitation_url' => 'https://portal.example.test/activate-invitation']);
        Event::listen(EmployeeInvitationIssued::class, static fn () => null);

        $employee = new Employee(['employee_number' => 'EEV-123']);
        $invitation = new EmployeeInvitation([
            'employee_id' => 1,
            'user_id' => 2,
            'issued_by_user_id' => 3,
            'recipient_email' => 'employee@example.test',
            'token_hash' => hash('sha256', $code),
            'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        ]);
        $invitation->setRelation('employee', $employee);

        $pendingMail = \Mockery::mock(PendingMail::class);
        Mail::shouldReceive('to')->once()->with('employee@example.test')->andReturn($pendingMail);
        $pendingMail->shouldReceive('send')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('test transport failure'));

        try {
            app(EmployeeInvitationDelivery::class)->send(new EmployeeInvitationIssued($invitation, $code));
            $this->fail('Failed email delivery must return a one-time code to the authorized inviter.');
        } catch (HttpResponseException $exception) {
            $response = $exception->getResponse();
            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame($code, $response->getData(true)['data']['activation_code']);
            $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
            $this->assertSame('no-cache', $response->headers->get('Pragma'));
        }
    }

    public function test_activation_rejects_malformed_token_before_any_database_lookup(): void
    {
        try {
            app(EmployeeInvitationService::class)->accept('not-a-token', 'StrongPassword!12345');
            $this->fail('Malformed invitation tokens must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }
    }

    public function test_activation_applies_the_secure_password_policy_before_database_lookup(): void
    {
        try {
            app(EmployeeInvitationService::class)->accept(str_repeat('a', 64), 'weak');
            $this->fail('Initial passwords must meet the configured security policy.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('password', $exception->errors());
        }
    }

    public function test_public_activation_endpoint_is_rate_limited(): void
    {
        config(['cache.default' => 'array']);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/v1/invitations/activate', [
                'token' => 'malformed-'.$attempt,
                'password' => 'StrongPassword!12345',
                'password_confirmation' => 'StrongPassword!12345',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/v1/invitations/activate', [
            'token' => 'malformed-extra',
            'password' => 'StrongPassword!12345',
            'password_confirmation' => 'StrongPassword!12345',
        ])->assertTooManyRequests();
    }
}
