<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Employees\IdleControlSetting;
use App\Services\Employees\OfficeHoursSetting;
use App\Services\Employees\PolicySettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Admin Policy Settings (Dec 2026, audit #24 + #26): GET/PATCH
 * /api/v1/admin/policy-settings against the PolicySettings store
 * (Worker A), delegated office-hours / idle-threshold writes, and the
 * reference-only policy document upload/list/download/delete flow.
 * Minimal SQLite schema, same pattern as TrackingProductivityTest.
 */
class AdminPolicySettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    public function test_get_returns_grouped_policies_with_defaults_and_sources(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin@example.test', 'EEV-POL-01');
        $this->authenticate($admin['user'], 'Admin');

        $response = $this->getJson('/api/v1/admin/policy-settings')->assertOk();
        $data = $response->json('data');
        self::assertSame(['office_time', 'leave', 'grace_periods', 'breaks', 'idle_tracking', 'attendance_overtime'],
            array_column($data['groups'], 'key'));
        self::assertSame([], $data['documents']);

        $byName = $this->policiesByName($data);
        self::assertSame(100, $byName['attendance.min_base_shift_percent']['value']);
        self::assertSame(100, $byName['attendance.min_base_shift_percent']['default']);
        self::assertSame('default', $byName['attendance.min_base_shift_percent']['source']);
        self::assertTrue($byName['attendance.min_base_shift_percent']['editable_here']);
        self::assertSame('09:00', $byName['office_hours_start']['value']);
        self::assertSame('default', $byName['office_hours_start']['source']);
        self::assertSame('18:00', $byName['office_hours_end']['value']);
        self::assertSame(300, $byName['attendance.idle_threshold_seconds']['value']);
        self::assertSame('default', $byName['attendance.idle_threshold_seconds']['source']);
        self::assertSame('IdleControlSetting', $byName['attendance.idle_threshold_seconds']['managed_by']);
        self::assertSame(180, $byName['attendance.max_ot_per_day_minutes']['value']);
        self::assertSame(false, $byName['attendance.pending_login_on_unverifiable']['value']);
        self::assertSame(true, $byName['attendance.pending_login_on_missing_shift']['value']);

        // Leave + breaks are managed elsewhere — read-only here, never invented.
        self::assertFalse($byName['leave_policy']['editable_here']);
        self::assertSame('managed_elsewhere', $byName['leave_policy']['source']);
        self::assertSame('/api/v1/leave/policies', $byName['leave_policy']['update_endpoint']);
        self::assertFalse($byName['break_duration_per_shift']['editable_here']);
        self::assertSame('managed_elsewhere', $byName['break_duration_per_shift']['source']);
    }

    public function test_patch_scalar_policy_persists_and_get_shows_admin_source(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin2@example.test', 'EEV-POL-02');
        $this->authenticate($admin['user'], 'Admin');

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.min_base_shift_percent' => 90, 'attendance.max_ot_per_day_minutes' => 120],
            'reason' => 'Demo tuning for the rehearsal team.',
        ])->assertOk()
            ->assertJsonPath('data.updated.0.name', 'attendance.min_base_shift_percent')
            ->assertJsonPath('data.updated.0.value', 90)
            ->assertJsonPath('data.updated.0.source', 'admin');

        $data = $this->getJson('/api/v1/admin/policy-settings')->assertOk()->json('data');
        $byName = $this->policiesByName($data);
        self::assertSame(90, $byName['attendance.min_base_shift_percent']['value']);
        self::assertSame('admin', $byName['attendance.min_base_shift_percent']['source']);
        self::assertSame(100, $byName['attendance.min_base_shift_percent']['default']);
        self::assertSame(120, $byName['attendance.max_ot_per_day_minutes']['value']);
        self::assertSame(180, $byName['attendance.max_ot_per_day_minutes']['default']);
        self::assertSame(90, app(PolicySettings::class)->attendanceMinBaseShiftPercent());
        self::assertSame(2, DB::table('audit_logs')->where('action', 'policy.settings.configured')->count());
        self::assertSame(1, DB::table('system_settings')->where('setting_key', 'policy.attendance.min_base_shift_percent')->count());
    }

    public function test_patch_validation_rejects_bad_values_unknown_fields_and_short_reason(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin3@example.test', 'EEV-POL-03');
        $this->authenticate($admin['user'], 'Admin');

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.min_base_shift_percent' => 101],
            'reason' => 'Out of range.',
        ])->assertStatus(422);
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.pending_login_on_unverifiable' => 'yes'],
            'reason' => 'Wrong type.',
        ])->assertStatus(422);
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.payroll_multiplier' => 2],
            'reason' => 'No such policy.',
        ])->assertStatus(422);
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.min_base_shift_percent' => 90],
            'reason' => 'ab',
        ])->assertStatus(422);
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => [],
            'reason' => 'Nothing to save.',
        ])->assertStatus(422);
        // Nothing was written by the rejected requests.
        self::assertSame(0, DB::table('system_settings')->where('setting_key', 'like', 'policy.%')->count());
        self::assertSame(100, app(PolicySettings::class)->attendanceMinBaseShiftPercent());
    }

    public function test_patch_office_hours_delegates_to_office_hours_setting(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin4@example.test', 'EEV-POL-04');
        $this->authenticate($admin['user'], 'Admin');

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['office_hours_start' => '08:30', 'office_hours_end' => '17:30'],
            'reason' => 'Winter hours for the demo office.',
        ])->assertOk()
            ->assertJsonPath('data.updated.0.name', 'office_hours_start')
            ->assertJsonPath('data.updated.0.value', '08:30');

        self::assertSame('08:30', app(OfficeHoursSetting::class)->get()['start']);
        self::assertSame('17:30', app(OfficeHoursSetting::class)->get()['end']);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'office.hours.configured')->count());
        // One system_settings row only — no second office-hours copy.
        self::assertSame(1, DB::table('system_settings')->where('setting_key', 'office.hours')->count());
        $data = $this->getJson('/api/v1/admin/policy-settings')->assertOk()->json('data');
        self::assertSame('admin', $this->policiesByName($data)['office_hours_start']['source']);

        // End before start is rejected.
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['office_hours_start' => '18:00', 'office_hours_end' => '09:00'],
            'reason' => 'Backwards window.',
        ])->assertStatus(422);
    }

    public function test_patch_idle_threshold_delegates_without_duplicating_the_control(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin5@example.test', 'EEV-POL-05');
        $this->authenticate($admin['user'], 'Admin');

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.idle_threshold_seconds' => 240],
            'reason' => 'Shorter idle window for the demo team.',
        ])->assertOk()->assertJsonPath('data.updated.0.value', 240);

        self::assertSame(240, app(IdleControlSetting::class)->effectiveThresholdSeconds());
        self::assertSame(1, DB::table('system_settings')->where('setting_key', 'attendance.idle_threshold_seconds')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_threshold.configured')->count());
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.idle_threshold_seconds' => 30],
            'reason' => 'Too short.',
        ])->assertStatus(422);
    }

    public function test_non_admin_is_forbidden_and_guest_is_unauthorized(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'pol-emp@example.test', 'EEV-POL-06');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/admin/policy-settings')->assertForbidden();
        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['attendance.min_base_shift_percent' => 90],
            'reason' => 'Not an admin.',
        ])->assertForbidden();
        $this->post('/api/v1/admin/policy-documents', [])->assertForbidden();

        Auth::forgetGuards();
        $this->getJson('/api/v1/admin/policy-settings')->assertUnauthorized();
    }

    public function test_document_upload_list_download_and_delete(): void
    {
        Storage::fake('local');
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin6@example.test', 'EEV-POL-07');
        $this->authenticate($admin['user'], 'Admin');

        $file = UploadedFile::fake()->create('leave-policy.pdf', 12, 'application/pdf');
        $upload = $this->postJson('/api/v1/admin/policy-documents', [
            'file' => $file, 'policy_group' => 'leave', 'title' => 'Leave policy 2026',
        ])->assertCreated();
        $record = $upload->json('data');
        self::assertSame('leave-policy.pdf', $record['original_filename']);
        self::assertSame('leave', $record['policy_group']);
        self::assertSame('Leave policy 2026', $record['title']);
        self::assertSame(hash('sha256', $file->getContent()), $record['sha256']);
        self::assertSame((int) $admin['user']->getKey(), $record['uploaded_by_user_id']);
        self::assertNotEmpty($record['uploaded_at_utc']);
        Storage::disk('local')->assertExists($record['storage_path']);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'policy.document.uploaded')->count());

        $data = $this->getJson('/api/v1/admin/policy-settings')->assertOk()->json('data');
        self::assertCount(1, $data['documents']);
        self::assertSame($record['id'], $data['documents'][0]['id']);

        $download = $this->get('/api/v1/admin/policy-documents/'.$record['id'])->assertOk();
        self::assertSame($file->getContent(), $download->streamedContent());
        $this->get('/api/v1/admin/policy-documents/does-not-exist')->assertNotFound();

        $this->deleteJson('/api/v1/admin/policy-documents/'.$record['id'])->assertOk()
            ->assertJsonPath('data.id', $record['id']);
        Storage::disk('local')->assertMissing($record['storage_path']);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'policy.document.deleted')->count());
        $data = $this->getJson('/api/v1/admin/policy-settings')->assertOk()->json('data');
        self::assertSame([], $data['documents']);
    }

    public function test_document_upload_rejects_wrong_type_group_and_size(): void
    {
        Storage::fake('local');
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin7@example.test', 'EEV-POL-08');
        $this->authenticate($admin['user'], 'Admin');

        $this->postJson('/api/v1/admin/policy-documents', [
            'file' => UploadedFile::fake()->create('evil.exe', 10, 'application/octet-stream'),
            'policy_group' => 'leave',
        ])->assertStatus(422);
        $this->postJson('/api/v1/admin/policy-documents', [
            'file' => UploadedFile::fake()->create('policy.pdf', 10, 'application/pdf'),
            'policy_group' => 'not_a_group',
        ])->assertStatus(422);
        $this->postJson('/api/v1/admin/policy-documents', [
            'file' => UploadedFile::fake()->create('policy.pdf', 10, 'application/pdf'),
        ])->assertStatus(422);
        self::assertSame([], app(\App\Services\Employees\PolicyDocumentStore::class)->documents());
    }


    public function test_activation_otp_switch_is_visible_and_patchable_by_admin(): void
    {
        // Regression (Worker C journey 2026-12-14): the PolicySettings
        // definition for auth.activation_otp_required existed and the
        // activation flow honoured it, but the Admin policy-settings
        // endpoint rejected it as an unknown field, so Admin could not
        // flip the OTP switch without env/code change.
        $admin = $this->makeEmployeeUser('Admin', ['system.configuration.manage'], 'pol-admin-otp@example.test', 'EEV-POL-OTP');
        $this->authenticate($admin['user'], 'Admin');

        $data = $this->getJson('/api/v1/admin/policy-settings')->assertOk()->json('data');
        $entry = $this->policiesByName($data)['auth.activation_otp_required'] ?? null;
        self::assertNotNull($entry, 'Activation OTP switch must be listed for Admin');
        self::assertSame(false, $entry['value']);
        self::assertSame(false, $entry['default']);
        self::assertTrue($entry['editable_here']);

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['auth.activation_otp_required' => true],
            'reason' => 'Email delivery live, require activation OTP.',
        ])->assertOk()
            ->assertJsonPath('data.updated.0.name', 'auth.activation_otp_required')
            ->assertJsonPath('data.updated.0.value', true);
        self::assertTrue(app(PolicySettings::class)->authActivationOtpRequired());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'policy.settings.configured')->count());

        $this->patchJson('/api/v1/admin/policy-settings', [
            'policies' => ['auth.activation_otp_required' => false],
            'reason' => 'Back to activation code plus email only.',
        ])->assertOk();
        self::assertFalse(app(PolicySettings::class)->authActivationOtpRequired());
    }

    /** @return array<string, array<string, mixed>> */
    private function policiesByName(array $data): array
    {
        $byName = [];
        foreach ($data['groups'] as $group) {
            foreach ($group['policies'] as $policy) {
                $byName[$policy['name']] = $policy;
            }
        }

        return $byName;
    }

    /** @return array{user: User, employee_id: int} */
    private function makeEmployeeUser(string $roleName, array $permissions, string $email, string $employeeNumber): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissions as $permissionName) {
            $permission = Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return ['user' => $user, 'employee_id' => $employeeId];
    }

    private function authenticate(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key')->unique();
            $table->string('category')->nullable();
            $table->text('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
