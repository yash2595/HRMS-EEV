<?php

namespace Tests\Unit;

use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmployeeDocumentValidatorTest extends TestCase
{
    public function test_synthetic_png_has_verified_signature_mime_size_and_hash(): void
    {
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $info = app(EmployeeDocumentValidator::class)->inspect(UploadedFile::fake()->createWithContent('synthetic.png', $data));
        $this->assertSame('image/png', $info['mime']);
        $this->assertSame(strlen($data), $info['bytes']);
        $this->assertSame(hash('sha256', $data), $info['hash']);
    }

    public function test_image_with_appended_executable_is_rejected(): void
    {
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $this->expectException(ValidationException::class);
        app(EmployeeDocumentValidator::class)->inspect(UploadedFile::fake()->createWithContent('synthetic.png', $data.'<?php echo 1;'));
    }

    public function test_private_disk_is_not_public_or_automatically_served(): void
    {
        $this->assertFalse(config('filesystems.disks.private.serve'));
        $this->assertSame('private', config('filesystems.disks.private.visibility'));
        $this->assertNotSame(config('filesystems.disks.local.root'), config('filesystems.disks.private.root'));
        $this->assertNotContains(config('filesystems.disks.private.root'), config('filesystems.links'));
    }
}
