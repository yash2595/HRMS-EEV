<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class FirstLoginOtpMail extends Mailable
{
    public function __construct(
        public readonly string $recipientName,
        #[SensitiveParameter] private readonly string $code,
        public readonly CarbonInterface $expiresAt,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your E2V Workforce activation code');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.first-login-otp',
            text: 'emails.first-login-otp-text',
            with: [
                'recipientName' => $this->recipientName,
                'code' => $this->code,
                'expiresAt' => $this->expiresAt,
            ],
        );
    }

    public function __debugInfo(): array
    {
        return [
            'recipientName' => $this->recipientName,
            'code' => '[REDACTED]',
            'expiresAt' => $this->expiresAt,
        ];
    }
}
