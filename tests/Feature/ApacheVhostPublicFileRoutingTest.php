<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Retest 2026-12-16 defect: on the live Render portal, GET /favicon.ico
 * and GET /robots.txt returned the SPA shell (200 text/html, 730 bytes)
 * instead of the real public files. In Apache virtual-host rewrite
 * context REQUEST_FILENAME is the URL path, not a filesystem path, so
 * the bare `-f` test always failed and every existing public file fell
 * through to the SPA fallback. The vhost must test
 * DOCUMENT_ROOT + REQUEST_URI. (public/.htaccess is per-directory
 * context, where REQUEST_FILENAME is a filesystem path, and the Nginx
 * block uses try_files $uri — both were already correct.)
 */
class ApacheVhostPublicFileRoutingTest extends TestCase
{
    public function test_vhost_tests_document_root_path_not_request_filename(): void
    {
        $conf = (string) file_get_contents(base_path('docker/apache-hrms.conf'));

        $this->assertStringNotContainsString(
            'RewriteCond %{REQUEST_FILENAME}',
            $conf,
            'Virtual-host rewrites must not -f test REQUEST_FILENAME (URL path, never a file).'
        );
        $this->assertStringContainsString(
            'RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} -f',
            $conf
        );
        $this->assertStringContainsString(
            'RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f',
            $conf,
            'Installer-absent redirect must use the same filesystem test.'
        );

        // Existing-file rule must come before the SPA fallback.
        $fileRule = strpos($conf, 'RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} -f');
        $spaFallback = strrpos($conf, 'RewriteRule ^ /index.html');
        $this->assertNotFalse($fileRule);
        $this->assertNotFalse($spaFallback);
        $this->assertLessThan($spaFallback, $fileRule);
    }

    public function test_robots_txt_disallows_crawling_the_internal_portal(): void
    {
        $robots = (string) file_get_contents(public_path('robots.txt'));

        $this->assertStringContainsString('Disallow: /', $robots);
    }

    public function test_favicon_is_a_real_icon_and_the_spa_shell_links_it(): void
    {
        // Fresh recheck 2026-12-16: live GET /favicon.ico returned
        // 200 image/vnd.microsoft.icon with Content-Length 0 (the repo
        // file was empty) and index.html had no icon link, so browser
        // tabs/bookmarks showed a blank icon. Source of truth is
        // frontend/favicon.ico.b64 (text, because the GitHub snapshot
        // push is UTF-8-only and cannot carry the binary); the Vite
        // build decodes it into dist/favicon.ico, which overwrites
        // public/ on deploy. The senior ZIP also ships the decoded
        // binary at public/ + frontend/public/ — when present, both
        // must be byte-identical to the decoded source.
        $decoded = base64_decode(
            preg_replace('/\s+/', '', (string) file_get_contents(base_path('frontend/favicon.ico.b64'))),
            true
        );
        $this->assertIsString($decoded);
        $this->assertGreaterThan(0, strlen($decoded), 'favicon.ico.b64 must not decode to empty.');
        // ICO magic: reserved 0x0000, type 0x0001.
        $this->assertSame("\x00\x00\x01\x00", substr($decoded, 0, 4), 'favicon.ico.b64 must decode to a real ICO.');
        $vite = (string) file_get_contents(base_path('frontend/vite.config.ts'));
        $this->assertStringContainsString('favicon.ico.b64', $vite, 'Vite build must emit dist/favicon.ico from the text source.');

        foreach ([public_path('favicon.ico'), base_path('frontend/public/favicon.ico')] as $favicon) {
            if (! is_file($favicon) || filesize($favicon) === 0) {
                // Historical 0-byte placeholder in a bare GitHub clone;
                // the frontend build output replaces it on deploy.
                continue;
            }
            $this->assertSame($decoded, (string) file_get_contents($favicon), $favicon.' must match favicon.ico.b64.');
        }

        $index = (string) file_get_contents(base_path('frontend/index.html'));
        $this->assertStringContainsString('<link rel="icon" href="/favicon.ico"', $index);
    }
}
