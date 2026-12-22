<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 2026-12-16 defect: the portal download button returned SPA HTML when
 * public/downloads/E2V-Workforce-Setup.exe was absent (Render testing).
 * The route must redirect to the configured hosted installer, or 404
 * plainly — never the SPA shell.
 */
class DesktopInstallerDownloadTest extends TestCase
{
    public function test_redirects_to_configured_hosted_installer_when_file_absent(): void
    {
        if (is_file(public_path('downloads/E2V-Workforce-Setup.exe'))) {
            $this->markTestSkipped('Real installer file present; redirect path not exercised.');
        }
        config(['desktop.installer_download_url' => 'https://example.com/E2V-Workforce-Setup.exe']);

        $response = $this->get('/downloads/E2V-Workforce-Setup.exe')
            ->assertRedirect('https://example.com/E2V-Workforce-Setup.exe');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_plain_404_when_no_installer_published(): void
    {
        if (is_file(public_path('downloads/E2V-Workforce-Setup.exe'))) {
            $this->markTestSkipped('Real installer file present; 404 path not exercised.');
        }
        config(['desktop.installer_download_url' => null]);

        $response = $this->get('/downloads/E2V-Workforce-Setup.exe');
        $response->assertStatus(404);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
    }
}
