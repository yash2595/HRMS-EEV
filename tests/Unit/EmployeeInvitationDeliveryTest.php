<?php

namespace Tests\Unit;

use App\Events\EmployeeInvitationIssued;
use App\Services\Employees\EmployeeInvitationDelivery;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EmployeeInvitationDeliveryTest extends TestCase
{
    /**
     * Delivery-capable SMTP config (mirrors the Hostinger setup in the
     * rehearsal .env) so the URL check is the only thing under test.
     */
    private function withSmtpConfigured(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.hostinger.com',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => 'connect@example.test',
            'mail.mailers.smtp.password' => 'test-mailbox-password',
            'mail.from.address' => 'connect@example.test',
        ]);
    }

    private function runInEnvironment(string $environment, callable $callback): mixed
    {
        $previous = app()->environment();
        app()->detectEnvironment(fn () => $environment);

        try {
            return $callback();
        } finally {
            app()->detectEnvironment(fn () => $previous);
        }
    }

    public function test_local_loopback_http_activation_url_is_trusted(): void
    {
        $this->withSmtpConfigured();

        $this->runInEnvironment('local', function (): void {
            foreach ([
                'http://127.0.0.1:8000/activate-invitation',
                'http://localhost:8000/activate-invitation',
                'http://[::1]:8000/activate-invitation',
            ] as $url) {
                config(['app.invitation_url' => $url]);
                app(EmployeeInvitationDelivery::class)->assertAvailable();
                $this->addToAssertionCount(1);
            }
        });
    }

    public function test_local_http_activation_url_outside_loopback_is_rejected(): void
    {
        $this->withSmtpConfigured();

        $this->runInEnvironment('local', function (): void {
            config(['app.invitation_url' => 'http://192.168.1.10/activate-invitation']);

            try {
                app(EmployeeInvitationDelivery::class)->assertAvailable();
                $this->fail('A non-loopback http activation URL must still be rejected.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
                $this->assertStringContainsString('INVITATION_URL', $exception->getMessage());
            }
        });
    }

    public function test_local_http_activation_url_with_credentials_or_fragment_is_rejected(): void
    {
        $this->withSmtpConfigured();

        $this->runInEnvironment('local', function (): void {
            foreach ([
                'http://user:pass@127.0.0.1:8000/activate-invitation',
                'http://127.0.0.1:8000/activate-invitation#section',
            ] as $url) {
                config(['app.invitation_url' => $url]);

                try {
                    app(EmployeeInvitationDelivery::class)->assertAvailable();
                    $this->fail("Activation URL {$url} must still be rejected.");
                } catch (HttpException $exception) {
                    $this->assertSame(503, $exception->getStatusCode());
                    $this->assertStringContainsString('INVITATION_URL', $exception->getMessage());
                }
            }
        });
    }

    public function test_production_still_requires_https_activation_url(): void
    {
        $this->withSmtpConfigured();

        $this->runInEnvironment('production', function (): void {
            config(['app.invitation_url' => 'http://127.0.0.1:8000/activate-invitation']);

            try {
                app(EmployeeInvitationDelivery::class)->assertAvailable();
                $this->fail('Production must still reject a loopback http activation URL.');
            } catch (HttpException $exception) {
                $this->assertSame(503, $exception->getStatusCode());
                $this->assertStringContainsString('INVITATION_URL', $exception->getMessage());
            }

            config(['app.invitation_url' => 'https://portal.example.test/activate-invitation']);
            app(EmployeeInvitationDelivery::class)->assertAvailable();
            $this->addToAssertionCount(1);
        });
    }

    public function test_invitation_email_listener_is_registered(): void
    {
        $this->assertTrue(Event::hasListeners(EmployeeInvitationIssued::class));
    }
}
