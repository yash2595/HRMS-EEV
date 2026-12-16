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
}
