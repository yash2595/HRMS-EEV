<?php

namespace Tests\Feature;

use App\Models\LoginActivity;
use App\Models\User;
use App\Services\Attendance\AttendanceReconciliationService;
use App\Services\Attendance\AttendanceScheduleContextResolver;
use App\Services\Employees\OfficeGeofenceService;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginActivityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->runMigration('database/migrations/2026_12_12_190000_create_login_activity_table.php');
        // DesktopSessionHandoffService::revokeEmployeeHandoffs (called when a
        // second login replaces the first) takes a database-backed cache lock.
        $this->runMigration('database/migrations/0001_01_01_000001_create_cache_table.php');
        // recordLogin/recordLogout resolve the schedule + reconciliation
        // services for their after-commit refresh; stub both so this test
        // proves the login-activity writes, not those services.
        $this->app->instance(AttendanceScheduleContextResolver::class, new class
        {
            public function forInstant(mixed $employee, mixed $instantUtc): array
            {
                return ['work_date' => CarbonImmutable::now('UTC')->toDateString()];
            }
        });
        $this->app->instance(AttendanceReconciliationService::class, new class
        {
            public function refreshFromSource(mixed $actor, int $employeeId, string $workDate): mixed
            {
                return null;
            }
        });
        $this->app->instance(OfficeGeofenceService::class, new class
        {
            public function verify(mixed $employee, array $location, mixed $now): void
            {
            }
        });
    }

    public function test_migration_creates_login_activity_table(): void
    {
        $this->assertTrue(Schema::hasTable('login_activity'));
        foreach (['user_id', 'employee_id', 'system_access_session_id', 'event', 'ip_address', 'user_agent', 'client_type', 'location_result', 'latitude', 'longitude', 'accuracy_meters', 'occurred_at_utc'] as $column) {
            $this->assertTrue(Schema::hasColumn('login_activity', $column), "Missing column {$column}");
        }
    }

    public function test_login_without_location_writes_login_activity_row(): void
    {
        [$user] = $this->createEmployeeUser();
        $request = $this->newBrowserSessionRequest('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0');

        app(SystemAccessSessionService::class)->recordLogin($user, $request, null);

        $rows = LoginActivity::query()->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('login', $row->event);
        $this->assertSame((int) $user->getKey(), (int) $row->user_id);
        $this->assertSame('not_provided', $row->location_result);
        $this->assertSame('web', $row->client_type);
        $this->assertSame('127.0.0.1', $row->ip_address);
        $this->assertNotNull($row->system_access_session_id);
        $this->assertNotNull($row->occurred_at_utc);
    }

    public function test_login_with_location_writes_verified_desktop_row(): void
    {
        [$user] = $this->createEmployeeUser();
        $request = $this->newBrowserSessionRequest('Mozilla/5.0 EEVWorkforce/0.1.14 Electron/30.0');

        app(SystemAccessSessionService::class)->recordLogin($user, $request, [
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'accuracy_meters' => 20,
            'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ]);

        $row = LoginActivity::query()->firstOrFail();
        $this->assertSame('login', $row->event);
        $this->assertSame('verified', $row->location_result);
        $this->assertSame('desktop', $row->client_type);
        $this->assertEqualsWithDelta(19.076, (float) $row->latitude, 0.0000001);
        $this->assertEqualsWithDelta(72.8777, (float) $row->longitude, 0.0000001);
    }

    public function test_logout_writes_logout_activity_row(): void
    {
        [$user] = $this->createEmployeeUser();
        $request = $this->newBrowserSessionRequest();

        app(SystemAccessSessionService::class)->recordLogin($user, $request, null);
        app(SystemAccessSessionService::class)->recordLogout($user, $request);

        $this->assertSame(['login', 'logout'], LoginActivity::query()->orderBy('id')->pluck('event')->all());
        $logout = LoginActivity::query()->where('event', 'logout')->firstOrFail();
        $this->assertSame('not_provided', $logout->location_result);
    }

    public function test_second_login_marks_previous_session_replaced(): void
    {
        [$user] = $this->createEmployeeUser();
        $first = $this->newBrowserSessionRequest();
        app(SystemAccessSessionService::class)->recordLogin($user, $first, null);

        $second = $this->newBrowserSessionRequest('Mozilla/5.0 TestAgent', true);
        app(SystemAccessSessionService::class)->recordLogin($user, $second, null);

        $this->assertSame(
            ['login', 'logout', 'login'],
            LoginActivity::query()->orderBy('id')->pluck('event')->all(),
        );
        $this->assertSame(
            'replaced_by_new_login',
            LoginActivity::query()->where('event', 'logout')->firstOrFail()->location_result,
        );
    }

    public function test_admin_api_lists_activity_own_api_is_scoped_and_employee_is_forbidden(): void
    {
        [$employeeUser, $employeeId] = $this->createEmployeeUser();
        [$admin] = $this->createEmployeeUser('admin@example.test', 'Admin', ['attendance.history.view.all']);
        // Seed activity rows directly: going through recordLogin here would
        // create a system_access_session, and the eligibility middleware
        // then 401s API calls made from a different (test) session as
        // "signed in on another device". The recordLogin writes are proven
        // by the service-level tests above.
        LoginActivity::query()->create([
            'user_id' => $employeeUser->getKey(),
            'employee_id' => $employeeId,
            'event' => 'login',
            'client_type' => 'web',
            'location_result' => 'not_provided',
            'occurred_at_utc' => now('UTC'),
        ]);

        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');
        $this->getJson('/api/v1/admin/login-activity')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event', 'login')
            ->assertJsonPath('data.0.employee_id', $employeeId)
            ->assertJsonPath('data.0.location_result', 'not_provided');
        $this->getJson('/api/v1/admin/login-activity?event=logout')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        app('auth')->forgetGuards();
        $this->selectWorkspaceForTest($employeeUser, 'Employee');
        Sanctum::actingAs($employeeUser->fresh(), [], 'web');
        $this->getJson('/api/v1/admin/login-activity')->assertStatus(403);
        $this->getJson('/api/v1/me/login-activity')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event', 'login');
    }

    /** @return array{0: User, 1: int} */
    private function createEmployeeUser(string $email = 'employee@example.test', string $roleName = 'Employee', array $permissions = []): array
    {
        $user = User::factory()->create([
            'name' => 'Login Activity Test',
            'email' => $email,
            'password' => Hash::make('SecureTestPassword!123'),
            'account_status' => 'active',
            'email_verified_at' => now('UTC'),
            'must_change_password' => false,
        ]);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->getKey(),
            'employee_number' => 'EEV-LA-'.strtoupper(substr(md5($email), 0, 8)),
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employeeId,
            'status' => 'approved',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            $record = Permission::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $role->givePermissionTo($record);
        }
        $user->assignRole($role);

        return [$user->fresh(), $employeeId];
    }

    private function newBrowserSessionRequest(string $userAgent = 'Mozilla/5.0 TestAgent', bool $freshSession = false): Request
    {
        $session = $this->app['session']->driver();
        $session->start();
        if ($freshSession) {
            // The session store is a singleton: start() alone reuses the same
            // id, so a second "browser" needs an explicit regeneration.
            $session->regenerate();
        }

        $request = Request::create('https://localhost/api/v1/me/login-activity', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => $userAgent,
        ]);
        $request->setLaravelSession($session);

        return $request;
    }

    private function runMigration(string $migration): void
    {
        // base_path() resolves to the main tree (Composer loader location),
        // so resolve migration files from this worktree's tests directory.
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.$migration;
        $exitCode = Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => $path,
            '--realpath' => true,
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode, Artisan::output());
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
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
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
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->char('session_fingerprint', 64)->unique();
            // Integration (G5+G7): G5's SystemAccessSessionService now
            // inserts web_session_id (migration 2026_12_12_200002); G7's
            // minimal schema predates it and must carry the column.
            $table->string('web_session_id', 64)->nullable();
            $table->dateTime('logged_in_at_utc', 6);
            $table->dateTime('logged_out_at_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->string('closure_reason')->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'employee_id']);
        });
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('system_access_session_id')->nullable();
            $table->foreignId('attendance_session_id')->nullable();
            $table->foreignId('approved_work_location_id')->nullable();
            $table->string('event_type', 32);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->dateTime('captured_at_utc', 6);
            $table->string('verification_status', 32)->default('pending');
            $table->timestamps(6);
        });
        // Queried (empty) when a second login revokes the first session's handoffs.
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        // Queried (empty) by EmployeeTaskTimeTrackingService when a session closes.
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('project_task_id')->nullable();
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('official_duty_request_id')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('ended_at_utc', 6)->nullable();
        });
    }
}
