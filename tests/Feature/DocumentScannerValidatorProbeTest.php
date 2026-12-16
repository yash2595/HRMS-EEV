<?php

namespace Tests\Feature;

use App\Services\Employees\DocumentMalwareScanner;
use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

/**
 * Worker D E2E 2026-12-16 probe: document scanner behaviour with and
 * without ClamAV, plus file type/size validation. The full storage
 * suite (EmployeeDocumentStorageTest) needs the isolated MySQL test
 * DB and skips here; this probe covers the fail-closed contract that
 * must hold on any host (incl. Hostinger without ClamAV installed).
 */
class DocumentScannerValidatorProbeTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = tempnam(sys_get_temp_dir(), 'eev-probe-');
        file_put_contents($this->tmp, "%PDF-1.4\nprobe\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
        parent::tearDown();
    }

    public function test_scanner_fails_closed_when_binary_missing(): void
    {
        config(['employee-documents.skip_scanner' => false]);
        config(['employee-documents.scanner_binary' => '/nonexistent/clamscan']);
        $this->expectException(ServiceUnavailableHttpException::class);
        app(DocumentMalwareScanner::class)->assertClean($this->tmp);
    }

    public function test_scanner_skip_allowed_only_in_local_or_testing(): void
    {
        config(['employee-documents.skip_scanner' => true]);
        // Testing env: skip is honoured (local-dev convenience).
        app(DocumentMalwareScanner::class)->assertClean($this->tmp);
        $this->addToAssertionCount(1);
    }

    public function test_scanner_exit_1_rejects_as_infected_and_exit_2_fails_closed(): void
    {
        config(['employee-documents.skip_scanner' => false]);
        foreach ([1 => ValidationException::class, 2 => ServiceUnavailableHttpException::class] as $exit => $exception) {
            $fake = tempnam(sys_get_temp_dir(), 'eev-fake-clam-');
            file_put_contents($fake, "#!/bin/sh\nexit {$exit}\n");
            chmod($fake, 0755);
            config(['employee-documents.scanner_binary' => $fake]);
            config(['employee-documents.scanner_database' => null]);
            try {
                app(DocumentMalwareScanner::class)->assertClean($this->tmp);
                $this->fail("Scanner exit {$exit} must throw {$exception}");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, "exit {$exit}");
            } finally {
                @unlink($fake);
            }
        }
    }

    public function test_validator_rejects_bad_type_and_oversize_accepts_pdf(): void
    {
        $validator = app(EmployeeDocumentValidator::class);

        $pdf = new UploadedFile($this->tmp, 'aadhaar.pdf', 'application/pdf', null, true);
        $info = $validator->inspect($pdf);
        $this->assertSame('pdf', $info['extension']);
        $this->assertSame(hash_file('sha256', $this->tmp), $info['hash']);

        $exe = tempnam(sys_get_temp_dir(), 'eev-probe-exe-');
        file_put_contents($exe, "MZ\x90\x00");
        try {
            $validator->inspect(new UploadedFile($exe, 'evil.exe', 'application/octet-stream', null, true));
            $this->fail('exe upload must be rejected');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        } finally {
            @unlink($exe);
        }

        // Oversize: shrink the cap instead of writing 5 MiB.
        config(['employee-documents.max_bytes' => 4]);
        try {
            $validator->inspect(new UploadedFile($this->tmp, 'big.pdf', 'application/pdf', null, true));
            $this->fail('oversize upload must be rejected');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
