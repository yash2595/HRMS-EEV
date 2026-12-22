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

    public function test_image_with_appended_executable_is_stripped_never_stored(): void
    {
        // Motion photos append data after the image end; the validator
        // keeps only the image bytes, so appended code never reaches disk.
        $data = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $info = app(EmployeeDocumentValidator::class)->inspect(UploadedFile::fake()->createWithContent('synthetic.png', $data.'<?php echo 1;'));
        $this->assertSame($data, $info['content']);
        $this->assertSame(hash('sha256', $data), $info['hash']);
    }

    public function test_private_disk_is_not_public_or_automatically_served(): void
    {
        $this->assertFalse(config('filesystems.disks.private.serve'));
        $this->assertSame('private', config('filesystems.disks.private.visibility'));
        $this->assertNotSame(config('filesystems.disks.local.root'), config('filesystems.disks.private.root'));
        $this->assertNotContains(config('filesystems.disks.private.root'), config('filesystems.links'));
    }

    public function test_pdf_with_dangerous_bytes_inside_image_stream_is_accepted(): void
    {
        // Regression 2026-12-19: a valid policy PDF was rejected because
        // its JPEG image stream randomly contained the bytes "/aa".
        $pdf = "%PDF-1.7\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
            ."2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]/Resources<</XObject<</Im1 4 0 R>>>>>>endobj\n"
            ."4 0 obj<</Type/XObject/Subtype/Image/Width 2/Height 2/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length 24>>stream\n"
            ."\xFF\xD8/aa/JS/OpenAction\xFF\xD9padding!!\nendstream endobj\n%%EOF\n";
        $info = app(EmployeeDocumentValidator::class)->inspect(
            UploadedFile::fake()->createWithContent('policy.pdf', $pdf));
        $this->assertSame('application/pdf', $info['mime']);
        $this->assertSame(hash('sha256', $pdf), $info['hash']);
    }

    public function test_pdf_with_benign_open_action_navigation_is_accepted(): void
    {
        $pdf = "%PDF-1.7\n1 0 obj<</Type/Catalog/Pages 2 0 R/OpenAction[3 0 R/XYZ null null null]>>endobj\n%%EOF\n";
        $info = app(EmployeeDocumentValidator::class)->inspect(
            UploadedFile::fake()->createWithContent('policy.pdf', $pdf));
        $this->assertSame('pdf', $info['extension']);
    }

    public function test_pdf_with_real_javascript_dictionary_is_rejected(): void
    {
        $pdf = "%PDF-1.7\n1 0 obj<</Type/Catalog/Names<</JavaScript<</Names[(x) 2 0 R]>>>>>>endobj\n%%EOF\n";
        $this->expectException(ValidationException::class);
        app(EmployeeDocumentValidator::class)->inspect(
            UploadedFile::fake()->createWithContent('policy.pdf', $pdf));
    }
}
