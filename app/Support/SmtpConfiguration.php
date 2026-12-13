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
