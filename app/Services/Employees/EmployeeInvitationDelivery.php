<?php

namespace App\Services\Employees;

use App\Events\EmployeeInvitationIssued;
use App\Mail\EmployeeInvitationMail;
use App\Models\EmployeeInvitation;
use App\Support\RequestMemo;
use App\Support\SmtpConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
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
            $this->recordOutcome($event->invitation, 'not_configured', 'mail_not_configured');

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
            $this->recordOutcome($event->invitation, 'failed', 'invitation_data_unavailable');
            throw new HttpException(503, 'Invitation delivery is temporarily unavailable.');
        }

        // Deliberately synchronous, NOT queued (evaluated 2026-12-14):
        // the issuer's response contract depends on the outcome of
        // this exact send — transport failure returns a structured
        // 503 carrying the manual activation code, success /
        // not-configured returns delivery_status — so the issuer
        // knows immediately whether to share the code out-of-band.
        // Queueing would also persist the plain activation token in
        // the jobs payload. Delivery outcome tracking above/below
        // (recordOutcome) assumes this in-request result.
        try {
            Mail::to($event->invitation->recipient_email)->send(new EmployeeInvitationMail(
                $employeeNumber,
                $event->invitation->recipient_email,
                $event->token,
                $invitationUrl,
                $event->invitation->expires_at,
            ));
        } catch (TransportExceptionInterface $exception) {
            $this->recordOutcome($event->invitation, 'failed', 'transport_failure');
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
        } catch (\Throwable $exception) {
            // Non-transport mail errors (template, transport config,
            // provider SDK) must be just as visible to Admin as a
            // transport failure — record, then let the caller decide
            // (provision/reissue catch and still return the manual
            // activation code; the business transaction already
            // committed and must not roll back for mail).
            $this->recordOutcome($event->invitation, 'failed', 'delivery_error');
            Log::error('Employee invitation email delivery failed.', [
                'invitation_id' => (int) $event->invitation->id,
                'employee_id' => (int) $event->invitation->employee_id,
                'transport' => (string) config('mail.default'),
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }

        $this->recordOutcome($event->invitation, 'sent', null);

        return 'sent';
    }

    /**
     * Persist the delivery outcome on the invitation row so Admin can
     * see failed / not-configured invitations later (list + filter),
     * not only in the immediate provision/reissue response. Best
     * effort by design: recording must never break delivery or roll
     * back the business transaction, and pre-migration databases
     * without the columns simply skip it. Only a machine-readable
     * error code is stored — never a raw transport message.
     */
    public function recordOutcome(EmployeeInvitation $invitation, string $status, ?string $errorCode): void
    {
        try {
            if (! RequestMemo::hasColumn('employee_invitations', 'delivery_status')) {
                return;
            }
            $now = CarbonImmutable::now('UTC');
            $update = [
                'delivery_status' => $status,
                'delivery_error_code' => $errorCode,
                'delivery_attempted_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ];
            if ($status === 'sent') {
                $update['delivered_at_utc'] = $now->format('Y-m-d H:i:s.u');
            }
            DB::table('employee_invitations')
                ->where('id', $invitation->getKey())
                ->update(array_merge($update, [
                    'delivery_attempt_count' => DB::raw('delivery_attempt_count + 1'),
                ]));
            $invitation->forceFill([
                'delivery_status' => $status,
                'delivery_error_code' => $errorCode,
                'delivery_attempted_at_utc' => $now,
                'delivery_attempt_count' => (int) ($invitation->delivery_attempt_count ?? 0) + 1,
            ]);
            if ($status === 'sent') {
                $invitation->forceFill(['delivered_at_utc' => $now]);
            }
        } catch (\Throwable $exception) {
            Log::warning('employee_invitation.delivery_outcome_record_failed', [
                'invitation_id' => (int) $invitation->getKey(),
                'delivery_status' => $status,
                'exception_class' => $exception::class,
            ]);
        }
    }
}
