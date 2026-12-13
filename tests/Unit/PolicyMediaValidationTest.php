<?php

namespace Tests\Unit;

use App\Services\Employees\DocumentMalwareScanner;
use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PolicyMediaValidationTest extends TestCase
{
    public function test_valid_policy_mp4_is_identified_and_hashed_without_loading_the_full_file(): void
    {
        $content = pack('N', 24).'ftypmp42'.pack('N', 0x200).'mp42isom';
        $file = UploadedFile::fake()->createWithContent('company-policy.mp4', $content);

        $media = app(EmployeeDocumentValidator::class)->inspectPolicyMedia($file);

        $this->assertSame('mp4', $media['media_type']);
        $this->assertSame('video/mp4', $media['mime']);
        $this->assertSame(strlen($content), $media['bytes']);
        $this->assertSame(hash('sha256', $content), $media['hash']);
    }

    public function test_policy_upload_rejects_unrecognized_or_misnamed_video_content(): void
    {
        $file = UploadedFile::fake()->createWithContent('company-policy.mp4', 'not an mp4');

        $this->expectException(ValidationException::class);
        app(EmployeeDocumentValidator::class)->inspectPolicyMedia($file);
    }

    public function test_large_policy_video_uses_explicit_bounded_scanner_limits(): void
    {
        config([
            'employee-documents.scanner_binary' => PHP_BINARY,
            'employee-documents.max_policy_video_bytes' => 40 * 1024 * 1024,
            'employee-documents.policy_video_scanner_timeout' => 120,
        ]);
        $process = \Mockery::mock(Process::class);
        $process->shouldReceive('setTimeout')->once()->with(120.0);
        $process->shouldReceive('run')->once()->andReturn(0);
        $process->shouldReceive('getExitCode')->once()->andReturn(0);
        $scanner = \Mockery::mock(DocumentMalwareScanner::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $scanner->shouldReceive('process')->once()->with(PHP_BINARY, 'synthetic.mp4', 40, 50)->andReturn($process);

        $scanner->assertPolicyVideoClean('synthetic.mp4');
        $this->assertTrue(true);
    }
}
