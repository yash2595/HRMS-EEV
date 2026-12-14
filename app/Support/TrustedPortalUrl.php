<?php

namespace App\Support;

/**
 * Derives trusted portal page URLs (password recovery, invitation
 * activation) from APP_URL when the explicit env override is unset.
 *
 * The explicit value always wins and is returned untouched; callers keep
 * validating it. The fallback only fires for a valid https APP_URL, or an
 * http loopback APP_URL for local rehearsal, and never carries credentials,
 * a query string, or a fragment into the derived URL.
 */
final class TrustedPortalUrl
{
    public static function derive(?string $explicitUrl, ?string $appUrl, string $path): ?string
    {
        $explicitUrl = trim((string) $explicitUrl);
        if ($explicitUrl !== '') {
            return $explicitUrl;
        }

        $parts = parse_url(trim((string) $appUrl));
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if (
            $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || ($scheme !== 'https' && ! ($scheme === 'http' && $isLoopback))
        ) {
            return null;
        }

        $authority = str_contains($host, ':') ? '['.$host.']' : $host;
        if (isset($parts['port'])) {
            $authority .= ':'.$parts['port'];
        }

        $basePath = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.$authority.$basePath.'/'.ltrim($path, '/');
    }
}
