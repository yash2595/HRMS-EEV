<?php

namespace Tests\Feature\Concerns;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Minimal SQLite schema + helpers for HTTP login-flow tests (Group 5).
 * Extracted verbatim from AuthenticationApiTest's proven setUp helpers —
 * the full migrate:fresh does NOT run on SQLite (MySQL-only
 * ALTER TABLE ... ADD CONSTRAINT statements), so login tests build the
 * tables they need. AuthenticationApiTest itself is untouched.
 */
trait BuildsLoginTestSchema
{
    private int $loginTestEmployeeSequence = 0;

    private int $loginTestDefaultLoginShiftId;

    private int $loginTestDefaultLoginScheduleId;

    protected function runMigration(string $migration): void
    {
        $path = str_starts_with($migration, DIRECTORY_SEPARATOR)
            ? $migration
            : base_path($migration);
        $exitCode = Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => $path,
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
    }

    protected function createOrganizationTables(): void
    {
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

        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->dateTime('revoked_at_utc', 6)->nullable();
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('geofence_radius_meters')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('draft');
            $table->text('review_notes')->nullable();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('designation_id')->constrained()->restrictOnDelete();
            $table->foreignId('office_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('employee_number')->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('office_id');
            $table->foreignId('assigned_by_user_id');
            $table->string('status');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
        });

        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('reports_to_employee_id');
            $table->string('relationship_type');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
        });
    }

    protected function createAttendanceAccessTables(): void
    {
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
        });

        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->char('session_fingerprint', 64)->unique();
            // Group 5: raw web session id (sessions table key) so a
            // session can be revoked exactly (migration 2026_12_12_200002).
            $table->string('web_session_id', 64)->nullable();
            // Real migration columns (2026_11_30_150708): the sessions
            // list maps these — omitting them 500s on a populated list.
            $table->string('device_information', 255)->nullable();
            $table->string('browser_information', 512)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('logged_in_at_utc', 6);
            $table->dateTime('logged_out_at_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->string('closure_reason', 255)->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'employee_id']);
        });

        // Minimal employee_task_time_intervals: a fresh login closes the
        // previous access session, and that path queries open task
        // intervals for that session (returns null when none exist).
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('system_access_session_id');
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->timestamps(6);
        });

        // Minimal cache tables: DesktopSessionHandoffService hard-codes
        // Cache::store('database') locks (revokeEmployeeHandoffs runs on
        // every fresh login that supersedes a previous session).
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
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
            $table->foreign(['system_access_session_id', 'employee_id'], 'test_attendance_location_access_employee_fk')
                ->references(['id', 'employee_id'])->on('system_access_sessions')->restrictOnDelete();
        });

        Schema::create('attendance_policy_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('desktop_activity_interval_id')->nullable();
            $table->string('decision_source', 32);
            $table->boolean('allowed');
            $table->string('window_type', 32);
            $table->string('location_status', 48);
            $table->boolean('countable');
            $table->string('count_reason', 64)->nullable();
            $table->string('approval_ref', 128)->nullable();
            $table->string('required_action', 64)->nullable();
            $table->json('flags')->nullable();
            $table->string('policy_version', 64);
            $table->string('overtime_status', 24)->nullable();
            $table->unsignedInteger('overtime_auto_approved_minutes')->default(0);
            $table->unsignedInteger('overtime_pending_minutes')->default(0);
            $table->dateTime('evaluated_at_utc', 6);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['employee_id', 'evaluated_at_utc'], 'test_attendance_policy_employee_time_index');
            $table->index(['attendance_session_id', 'evaluated_at_utc'], 'test_attendance_policy_session_time_index');
            $table->index(['desktop_activity_interval_id', 'evaluated_at_utc'], 'test_attendance_policy_interval_time_index');
        });

        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
        });

        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->date('work_date');
            $table->string('leave_status', 24)->nullable();
        });

    }

    protected function createLoginScheduleTables(): void
    {
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_duration_minutes')->default(0);
            $table->unsignedSmallInteger('arrival_grace_minutes')->default(0);
            $table->unsignedSmallInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->string('status')->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('weekly_work_schedule_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->boolean('is_weekly_off')->default(false);
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_day_shifts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_day_id');
            $table->unsignedBigInteger('shift_id');
            $table->timestamps();
            $table->unique(['weekly_work_schedule_day_id', 'shift_id'], 'test_weekly_schedule_day_shift_unique');
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('weekly_work_schedule_id');
            $table->foreignId('assigned_by_user_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status')->default('scheduled');
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('name');
            $table->date('holiday_date');
            $table->string('holiday_type')->default('company');
            $table->string('status')->default('active');
        });
        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->date('starts_on');
            $table->date('ends_on');
        });
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->boolean('field_access_approved')->default(false);
        });
        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('official_duty_request_id');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
        });
        Schema::create('login_geofence_exemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->text('reason');
            $table->dateTime('valid_from_utc', 6);
            $table->dateTime('valid_to_utc', 6);
            $table->string('status', 16)->default('approved');
            $table->dateTime('revoked_at_utc', 6)->nullable();
        });

        $now = CarbonImmutable::now('UTC');
        $this->loginTestDefaultLoginShiftId = DB::table('shifts')->insertGetId([
            'code' => 'TEST-DAY', 'version' => 1, 'name' => 'Test Day', 'start_time' => '00:00:00', 'end_time' => '23:59:00',
            'break_duration_minutes' => 0, 'arrival_grace_minutes' => 0, 'departure_grace_minutes' => 0,
            'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->loginTestDefaultLoginScheduleId = DB::table('weekly_work_schedules')->insertGetId([
            'code' => 'TEST-WEEK', 'version' => 1, 'name' => 'Test Week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
            'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        for ($day = 0; $day <= 6; $day++) {
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => $this->loginTestDefaultLoginScheduleId,
                'day_of_week' => $day, 'shift_id' => $this->loginTestDefaultLoginShiftId, 'is_weekly_off' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    protected function requestWithSession(string $sessionId): HttpRequest
    {
        $request = HttpRequest::create('/api/v1/me/workspaces', 'GET');
        $session = new Store('workspace_test', new ArraySessionHandler(120), $sessionId);
        $session->start();
        $request->setLaravelSession($session);

        return $request;
    }

    /** Assign a role and select it as the active workspace for the test. */
    protected function asRole(User $user, string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user->fresh(), $roleName);

        return $user->fresh();
    }

    /** @return array{0: User, 1: string} */
    protected function createActiveEmployee(string $email = 'active@example.test', array $overrides = []): array
    {
        $suffix = Str::lower(Str::random(10));
        $department = Department::query()->create([
            'code' => 'DEP-'.$suffix,
            'name' => 'Technology '.$suffix,
            'status' => 'active',
        ]);
        $designation = Designation::query()->create([
            'department_id' => $department->id,
            'code' => 'DES-'.$suffix,
            'name' => 'Engineer',
            'status' => 'active',
        ]);
        $office = Office::query()->create([
            'code' => 'OFF-'.$suffix,
            'name' => 'Mumbai Office',
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
            'status' => 'active',
        ]);
        $password = 'SecureTestPassword!123';
        $user = User::query()->create([
            'name' => 'Test User',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        $user->forceFill(array_replace([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
            'password_changed_at' => now('UTC'),
        ], $overrides));
        $user->save();

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => 'EEV-'.str_pad((string) ++$this->loginTestEmployeeSequence, 4, '0', STR_PAD_LEFT),
            'employment_started_at' => now('UTC')->toDateString(),
        ]);
        DB::table('employee_shift_assignments')->insert([
            'employee_id' => $employee->id,
            'weekly_work_schedule_id' => $this->loginTestDefaultLoginScheduleId,
            'assigned_by_user_id' => $user->id,
            'effective_from' => CarbonImmutable::now('Asia/Kolkata')->subDay()->toDateString(),
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $user->setRelation('employee', $employee);

        return [$user, $password];
    }

}
