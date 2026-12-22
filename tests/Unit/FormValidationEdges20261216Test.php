<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\DesktopSyncRejectionController;
use App\Models\User;
use App\Services\Drive\DriveSettings;
use App\Services\Employees\EmployeeDocumentValidator;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Form-validation edge recheck (2026-12-16, area B):
 * - onboarding UI advertises WebP document uploads; the backend must
 *   accept a genuine WebP and still reject a renamed non-WebP.
 * - non-string (array) Master Drive settings input must be a 422
 *   validation error, never an array-to-string 500.
 * - an inverted from/to filter range must be a 422 like every other
 *   from/to endpoint, not a silently empty list.
 */
class FormValidationEdges20261216Test extends TestCase
{
    private const WEBP_1X1 = 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=';

    public function test_genuine_webp_document_is_accepted(): void
    {
        $data = base64_decode(self::WEBP_1X1);
        $info = app(EmployeeDocumentValidator::class)
            ->inspect(UploadedFile::fake()->createWithContent('aadhaar-scan.webp', $data));
        $this->assertSame('webp', $info['extension']);
        $this->assertSame('image/webp', $info['mime']);
        $this->assertSame(hash('sha256', $data), $info['hash']);
    }

    public function test_renamed_png_with_webp_extension_is_stored_as_png(): void
    {
        // Content decides the format (2026-12-21); the stored file gets
        // the true extension, so a renamed candidate photo just works.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $info = app(EmployeeDocumentValidator::class)
            ->inspect(UploadedFile::fake()->createWithContent('aadhaar-scan.webp', $png));
        $this->assertSame('png', $info['extension']);
        $this->assertSame('image/png', $info['mime']);
    }

    public function test_webp_is_not_accepted_where_only_photo_formats_are_allowed(): void
    {
        $this->expectException(ValidationException::class);
        app(EmployeeDocumentValidator::class)->inspect(
            UploadedFile::fake()->createWithContent('photo.webp', base64_decode(self::WEBP_1X1)),
            ['png', 'jpg', 'jpeg'],
        );
    }

    public function test_drive_settings_array_input_is_validation_error_not_500(): void
    {
        try {
            app(DriveSettings::class)->update(new User, [
                'master_admin_email' => ['not', 'a', 'string'],
                'master_folder_link' => 'https://drive.google.com/drive/folders/abcdefghij1234567890',
                'enabled' => true,
            ]);
            $this->fail('Expected ValidationException for array master_admin_email.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('master_admin_email', $exception->errors());
        }

        try {
            app(DriveSettings::class)->update(new User, [
                'master_admin_email' => 'master@example.test',
                'master_folder_link' => ['not', 'a', 'string'],
                'enabled' => true,
            ]);
            $this->fail('Expected ValidationException for array master_folder_link.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('master_folder_link', $exception->errors());
        }
    }

    public function test_inverted_sync_rejection_date_range_is_validation_error(): void
    {
        $request = Request::create('/api/v1/admin/desktop-sync-rejections', 'GET', [
            'from' => '2026-12-16', 'to' => '2026-12-01',
        ]);
        $request->setUserResolver(static fn () => new User);

        try {
            app(DesktopSyncRejectionController::class)->index($request);
            $this->fail('Expected ValidationException for inverted from/to range.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('to', $exception->errors());
        }
    }
}
