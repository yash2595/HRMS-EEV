<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeDriveFolder;
use App\Models\EmployeeDriveSyncItem;
use App\Models\TcrMonthlySubmission;
use App\Models\User;
use App\Services\Attendance\TcrMonthlyService;
use App\Services\Drive\DriveClient;
use App\Services\Drive\DriveSettings;
use App\Services\Drive\EmployeeDriveSyncService;
use App\Services\Drive\FakeDriveClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Master Drive sync (Yash spec 2026-12-16): Admin-only, append-only,
 * one folder per employee in the master folder, queued/idempotent sync
 * with integrity verification. Fake Drive driver only — no real Drive,
 * no real employee documents.
 */
class EmployeeDriveSyncTest extends TestCase
{
    private FakeDriveClient $drive;

    private EmployeeDriveSyncService $sync;

    private DriveSettings $settings;

    private User $admin;

    private Employee $employee;

    private string $masterId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        (require database_path('migrations/2026_12_16_120000_create_employee_drive_sync_tables.php'))->up();

        foreach (['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->drive = new FakeDriveClient;
        $this->app->instance(DriveClient::class, $this->drive);
        $master = $this->drive->ensureFolder('Master Drive', 'root');
        $this->masterId = $master['id'];

        config([
            'google-drive.driver' => 'fake',
            'google-drive.enabled' => true,
            'google-drive.master_folder_id' => $this->masterId,
            'google-drive.master_admin_email' => 'master-admin@example.test',
        ]);
        $this->settings = app(DriveSettings::class);
        $this->sync = app(EmployeeDriveSyncService::class);

        $this->admin = $this->makeUser('Admin', 'admin@example.test', 'EEV-001', 'Admin User');
        $employeeUser = $this->makeUser('Employee', 'yash@example.test', 'EEV-002', 'Yash Kumar');
        $this->employee = Employee::query()->where('user_id', $employeeUser->id)->firstOrFail();
        $this->actAsRole($this->admin, 'Admin');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Naming / subfolders / idempotency / sharing
    // ------------------------------------------------------------------

    public function test_folder_name_and_subfolders_created_once_idempotently(): void
    {
        $this->assertSame('EEV-002 - Yash Kumar', $this->sync->folderNameFor($this->employee));

        $this->sync->provisionEmployee($this->employee, $this->admin);
        $this->sync->provisionEmployee($this->employee, $this->admin);

        $folders = $this->drive->foldersNamed('EEV-002 - Yash Kumar');
        $this->assertCount(1, $folders, 'Retry must not duplicate the employee folder');
        $this->assertSame($this->masterId, $folders[0]['parent_id']);
        foreach (['Documents', 'Attendance', 'TCR', 'Orientation', 'Tasks'] as $subfolder) {
            $found = array_filter($this->drive->foldersNamed($subfolder),
                fn (array $node): bool => $node['parent_id'] === $folders[0]['id']);
            $this->assertCount(1, $found, "Subfolder {$subfolder} missing or duplicated");
        }
        $row = EmployeeDriveFolder::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->assertSame('synced', $row->status);
        $this->assertSame($folders[0]['id'], $row->drive_folder_id);
        // Restricted sharing: master admin email only, never public.
        $this->assertCount(1, $this->drive->shares);
        $this->assertSame('master-admin@example.test', $this->drive->shares[0]['email']);
        // Least privilege: master admin only views/downloads employee
        // folders; HRMS (service/OAuth account) does the writing, so a
        // compromised master-admin login cannot edit/delete records.
        $this->assertSame('reader', $this->drive->shares[0]['role']);
        $this->assertNull($this->drive->shares[0]['domain']);
        // Audit: folder created + shared + sync succeeded.
        $actions = DB::table('audit_logs')->pluck('action')->all();
        $this->assertContains('drive.folder.created', $actions);
        $this->assertContains('drive.folder.shared', $actions);
        $this->assertContains('drive.sync.succeeded', $actions);
    }

    public function test_disabled_feature_is_a_noop(): void
    {
        config(['google-drive.enabled' => false]);
        $this->assertNull($this->sync->queueFolderProvisioning($this->employee, $this->admin));
        $this->sync->provisionEmployee($this->employee, $this->admin, includeExisting: true);
        $this->assertSame(0, EmployeeDriveSyncItem::query()->count());
        $this->assertCount(0, $this->drive->foldersNamed('EEV-002 - Yash Kumar'));
    }

    // ------------------------------------------------------------------
    // Document sync: success, failure, retry, integrity, append-only
    // ------------------------------------------------------------------

    public function test_document_sync_success_records_id_link_checksum_and_mirrors_status(): void
    {
        Storage::fake('private');
        $contents = "%PDF-1.4 fake identity document bytes";
        Storage::disk('private')->put('employees/2/doc.pdf', $contents);
        $document = $this->makeDocument('employees/2/doc.pdf', $contents);

        $item = $this->sync->queueDocument($document, $this->admin);
        $this->assertNotNull($item);
        $this->assertSame('synced', $item->status);
        $this->assertNotEmpty($item->drive_file_id);
        $this->assertSame(strlen($contents), (int) $item->size_bytes);
        $this->assertSame(md5($contents), $item->checksum_md5);

        $fresh = DB::table('employee_documents')->where('id', $document->id)->first();
        $this->assertSame('synced', $fresh->drive_sync_status);
        $this->assertSame($item->drive_file_id, $fresh->drive_file_id);
        $this->assertSame(md5($contents), $fresh->drive_checksum_md5);

        // Re-queue same document: no duplicate file.
        $before = count($this->drive->nodes);
        $this->sync->queueDocument($document, $this->admin);
        $this->assertSame($before, count($this->drive->nodes));
    }

    public function test_document_sync_failure_keeps_exact_error_and_retry_succeeds_without_duplicate(): void
    {
        Storage::fake('private');
        $contents = 'resume-bytes';
        Storage::disk('private')->put('employees/2/resume.pdf', $contents);
        $document = $this->makeDocument('employees/2/resume.pdf', $contents, 'resume');

        $this->drive->failNext(1, 'Drive quota exceeded (fake).');
        $item = $this->sync->queueDocument($document, $this->admin);
        $this->assertNotNull($item);
        $this->assertSame('pending', $item->status);
        $this->assertSame('Drive quota exceeded (fake).', $item->last_error);
        $this->assertSame(1, (int) $item->attempts);

        $this->sync->processItem((int) $item->id);
        $item->refresh();
        $this->assertSame('synced', $item->status);
        $this->assertNull($item->last_error);
        $files = array_filter($this->drive->nodes,
            fn (array $node): bool => $node['kind'] === 'file' && str_starts_with($node['name'], 'resume-'));
        $this->assertCount(1, $files, 'Retry must not duplicate the file');
    }

    public function test_partial_upload_is_kept_reported_and_versioned_copy_added(): void
    {
        Storage::fake('private');
        $contents = str_repeat('A', 200);
        Storage::disk('private')->put('employees/2/pan.pdf', $contents);
        $document = $this->makeDocument('employees/2/pan.pdf', $contents, 'pan_card');

        $this->sync->queueFolderProvisioning($this->employee, $this->admin);
        $this->drive->corruptNextUpload();
        $item = $this->sync->queueDocument($document, $this->admin);

        $this->assertSame('synced', $item->status);
        $this->assertStringContainsString('failed integrity verification', (string) $item->note);
        $this->assertStringContainsString('append-only', (string) $item->note);
        $files = array_values(array_filter($this->drive->nodes,
            fn (array $node): bool => $node['kind'] === 'file' && str_starts_with($node['name'], 'pan_card-')));
        $this->assertCount(2, $files, 'Partial file kept + versioned copy added; nothing deleted/overwritten');
        $sizes = array_map(fn (array $node): int => strlen((string) $node['contents']), $files);
        sort($sizes);
        $this->assertSame([100, 200], $sizes);
        $this->assertContains('drive.sync.partial_detected', DB::table('audit_logs')->pluck('action')->all());
    }

    public function test_drive_service_has_no_delete_trash_move_or_overwrite_path(): void
    {
        foreach ([DriveClient::class, FakeDriveClient::class, \App\Services\Drive\GoogleDriveClient::class,
            EmployeeDriveSyncService::class] as $class) {
            foreach (get_class_methods($class) as $method) {
                $this->assertDoesNotMatchRegularExpression(
                    '/delete|trash|move|overwrite|updateFile|remove/i',
                    $method,
                    "{$class}::{$method} violates append-only",
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // Snapshot: secrets excluded, versioned on change
    // ------------------------------------------------------------------

    public function test_snapshot_excludes_secrets_and_versions_on_change(): void
    {
        DB::table('employee_personal_details')->insert([
            'employee_id' => $this->employee->id, 'mobile_number' => '9999999999',
            'personal_email' => 'personal@example.test',
        ]);
        $item = $this->sync->queueSnapshot($this->employee, $this->admin);
        $this->assertSame('synced', $item->status);

        $snapshotFile = collect($this->drive->nodes)
            ->first(fn (array $node): bool => str_starts_with($node['name'], 'employee-details-'));
        $this->assertNotNull($snapshotFile);
        $json = (string) $snapshotFile['contents'];
        $user = User::query()->findOrFail($this->employee->user_id);
        $this->assertStringNotContainsString((string) $user->password, $json);
        foreach (['password', 'remember_token', 'two_factor', 'token', 'secret', 'storage_key', 'bank'] as $needle) {
            $this->assertStringNotContainsString($needle, mb_strtolower($json), "Snapshot leaks {$needle}");
        }
        $this->assertStringContainsString('EEV-002', $json);
        $this->assertStringContainsString('9999999999', $json);

        // Unchanged profile: no new file. Changed profile: new version, old remains.
        $this->sync->queueSnapshot($this->employee, $this->admin);
        $count = collect($this->drive->nodes)
            ->filter(fn (array $node): bool => str_starts_with($node['name'], 'employee-details-'))->count();
        $this->assertSame(1, $count);
        DB::table('employee_personal_details')->where('employee_id', $this->employee->id)
            ->update(['mobile_number' => '8888888888']);
        $this->sync->queueSnapshot($this->employee, $this->admin);
        $count = collect($this->drive->nodes)
            ->filter(fn (array $node): bool => str_starts_with($node['name'], 'employee-details-'))->count();
        $this->assertSame(2, $count, 'Changed snapshot must be a new versioned file, old kept');
    }

    // ------------------------------------------------------------------
    // TCR + orientation hooks
    // ------------------------------------------------------------------

    public function test_tcr_submit_copies_excel_and_pdf_and_new_version_is_append_only(): void
    {
        $submissionId = (int) DB::table('tcr_monthly_submissions')->insertGetId([
            'employee_id' => $this->employee->id, 'month' => '2026-11', 'status' => 'submitted',
            'submitted_at_utc' => now('UTC'), 'total_minutes' => 100, 'tracked_minutes' => 100,
        ]);
        $tcr = Mockery::mock(TcrMonthlyService::class);
        $tcr->shouldReceive('export')->andReturnUsing(
            fn (User $actor, string $month, string $format, ?int $employeeId): array => [
                'contents' => 'tcr-'.$format.'-bytes-'.uniqid(),
                'filename' => 'monthly-tcr-'.$month.'-'.$this->employee->id.'.'.$format,
                'mime' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.ms-excel',
            ]);
        $this->app->instance(TcrMonthlyService::class, $tcr);

        $submission = TcrMonthlySubmission::query()->findOrFail($submissionId);
        $this->sync->queueTcrSubmission($submission, $this->admin);
        $items = EmployeeDriveSyncItem::query()->where('reference_id', $submissionId)->get();
        $this->assertCount(2, $items);
        $this->assertSame(['synced', 'synced'], $items->pluck('status')->all());
        $this->assertSame(['TCR', 'TCR'], $items->pluck('target_subfolder')->all());

        $this->sync->queueTcrSubmission($submission, $this->admin, newVersion: true);
        $tcrFiles = collect($this->drive->nodes)
            ->filter(fn (array $node): bool => str_starts_with($node['name'], 'monthly-tcr-'));
        $this->assertCount(4, $tcrFiles, 'New version adds files; previous copies remain');
    }

    public function test_orientation_acknowledgement_copied(): void
    {
        DB::table('orientation_completion_records')->insert([
            'employee_id' => $this->employee->id, 'content_version' => 'v1',
            'completed_at_utc' => '2026-12-16 10:00:00',
            'acknowledged_at_utc' => '2026-12-16 10:05:00',
            'acknowledged_by_user_id' => $this->employee->user_id,
        ]);
        $item = $this->sync->queueOrientationAcknowledgement($this->employee, $this->admin);
        $this->assertNotNull($item);
        $this->assertSame('synced', $item->status);
        $this->assertSame('Orientation', $item->target_subfolder);
        $file = collect($this->drive->nodes)
            ->first(fn (array $node): bool => $node['name'] === 'orientation-acknowledgement.json');
        $this->assertNotNull($file);
        $this->assertStringContainsString('2026-12-16 10:05:00', (string) $file['contents']);
    }

    // ------------------------------------------------------------------
    // Admin-only visibility
    // ------------------------------------------------------------------

    public function test_only_admin_can_see_drive_status_master_link_and_settings(): void
    {
        $this->sync->provisionEmployee($this->employee, $this->admin);
        $status = $this->sync->statusForAdmin($this->admin, $this->employee);
        $this->assertNotEmpty($status['folder_link']);
        $this->assertNotEmpty($status['master_folder_link']);
        $this->assertSame('master-admin@example.test', $status['master_admin_email']);

        foreach (['HR', 'Manager', 'Team Leader', 'Employee'] as $role) {
            $user = $this->makeUser($role, mb_strtolower(str_replace(' ', '', $role)).'@example.test',
                'EEV-'.random_int(100, 999), $role.' User');
            $this->actAsRole($user, $role);
            foreach ([
                fn () => $this->sync->statusForAdmin($user, $this->employee),
                fn () => $this->sync->adminOverview($user),
                fn () => $this->sync->retryEmployee($user, $this->employee),
                fn () => $this->sync->testConnection($user),
            ] as $call) {
                try {
                    $call();
                    $this->fail("{$role} must not access Drive sync");
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }
        }
        // Even the employee themselves: no own-folder visibility.
        $own = User::query()->findOrFail($this->employee->user_id);
        $this->actAsRole($own, 'Employee');
        $this->expectException(HttpException::class);
        $this->sync->statusForAdmin($own, $this->employee);
    }

    public function test_admin_routes_registered_and_no_employee_drive_route(): void
    {
        // Per-route middleware assertion (2026-12-16 hardening): EVERY
        // Drive route — including oauth.disconnect, previously omitted
        // from this list — must carry the Admin-only permission gate,
        // not just exist under an admin-looking URI.
        $routes = collect(Route::getRoutes()->getRoutes());
        $byName = $routes->filter(fn ($route) => $route->getName() !== null)
            ->keyBy(fn ($route) => $route->getName());
        foreach (['api.v1.admin.drive-sync.overview', 'api.v1.admin.drive-sync.settings',
            'api.v1.admin.drive-sync.settings.update', 'api.v1.admin.drive-sync.test',
            'api.v1.admin.drive-sync.oauth.connect', 'api.v1.admin.drive-sync.oauth.callback',
            'api.v1.admin.drive-sync.oauth.disconnect',
            'api.v1.admin.drive-sync.employee', 'api.v1.admin.drive-sync.provision',
            'api.v1.admin.drive-sync.retry'] as $name) {
            $this->assertTrue($byName->has($name), "Drive route missing: {$name}");
            $this->assertContains(
                'permission:system.configuration.manage',
                $byName->get($name)->gatherMiddleware(),
                "Drive route {$name} lacks the Admin-only permission middleware",
            );
        }
        foreach ($routes as $route) {
            if (str_contains($route->uri(), 'drive-sync')) {
                $this->assertStringContainsString('admin/drive-sync', $route->uri(),
                    "Non-admin Drive route exists: {$route->uri()}");
                $this->assertContains(
                    'permission:system.configuration.manage',
                    $route->gatherMiddleware(),
                    "Drive route {$route->uri()} lacks the Admin-only permission middleware",
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // Settings: validation, audit, routing to new master, test connection
    // ------------------------------------------------------------------

    public function test_settings_validation_exact_errors(): void
    {
        try {
            $this->settings->update($this->admin, [
                'master_admin_email' => 'not-an-email',
                'master_folder_link' => 'https://drive.google.com/drive/folders/abc123XYZ_-folder',
                'enabled' => true,
            ]);
            $this->fail('Invalid email accepted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not a valid email address',
                $exception->errors()['master_admin_email'][0]);
        }
        try {
            $this->settings->update($this->admin, [
                'master_admin_email' => 'master@example.test',
                'master_folder_link' => 'https://example.com/not-drive',
                'enabled' => true,
            ]);
            $this->fail('Invalid folder link accepted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not a Google Drive folder link',
                $exception->errors()['master_folder_link'][0]);
        }
        $this->assertSame('abc123XYZ_-folder',
            DriveSettings::parseFolderId('https://drive.google.com/drive/u/0/folders/abc123XYZ_-folder?usp=sharing'));
    }

    public function test_changing_master_routes_new_saves_and_never_deletes_old_and_audits(): void
    {
        $this->sync->provisionEmployee($this->employee, $this->admin);
        $oldFolder = EmployeeDriveFolder::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $oldFolderId = $oldFolder->drive_folder_id;
        $nodesBefore = count($this->drive->nodes);

        $newMaster = $this->drive->ensureFolder('New Master', 'root');
        $this->settings->update($this->admin, [
            'master_admin_email' => 'new-master@example.test',
            'master_folder_link' => 'https://drive.google.com/drive/folders/'.$newMaster['id'],
            'enabled' => true,
        ]);
        // Audit-logged change with old/new values.
        $audit = DB::table('audit_logs')->where('action', 'drive.settings.updated')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('new-master@example.test', (string) $audit->after_state);
        $this->assertStringContainsString('master-admin@example.test', (string) $audit->before_state);

        $this->sync->provisionEmployee($this->employee, $this->admin);
        $row = EmployeeDriveFolder::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->assertSame($newMaster['id'], $row->master_folder_id);
        $this->assertNotSame($oldFolderId, $row->drive_folder_id);
        // Old folder + files untouched (append-only), new folder in new master.
        $this->assertArrayHasKey($oldFolderId, $this->drive->nodes);
        $this->assertGreaterThan($nodesBefore, count($this->drive->nodes));
        $newEmployeeFolder = $this->drive->nodes[$row->drive_folder_id];
        $this->assertSame($newMaster['id'], $newEmployeeFolder['parent_id']);
        // Shared with the NEW master email.
        $this->assertSame('new-master@example.test', collect($this->drive->shares)->last()['email']);
    }

    public function test_connection_test_exact_result(): void
    {
        $result = $this->sync->testConnection($this->admin);
        $this->assertTrue($result['ok']);
        $names = array_column($result['checks'], 'name');
        $this->assertContains('Master Drive admin email', $names);
        $this->assertContains('Master folder access', $names);
        foreach ($result['checks'] as $check) {
            $this->assertTrue($check['ok'], $check['name'].': '.$check['detail']);
        }

        config(['google-drive.master_folder_id' => 'missing-folder-id']);
        DB::table('system_settings')->where('setting_key', 'like', 'drive.%')->delete();
        $result = $this->sync->testConnection($this->admin);
        $this->assertFalse($result['ok']);
        $access = collect($result['checks'])->firstWhere('name', 'Master folder access');
        $this->assertFalse($access['ok']);
        $this->assertStringContainsString('not found', $access['detail']);
    }

    public function test_oauth_connect_url_requires_server_setup_and_never_leaks_secret(): void
    {
        config(['google-drive.oauth_client_id' => null, 'google-drive.oauth_client_secret' => null]);
        try {
            $this->sync->oauthConnectUrl($this->admin);
            $this->fail('Connect URL generated without OAuth client');
        } catch (\App\Services\Drive\DriveSyncException $exception) {
            $this->assertStringContainsString('not set up on the server', $exception->getMessage());
        }
        config(['google-drive.oauth_client_id' => 'client-id-123',
            'google-drive.oauth_client_secret' => 'super-secret-value',
            'google-drive.oauth_redirect_uri' => 'https://hrms.example.test/api/v1/admin/drive-sync/oauth/callback']);
        $url = $this->sync->oauthConnectUrl($this->admin);
        $this->assertStringContainsString('accounts.google.com', $url);
        $this->assertStringContainsString('client-id-123', $url);
        $this->assertStringNotContainsString('super-secret-value', $url);
        $this->assertStringContainsString('access_type=offline', $url);
    }

    public function test_oauth_callback_rejects_account_that_is_not_master_admin_email(): void
    {
        config(['google-drive.oauth_client_id' => 'client-id-123',
            'google-drive.oauth_client_secret' => 'super-secret-value',
            'google-drive.oauth_redirect_uri' => 'https://hrms.example.test/api/v1/admin/drive-sync/oauth/callback']);
        // Master email in config is master-admin@example.test (setUp).
        $url = $this->sync->oauthConnectUrl($this->admin);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'refresh_token' => 'refresh-token-must-not-be-stored',
                'access_token' => 'access-token',
            ]),
            'www.googleapis.com/oauth2/v3/userinfo' => Http::response([
                'email' => 'someone-else@example.test',
            ]),
        ]);

        try {
            $this->sync->oauthCallback($this->admin, 'auth-code', (string) $query['state']);
            $this->fail('OAuth connect accepted a non-master Google account');
        } catch (\App\Services\Drive\DriveSyncException $exception) {
            $this->assertStringContainsString('does not match the Master Drive admin email',
                $exception->getMessage());
        }
        // Token must NOT be stored for the wrong account.
        $this->assertNull($this->settings->oauthRefreshToken());
        $this->assertNull($this->settings->oauthConnectedEmail());
    }

    public function test_oauth_callback_accepts_master_admin_email_and_stores_token_encrypted(): void
    {
        config(['google-drive.oauth_client_id' => 'client-id-123',
            'google-drive.oauth_client_secret' => 'super-secret-value',
            'google-drive.oauth_redirect_uri' => 'https://hrms.example.test/api/v1/admin/drive-sync/oauth/callback']);
        $url = $this->sync->oauthConnectUrl($this->admin);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response([
                'refresh_token' => 'refresh-token-value',
                'access_token' => 'access-token',
            ]),
            'www.googleapis.com/oauth2/v3/userinfo' => Http::response([
                'email' => 'Master-Admin@Example.Test',
            ]),
        ]);

        $this->sync->oauthCallback($this->admin, 'auth-code', (string) $query['state']);

        $this->assertSame('master-admin@example.test', $this->settings->oauthConnectedEmail());
        $this->assertSame('refresh-token-value', $this->settings->oauthRefreshToken());
        $stored = DB::table('system_settings')
            ->where('setting_key', 'drive.oauth_refresh_token_encrypted')->value('setting_value');
        $this->assertStringNotContainsString('refresh-token-value', (string) $stored,
            'Refresh token must be stored encrypted, never plain text');
        // Admin payload never leaks the token.
        $this->assertStringNotContainsString('refresh-token-value',
            json_encode($this->settings->adminPayload(), JSON_THROW_ON_ERROR));
    }

    public function test_changing_master_email_while_oauth_connected_to_other_account_is_rejected(): void
    {
        $this->settings->storeOauthConnection($this->admin, 'refresh-token-value', 'master-admin@example.test');
        try {
            $this->settings->update($this->admin, [
                'master_admin_email' => 'new-master@example.test',
                'master_folder_link' => 'https://drive.google.com/drive/folders/'.$this->masterId,
                'enabled' => true,
            ]);
            $this->fail('Master email changed while OAuth is connected to a different account');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Disconnect Google Drive first',
                $exception->errors()['master_admin_email'][0]);
        }
        $this->assertSame('master-admin@example.test', $this->settings->masterAdminEmail());
    }

    public function test_connection_test_fails_when_connected_account_is_not_master_email(): void
    {
        // Simulate a pre-fix stored connection to the wrong account.
        config(['google-drive.driver' => 'google']);
        $this->settings->storeOauthConnection($this->admin, 'refresh-token-value', 'someone-else@example.test');
        $result = $this->sync->testConnection($this->admin);
        $this->assertFalse($result['ok']);
        $check = collect($result['checks'])->firstWhere('name', 'Connected account');
        $this->assertNotNull($check);
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('does not match', $check['detail']);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function actAsRole(User $user, string $role): void
    {
        $roleId = Role::query()->where('name', $role)->value('id');
        $request = app('request');
        $request->attributes->set('workspace.user_id', (int) $user->id);
        $request->attributes->set('workspace.role_id', (int) $roleId);
        $request->attributes->set('workspace.role_name', $role);
    }

    private function makeUser(string $role, string $email, string $number, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name, 'email' => $email, 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        DB::table('employees')->insert([
            'user_id' => $user->id, 'employee_number' => $number, 'status' => 'active',
            'designation_id' => null, 'office_id' => null,
            'employment_started_at' => '2026-01-01', 'employment_type' => 'full_time',
        ]);

        return $user;
    }

    private function makeDocument(string $key, string $contents, string $type = 'identity'): EmployeeDocument
    {
        $document = new EmployeeDocument;
        $document->forceFill([
            'employee_id' => $this->employee->id,
            'uploaded_by_user_id' => $this->admin->id,
            'document_type' => $type,
            'storage_disk' => 'private',
            'storage_key' => $key,
            'original_filename' => 'document.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'verification_status' => 'pending',
            'uploaded_at_utc' => now('UTC'),
        ])->save();

        return $document;
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable(); $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken(); $table->softDeletes(); $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id'); $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->unsignedBigInteger('role_id');
        });
        Schema::create('departments', function (Blueprint $table): void {
            $table->id(); $table->string('code')->nullable(); $table->string('name');
            $table->string('status')->default('active'); $table->softDeletes(); $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('department_id')->nullable();
            $table->string('code')->nullable(); $table->string('name');
            $table->string('status')->default('active'); $table->softDeletes(); $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id(); $table->string('code')->nullable(); $table->string('name');
            $table->string('city')->nullable(); $table->string('state')->nullable();
            $table->softDeletes(); $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->date('employment_started_at')->nullable();
            $table->date('employment_ended_at')->nullable();
            $table->string('employment_type')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable(); $table->timestamps();
        });
        Schema::create('employee_personal_details', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id')->unique();
            $table->string('father_name')->nullable(); $table->string('mother_name')->nullable();
            $table->date('date_of_birth')->nullable(); $table->string('gender')->nullable();
            $table->string('personal_email')->nullable(); $table->string('mobile_number')->nullable();
            $table->string('alternate_number')->nullable(); $table->timestamps();
        });
        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->string('document_type'); $table->string('storage_disk');
            $table->string('storage_key'); $table->string('original_filename')->nullable();
            $table->string('mime_type')->nullable(); $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('sha256')->nullable(); $table->string('verification_status')->default('pending');
            $table->timestamp('uploaded_at_utc')->nullable(); $table->timestamps();
        });
        Schema::create('tcr_monthly_submissions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->string('month');
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->timestamp('submitted_at_utc')->nullable();
            $table->date('deadline_date')->nullable();
            $table->unsignedInteger('total_minutes')->default(0);
            $table->unsignedInteger('tracked_minutes')->default(0);
            $table->boolean('mismatch')->default(false); $table->timestamps();
        });
        Schema::create('orientation_completion_records', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->string('content_version');
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamp('acknowledged_at_utc')->nullable();
            $table->unsignedBigInteger('acknowledged_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id(); $table->string('setting_key')->unique(); $table->string('category');
            $table->json('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable(); $table->string('action');
            $table->string('entity_type')->nullable(); $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('correlation_id')->nullable(); $table->text('reason')->nullable();
            $table->json('before_state')->nullable(); $table->json('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->string('prev_hash')->nullable(); $table->string('entry_hash')->nullable();
            $table->timestamps();
        });
    }
}
