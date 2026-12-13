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
 * Admin dashboard analytics: daily/weekly/monthly switcher, department
 * performance scores, team ranking (Dec 2026, spec-gaps Group 4 — PDF §4/§5).
 *
 * Seeded day: Saturday 2026-12-12. All sessions are completed, shift
 * 09:00–18:00 IST on the day row, SYSTEM_WORK mode covering the session.
 * Intervals use the known-good live shape (6s gap before an idle interval,
 * so the retroactive backfill does not move active seconds into idle).
 *
 * - Asha (ENG / Team Alpha): session 2167s, active 1800s, idle 361s,
 *   unknown 6s → productive 1806s, verified 1800s, productivity 83%.
 * - Bala (ENG / Team Alpha): session 1800s, active 1800s, idle 0s →
 *   productive 1800s, verified 1800s, productivity 100%.
 * - Chetan (OPS / Team Beta): session 1800s, active 900s, idle 894s,
 *   unknown 6s → productive 906s, verified 900s, productivity 50%.
 *
 * Department totals: ENG active 3600 / idle 361 → 91%; OPS 900 / 894 → 50%.
 * Org totals for the day: active 4500, idle 1255, productive 4512,
 * verified 4500, productivity 78%.
 */
class AdminDashboardAnalyticsTest extends TestCase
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

    public function test_range_switcher_returns_exact_daily_weekly_monthly_numbers(): void
    {
        $this->makeAdmin();
        $this->seedAnalytics();

        $daily = $this->getJson('/api/v1/analytics/range?range=daily&date=2026-12-12')->assertOk()->json('data');
        $this->assertSame('daily', $daily['range']);
        $this->assertSame('2026-12-12', $daily['start']);
        $this->assertSame('2026-12-12', $daily['end']);
        $this->assertCount(1, $daily['days']);
        $this->assertSame(4500, $daily['totals']['active_seconds']);
        $this->assertSame(1255, $daily['totals']['idle_seconds']);
        $this->assertSame(4512, $daily['totals']['productive_seconds']);
        $this->assertSame(4500, $daily['totals']['verified_productive_seconds']);
        $this->assertSame(78, $daily['totals']['productivity_percent']);
        $this->assertSame(1, $daily['totals']['worked_days']);
        // The day row aggregates the whole organisation: gross 2167 + 1800
        // + 1800 = 5767, productivity 4500 / (4500 + 1255) = 78%.
        $this->assertSame(5767, $daily['days'][0]['gross_seconds']);
        $this->assertSame(78, $daily['days'][0]['productivity_percent']);

        $weekly = $this->getJson('/api/v1/analytics/range?range=weekly&date=2026-12-12')->assertOk()->json('data');
        $this->assertSame('weekly', $weekly['range']);
        $this->assertSame('2026-12-07', $weekly['start']);
        $this->assertSame('2026-12-13', $weekly['end']);
        $this->assertCount(7, $weekly['days']);
        $this->assertSame(4500, $weekly['totals']['active_seconds']);
        $this->assertSame(78, $weekly['totals']['productivity_percent']);

        $monthly = $this->getJson('/api/v1/analytics/range?range=monthly&date=2026-12-12')->assertOk()->json('data');
        $this->assertSame('monthly', $monthly['range']);
        $this->assertSame('2026-12', $monthly['month']);
        $this->assertCount(31, $monthly['days']);
        $this->assertSame(4500, $monthly['totals']['active_seconds']);
        $this->assertSame(1255, $monthly['totals']['idle_seconds']);
        $this->assertSame(78, $monthly['totals']['productivity_percent']);
    }

    public function test_range_rejects_unknown_range_values(): void
    {
        $this->makeAdmin();
        $this->getJson('/api/v1/analytics/range?range=yearly&date=2026-12-12')->assertStatus(422);
    }

    public function test_department_scores_use_the_productive_hours_formula(): void
    {
        $this->makeAdmin();
        $this->seedAnalytics();

        $data = $this->getJson('/api/v1/analytics/departments?month=2026-12')->assertOk()->json('data');
        $this->assertSame('2026-12', $data['month']);
        $this->assertSame('completed_sessions', $data['basis']);
        $departments = $data['departments'];
        $this->assertCount(2, $departments);

        // Best first: Engineering 91%, then Operations 50%.
        $this->assertSame('Engineering', $departments[0]['department_name']);
        $this->assertSame(1, $departments[0]['rank']);
        $this->assertSame(2, $departments[0]['employee_count']);
        $this->assertSame(3600, $departments[0]['active_seconds']);
        $this->assertSame(361, $departments[0]['idle_seconds']);
        $this->assertSame(3606, $departments[0]['productive_seconds']);
        $this->assertSame(3600, $departments[0]['verified_productive_seconds']);
        $this->assertSame(91, $departments[0]['productivity_percent']);

        $this->assertSame('Operations', $departments[1]['department_name']);
        $this->assertSame(2, $departments[1]['rank']);
        $this->assertSame(1, $departments[1]['employee_count']);
        $this->assertSame(900, $departments[1]['active_seconds']);
        $this->assertSame(894, $departments[1]['idle_seconds']);
        $this->assertSame(906, $departments[1]['productive_seconds']);
        $this->assertSame(50, $departments[1]['productivity_percent']);
    }

    public function test_team_ranking_orders_teams_by_productivity(): void
    {
        $this->makeAdmin();
        $this->seedAnalytics();

        $data = $this->getJson('/api/v1/analytics/teams?month=2026-12')->assertOk()->json('data');
        $this->assertSame('2026-12', $data['month']);
        $teams = $data['teams'];
        $this->assertCount(2, $teams);

        $this->assertSame('Team Alpha', $teams[0]['team_name']);
        $this->assertSame(1, $teams[0]['rank']);
        $this->assertSame(2, $teams[0]['member_count']);
        $this->assertSame(3600, $teams[0]['active_seconds']);
        $this->assertSame(361, $teams[0]['idle_seconds']);
        $this->assertSame(91, $teams[0]['productivity_percent']);
        $this->assertSame('Engineering', $teams[0]['department_name']);

        $this->assertSame('Team Beta', $teams[1]['team_name']);
        $this->assertSame(2, $teams[1]['rank']);
        $this->assertSame(1, $teams[1]['member_count']);
        $this->assertSame(900, $teams[1]['active_seconds']);
        $this->assertSame(894, $teams[1]['idle_seconds']);
        $this->assertSame(50, $teams[1]['productivity_percent']);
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
            'name' => 'Zara Admin', 'email' => 'admin-analytics@example.test', 'account_status' => 'active',
            'must_change_password' => false, 'email_verified_at' => now(),
        ]);
        $admin->assignRole($adminRole);
        DB::table('employees')->insert([
            'user_id' => $admin->id, 'employee_number' => 'EEV-ADM-0', 'status' => 'active',
        ]);
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($admin, 'Admin');
        Sanctum::actingAs($admin->fresh(), [], 'web');

        return $admin;
    }

    private function seedAnalytics(): void
    {
        $engId = DB::table('departments')->insertGetId(['code' => 'ENG', 'name' => 'Engineering', 'status' => 'active']);
        $opsId = DB::table('departments')->insertGetId(['code' => 'OPS', 'name' => 'Operations', 'status' => 'active']);
        $engDesig = DB::table('designations')->insertGetId(['department_id' => $engId, 'code' => 'SDE', 'name' => 'Developer', 'status' => 'active']);
        $opsDesig = DB::table('designations')->insertGetId(['department_id' => $opsId, 'code' => 'OPS1', 'name' => 'Operator', 'status' => 'active']);

        $alphaId = DB::table('teams')->insertGetId(['department_id' => $engId, 'office_id' => null, 'code' => 'ALPHA', 'name' => 'Team Alpha', 'status' => 'active']);
        $betaId = DB::table('teams')->insertGetId(['department_id' => $opsId, 'office_id' => null, 'code' => 'BETA', 'name' => 'Team Beta', 'status' => 'active']);

        $shiftId = DB::table('shifts')->insertGetId([
            'code' => 'DAY', 'version' => 1, 'name' => 'Day shift',
            'start_time' => '09:00:00', 'end_time' => '18:00:00',
            'break_duration_minutes' => 60, 'arrival_grace_minutes' => 15,
            'departure_grace_minutes' => 0, 'status' => 'published',
        ]);

        $employees = [];
        foreach ([
            'Asha' => ['EMP-A', $engDesig, $alphaId, '2026-12-12 03:30:00.000000', '2026-12-12 04:06:07.000000',
                [['system_active', '2026-12-12 03:30:00.000000', '2026-12-12 04:00:00.000000'],
                 ['system_idle', '2026-12-12 04:00:06.000000', '2026-12-12 04:06:07.000000']]],
            'Bala' => ['EMP-B', $engDesig, $alphaId, '2026-12-12 03:40:00.000000', '2026-12-12 04:10:00.000000',
                [['system_active', '2026-12-12 03:40:00.000000', '2026-12-12 04:10:00.000000']]],
            'Chetan' => ['EMP-C', $opsDesig, $betaId, '2026-12-12 03:30:00.000000', '2026-12-12 04:00:00.000000',
                [['system_active', '2026-12-12 03:30:00.000000', '2026-12-12 03:45:00.000000'],
                 ['system_idle', '2026-12-12 03:45:06.000000', '2026-12-12 04:00:00.000000']]],
        ] as $name => [$number, $designationId, $teamId, $checkIn, $checkOut, $intervals]) {
            $user = User::factory()->create(['name' => $name, 'email' => strtolower($name).'@example.test']);
            $employeeId = DB::table('employees')->insertGetId([
                'user_id' => $user->id, 'designation_id' => $designationId,
                'employee_number' => $number, 'status' => 'active',
            ]);
            $employees[$name] = $employeeId;
            DB::table('team_members')->insert([
                'employee_id' => $employeeId, 'team_id' => $teamId,
                'membership_type' => 'primary', 'status' => 'active',
                'effective_from' => '2026-12-01 00:00:00', 'effective_to' => null,
            ]);

            $dayId = DB::table('attendance_days')->insertGetId([
                'employee_id' => $employeeId, 'shift_id' => $shiftId,
                'work_date' => '2026-12-12', 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
            ]);
            $sessionId = DB::table('attendance_sessions')->insertGetId([
                'attendance_day_id' => $dayId, 'employee_id' => $employeeId,
                'check_in_at_utc' => $checkIn, 'check_out_at_utc' => $checkOut,
                'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active',
            ]);
            DB::table('attendance_work_mode_intervals')->insert([
                'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId,
                'employee_id' => $employeeId, 'started_by_user_id' => 1,
                'mode' => 'SYSTEM_WORK', 'started_at_utc' => $checkIn, 'ended_at_utc' => $checkOut,
                'ended_reason' => 'session_ended',
            ]);
            $deviceId = DB::table('desktop_devices')->insertGetId([
                'employee_id' => $employeeId, 'device_name' => $name.' laptop', 'status' => 'active',
            ]);
            foreach ($intervals as [$state, $start, $end]) {
                $intervalId = DB::table('desktop_activity_intervals')->insertGetId([
                    'desktop_device_id' => $deviceId, 'employee_id' => $employeeId,
                    'attendance_session_id' => $sessionId, 'attendance_day_id' => $dayId,
                    'activity_state' => $state, 'connectivity_state' => 'connected',
                    'client_end_reason' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
                ]);
                DB::table('attendance_policy_decisions')->insert([
                    'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
                    'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'test',
                    'allowed' => true, 'window_type' => 'office', 'location_status' => 'verified',
                    'countable' => true, 'count_reason' => null, 'policy_version' => 'test',
                    'evaluated_at_utc' => '2026-12-12 06:00:00.000000',
                ]);
            }
        }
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
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('team_id');
            $table->string('membership_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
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
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id')->nullable();
            $table->string('mode');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->string('ended_reason')->nullable();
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
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
    }
}
