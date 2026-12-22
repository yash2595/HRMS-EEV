<?php

namespace App\Support;

/**
 * QA 2026-12-17 D3: production HASH_DRIVER=argon2id, but Argon2id
 * support was missing from the deploy checklist. On a PHP build
 * without it, bootstrap/login died with a bare
 * `RuntimeException: Argon2 hashing not supported`. This guard turns
 * that into one clear, actionable message at bootstrap time and in
 * `hrms:production-check`, before any user hits it.
 */
class HashingGuard
{
    /**
     * Null when the configured driver can actually hash on this PHP
     * build; otherwise the exact fix for the operator.
     */
    public static function problem(?string $driver = null, ?bool $argon2idAvailable = null): ?string
    {
        $driver ??= (string) config('hashing.driver', 'argon2id');
        $argon2idAvailable ??= defined('PASSWORD_ARGON2ID');

        if ($driver === 'argon2id' && ! $argon2idAvailable) {
            return 'HASH_DRIVER=argon2id but this PHP build has no Argon2id support '
                .'(PASSWORD_ARGON2ID is undefined) — password hashing would fail at '
                .'bootstrap/login. Install a PHP 8.3 build with Argon2 (libsodium / '
                .'--with-password-argon2; verify: php -r "var_dump(PASSWORD_ARGON2ID);") '
                .'or, only as a deliberate decision, set HASH_DRIVER=bcrypt. '
                .'See HOSTINGER-DEPLOY-NOTES.md section 1.';
        }

        return null;
    }
}
