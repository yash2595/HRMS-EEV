<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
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
 * Admin dashboard live panels (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * Seeded day: Saturday 2026-12-12, "now" 12:00 IST (06:30 UTC).
 * Shift 09:00–18:00 IST, arrival grace 15 min.
 *
 * - Emp A (Asha): open session, clock-in 09:30 IST → 15 min late; device
 *   fresh, last state idle; countable intervals active 1800s + idle 361s.
 * - Emp B (Bala): open session, clock-in 09:10 IST → inside grace, not
 *   late; device fresh, last state active; countable active interval 1800s.
 * - Emp C (Chetan): no device, no session → offline, no late row.
 * - Emp D (Deepa): open session but heartbeat 2h stale → offline; no
 *   individual assignment, but the common shift (= office hours) applies
 *   to her too, so her 09:20 IST clock-in is 5 min late past grace.
 *
 * Overtime today: A submitted 120 min; B approved 90 of 120; C rejected 60.
 */
class AdminDashboardLiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-12 12:00:00+05:30'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_live_endpoint_returns_exact_presence_late_and_overtime_numbers(): void
    {
        $admin = $this->makeAdmin();
        $this->seedDay();

        $response = $this->getJson('/api/v1/admin-dashboard/live');
        $response->assertOk();
        $data = $response->json('data');

        $this->assertSame('2026-12-12', $data['date']);
        $this->assertSame(15000, $data['refresh_interval_ms']);

        // Presence counts + ordering (active, idle, offline). The admin's
        // own employee row is offline and sorts last by name.
        $this->assertSame(['active' => 1, 'idle' => 1, 'offline' => 3], $data['presence']['counts']);
        $employees = collect($data['presence']['employees']);
        $this->assertSame(['Bala', 'Asha', 'Chetan', 'Deepa', 'Zara Admin'], $employees->pluck('full_name')->all());

        $asha = $employees->firstWhere('full_name', 'Asha');
        $this->assertSame('idle', $asha['presence']);
        $this->assertTrue($asha['clocked_in']);
        $this->assertSame('2026-12-12T04:00:00+00:00', $asha['clock_in_at_utc']);
        $this->assertSame(1800, $asha['today_active_seconds']);
        $this->assertSame(361, $asha['today_idle_seconds']);
        $this->assertSame('2026-12-12T04:30:06+00:00', $asha['idle_since_utc']);

        $bala = $employees->firstWhere('full_name', 'Bala');
        $this->assertSame('active', $bala['presence']);
        $this->assertSame(1800, $bala['today_active_seconds']);
        $this->assertSame(0, $bala['today_idle_seconds']);
        $this->assertNull($bala['idle_since_utc']);

        $deepa = $employees->firstWhere('full_name', 'Deepa');
        $this->assertSame('offline', $deepa['presence']);
        $this->assertTrue($deepa['clocked_in']);

        $chetan = $employees->firstWhere('full_name', 'Chetan');
        $this->assertSame('offline', $chetan['presence']);
        $this->assertFalse($chetan['clocked_in']);
        $this->assertSame(0, $chetan['today_active_seconds']);

        // Late logins: Asha 15 min past common-shift start + 15 min grace,
        // and Deepa 5 min — the common shift applies without any assignment.
        $this->assertSame(2, $data['late_logins']['count']);
        $late = $data['late_logins']['rows'][0];
        $this->assertSame('Asha', $late['full_name']);
        $this->assertSame(15, $late['late_by_minutes']);
        $this->assertSame(15, $late['arrival_grace_minutes']);
        $this->assertSame('09:00', $late['shift_start_local']);
        $this->assertSame('2026-12-12T04:00:00+00:00', $late['first_check_in_at_utc']);
        $deepaLate = $data['late_logins']['rows'][1];
        $this->assertSame('Deepa', $deepaLate['full_name']);
        $this->assertSame(5, $deepaLate['late_by_minutes']);

        // Overtime panel.
        $overtime = $data['overtime'];
        $this->assertSame(3, $overtime['count']);
        $this->assertSame(1, $overtime['pending_count']);
        $countsByStatus = $overtime['counts_by_status'];
        ksort($countsByStatus);
        $this->assertSame(['approved' => 1, 'rejected' => 1, 'submitted' => 1], $countsByStatus);
        $this->assertSame(90, $overtime['approved_minutes']);
        $this->assertSame(1.5, $overtime['approved_hours']);
        $this->assertSame(90, collect($overtime['requests'])->firstWhere('status', 'approved')['approved_minutes']);
        $this->assertSame(120, collect($overtime['requests'])->firstWhere('status', 'submitted')['requested_minutes']);
    }

    public function test_live_endpoint_forbids_users_without_org_snapshot_permission(): void
    {
        $user = User::factory()->create(['name' => 'Plain User', 'email' => 'plain@example.test', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $role = Role::findOrCreate('Employee', 'web');
        $user->assignRole($role);
        DB::table('employees')->insert([
            'user_id' => $user->id, 'employee_number' => 'EEV-PLN-0', 'status' => 'active',
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, 'Employee');
        Sanctum::actingAs($user->fresh(), [], 'web');

        $this->getJson('/api/v1/admin-dashboard/live')->assertForbidden();
    }

    private function makeAdmin(): User
    {
        foreach (['organization.dashboard.view', 'attendance.history.view.all'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $adminRole = Role::findOrCreate('Admin', 'web');
        $adminRole->syncPermissions(['organization.dashboard.view', 'attendance.history.view.all']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::factory()->create([
            'name' => 'Zara Admin', 'email' => 'admin-live@example.test', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $admin->assignRole($adminRole);
        // account.eligible requires a linked active employee record.
        DB::table('employees')->insert([
            'user_id' => $admin->id, 'employee_number' => 'EEV-ADM-0', 'status' => 'active',
        ]);
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');

        return $admin;
    }

    /** @return array<string, int> employee ids keyed by short name */
    private function seedDay(): array
    {
        $deptId = DB::table('departments')->insertGetId(['code' => 'ENG', 'name' => 'Engineering', 'status' => 'active']);
        $desigId = DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'SDE', 'name' => 'Developer', 'status' => 'active']);

        $ids = [];
        foreach (['Asha' => 'EMP-A', 'Bala' => 'EMP-B', 'Chetan' => 'EMP-C', 'Deepa' => 'EMP-D'] as $name => $number) {
            $user = User::factory()->create(['name' => $name, 'email' => strtolower($name).'@example.test']);
            $ids[$name] = DB::table('employees')->insertGetId([
                'user_id' => $user->id, 'designation_id' => $desigId,
                'employee_number' => $number, 'status' => 'active',
            ]);
        }

        $shiftId = DB::table('shifts')->insertGetId([
            'code' => 'DAY', 'version' => 1, 'name' => 'Day shift',
            'start_time' => '09:00:00', 'end_time' => '18:00:00',
            'break_duration_minutes' => 60, 'arrival_grace_minutes' => 15,
            'departure_grace_minutes' => 0, 'status' => 'published',
        ]);
        $scheduleId = DB::table('weekly_work_schedules')->insertGetId([
            'code' => 'WEEK', 'version' => 1, 'name' => 'Week', 'timezone' => 'Asia/Kolkata', 'status' => 'published',
        ]);
        for ($dow = 0; $dow <= 6; $dow++) {
            DB::table('weekly_work_schedule_days')->insert([
                'weekly_work_schedule_id' => $scheduleId, 'day_of_week' => $dow,
                'shift_id' => $shiftId, 'is_weekly_off' => false,
            ]);
        }
        // Asha + Bala have legacy assignments; Deepa has none (common shift).
        foreach (['Asha', 'Bala'] as $name) {
            DB::table('employee_shift_assignments')->insert([
                'employee_id' => $ids[$name], 'weekly_work_schedule_id' => $scheduleId,
                'assigned_by_user_id' => 1, 'effective_from' => '2026-12-01',
                'effective_to' => null, 'status' => 'active',
            ]);
        }

        $now = CarbonImmutable::now('UTC');
        // Asha: open session from 09:30 IST (04:00 UTC); active 1800s + idle 361s.
        $ashaDay = $this->day($ids['Asha'], $shiftId);
        $ashaSession = $this->seedSession($ashaDay, $ids['Asha'], '2026-12-12 04:00:00.000000', null);
        $ashaDevice = $this->device($ids['Asha'], 'Asha laptop', $now, 'system_idle');
        $this->interval($ashaDay, $ashaSession, $ashaDevice, $ids['Asha'], 'system_active', '2026-12-12 04:00:00.000000', '2026-12-12 04:30:00.000000');
        $this->interval($ashaDay, $ashaSession, $ashaDevice, $ids['Asha'], 'system_idle', '2026-12-12 04:30:06.000000', '2026-12-12 04:36:07.000000');

        // Bala: open session from 09:10 IST (03:40 UTC); active interval 1800s.
        $balaDay = $this->day($ids['Bala'], $shiftId);
        $balaSession = $this->seedSession($balaDay, $ids['Bala'], '2026-12-12 03:40:00.000000', null);
        $balaDevice = $this->device($ids['Bala'], 'Bala laptop', $now, 'system_active');
        $this->interval($balaDay, $balaSession, $balaDevice, $ids['Bala'], 'system_active', '2026-12-12 03:40:00.000000', '2026-12-12 04:10:00.000000');

        // Deepa: open session, stale heartbeat (2h ago) — offline.
        $deepaDay = $this->day($ids['Deepa'], $shiftId);
        $this->seedSession($deepaDay, $ids['Deepa'], '2026-12-12 03:50:00.000000', null);
        $this->device($ids['Deepa'], 'Deepa laptop', $now->subHours(2), 'system_active');

        // Overtime requests for today.
        DB::table('overtime_requests')->insert([
            ['employee_id' => $ids['Asha'], 'attendance_day_id' => $ashaDay, 'requested_by_user_id' => 1,
                'work_date' => '2026-12-12', 'planned_start_at_utc' => '2026-12-12 12:30:00.000000',
                'planned_end_at_utc' => '2026-12-12 14:30:00.000000', 'requested_minutes' => 120,
                'reason' => 'Release work', 'status' => 'submitted', 'eligible_minutes' => 120, 'approved_minutes' => null],
            ['employee_id' => $ids['Bala'], 'attendance_day_id' => $balaDay, 'requested_by_user_id' => 1,
                'work_date' => '2026-12-12', 'planned_start_at_utc' => '2026-12-12 12:30:00.000000',
                'planned_end_at_utc' => '2026-12-12 14:30:00.000000', 'requested_minutes' => 120,
                'reason' => 'Release work', 'status' => 'approved', 'eligible_minutes' => 120, 'approved_minutes' => 90],
            ['employee_id' => $ids['Chetan'], 'attendance_day_id' => null, 'requested_by_user_id' => 1,
                'work_date' => '2026-12-12', 'planned_start_at_utc' => '2026-12-12 12:30:00.000000',
                'planned_end_at_utc' => '2026-12-12 13:30:00.000000', 'requested_minutes' => 60,
                'reason' => 'Release work', 'status' => 'rejected', 'eligible_minutes' => 60, 'approved_minutes' => null],
        ]);

        return $ids;
    }

    private function day(int $employeeId, int $shiftId): int
    {
        return DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => $shiftId,
            'work_date' => '2026-12-12', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
    }

    private function seedSession(int $dayId, int $employeeId, string $checkInUtc, ?string $checkOutUtc): int
    {
        return DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
            'check_in_at_utc' => $checkInUtc, 'check_out_at_utc' => $checkOutUtc,
            'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active',
        ]);
    }

    private function device(int $employeeId, string $name, CarbonImmutable $heartbeatUtc, string $state): int
    {
        return DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'device_name' => $name, 'status' => 'active',
            'last_heartbeat_at_utc' => $heartbeatUtc->format('Y-m-d H:i:s.u'),
            'last_activity_state' => $state,
        ]);
    }

    private function interval(int $dayId, int $sessionId, int $deviceId, int $employeeId, string $state, string $startUtc, string $endUtc): void
    {
        $intervalId = DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => $deviceId, 'employee_id' => $employeeId,
            'attendance_session_id' => $sessionId, 'attendance_day_id' => $dayId,
            'activity_state' => $state, 'connectivity_state' => 'connected',
            'client_end_reason' => null, 'started_at_utc' => $startUtc, 'ended_at_utc' => $endUtc,
        ]);
        DB::table('attendance_policy_decisions')->insert([
            'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'test',
            'allowed' => true, 'window_type' => 'office', 'location_status' => 'verified',
            'countable' => true, 'count_reason' => null, 'policy_version' => 'test',
            'evaluated_at_utc' => '2026-12-12 06:00:00.000000',
        ]);
    }

    private function createSchema(): void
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
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('code', 32);
            $table->string('name', 120);
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->string('employee_number')->unique();
            $table->date('employment_started_at')->nullable();
            $table->date('employment_ended_at')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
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
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->string('status')->default('draft');
            $table->timestamps();
        });
        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('weekly_work_schedule_id');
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
        });
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('weekly_work_schedule_id');
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status')->default('scheduled');
            $table->timestamps();
        });
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone')->default('Asia/Kolkata');
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->timestamp('check_in_at_utc')->nullable();
            $table->timestamp('check_out_at_utc')->nullable();
            $table->string('check_in_source')->default('manual_entry');
            $table->string('work_mode')->default('office');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('device_name')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('last_heartbeat_at_utc')->nullable();
            $table->string('last_activity_state')->nullable();
            $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->string('activity_state');
            $table->string('connectivity_state')->nullable();
            $table->string('client_end_reason')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->timestamps();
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
            $table->string('policy_version', 64);
            $table->dateTime('evaluated_at_utc', 6);
            $table->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('requested_by_user_id');
            $table->date('work_date');
            $table->dateTime('planned_start_at_utc', 6);
            $table->dateTime('planned_end_at_utc', 6);
            $table->unsignedSmallInteger('requested_minutes');
            $table->text('reason');
            $table->string('status')->default('draft');
            $table->unsignedSmallInteger('eligible_minutes')->nullable();
            $table->unsignedSmallInteger('approved_minutes')->nullable();
            $table->timestamps();
        });
    }
}
