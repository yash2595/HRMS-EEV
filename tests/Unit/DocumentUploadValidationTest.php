<?php

namespace Tests\Unit;

use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Upload gate after ClamAV/ADMS removal (2026-12-17): document uploads
 * must work with no scanner installed, gated only by strict
 * type/size/content validation + SHA-256 integrity.
 */
class DocumentUploadValidationTest extends TestCase
{
    private function validator(): EmployeeDocumentValidator
    {
        return app(EmployeeDocumentValidator::class);
    }

    public function test_valid_pdf_and_png_pass_without_any_scanner(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('aadhaar.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n%%EOF\n");
        $info = $this->validator()->inspect($pdf);
        $this->assertSame('pdf', $info['extension']);
        $this->assertSame('application/pdf', $info['mime']);
        $this->assertSame(64, strlen($info['hash']));

        $png = UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII='));
        $this->assertSame('png', $this->validator()->inspect($png)['extension']);
    }

    public function test_executable_renamed_and_active_content_are_rejected(): void
    {
        foreach ([
            ['evil.pdf', "MZ\x90\x00executable"],
            ['evil.pdf', "%PDF-1.4 /JavaScript (bad) %%EOF"],
            ['evil.php', '<?php echo 1;'],
            ['evil.pdf', ''],
        ] as [$name, $content]) {
            try {
                $this->validator()->inspect(UploadedFile::fake()->createWithContent($name, $content));
                $this->fail("Accepted unsafe upload: {$name}");
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_oversize_document_is_rejected(): void
    {
        $big = UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('a', 5 * 1024 * 1024)."\n%%EOF\n");
        $this->expectException(ValidationException::class);
        $this->validator()->inspect($big);
    }


    private function jpegBytes(int $width, int $height, bool $exif = false): string
    {
        $sof = "\xFF\xC0".pack('n', 17)."\x08".pack('n', $height).pack('n', $width)."\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
        $app1 = $exif ? "\xFF\xE1".pack('n', 16)."Exif\x00\x00".str_repeat("\x00", 8) : '';
        $sos = "\xFF\xDA".pack('n', 12)."\x03\x01\x00\x02\x11\x03\x11\x00\x3F\x00";

        return "\xFF\xD8".$app1.$sof.$sos."\x00\xFF\xD9";
    }

    private function rejectionMessage(string $name, string $content): string
    {
        try {
            $this->validator()->inspect(UploadedFile::fake()->createWithContent($name, $content));
            $this->fail("Accepted upload that must be rejected: {$name}");
        } catch (ValidationException $e) {
            return $e->errors()['file'][0];
        }
    }

    public function test_phone_photo_names_and_dimensions_are_accepted(): void
    {
        // 50 MP phone photo with EXIF, brackets/dots/spaces in the name,
        // capital extension — all ordinary, all must pass.
        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent(
            'IMG_20261221 (1).final.JPG', $this->jpegBytes(8160, 6120, true)));
        $this->assertSame('jpg', $info['extension']);

        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent(
            'आधार कार्ड (masked).jpeg', $this->jpegBytes(4032, 3024, true)));
        $this->assertSame('jpg', $info['extension']); // normalized from content

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent('Screenshot 2026-12-21 (2).png', $png));
        $this->assertSame('png', $info['extension']);
    }

    public function test_every_rejection_gives_the_exact_plain_reason(): void
    {
        $this->assertStringContainsString('too large', $this->rejectionMessage('big.pdf', "%PDF-1.4\n".str_repeat('a', 5 * 1024 * 1024)."\n%%EOF\n"));
        $this->assertStringContainsString('5 MB', $this->rejectionMessage('big.pdf', "%PDF-1.4\n".str_repeat('a', 5 * 1024 * 1024)."\n%%EOF\n"));
        $this->assertStringContainsString('not allowed', $this->rejectionMessage('aadhaar.heic', pack('N', 24).'ftypheic'.pack('N', 0).'heicmif1'));
        $this->assertStringContainsString('password-protected', $this->rejectionMessage('aadhaar.pdf', "%PDF-1.4\ntrailer<</Encrypt 1 0 R>>\n%%EOF\n"));
        $this->assertStringContainsString('damaged or incomplete', $this->rejectionMessage('aadhaar.pdf', "%PDF-1.4\nno eof here"));
        $this->assertStringContainsString('damaged', $this->rejectionMessage('photo.jpg', "\xFF\xD8\xFF\x00not a real jpeg\xFF\xD9"));
        $this->assertStringContainsString('empty', $this->rejectionMessage('aadhaar.pdf', ''));
        $this->assertStringContainsString('rename the file', $this->rejectionMessage('aadhaar.exe.pdf', "%PDF-1.4\n%%EOF\n"));
    }


    public function test_real_candidate_photo_formats_are_accepted(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        $jpeg = $this->jpegBytes(4032, 3024, true);

        // Name/content mismatch (WhatsApp/camera renames): content wins.
        $this->assertSame('png', $this->validator()->inspect(UploadedFile::fake()->createWithContent('photo.jpg', $png))['extension']);
        $this->assertSame('jpg', $this->validator()->inspect(UploadedFile::fake()->createWithContent('photo.png', $jpeg))['extension']);
        $this->assertSame('jpg', $this->validator()->inspect(UploadedFile::fake()->createWithContent('photo.heic', $jpeg))['extension']);

        // Motion photo / trailing camera data: accepted, trailing bytes stripped.
        $motion = $jpeg."\x00\x00\x00\x18ftypmp42".str_repeat("\x00", 100);
        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent('IMG_0001.jpg', $motion));
        $this->assertSame(strlen($jpeg), $info['bytes']);
        $this->assertStringEndsWith("\xFF\xD9", $info['content']);

        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent('shot.png', $png.'trailing'));
        $this->assertSame(strlen($png), $info['bytes']);

        $webp = base64_decode('UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=');
        $this->assertSame('webp', $this->validator()->inspect(UploadedFile::fake()->createWithContent('photo.webp', $webp))['extension']);
        // WebP/PDF supported formats pass the same simple gate.
        $this->assertSame('pdf', $this->validator()->inspect(UploadedFile::fake()->createWithContent('aadhaar.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"))['extension']);

        // Progressive JPEG (SOF2) and CMYK JPEG (4 components).
        $progressive = str_replace("\xFF\xC0", "\xFF\xC2", $this->jpegBytes(800, 600));
        $this->assertSame('jpg', $this->validator()->inspect(UploadedFile::fake()->createWithContent('prog.jpg', $progressive))['extension']);
        $sof = "\xFF\xC0".pack('n', 20)."\x08".pack('n', 480).pack('n', 640)."\x04\x01\x22\x00\x02\x11\x01\x03\x11\x01\x04\x11\x01";
        $cmyk = "\xFF\xD8".$sof."\xFF\xDA".pack('n', 12)."\x03\x01\x00\x02\x11\x03\x11\x00\x3F\x00"."\x00\xFF\xD9";
        $this->assertSame('jpg', $this->validator()->inspect(UploadedFile::fake()->createWithContent('cmyk.jpg', $cmyk))['extension']);
    }

    public function test_unsupported_format_and_unsafe_trailing_content(): void
    {
        $heic = pack('N', 24).'ftypheic'.pack('N', 0).'heicmif1';
        $this->assertStringContainsString('Please upload a PDF, JPG, PNG or WebP file', $this->rejectionMessage('IMG_0001.heic', $heic));
        $this->assertStringContainsString('Please upload a PDF, JPG, PNG or WebP file', $this->rejectionMessage('IMG_0001.jpg', $heic));
        // Appended script is stripped with the trailing bytes, never stored.
        $info = $this->validator()->inspect(UploadedFile::fake()->createWithContent('photo.jpg', $this->jpegBytes(100, 100).'<?php echo 1;'));
        $this->assertStringNotContainsString('<?php', $info['content']);
    }

    public function test_scanner_and_adms_code_are_gone(): void
    {
        $this->assertFalse(class_exists('App\\Services\\Employees\\DocumentMalwareScanner'));
        $this->assertFalse(class_exists('App\\Http\\Controllers\\Api\\V1\\AdmsController'));
        $this->assertFalse(class_exists('App\\Services\\Biometrics\\AdmsDeviceSecretService'));
        $this->assertNull(config('adms'));
        foreach (Route::getRoutes() as $route) {
            $this->assertStringStartsNotWith('iclock', $route->uri());
            $this->assertStringNotContainsString('adms', (string) $route->getName());
        }
    }
}
