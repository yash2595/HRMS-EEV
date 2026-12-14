<?php

namespace Tests\Unit;

use App\Support\TrustedPortalUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrustedPortalUrlTest extends TestCase
{
    public function test_derives_recovery_url_from_https_app_url_when_override_unset(): void
    {
        $this->assertSame(
            'https://hrms-eev.onrender.com/reset-password',
            TrustedPortalUrl::derive(null, 'https://hrms-eev.onrender.com', '/reset-password'),
        );
        $this->assertSame(
            'https://hrms-eev.onrender.com/activate-invitation',
            TrustedPortalUrl::derive('', 'https://hrms-eev.onrender.com/', '/activate-invitation'),
        );
    }

    public function test_explicit_override_wins_over_app_url(): void
    {
        $this->assertSame(
            'https://portal.example.test/reset-password',
            TrustedPortalUrl::derive(
                'https://portal.example.test/reset-password',
                'https://hrms-eev.onrender.com',
                '/reset-password',
            ),
        );
    }

    public function test_derives_from_http_loopback_app_url_for_local_rehearsal(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8000/reset-password',
            TrustedPortalUrl::derive(null, 'http://127.0.0.1:8000', '/reset-password'),
        );
        $this->assertSame(
            'http://localhost:8000/activate-invitation',
            TrustedPortalUrl::derive(null, 'http://localhost:8000', '/activate-invitation'),
        );
    }

    public function test_keeps_app_url_path_prefix(): void
    {
        $this->assertSame(
            'https://example.test/hrms/reset-password',
            TrustedPortalUrl::derive(null, 'https://example.test/hrms/', '/reset-password'),
        );
    }

    #[DataProvider('invalidAppUrls')]
    public function test_invalid_app_url_derives_nothing(?string $appUrl): void
    {
        $this->assertNull(TrustedPortalUrl::derive(null, $appUrl, '/reset-password'));
    }

    /** @return iterable<string, array{0: ?string}> */
    public static function invalidAppUrls(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'no scheme' => ['hrms-eev.onrender.com'];
        yield 'http non-loopback' => ['http://portal.example.test'];
        yield 'credentials' => ['https://user:pass@portal.example.test'];
        yield 'query string' => ['https://portal.example.test/?next=/admin'];
        yield 'fragment' => ['https://portal.example.test/#section'];
        yield 'other scheme' => ['ftp://portal.example.test'];
    }
}
