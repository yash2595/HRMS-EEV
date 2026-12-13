<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class EmployeeInvitationMail extends Mailable
{
    private string $invitationUrl;

    public function __construct(
        public readonly string $employeeNumber,
        public readonly string $recipientEmail,
        #[\SensitiveParameter] private readonly string $activationCode,
        #[\SensitiveParameter] string $invitationUrl,
        public readonly CarbonInterface $expiresAt,
    ) {
        $this->invitationUrl = $invitationUrl;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Set up your EEV Workforce account');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.employee-invitation',
            text: 'emails.employee-invitation-text',
            with: [
                'employeeNumber' => $this->employeeNumber,
                'recipientEmail' => $this->recipientEmail,
                'activationCode' => $this->activationCode,
                'invitationUrl' => $this->invitationUrl,
                'expiresAt' => $this->expiresAt,
            ],
        );
    }

    public function __debugInfo(): array
    {
        return [
            'employeeNumber' => $this->employeeNumber,
            'recipientEmail' => $this->recipientEmail,
            'activationCode' => '[REDACTED]',
            'invitationUrl' => '[REDACTED]',
            'expiresAt' => $this->expiresAt,
        ];
    }
}
