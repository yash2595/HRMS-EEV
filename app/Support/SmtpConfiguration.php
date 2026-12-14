<?php

namespace App\Support;

final class SmtpConfiguration
{
    public static function defaultMailer(
        string $configuredMailer,
        bool $production,
        ?string $hostingerApiToken,
        bool $smtpConfigured,
    ): string {
        if (! $production) {
            return $configuredMailer;
        }

        if ($configuredMailer === 'hostinger') {
            return trim((string) $hostingerApiToken) === '' && $smtpConfigured
                ? 'smtp'
                : $configuredMailer;
        }

        if (! in_array($configuredMailer, ['log', 'array'], true)) {
            return $configuredMailer;
        }

        if (trim((string) $hostingerApiToken) !== '') {
            return 'hostinger';
        }

        return $smtpConfigured ? 'smtp' : $configuredMailer;
    }

    public static function smtpConfigured(
        ?string $host,
        int $port,
        ?string $username,
        ?string $password,
        ?string $fromAddress,
    ): bool {
        return trim((string) $host) !== ''
            && $port >= 1
            && $port <= 65535
            && trim((string) $username) !== ''
            && trim((string) $password) !== ''
            && filter_var(trim((string) $fromAddress), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Is the configured default mailer actually able to deliver?
     * Mirrors the invitation-delivery checks: hostinger needs its API
     * token + a valid from address, smtp needs host/port/user/pass/from
     * complete, failover/roundrobin need at least one delivering
     * sub-mailer (a failover to `log` alone does not deliver), and
     * log/array never deliver (array only when explicitly allowed for
     * the testing environment).
     */
    public static function mailConfiguredFromConfig(bool $allowTestingArray = false): bool
    {
        return self::mailerConfigured((string) config('mail.default'), $allowTestingArray, []);
    }

    /** @param list<string> $seen */
    private static function mailerConfigured(string $mailer, bool $allowTestingArray, array $seen): bool
    {
        if ($mailer === '' || in_array($mailer, $seen, true)) {
            return false;
        }
        $seen[] = $mailer;
        $transport = (string) config('mail.mailers.'.$mailer.'.transport', '');
        $fromAddress = trim((string) config('mail.from.address', ''));

        return match ($transport) {
            'hostinger' => trim((string) config('mail.mailers.hostinger.api_token', '')) !== ''
                && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) !== false,
            'smtp' => self::smtpConfigured(
                (string) config('mail.mailers.smtp.host', ''),
                (int) config('mail.mailers.smtp.port', 0),
                config('mail.mailers.smtp.username'),
                config('mail.mailers.smtp.password'),
                $fromAddress,
            ),
            'failover', 'roundrobin' => collect((array) config('mail.mailers.'.$mailer.'.mailers', []))
                ->contains(fn ($sub): bool => is_string($sub) && self::mailerConfigured($sub, $allowTestingArray, $seen)),
            'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun' => true,
            'array' => $allowTestingArray && app()->environment('testing'),
            default => false,
        };
    }

    public static function scheme(?string $scheme, ?string $legacyEncryption, int $port): ?string
    {
        $port = max(0, $port);
        $candidates = [$scheme, $legacyEncryption];

        foreach ($candidates as $candidate) {
            $value = strtolower(trim((string) $candidate));
            if ($value === '' || in_array($value, ['null', 'none'], true)) {
                continue;
            }

            if ($port === 465 || in_array($value, ['ssl', 'smtps', 'ssl/tls'], true)) {
                return 'smtps';
            }
            if (in_array($value, ['smtp', 'tls', 'starttls'], true)) {
                return 'smtp';
            }
        }

        return $port === 465 ? 'smtps' : null;
    }

    public static function senderAddress(?string $configuredAddress, ?string $smtpUsername): string
    {
        $configuredAddress = trim((string) $configuredAddress);
        $smtpUsername = trim((string) $smtpUsername);

        if ($configuredAddress === '' || in_array(strtolower($configuredAddress), [
            'hello@example.com',
            'mail@example.com',
            'your-email@example.com',
        ], true)) {
            return $smtpUsername !== '' ? $smtpUsername : 'hello@example.com';
        }

        return $configuredAddress;
    }
}
