<?php

namespace Tests\Unit;

use App\Support\HashingGuard;
use PHPUnit\Framework\TestCase;

/** QA 2026-12-17 D3: argon2id driver on a PHP build without Argon2. */
class HashingGuardTest extends TestCase
{
    public function test_argon2id_driver_without_support_reports_the_exact_fix(): void
    {
        $problem = HashingGuard::problem('argon2id', false);

        self::assertNotNull($problem);
        self::assertStringContainsString('PASSWORD_ARGON2ID', $problem);
        self::assertStringContainsString('HASH_DRIVER=bcrypt', $problem);
    }

    public function test_supported_combinations_pass(): void
    {
        self::assertNull(HashingGuard::problem('argon2id', true));
        self::assertNull(HashingGuard::problem('bcrypt', false));
    }
}
