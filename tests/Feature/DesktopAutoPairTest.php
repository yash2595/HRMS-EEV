<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * POST /api/v1/desktop/enrollments/auto-pair (portal-login auto-pair):
 * success contract, repeat-pairing 409, validation 422, auth 401/403.
 * Minimal SQLite schema, same pattern as ScopedRateLimitingTest.
 */
class DesktopAutoPairTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        config()->set('app.env', 'local');
        config()->set('desktop.allow_loopback_http', true);
    }

    public function test_auto_pair_success_returns_launch_url_and_pending_device(): void
    {
        [$user, $employeeId] = $this->makeEmployee('autopair@example.test', 'EEV-AP-01', true);
        $this->authenticate($user);

        $response = $this->postJson('/api/v1/desktop/enrollments/auto-pair', [
            'device_name' => 'Yash Laptop', 'platform' => 'windows',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['data' => ['device_id', 'pairing_code', 'client_device_uuid', 'expires_at_utc', 'launch_url']]);
        $data = $response->json('data');
        self::assertSame(64, strlen($data['pairing_code']));
        self::assertStringStartsWith('eevworkforce://device/pair?pairing_code='.$data['pairing_code'], $data['launch_url']);
        self::assertStringContainsString('client_device_uuid='.$data['client_device_uuid'], $data['launch_url']);

        $device = DB::table('desktop_devices')->where('id', $data['device_id'])->first();
        self::assertNotNull($device);
        self::assertSame($employeeId, (int) $device->employee_id);
        self::assertSame('pending', $device->status);
        self::assertSame($data['client_device_uuid'], $device->client_device_uuid);
        self::assertSame(hash('sha256', $data['pairing_code']), $device->enrollment_token_hash);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'desktop.device.enrollment_issued')->count());
    }

    public function test_second_auto_pair_replaces_unfinished_pending_attempt(): void
    {
        // Yash, 2026-12-21: repeated testing connects left a half-finished
        // pending attempt that blocked every new Connect with a 409, so
        // the account could not pair at all. A new attempt must replace
        // the unfinished one instead of being refused.
        [$user] = $this->makeEmployee('autopair2@example.test', 'EEV-AP-02', true);
        $this->authenticate($user);

        $first = $this->postJson('/api/v1/desktop/enrollments/auto-pair', [])
            ->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/desktop/enrollments/auto-pair', [])
            ->assertCreated()->json('data');

        self::assertNotSame($first['device_id'], $second['device_id']);
        $old = DB::table('desktop_devices')->where('id', $first['device_id'])->first();
        self::assertSame('revoked', $old->status);
        self::assertSame('pending_replaced_by_new_pairing', $old->revocation_reason);
        self::assertNull($old->enrollment_token_hash);
        $new = DB::table('desktop_devices')->where('id', $second['device_id'])->first();
        self::assertSame('pending', $new->status);
        self::assertSame(hash('sha256', $second['pairing_code']), $new->enrollment_token_hash);
        self::assertSame(1, DB::table('desktop_devices')->where('status', 'pending')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'desktop.device.pending_replaced')->count());

        // The replaced attempt's code is dead; the new one still pairs.
        $this->postJson('/api/v1/desktop/enrollments/consume', [
            'pairing_code' => $first['pairing_code'],
            'client_device_uuid' => $first['client_device_uuid'],
        ])->assertUnprocessable();
    }

    public function test_repeated_auto_pair_clicks_never_block_pairing(): void
    {
        [$user] = $this->makeEmployee('autopair-repeat@example.test', 'EEV-AP-06', true);
        $this->authenticate($user);

        $latest = null;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $latest = $this->postJson('/api/v1/desktop/enrollments/auto-pair', ['replace_existing' => true])
                ->assertCreated()->json('data');
        }

        self::assertSame(1, DB::table('desktop_devices')->where('status', 'pending')->count());
        self::assertSame(3, DB::table('desktop_devices')->where('status', 'revoked')->count());
        self::assertSame($latest['device_id'], (int) DB::table('desktop_devices')->where('status', 'pending')->value('id'));
    }

    public function test_invalid_connect_link_is_422_with_plain_message_and_same_field(): void
    {
        [$user] = $this->makeEmployee('autopair-link@example.test', 'EEV-AP-05', true);
        $this->authenticate($user);

        $this->postJson('/api/v1/desktop/enrollments/consume', [
            'pairing_code' => str_repeat('a', 64),
            'client_device_uuid' => '123e4567-e89b-42d3-a456-426614174000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pairing_code')
            ->assertJsonPath(
                'errors.pairing_code.0',
                'This connect link is no longer valid. Click Connect E2V Desktop in the portal again — a fresh link is created automatically.',
            );
    }

    public function test_auto_pair_validation_failures_are_422(): void
    {
        [$user] = $this->makeEmployee('autopair3@example.test', 'EEV-AP-03', true);
        $this->authenticate($user);

        $this->postJson('/api/v1/desktop/enrollments/auto-pair', ['platform' => 'amiga'])
            ->assertUnprocessable()->assertJsonValidationErrors('platform');
        $this->postJson('/api/v1/desktop/enrollments/auto-pair', ['device_name' => str_repeat('x', 121)])
            ->assertUnprocessable()->assertJsonValidationErrors('device_name');
        self::assertSame(0, DB::table('desktop_devices')->count());
    }

    public function test_auto_pair_requires_auth_and_permission(): void
    {
        $this->postJson('https://localhost/api/v1/desktop/enrollments/auto-pair', [])->assertUnauthorized();

        [$user] = $this->makeEmployee('autopair4@example.test', 'EEV-AP-04', false);
        $this->authenticate($user);
        $this->postJson('/api/v1/desktop/enrollments/auto-pair', [])->assertForbidden();
        self::assertSame(0, DB::table('desktop_devices')->count());
    }

    /** @return array{0: User, 1: int} */
    private function makeEmployee(string $email, string $number, bool $withPermission): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        if ($withPermission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => 'desktop.devices.manage-own', 'guard_name' => 'web']));
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email, 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id, 'employee_number' => $number, 'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return [$user, $employeeId];
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, 'Employee');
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
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id'); $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_started_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('approved'); $table->timestamps();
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
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('reason')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
