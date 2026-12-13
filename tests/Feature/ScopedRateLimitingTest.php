<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ScopedRateLimitingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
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
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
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
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved');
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
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('registered_by_user_id')->nullable();
            $table->string('client_device_uuid')->nullable();
            $table->string('device_name')->default('Win Desktop');
            $table->string('platform')->default('windows');
            $table->string('app_version')->nullable();
            $table->string('enrollment_token_hash')->nullable();
            $table->timestamp('enrollment_expires_at_utc')->nullable();
            $table->timestamp('enrolled_at_utc')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->timestamp('credential_expires_at_utc')->nullable();
            $table->timestamp('credential_rotated_at_utc')->nullable();
            $table->timestamp('revoked_at_utc')->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->string('revocation_reason')->nullable();
            $table->timestamp('last_heartbeat_at_utc')->nullable();
            $table->string('last_activity_state')->default('unknown');
            $table->string('last_work_state')->default('unknown');
            $table->string('offline_lease_id')->nullable();
            $table->timestamp('offline_lease_from_utc')->nullable();
            $table->timestamp('offline_lease_until_utc')->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable();
            $table->string('active_client_device_uuid')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('reason')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }

    public function test_authenticated_endpoints_use_isolated_rate_limit_buckets_and_enforce_429(): void
    {
        Permission::findOrCreate('desktop.devices.manage-own', 'web');
        $empRole = Role::findOrCreate('Employee', 'web');
        $empRole->syncPermissions(['desktop.devices.manage-own']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => 'scoped-rl@example.test',
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($empRole);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => 'EEV-RL-01',
            'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $empId, 'status' => 'approved']);

        config()->set('app.env', 'local');
        config()->set('desktop.allow_loopback_http', true);
        $this->selectWorkspaceForTest($user, 'Employee');
        Sanctum::actingAs($user->fresh(), [], 'web');

        // 5 workspace switches (throttle:10,1) must NOT exhaust /desktop/enrollments (throttle:5,1)
        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/v1/me/workspace', ['workspace_id' => $empRole->id])->assertOk();
        }

        // All 5 desktop enrollments succeed on their own endpoint limit; 6th returns 429
        for ($i = 0; $i < 5; $i++) {
            DB::table('desktop_devices')->delete();
            $this->postJson('/api/v1/desktop/enrollments', [
                'client_device_uuid' => (string) Str::uuid(),
                'device_name' => 'Workstation '.$i,
                'platform' => 'windows',
            ])->assertStatus(201);
        }
        $this->postJson('/api/v1/desktop/enrollments', [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Workstation Over',
            'platform' => 'windows',
        ])->assertStatus(429);

        // Unrelated workspace switch still has 5 remaining attempts (total 10), then 11th returns 429
        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/v1/me/workspace', ['workspace_id' => $empRole->id])->assertOk();
        }
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => $empRole->id])->assertStatus(429);
    }

    public function test_unauthenticated_endpoints_keep_strict_limits_without_cross_endpoint_bleed(): void
    {
        Notification::fake();
        config()->set('app.password_recovery_url', 'https://portal.example.test/reset-password');
        config()->set('mail.default', 'smtp');

        // 5 attempts on guest invitation activation must NOT exhaust /forgot-password (throttle:5,1)
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/invitations/activate', [])->assertStatus(422);
        }

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/forgot-password', ['email' => 'missing@example.test'])->assertOk();
        }
        $this->postJson('/forgot-password', ['email' => 'missing@example.test'])->assertStatus(429);

        // Guest activation still has its remaining 5 attempts (10 total) and enforces 429 on 11th
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/invitations/activate', [])->assertStatus(422);
        }
        $this->postJson('/api/v1/invitations/activate', [])->assertStatus(429);
    }
}
