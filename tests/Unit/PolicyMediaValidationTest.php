<?php

namespace Tests\Unit;

use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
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

}
