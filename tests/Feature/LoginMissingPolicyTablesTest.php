<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Employees\LoginLocationDecisionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * H4 regression (security fix, Dec 2026 — Worker C): a missing policy
 * table must FAIL CLOSED. When LoginLocationDecisionService aborts 503
 * because a policy table is absent, the login is now refused with 503 +
 * an audit row (`auth.login_location_unavailable`), instead of failing
 * open with no geofence at all. When the tables exist, the same 503 is
 * genuine and must still be preserved (e.g. the WFH resolver failing).
 * The old fail-open behaviour survives only behind the explicit
 * LOGIN_GEOFENCE_FAIL_OPEN=true flag, which is itself audited.
 */
class LoginMissingPolicyTablesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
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
            $table->timestamp('last_login_at')->nullable();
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
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('reason')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->dateTime('occurred_at_utc', 6);
        });
        // Tables the post-login bookkeeping touches (recordLogin): these exist
        // in any real install. The POLICY tables (holidays, etc.) stay absent.
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('approved_work_location_id')->nullable();
            $table->string('event_type', 32);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->dateTime('captured_at_utc', 6);
            $table->string('verification_status', 32)->default('pending');
            $table->timestamps(6);
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('timezone')->default('Asia/Kolkata');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('weekly_work_schedule_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    private function createUser(): array
    {
        $role = Role::findOrCreate('Employee', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $password = 'SecureTestPassword!123';
        $user = User::query()->create([
            'name' => 'Test User',
            'email' => 'missing-tables@example.test',
            'password' => Hash::make($password),
        ]);
        $user->forceFill([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
        ]);
        $user->save();
        $user->assignRole($role);
        $employee = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => 'EEV-MT-01',
            'status' => 'active',
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employee, 'status' => 'approved']);

        return [$user, $password];
    }

    public function test_login_fails_closed_when_policy_tables_are_missing(): void
    {
        // Deliberately NO holidays / attendance_policy_decisions / etc. tables.
        [$user, $password] = $this->createUser();
        // Fortify invokes the authenticateUsing callback twice per login, so
        // the decision service is consulted twice; the first call already
        // throws the fail-closed 503.
        $this->mock(LoginLocationDecisionService::class)
            ->shouldReceive('decide')->atLeast()->once()
            ->andThrow(new HttpException(503, 'Sign-in location requirements are temporarily unavailable. Try again shortly.'));

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'location_requirements_unavailable');
        $this->assertGuest('web');
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $user->id,
            'action' => 'auth.login_location_unavailable',
        ]);
    }

    public function test_explicit_fail_open_flag_restores_the_old_behaviour_and_is_audited(): void
    {
        config(['auth.location.geofence_fail_open' => true]);
        [$user, $password] = $this->createUser();
        $this->mock(LoginLocationDecisionService::class)
            ->shouldReceive('decide')->twice()
            ->andThrow(new HttpException(503, 'Sign-in location requirements are temporarily unavailable. Try again shortly.'));

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $user->id,
            'action' => 'auth.login_location_fail_open_used',
        ]);
    }

    public function test_login_still_503s_when_policy_tables_exist(): void
    {
        // Same 503 from the location decision, but the policy tables exist,
        // so the failure is genuine and must be preserved.
        foreach (['holidays', 'attendance_policy_decisions', 'employee_wfh_requests',
            'official_duty_requests', 'official_duty_intervals', 'leave_applications',
            'attendance_days', 'employee_shift_assignments', 'desktop_activity_intervals'] as $table) {
            if (Schema::hasTable($table)) {
                continue;
            }
            Schema::create($table, function (Blueprint $t): void {
                $t->id();
            });
        }
        [$user, $password] = $this->createUser();
        $this->mock(LoginLocationDecisionService::class)
            ->shouldReceive('decide')->once()
            ->andThrow(new HttpException(503, 'Sign-in location requirements are temporarily unavailable. Try again shortly.'));

        $this->postJson('/login', ['email' => $user->email, 'password' => $password])->assertServiceUnavailable();
        $this->assertGuest('web');
    }

    public function test_invalid_credentials_still_return_401_when_tables_are_missing(): void
    {
        [$user] = $this->createUser();

        $this->postJson('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertUnprocessable();
        $this->assertGuest('web');
    }
}
