<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Security fixes (Dec 2026 — Worker C findings, Worker F fixes).
 *
 * - H1: the login throttle survives X-Forwarded-For rotation (the
 *   per-email bucket is global now, not per-IP).
 * - H2: plain-HTTP desktop enrollment is 426 even when the request spoofs
 *   Host/X-Forwarded-For as loopback (route-level, not just middleware
 *   unit level).
 * - H5: mandatory MFA for Admin/HR — grace mode flags the login response
 *   + audits; enforce mode blocks the login with 403.
 * - M5: failed logins are audited (auth.login_failed).
 */
class SecurityFixesTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'cache.stores.mfa' => ['driver' => 'array', 'serialize' => false],
            'session.driver' => 'array',
            'app.password_recovery_url' => 'https://portal.example.test/reset-password',
            'mail.default' => 'smtp',
        ]);
        $this->withCredentials();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->assertCount(1, $sanctumMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
    }

    public function test_login_throttle_survives_xff_rotation(): void
    {
        [$user, $password] = $this->adminUser();

        // 5 wrong attempts behind the first spoofed IP: 422 each.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'], [
                'X-Forwarded-For' => '203.0.113.21',
            ])->assertUnprocessable();
        }

        // Rotating the header to a fresh IP used to reset the budget
        // (another 5x 422). Now the global per-email bucket fires: 429.
        $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'], [
            'X-Forwarded-For' => '203.0.113.22',
        ])->assertTooManyRequests();

        // And a third rotation does not help either.
        $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'], [
            'X-Forwarded-For' => '203.0.113.23',
        ])->assertTooManyRequests();
    }

    public function test_plain_http_desktop_enroll_is_426_despite_spoofed_loopback_headers(): void
    {
        config(['app.env' => 'local', 'desktop.allow_loopback_http' => true]);

        // Remote peer claiming to be loopback via Host + X-Forwarded-For:
        // the H2 bypass. Must be 426, not the controller's 422.
        $this->call('POST', '/api/v1/desktop/enrollments/consume', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_HOST' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ], json_encode(['pairing_code' => 'garbage']))
            ->assertStatus(426)
            ->assertJsonPath('message', 'A verified HTTPS connection is required.');
    }

    public function test_admin_without_mfa_gets_grace_flag_and_audit_on_login(): void
    {
        [$user, $password] = $this->adminUser();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_enrol_url', '/security');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $user->id,
            'action' => 'auth.mfa_required_missing',
        ]);
    }

    public function test_employee_without_mfa_is_not_flagged(): void
    {
        // Location-exempt so the test is day-independent (no weekend
        // dependence): only the MFA flag is under test here.
        config(['auth.location.non_office_bound_roles' => ['Employee']]);
        [$user, $password] = $this->createActiveEmployee('employee-no-mfa@example.test');
        $user->assignRole(Role::findOrCreate('Employee', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertOk()
            ->assertJsonMissing(['mfa_required' => true]);
    }

    public function test_mfa_enforce_mode_blocks_admin_without_mfa(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        [$user, $password] = $this->adminUser();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertForbidden()
            ->assertJsonPath('code', 'mfa_required');
        $this->assertGuest('web');
    }

    public function test_mfa_enforce_mode_does_not_block_employee_without_mfa(): void
    {
        config(['auth-security.mfa.enforce' => true]);
        config(['auth.location.non_office_bound_roles' => ['Employee']]);
        [$user, $password] = $this->createActiveEmployee('employee-enforce@example.test');
        $user->assignRole(Role::findOrCreate('Employee', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
    }

    public function test_failed_login_is_audited(): void
    {
        [$user, $password] = $this->adminUser();

        $this->postJson('/login', ['email' => $user->email, 'password' => $password.'wrong'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $user->id,
            'action' => 'auth.login_failed',
        ]);
    }

    public function test_desktop_token_ttl_is_seven_days(): void
    {
        // L2: desktop companion tokens live 7 days, not 30.
        $this->assertSame(7, (int) config('desktop.credential_ttl_days'));
    }

    public function test_biometric_token_ttl_is_thirty_days(): void
    {
        // Biometric device-ingestion tokens live 30 days, not 90.
        $this->assertSame(30, (int) config('biometric.credential_ttl_days'));
    }

    public function test_device_revoke_clears_desktop_session_binding(): void
    {
        // M3: revoking a device must clear its cached handoff binding at
        // once — the portal must not keep reporting it as live/bound.
        [$user] = $this->employeeWithDevice();
        $device = \App\Models\DesktopDevice::query()->firstOrFail();
        $key = 'desktop:session-handoff:active-session:'.$device->getKey();
        Cache::store('database')->put($key, [
            'system_access_session_id' => 999,
            'employee_id' => $user->employee->getKey(),
        ], 600);
        $this->assertNotNull(Cache::store('database')->get($key));

        app(\App\Services\Desktop\DesktopDeviceService::class)
            ->revokeCurrentDevice($user, $device, (int) $device->access_token_id);

        $this->assertNull(Cache::store('database')->get($key));
        $this->assertSame('revoked', $device->fresh()->status);
    }

    public function test_logout_clears_desktop_session_binding(): void
    {
        // M2: logging out must clear the handoff binding for that access
        // session — the paired desktop must not keep syncing on a dead
        // browser session. A binding for a DIFFERENT access session is
        // left alone.
        [$user] = $this->employeeWithDevice();
        $device = \App\Models\DesktopDevice::query()->firstOrFail();
        $employee = $user->employee;

        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $employee->getKey(),
            'session_fingerprint' => hash('sha256', $sessionId = str_repeat('b', 40)),
            'web_session_id' => $sessionId,
            'logged_in_at_utc' => now('UTC'),
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $key = 'desktop:session-handoff:active-session:'.$device->getKey();
        Cache::store('database')->put($key, [
            'system_access_session_id' => $accessSessionId,
            'employee_id' => $employee->getKey(),
        ], 600);

        $session = app('session.store');
        // setId() silently regenerates an invalid id, so the id must be a
        // valid 40-char session id or the fingerprint lookup misses.
        $session->setId($sessionId);
        $session->start();
        $request = \Illuminate\Http\Request::create('/logout', 'POST');
        $request->setLaravelSession($session);

        app(\App\Services\Employees\SystemAccessSessionService::class)
            ->recordLogout($user, $request);

        $this->assertNull(Cache::store('database')->get($key));
        $this->assertSame('closed', DB::table('system_access_sessions')
            ->where('id', $accessSessionId)->value('status'));
    }

    /**
     * Employee user with an active desktop device whose access token is a
     * real Sanctum token, so revokeCurrentDevice's ownership check passes.
     * Extends the minimal test desktop_devices table with the columns the
     * revoke path touches. @return array{0: \App\Models\User, 1: \App\Models\DesktopDevice}
     */
    private function employeeWithDevice(): array
    {
        [$user, $password] = $this->createActiveEmployee('emp-device-'.strtolower(Str::random(8)).'@example.test');
        $user->assignRole(Role::findOrCreate('Employee', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The handoff bindings live in the database cache store.
        if (! Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }

        // The revoke path audits with actor_role + ip_address, which the
        // minimal test audit_logs table does not have.
        if (! Schema::hasColumn('audit_logs', 'actor_role')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->string('actor_role')->nullable();
                $table->string('ip_address', 45)->nullable();
            });
        }

        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->string('status')->default('pending');
            $table->string('client_device_uuid')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->string('enrollment_token_hash')->nullable();
            $table->dateTime('enrollment_expires_at_utc', 6)->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->string('revocation_reason')->nullable();
            $table->unsignedBigInteger('offline_lease_id')->nullable();
            $table->dateTime('offline_lease_from_utc', 6)->nullable();
            $table->dateTime('offline_lease_until_utc', 6)->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->timestamps(6);
        });

        $token = $user->createToken('desktop-device-test', ['desktop:companion']);
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $user->employee->getKey(),
            'status' => 'active',
            'client_device_uuid' => (string) Str::uuid(),
            'access_token_id' => $token->accessToken->getKey(),
            'enrolled_at_utc' => now('UTC'),
            'credential_expires_at_utc' => now('UTC')->addDays(7),
        ]);

        return [$user, \App\Models\DesktopDevice::query()->findOrFail($deviceId)];
    }

    /** Admin login needs no browser location any day of the week. */
    private function adminUser(): array
    {
        $this->seed(DatabaseSeeder::class);
        [$user, $password] = $this->createActiveEmployee('admin-secfix-'.strtolower(Str::random(8)).'@example.test');
        $user->assignRole(Role::findByName('Admin', 'web'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['auth.location.non_office_bound_roles' => ['Admin']]);

        return [$user, $password];
    }
}
