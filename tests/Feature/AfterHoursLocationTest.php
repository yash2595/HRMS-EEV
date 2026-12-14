<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Attendance\AttendanceLocationVerifier;
use App\Services\Employees\LoginLocationDecisionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * After-hours location regression tests.
 *
 * Spec (Yash, 2026-12-12): the admin specifies the office shift (e.g. till
 * 6 PM). Inside the shift, login/clock-in must happen inside the office
 * geofence. AFTER the shift, the employee can log in and work from anywhere
 * (e.g. from home) — no geofencing and NO location fetch at all.
 *
 * These tests pin the server side of that rule: after office hours a remote
 * (overtime) clock-in/out without any location must be accepted, while the
 * inside-hours geofence requirement must stay intact.
 */
class AfterHoursLocationTest extends TestCase
{
    private User $user;

    private Employee $employee;

    private function runMigration(string $migration): void
    {
        $exitCode = Artisan::call('migrate', [
            '--database' => 'sqlite',
            '--path' => base_path($migration),
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode, Artisan::output());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');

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
            $table->foreignId('department_id');
            $table->string('code')->unique();
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('geofence_radius_meters')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique();
            $table->foreignId('designation_id');
            $table->foreignId('office_id')->nullable();
            $table->string('employee_number', 32)->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('status');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->dateTime('revoked_at_utc', 6)->nullable();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 120)->unique();
            $table->string('category', 64);
            $table->json('setting_value')->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->unsignedBigInteger('scope_office_id')->default(0);
            $table->string('name', 160);
            $table->date('holiday_date');
            $table->enum('holiday_type', ['public', 'company', 'optional'])->default('company');
            $table->enum('status', ['active', 'cancelled'])->default('active');
            $table->timestamps();
        });

        $department = Department::query()->create(['code' => 'DEP-AH', 'name' => 'After hours dept', 'status' => 'active']);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => 'DES-AH', 'name' => 'Engineer', 'status' => 'active']);
        $office = Office::query()->create([
            'code' => 'OFF-AH', 'name' => 'Noida Office',
            'latitude' => 28.6139, 'longitude' => 77.2090, 'geofence_radius_meters' => 100, 'status' => 'active',
        ]);
        $this->user = User::query()->create([
            'name' => 'After Hours Employee', 'email' => 'after-hours@example.test',
            'password' => Hash::make('SecureTestPassword!123'),
        ]);
        $this->user->forceFill([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
            'password_changed_at' => now('UTC'),
        ]);
        $this->user->save();
        $this->employee = Employee::query()->create([
            'user_id' => $this->user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => 'EEV-AH-0001',
            'employment_started_at' => '2026-12-01',
        ]);
        $this->user->setRelation('employee', $this->employee);

        // Admin office hours 09:00-18:00 Asia/Kolkata — the single source of
        // truth for the after-hours rule (same as the login gate uses).
        DB::table('system_settings')->insert([
            'setting_key' => 'office.hours',
            'category' => 'office',
            'setting_value' => json_encode(['start' => '09:00', 'end' => '18:00', 'timezone' => 'Asia/Kolkata']),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    public function test_after_hours_login_decision_requires_no_location(): void
    {
        // Wednesday 2026-12-02 22:00 IST = after office hours.
        $afterHours = CarbonImmutable::parse('2026-12-02T16:30:00Z');
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $decision = app(LoginLocationDecisionService::class)
            ->decide($this->user, $request, $afterHours, null);

        $this->assertTrue($decision['allowed']);
        $this->assertFalse($decision['location_required']);
        $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $decision['reason_code']);
    }

    public function test_after_hours_remote_clock_in_requires_no_location(): void
    {
        // Wednesday 2026-12-02 22:00 IST = after office hours, no WFH approval.
        $afterHours = CarbonImmutable::parse('2026-12-02T16:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'remote', null, null, 'Asia/Kolkata', $afterHours,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
        $this->assertNull($result['latitude']);
    }

    public function test_after_hours_remote_clock_out_requires_no_location(): void
    {
        // Clock-out uses the same validate() call (with session-start policy
        // enforcement off), so the after-hours exemption must cover it too.
        $afterHours = CarbonImmutable::parse('2026-12-02T16:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'remote', null, null, 'Asia/Kolkata', $afterHours,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
    }

    public function test_clock_out_never_requires_location_even_pre_shift_or_inside_hours(): void
    {
        // Yash, 2026-12-14 00:21 IST: an after-hours session crossing
        // midnight hit the next day's pre-shift window at logout, the
        // server demanded a fresh GPS fix, and clock-out blocked for 45s.
        // Clock-out must never require location — pre-shift, inside hours,
        // any mode. (Monday 2026-12-14 00:21 IST = 2026-12-13T18:51:00Z;
        // Wednesday 2026-12-02 13:30 IST = inside office hours.)
        foreach (['2026-12-13T18:51:00Z', '2026-12-02T08:00:00Z'] as $instant) {
            $result = app(AttendanceLocationVerifier::class)->validate(
                $this->employee, 'office', 1, null, 'Asia/Kolkata',
                CarbonImmutable::parse($instant),
                enforceSessionStartPolicy: false,
                isClockOut: true,
            );

            $this->assertSame('not_provided', $result['verification_status']);
            $this->assertNull($result['latitude']);
        }
    }

    public function test_inside_hours_remote_clock_in_still_requires_location(): void
    {
        // Wednesday 2026-12-02 13:30 IST = inside office hours, no WFH.
        // The geofence rule must stay intact: no location => rejected.
        $insideHours = CarbonImmutable::parse('2026-12-02T08:00:00Z');

        try {
            app(AttendanceLocationVerifier::class)->validate(
                $this->employee, 'remote', null, null, 'Asia/Kolkata', $insideHours,
                enforceSessionStartPolicy: false,
            );
            $this->fail('Inside office hours a remote clock-in without location must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }

    public function test_office_mode_after_hours_clock_in_requires_no_location(): void
    {
        // CORRECTION (Yash, 2026-12-13): after the Admin-specified shift,
        // office-mode work is overtime from anywhere — no location and no
        // geofence, exactly like the remote path. The old test asserted the
        // opposite ("office means in the office even after hours") and that
        // blocked a real Sunday 21:07 clock-in 546 m from the office.
        // Wednesday 2026-12-02 22:00 IST = after office hours.
        $afterHours = CarbonImmutable::parse('2026-12-02T16:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $afterHours,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
        $this->assertNull($result['latitude']);
    }

    public function test_office_mode_sunday_clock_in_requires_no_location(): void
    {
        // Sunday 2026-12-13 21:00 IST: weekend = outside office hours, so
        // an office-mode clock-in without any location must be accepted.
        $sundayNight = CarbonImmutable::parse('2026-12-13T15:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $sundayNight,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
    }

    public function test_office_mode_admin_holiday_clock_in_requires_no_location(): void
    {
        // Wednesday 2026-12-02 13:30 IST is inside office hours, but the
        // Admin marked the day a (global) holiday — so no shift, no
        // location, no geofence.
        DB::table('holidays')->insert([
            'office_id' => null,
            'scope_office_id' => 0,
            'name' => 'Company holiday',
            'holiday_date' => '2026-12-02',
            'holiday_type' => 'company',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $holidayNoon = CarbonImmutable::parse('2026-12-02T08:00:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $holidayNoon,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
    }

    public function test_office_mode_inside_hours_clock_in_still_requires_location(): void
    {
        // Wednesday 2026-12-02 13:30 IST = inside office hours on a working
        // day: the geofence rule stays intact — no location => rejected.
        $insideHours = CarbonImmutable::parse('2026-12-02T08:00:00Z');

        try {
            app(AttendanceLocationVerifier::class)->validate(
                $this->employee, 'office', 1, null, 'Asia/Kolkata', $insideHours,
                enforceSessionStartPolicy: false,
            );
            $this->fail('Inside office hours an office-mode clock-in without location must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }

    public function test_after_hours_office_clock_in_returns_effective_office_id(): void
    {
        // LIVE BUG (2026-12-13 22:12 IST): the after-hours exemption payload
        // carried no office_id, so the session insert violated the
        // attendance_session_office_mode_check constraint (office work_mode
        // requires office_id) and the clock-in 500'd — after the location
        // gate itself had passed. The exemption must still name the
        // employee's effective office, so the session can be recorded.
        // Wednesday 2026-12-02 22:00 IST = after office hours.
        $afterHours = CarbonImmutable::parse('2026-12-02T16:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $afterHours,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
        $this->assertSame($this->employee->office_id, $result['office_id']);
    }

    public function test_office_mode_sunday_clock_in_requires_no_location_when_office_hours_unset(): void
    {
        // LIVE BUG (2026-12-13): the live portal never had office.hours
        // configured, so the previous fail-closed check returned false and
        // the Sunday 21:07 office clock-in was geofenced 546 m from the
        // office even though the fix was deployed. With no Admin window
        // stored, the shift-schedule fallback must still exempt weekends.
        DB::table('system_settings')->where('setting_key', 'office.hours')->delete();
        $sundayNight = CarbonImmutable::parse('2026-12-13T15:30:00Z');

        $result = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $sundayNight,
            enforceSessionStartPolicy: false,
        );

        $this->assertSame('not_provided', $result['verification_status']);
        $this->assertSame('OUTSIDE', $result['policy_location_status']);
    }

    public function test_inside_hours_clock_in_still_requires_location_when_office_hours_unset(): void
    {
        // With no Admin window stored and no resolvable shift context in
        // this fixture, the fallback must fail CLOSED: a weekday inside
        // office hours still requires a location.
        DB::table('system_settings')->where('setting_key', 'office.hours')->delete();
        $insideHours = CarbonImmutable::parse('2026-12-02T08:00:00Z');

        try {
            app(AttendanceLocationVerifier::class)->validate(
                $this->employee, 'office', 1, null, 'Asia/Kolkata', $insideHours,
                enforceSessionStartPolicy: false,
            );
            $this->fail('Inside office hours an office-mode clock-in without location must be rejected even when office.hours is unset.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }

    /** Published common/default schedule 09:00-18:00 Mon-Fri, no explicit assignment. */
    private function installCommonShift(): void
    {
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id(); $table->string('code'); $table->unsignedInteger('version')->default(1);
            $table->string('name'); $table->string('start_time'); $table->string('end_time');
            $table->unsignedInteger('break_duration_minutes')->default(45);
            $table->unsignedInteger('arrival_grace_minutes')->default(0);
            $table->unsignedInteger('departure_grace_minutes')->default(0);
            $table->string('status')->default('published');
            $table->timestamp('published_at')->nullable(); $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable(); $table->string('code');
            $table->unsignedInteger('version')->default(1); $table->string('name');
            $table->string('timezone')->default('Asia/Kolkata'); $table->string('status')->default('published');
            $table->boolean('is_default')->default(false);
            $table->timestamp('published_at')->nullable(); $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedTinyInteger('day_of_week'); $table->boolean('is_weekly_off')->default(false);
            $table->unsignedBigInteger('shift_id')->nullable(); $table->timestamps();
        });
        Schema::create('weekly_work_schedule_day_shifts', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('weekly_work_schedule_day_id');
            $table->unsignedBigInteger('shift_id'); $table->timestamps();
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->date('effective_from'); $table->date('effective_to')->nullable();
            $table->string('status')->default('active'); $table->timestamps();
        });
        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->unsignedBigInteger('office_id');
            $table->string('status')->default('active');
            $table->dateTime('effective_from_utc', 6); $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->date('work_date');
            $table->string('leave_status')->nullable(); $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->dateTime('started_at_utc', 6); $table->dateTime('ended_at_utc', 6); $table->timestamps();
        });
        Schema::create('attendance_policy_decisions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('desktop_activity_interval_id');
            $table->dateTime('evaluated_at_utc', 6); $table->string('window_type')->nullable();
            $table->boolean('countable')->default(false); $table->timestamps();
        });
        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id');
            $table->decimal('latitude', 10, 7)->nullable(); $table->decimal('longitude', 10, 7)->nullable();
            $table->dateTime('captured_at_utc', 6)->nullable(); $table->timestamps();
        });
        if (! Schema::hasColumn('offices', 'deleted_at')) {
            Schema::table('offices', fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable());
        }
        $now = now('UTC');
        DB::table('shifts')->insert([
            'id' => 1, 'code' => 'GEN-09-18', 'version' => 1, 'name' => 'General',
            'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_duration_minutes' => 45,
            'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('weekly_work_schedules')->insert([
            'id' => 1, 'department_id' => null, 'team_id' => null, 'code' => 'STD-WEEK', 'version' => 1,
            'name' => 'Standard week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
            'is_default' => true, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        for ($day = 0; $day <= 6; $day++) {
            $weeklyOff = in_array($day, [0, 6], true);
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => 1, 'day_of_week' => $day,
                'is_weekly_off' => $weeklyOff, 'shift_id' => $weeklyOff ? null : 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function test_common_shift_employee_inside_hours_login_requires_geofence_not_no_shift(): void
    {
        // Role-flow check 2026-12-14: employee on the common/default shift
        // (no explicit assignment) was blocked 422 NO_SHIFT_ASSIGNED at
        // inside-hours login. The common shift counts as a shift: the
        // geofence applies normally — no free pass, no block.
        $this->installCommonShift();
        $insideHours = CarbonImmutable::parse('2026-12-14T08:00:00Z'); // Mon 13:30 IST
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $noLocation = app(LoginLocationDecisionService::class)->decide($this->user, $request, $insideHours, null);
        $this->assertFalse($noLocation['allowed']);
        $this->assertTrue($noLocation['location_required']);
        $this->assertSame('LOCATION_REQUIRED', $noLocation['reason_code']);

        $outside = app(LoginLocationDecisionService::class)->decide($this->user, $request, $insideHours, [
            'latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20.0,
            'captured_at' => $insideHours->toIso8601String(),
        ]);
        $this->assertFalse($outside['allowed']);
        $this->assertSame('LOCATION_OUTSIDE_BOUNDARY', $outside['reason_code']);
    }

    public function test_no_office_hours_pre_shift_clock_in_and_login_need_no_location(): void
    {
        // Fresh install: no office.hours row. Mon 01:24 IST is pre-shift
        // (common shift 09:00-18:00) — outside the shift, so NO location
        // for login or clock-in. Inside 09-18 the geofence still applies.
        $this->installCommonShift();
        DB::table('system_settings')->where('setting_key', 'office.hours')->delete();
        $preShift = CarbonImmutable::parse('2026-12-13T19:54:00Z'); // Mon 2026-12-14 01:24 IST
        $request = HttpRequest::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        $login = app(LoginLocationDecisionService::class)->decide($this->user, $request, $preShift, null);
        $this->assertTrue($login['allowed']);
        $this->assertSame('LOCATION_NOT_REQUIRED_OFF_HOURS', $login['reason_code']);

        $clockIn = app(AttendanceLocationVerifier::class)->validate(
            $this->employee, 'office', 1, null, 'Asia/Kolkata', $preShift,
            enforceSessionStartPolicy: false,
        );
        $this->assertSame('not_provided', $clockIn['verification_status']);
        $this->assertSame($this->employee->office_id, $clockIn['office_id']);

        $insideHours = CarbonImmutable::parse('2026-12-14T08:00:00Z'); // Mon 13:30 IST
        $loginInside = app(LoginLocationDecisionService::class)->decide($this->user, $request, $insideHours, null);
        $this->assertFalse($loginInside['allowed']);
        $this->assertSame('LOCATION_REQUIRED', $loginInside['reason_code']);

        try {
            app(AttendanceLocationVerifier::class)->validate(
                $this->employee, 'office', 1, null, 'Asia/Kolkata', $insideHours,
                enforceSessionStartPolicy: false,
            );
            $this->fail('Inside the common shift an office clock-in without location must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }

    public function test_common_shift_employee_can_request_wfh(): void
    {
        // Role-flow check 2026-12-14: WFH validation iterated explicit
        // assignments only, so a common-shift employee always 422'd.
        $this->installCommonShift();
        $monday = CarbonImmutable::now('Asia/Kolkata')->next(CarbonImmutable::MONDAY);
        $period = \App\Services\Employees\WfhRequestPeriod::fromInput(
            'full_day',
            $monday->format('Y-m-d').'T09:00:00+05:30',
            $monday->format('Y-m-d').'T18:00:00+05:30',
            CarbonImmutable::now('UTC'),
        );
        $method = new \ReflectionMethod(\App\Services\Employees\EmployeeWfhRequestService::class, 'validateScheduleWindow');
        $method->setAccessible(true);
        $timezone = $method->invoke(
            app(\App\Services\Employees\EmployeeWfhRequestService::class),
            $this->employee, $period, $period->startsAtUtc, $period->endsAtUtc,
        );
        $this->assertSame('Asia/Kolkata', $timezone);
    }
}
