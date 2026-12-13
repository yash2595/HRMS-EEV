<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\ProductivityFixtures;
use Tests\TestCase;

/**
 * Tracking / idle / productivity build (Dec 2026, audit #8, #11, #12, #13b-e,
 * #20, #26): named Productive Hours, monthly analytics, SSE live updates,
 * system-lock surfacing, admin idle controls — on a minimal SQLite schema.
 */
class TrackingProductivityTest extends TestCase
{
    use ProductivityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    // ------------------------------------------------------------------
    // Monthly analytics (#13c) + weekly score (#13b)
    // ------------------------------------------------------------------

    public function test_monthly_self_returns_days_totals_previous_and_weekly(): void
    {
        // The weekly score covers the CURRENT week, so freeze "now" inside
        // the seeded week (2026-12-11 is a Friday) — otherwise this test
        // breaks every Monday when the seeded day leaves the current week.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00', 'Asia/Kolkata'));
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp@example.test', 'EEV-TRK-01');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/analytics/monthly?month=2026-12')
            ->assertOk()
            ->assertJsonPath('data.month', '2026-12')
            ->assertJsonPath('data.scope.type', 'employee')
            ->assertJsonPath('data.totals.gross_seconds', 2167)
            // Stored: active 1800s, idle 361s. The 361s idle interval is a
            // complete episode from its start, so the backfill guard
            // (Dec 2026, spec-gaps §1 FLAG) keeps the 300s window before
            // the 18:51:07 idle start as active: active 1800s, idle 361s,
            // productive 1806s, 83% — the same numbers the SSE live
            // presence reports for this day.
            ->assertJsonPath('data.totals.active_seconds', 1800)
            ->assertJsonPath('data.totals.idle_seconds', 361)
            ->assertJsonPath('data.totals.unknown_seconds', 6)
            ->assertJsonPath('data.totals.productive_seconds', 1806)
            ->assertJsonPath('data.totals.verified_productive_seconds', 1800)
            ->assertJsonPath('data.totals.productivity_percent', 83)
            ->assertJsonPath('data.totals.worked_days', 1)
            ->assertJsonPath('data.previous_month.month', '2026-11')
            ->assertJsonPath('data.previous_month.totals.worked_days', 0)
            ->assertJsonPath('data.weekly.score', 83)
            ->assertJsonPath('data.weekly.productive_seconds', 1806)
            ->assertJsonPath('data.weekly.idle_seconds', 361);

        $days = $this->getJson('/api/v1/analytics/monthly?month=2026-12')->json('data.days');
        $day11 = collect($days)->firstWhere('date', '2026-12-11');
        self::assertSame(1800, $day11['active_seconds']);
        self::assertSame(361, $day11['idle_seconds']);
        self::assertSame(1806, $day11['productive_seconds']);
        self::assertSame(83, $day11['productivity_percent']);
        self::assertTrue($day11['worked']);
        self::assertSame(31, count($days));
        self::assertFalse(collect($days)->firstWhere('date', '2026-12-10')['worked']);
    }

    public function test_monthly_employee_scoping_denies_other_employee(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp2@example.test', 'EEV-TRK-02');
        $other = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-other@example.test', 'EEV-TRK-03');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/analytics/monthly?month=2026-12&employee_id='.$other['employee_id'])
            ->assertNotFound();
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id=999')
            ->assertNotFound();
        $this->getJson('/api/v1/analytics/monthly?month=2026-13')
            ->assertStatus(422);
    }

    public function test_monthly_team_scope_for_team_leader_and_admin(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp3@example.test', 'EEV-TRK-04');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'track-tl@example.test', 'EEV-TRK-05');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'system.configuration.manage'], 'track-admin@example.test', 'EEV-TRK-06');
        $teamId = $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');

        // Team Leader sees their team, with per-employee rows + averages.
        $this->authenticate($tl['user'], 'Team Leader');
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$teamId)
            ->assertOk()
            ->assertJsonPath('data.scope.type', 'team')
            ->assertJsonPath('data.totals.active_seconds', 1800)
            ->assertJsonPath('data.employees.team_average_productivity_percent', 83)
            ->assertJsonCount(2, 'data.employees.rows');
        $rows = $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$teamId)->json('data.employees.rows');
        self::assertSame((int) $emp['employee_id'], $rows[0]['employee_id']);
        self::assertSame(1, $rows[0]['rank']);

        // Admin may view any team; a plain employee may not.
        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$teamId)->assertOk()
            ->assertJsonPath('data.scope.type', 'team');
        $this->authenticate($emp['user'], 'Employee');
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&team_id='.$teamId)->assertNotFound();
    }

    public function test_monthly_department_scope_returns_employee_rows_and_averages(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp4@example.test', 'EEV-TRK-07');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'system.configuration.manage'], 'track-admin2@example.test', 'EEV-TRK-08');
        $deptId = (int) DB::table('departments')->insertGetId(['code' => 'TRK-DEPT', 'name' => 'Tracking test dept']);
        $desgId = (int) DB::table('designations')->insertGetId(['department_id' => $deptId, 'code' => 'TRK-DSG', 'name' => 'Tracking test designation']);
        DB::table('employees')->where('id', $emp['employee_id'])->update(['designation_id' => $desgId]);
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');

        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&department_id='.$deptId)
            ->assertOk()
            ->assertJsonPath('data.scope.type', 'department')
            ->assertJsonPath('data.employees.department_average_productivity_percent', 83)
            ->assertJsonPath('data.employees.team_average_productivity_percent', null)
            ->assertJsonCount(1, 'data.employees.rows');
    }

    // ------------------------------------------------------------------
    // Work-mode summary: productive hours (#12) + system lock (#8)
    // ------------------------------------------------------------------

    public function test_work_mode_summary_exposes_productive_hours_and_lock_seconds(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp5@example.test', 'EEV-TRK-09');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');
        $this->seedLockDay((int) $emp['employee_id'], '2026-12-12');
        $this->authenticate($emp['user'], 'Employee');

        $this->getJson('/api/v1/attendance/me/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.gross_recorded_seconds', 2167)
            ->assertJsonPath('data.activity.system_active_seconds', 1800)
            ->assertJsonPath('data.activity.system_idle_seconds', 361)
            ->assertJsonPath('data.activity.unknown_or_unverified_seconds', 6)
            ->assertJsonPath('data.activity.productive_hours_seconds', 1806)
            ->assertJsonPath('data.activity.productive_hours', '00:30')
            ->assertJsonPath('data.activity.verified_productive_seconds', 1800)
            ->assertJsonPath('data.activity.system_lock_seconds', 0)
            ->assertJsonPath('data.activity.idle_adjustment_seconds', 0);

        // Lock day: 09:00–09:10 active ends screen_locked, next interval
        // starts 09:15 → 300s locked, still counted as unknown.
        $this->getJson('/api/v1/attendance/me/days/2026-12-12/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_lock_seconds', 300)
            ->assertJsonPath('data.activity.system_active_seconds', 900)
            ->assertJsonPath('data.activity.unknown_or_unverified_seconds', 300);
    }

    // ------------------------------------------------------------------
    // SSE live updates (#11/#20)
    // ------------------------------------------------------------------

    public function test_sse_streams_presence_event(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp6@example.test', 'EEV-TRK-10');
        // Seed for TODAY: the SSE feed reports the caller's current day.
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $this->seedLiveDay((int) $emp['employee_id'], $today);
        DB::table('desktop_devices')->insert([
            'employee_id' => $emp['employee_id'], 'registered_by_user_id' => $emp['user']->getKey(),
            'client_device_uuid' => (string) Str::uuid(), 'device_name' => 'SSE test device',
            'platform' => 'linux', 'status' => 'active',
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'last_activity_state' => 'system_idle',
        ]);
        $this->authenticate($emp['user'], 'Employee');

        $response = $this->get('/api/v1/live/updates?max_events=1&interval_seconds=1');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $content = $response->streamedContent();
        self::assertStringContainsString('event: presence', $content);
        self::assertStringContainsString('"type":"presence"', $content);
        self::assertStringContainsString('"active_seconds":1800', $content);
        self::assertStringContainsString('"idle_seconds":361', $content);
    }

    public function test_sse_admin_gets_org_snapshot_event(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp7@example.test', 'EEV-TRK-11');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'desktop.presence.view.all', 'system.configuration.manage'], 'track-admin3@example.test', 'EEV-TRK-12');
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $this->seedLiveDay((int) $emp['employee_id'], $today);
        DB::table('desktop_devices')->insert([
            'employee_id' => $emp['employee_id'], 'registered_by_user_id' => $emp['user']->getKey(),
            'client_device_uuid' => (string) Str::uuid(), 'device_name' => 'SSE test device 2',
            'platform' => 'linux', 'status' => 'active',
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'last_activity_state' => 'system_idle',
        ]);
        $this->authenticate($admin['user'], 'Admin');

        $response = $this->get('/api/v1/live/updates?max_events=2&interval_seconds=1');
        $response->assertOk();
        $content = $response->streamedContent();
        self::assertStringContainsString('event: presence', $content);
        self::assertStringContainsString('event: org_snapshot', $content);
        self::assertStringContainsString('"type":"org_snapshot"', $content);
        self::assertStringContainsString('"idle":1', $content);
    }

    // ------------------------------------------------------------------
    // Admin idle controls (#26)
    // ------------------------------------------------------------------

    public function test_admin_idle_threshold_configuration(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'system.configuration.manage', 'finance.policy.manage'], 'track-admin4@example.test', 'EEV-TRK-13');
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp8@example.test', 'EEV-TRK-14');

        $this->authenticate($admin['user'], 'Admin');
        $this->patchJson('/api/v1/admin/idle-threshold', ['idle_threshold_seconds' => 240, 'reason' => 'Shorter idle window for the demo team.'])
            ->assertOk()->assertJsonPath('data.seconds', 240);
        $settings = $this->getJson('/api/v1/admin/system-settings')->assertOk()->json('data');
        // Dotted keys cannot be addressed with assertJsonPath dot notation.
        self::assertSame(240, $settings['attendance.idle_threshold_seconds']['value']['seconds']);
        self::assertTrue($settings['attendance.idle_threshold_seconds']['value']['configured']);
        self::assertSame(240, app(\App\Services\Employees\IdleControlSetting::class)->effectiveThresholdSeconds());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_threshold.configured')->count());

        $this->patchJson('/api/v1/admin/idle-threshold', ['idle_threshold_seconds' => 30, 'reason' => 'Too short.'])
            ->assertStatus(422);

        $this->authenticate($emp['user'], 'Employee');
        $this->patchJson('/api/v1/admin/idle-threshold', ['idle_threshold_seconds' => 240, 'reason' => 'Not an admin.'])
            ->assertForbidden();
    }

    public function test_admin_idle_adjustment_reflected_in_summary(): void
    {
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'system.configuration.manage'], 'track-admin5@example.test', 'EEV-TRK-15');
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'track-emp9@example.test', 'EEV-TRK-16');
        $this->seedLiveDay((int) $emp['employee_id'], '2026-12-11');

        $this->authenticate($admin['user'], 'Admin');
        $this->putJson('/api/v1/admin/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/idle-adjustment',
            ['idle_adjustment_seconds' => 60, 'reason' => 'Six unverified seconds were a locked screen; rest was idle.'])
            ->assertOk()->assertJsonPath('data.seconds', 60);
        $this->getJson('/api/v1/admin/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/idle-adjustment')
            ->assertOk()->assertJsonPath('data.seconds', 60);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_adjustment.set')->count());

        // Only 6s of unknown exist, so +60 clamps to +6: idle 367 (361 raw
        // + 6), unknown 0. (Before the backfill-guard fix the raw idle was
        // 661, so this read 667.)
        $this->authenticate($emp['user'], 'Employee');
        $this->getJson('/api/v1/attendance/me/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.idle_adjustment_seconds', 6)
            ->assertJsonPath('data.activity.system_idle_seconds', 367)
            ->assertJsonPath('data.activity.system_idle_seconds_before_adjustment', 361)
            ->assertJsonPath('data.activity.unknown_or_unverified_seconds', 0)
            ->assertJsonPath('data.activity.productive_hours_seconds', 1800)
            ->assertJsonPath('data.activity.verified_productive_seconds', 1800);
    }

}
