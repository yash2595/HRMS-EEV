<?php

namespace Tests\Unit;

use App\Support\SmtpConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmtpConfigurationTest extends TestCase
{
    public function test_explicit_smtp_selection_is_not_replaced_by_hostinger_api_transport(): void
    {
        $this->assertSame('smtp', SmtpConfiguration::defaultMailer('smtp', true, 'api-token', true));
    }

    public function test_production_log_default_selects_a_configured_smtp_mailbox(): void
    {
        $this->assertSame('smtp', SmtpConfiguration::defaultMailer('log', true, '', true));
    }

    public function test_hostinger_api_default_falls_back_to_smtp_when_no_api_token_exists(): void
    {
        $this->assertSame('smtp', SmtpConfiguration::defaultMailer('hostinger', true, '', true));
    }

    public function test_production_log_default_selects_hostinger_api_when_a_token_is_present(): void
    {
        $this->assertSame('hostinger', SmtpConfiguration::defaultMailer('log', true, 'api-token', true));
    }

    public function test_nonproduction_mailer_selection_is_preserved(): void
    {
        $this->assertSame('log', SmtpConfiguration::defaultMailer('log', false, 'api-token', true));
    }

    public function test_smtp_requires_a_complete_authenticated_mailbox_configuration(): void
    {
        $this->assertTrue(SmtpConfiguration::smtpConfigured(
            'smtp.hostinger.com', 465, 'connect@example.test', 'secret', 'connect@example.test',
        ));
        $this->assertFalse(SmtpConfiguration::smtpConfigured(
            'smtp.hostinger.com', 465, 'connect@example.test', '', 'connect@example.test',
        ));
    }

    #[DataProvider('schemeCases')]
    public function test_smtp_security_mode_matches_the_port_and_legacy_settings(?string $scheme, ?string $encryption, int $port, ?string $expected): void
    {
        $this->assertSame($expected, SmtpConfiguration::scheme($scheme, $encryption, $port));
    }

    public static function schemeCases(): array
    {
        return [
            'Hostinger SSL port defaults to implicit TLS' => [null, null, 465, 'smtps'],
            'legacy SSL setting is normalized' => [null, 'ssl', 465, 'smtps'],
            'SSL slash TLS label is normalized' => ['SSL/TLS', null, 465, 'smtps'],
            'wrong plain SMTP scheme on SSL port is corrected' => ['smtp', null, 465, 'smtps'],
            'STARTTLS uses SMTP scheme' => [null, 'tls', 587, 'smtp'],
            'unset scheme on ordinary SMTP port stays automatic' => [null, null, 2525, null],
        ];
    }

    public function test_example_sender_falls_back_to_the_authenticated_mailbox(): void
    {
        $this->assertSame(
            'connect@example.test',
            SmtpConfiguration::senderAddress('hello@example.com', 'connect@example.test'),
        );
        $this->assertSame(
            'custom@example.test',
            SmtpConfiguration::senderAddress('custom@example.test', 'connect@example.test'),
        );
    }
}
