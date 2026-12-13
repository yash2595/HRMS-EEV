<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\TestCase;

class HostingerMailApiTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.mailers.hostinger.api_token' => 'test-api-token',
            'mail.mailers.hostinger.mailbox_resource_id' => '',
            'mail.mailers.hostinger.timeout' => 2,
            'mail.from.address' => 'connect@example.test',
            'mail.from.name' => 'EEV Workforce',
        ]);

        Mail::purge('hostinger');
    }

    public function test_hostinger_transport_resolves_sender_and_posts_a_complete_email_over_https(): void
    {
        Http::fake([
            'api.mail.hostinger.com/api/v1/me' => Http::response([
                'data' => [
                    'mailboxes' => [
                        ['address' => 'other@example.test', 'resourceId' => 'mailbox-other'],
                        ['address' => 'connect@example.test', 'resourceId' => 'mailbox-sender'],
                    ],
                ],
            ], 200),
            'api.mail.hostinger.com/api/v1/mailboxes/*/send' => Http::response(null, 204),
        ]);

        Mail::mailer('hostinger')->html(
            '<p>Activation link</p>',
            function ($message): void {
                $message->to('employee@example.test')
                    ->cc('manager@example.test')
                    ->bcc('audit@example.test')
                    ->subject('Set up your account');
            },
        );

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.mail.hostinger.com/api/v1/me'
                && $request->hasHeader('Authorization', 'Bearer test-api-token');
        });
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.mail.hostinger.com/api/v1/mailboxes/mailbox-sender/send'
                && $request->hasHeader('Authorization', 'Bearer test-api-token')
                && $request['to'] === ['employee@example.test']
                && $request['cc'] === ['manager@example.test']
                && $request['bcc'] === ['audit@example.test']
                && $request['subject'] === 'Set up your account'
                && $request['html'] === '<p>Activation link</p>'
                && $request['displayName'] === 'EEV Workforce';
        });
    }

    public function test_hostinger_transport_uses_configured_mailbox_id_without_lookup(): void
    {
        config(['mail.mailers.hostinger.mailbox_resource_id' => 'mailbox-explicit']);

        Http::fake([
            'api.mail.hostinger.com/api/v1/mailboxes/mailbox-explicit/send' => Http::response(null, 204),
        ]);

        Mail::mailer('hostinger')->raw('Activation text', function ($message): void {
            $message->to('employee@example.test')->subject('Invitation');
        });

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/mailbox-explicit/send')
            && $request['text'] === 'Activation text');
    }

    public function test_hostinger_api_failure_is_reported_without_echoing_response_secrets(): void
    {
        config(['mail.mailers.hostinger.mailbox_resource_id' => 'mailbox-explicit']);
        Http::fake([
            'api.mail.hostinger.com/api/v1/mailboxes/mailbox-explicit/send' => Http::response([
                'error' => 'test-api-token must never be echoed',
            ], 401),
        ]);

        try {
            Mail::mailer('hostinger')->raw('Activation text', function ($message): void {
                $message->to('employee@example.test')->subject('Invitation');
            });
            $this->fail('An unauthorized API response must fail delivery.');
        } catch (TransportExceptionInterface $exception) {
            $this->assertStringNotContainsString('test-api-token', $exception->getMessage());
        }
    }
}
