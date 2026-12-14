<?php

namespace App\Services\Employees;

use App\Events\EmployeeInvitationIssued;
use App\Mail\EmployeeInvitationMail;
use App\Support\SmtpConfiguration;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class EmployeeInvitationDelivery
{
    public function assertAvailable(): void
    {
        $issues = $this->configurationIssues();
        if ($issues !== []) {
            throw new HttpException(503, 'Invitation delivery is not configured: '.implode('; ', $issues).'. No employee record was created.');
        }
    }

    /** Manual activation-code path: is email delivery usable at all? */
    public function isConfigured(): bool
    {
        return $this->configurationIssues() === [];
    }

    /** @return list<string> */
    public function configurationIssues(): array
    {
        $url = config('app.invitation_url');
        $parts = is_string($url) ? parse_url($url) : false;
        $isTrustedUrl = is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && is_string($parts['host'] ?? null)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment']);
        if (! $isTrustedUrl) {
            $isTrustedUrl = $this->isLocalLoopbackActivationUrl($parts);
        }
        $mailer = (string) config('mail.default');
        $transport = config('mail.mailers.'.$mailer.'.transport');
        $hostingerToken = trim((string) config('mail.mailers.hostinger.api_token', ''));
        $hostingerSender = trim((string) config('mail.from.address', ''));
        $hostingerReady = $transport === 'hostinger'
            && $hostingerToken !== ''
            && filter_var($hostingerSender, FILTER_VALIDATE_EMAIL) !== false;
        $smtpReady = $transport === 'smtp' && SmtpConfiguration::smtpConfigured(
            (string) config('mail.mailers.smtp.host', ''),
            (int) config('mail.mailers.smtp.port', 0),
            config('mail.mailers.smtp.username'),
            config('mail.mailers.smtp.password'),
            $hostingerSender,
        );
        $mailerReady = $smtpReady
            || in_array($transport, ['sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)
            || $hostingerReady
            || (app()->environment('testing') && $mailer === 'array');

        $issues = [];
        if (! $isTrustedUrl) {
            $issues[] = 'set INVITATION_URL to the trusted HTTPS activation page';
        }
        if (! $mailerReady) {
            if ($transport === 'hostinger' && $hostingerToken === '') {
                $issues[] = 'set HOSTINGER_MAIL_API_TOKEN to a Hostinger Mail API token';
            } elseif ($transport === 'hostinger' && filter_var($hostingerSender, FILTER_VALIDATE_EMAIL) === false) {
                $issues[] = 'set MAIL_FROM_ADDRESS to the managed Hostinger mailbox address';
            } elseif ($transport === 'smtp' && ! $smtpReady) {
                $issues[] = 'configure MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, and a valid MAIL_FROM_ADDRESS for SMTP delivery';
            } else {
                $issues[] = 'configure MAIL_MAILER with a delivery-capable email transport';
            }
        }
        if (! Event::hasListeners(EmployeeInvitationIssued::class)) {
            $issues[] = 'register the employee invitation email listener';
        }

        return $issues;
    }

    /**
     * Local rehearsal/demo only: the local stack (artisan serve + Vite)
     * runs over plain HTTP on loopback, and the rehearsal .env points
     * INVITATION_URL at http://127.0.0.1:8000/activate-invitation. Production
     * keeps the HTTPS-only rule — this branch requires APP_ENV=local and a
     * loopback host, mirroring PasswordRecoveryController and
     * RequireDesktopTls. A non-loopback or non-local http URL is still
     * rejected, as is any URL carrying credentials or a fragment.
     */
    private function isLocalLoopbackActivationUrl(array|false $parts): bool
    {
        if (! app()->environment('local') || ! is_array($parts)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        return strtolower((string) ($parts['scheme'] ?? '')) === 'http'
            && in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['fragment']);
    }

    /**
     * @return string 'sent' or 'not_configured'. Transport failure still
     * throws the structured 503 carrying the activation code for the
     * authorized issuer. Not-configured no longer throws: provisioning/
     * reissue must still return the manual activation code with
     * delivery_status=not_configured instead of creating nothing.
     */
    public function send(EmployeeInvitationIssued $event): string
    {
        if (! $this->isConfigured()) {
            Log::warning('employee_invitation.delivery_not_configured', [
                'invitation_id' => (int) $event->invitation->id,
                'employee_id' => (int) $event->invitation->employee_id,
                'mailer' => (string) config('mail.default'),
            ]);

            return 'not_configured';
        }
        $baseUrl = (string) config('app.invitation_url');
        $separator = str_ends_with($baseUrl, '?') || str_ends_with($baseUrl, '&')
            ? ''
            : (str_contains($baseUrl, '?') ? '&' : '?');
        $invitationUrl = $baseUrl.$separator.http_build_query(
            ['token' => $event->token, 'email' => $event->invitation->recipient_email],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
        $employeeNumber = $event->invitation->relationLoaded('employee')
            ? $event->invitation->employee?->employee_number
            : $event->invitation->employee()->value('employee_number');

        if (! is_string($employeeNumber) || $employeeNumber === '') {
            throw new HttpException(503, 'Invitation delivery is temporarily unavailable.');
        }

        try {
            Mail::to($event->invitation->recipient_email)->send(new EmployeeInvitationMail(
                $employeeNumber,
                $event->invitation->recipient_email,
                $event->token,
                $invitationUrl,
                $event->invitation->expires_at,
            ));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Employee invitation email delivery failed.', [
                'invitation_id' => (int) $event->invitation->id,
                'employee_id' => (int) $event->invitation->employee_id,
                'transport' => (string) config('mail.default'),
                'exception_class' => $exception::class,
                'failure_reason' => config('mail.default') === 'hostinger' ? $exception->getMessage() : null,
            ]);

            throw new HttpResponseException(response()->json([
                'code' => 'invitation_delivery_failed',
                'message' => 'The account remains pending. Reissue the invitation to retry delivery.',
                'data' => [
                    'employee_id' => (int) $event->invitation->employee_id,
                    'employee_number' => $employeeNumber,
                    'invitation_id' => (int) $event->invitation->id,
                    'activation_code' => $event->token,
                ],
            ], 503)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache'));
        }

        return 'sent';
    }
}
