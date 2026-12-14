<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\WorkModeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\ProductivityFixtures;
use Tests\TestCase;

/**
 * Companion today-summary (Dec 2026): GET /api/v1/desktop/today-summary must
 * return exactly the Activity Breakdown buckets the employee dashboard
 * derives from WorkModeService::dailySummary() live_activity, so companion
 * and dashboard never disagree. Fixture mirrors the 2026-12-14 emp-11 day
 * shape: a closed remote session with connected active/idle intervals
 * (incl. one reclassified_from_active idle), a 160s NON_SYSTEM_WORK
 * disconnect gap, a break, an offline interval and an unclassified gap.
 */
class DesktopTodaySummaryTest extends TestCase
{
    use ProductivityFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->extendSchemaForDeviceAuth();
        // Freeze inside the seeded business day (2026-12-14 20:00 IST =
        // 14:30 UTC, after the seeded session closed at 06:30 UTC).
        $this->travelTo(CarbonImmutable::parse('2026-12-14 20:00:00', 'Asia/Kolkata'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 20:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        $this->travelBack();
        parent::tearDown();
    }

    public function test_today_summary_matches_dashboard_derivation_and_hand_computed_buckets(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'today-summary@example.test', 'EEV-TS-01');
        $device = $this->pairDevice($emp['user'], (int) $emp['employee_id']);
        $this->seedEmp11ShapedDay($emp['user'], (int) $emp['employee_id'], $device['device_id']);

        // Expected values derived from dailySummary exactly the way the
        // dashboard (EmployeeWorkspace.tsx) derives its buckets, in the
        // employee's own portal workspace context.
        $this->selectWorkspaceForTest($emp['user'], 'Employee');
        $summary = app(WorkModeService::class)->dailySummary($emp['user']->fresh(), (int) $emp['employee_id'], '2026-12-14');
        // The companion call itself carries no portal workspace context
        // (no confirmed session binding): the endpoint must still answer
        // with the employee's own totals.
        $this->forgetWorkspaceContextForTest();
        $live = $summary['live_activity'];
        $expected = [
            'gross_seconds' => (int) $live['gross_recorded_seconds'],
            'system_active_seconds' => (int) $live['observed_system_active_seconds'],
            'idle_seconds' => (int) $live['observed_system_idle_seconds'],
            'non_system_seconds' => (int) $live['declared_non_system_seconds'],
            'break_seconds' => (int) $live['break_seconds'],
            'offline_unverified_seconds' => (int) $live['observed_offline_seconds'] + (int) $live['observed_unclassified_seconds'],
            'unknown_seconds' => (int) $live['unknown_or_unverified_seconds'],
            'productive_seconds' => (int) $live['productive_hours_seconds'],
            'verified_productive_seconds' => (int) $live['verified_productive_seconds'],
            'counted_active_seconds' => (int) $live['system_active_seconds'],
            'counted_idle_seconds' => (int) $live['system_idle_seconds'],
            'excluded_idle_seconds' => (int) $live['approved_excluded_idle_seconds'],
            'productivity_percent' => $summary['activity']['productivity_percent'] !== null
                ? (int) $summary['activity']['productivity_percent']
                : ($live['productivity_percent'] !== null ? (int) $live['productivity_percent'] : null),
            'synced_interval_count' => (int) $live['synced_interval_count'],
            'active_session_open' => (bool) $live['active_session_open'],
        ];

        $response = $this->withToken($device['token'])
            ->getJson('https://localhost/api/v1/desktop/today-summary')
            ->assertOk();
        $data = $response->json('data');

        self::assertSame('2026-12-14', $data['work_date']);
        self::assertSame((string) config('app.business_timezone', 'Asia/Kolkata'), $data['business_timezone']);
        self::assertSame('2026-12-14T14:30:00.000000Z', $data['generated_at_utc']);
        foreach ($expected as $key => $value) {
            self::assertSame($value, $data[$key], "Bucket {$key} must equal the dashboard derivation");
        }

        // Hand-computed absolutes for the seeded day (all UTC):
        // session 03:30–06:30 (10800s), break 05:30–05:45 (900s),
        // NON_SYSTEM gap 05:00–05:02:40 (160s), active 3600+1440+1640+1500,
        // reclassified idle 360s, offline 600s, unclassified gap 600s.
        self::assertSame(10800, $data['gross_seconds']);
        self::assertSame(8180, $data['system_active_seconds']);
        self::assertSame(360, $data['idle_seconds']);
        self::assertSame(160, $data['non_system_seconds']);
        self::assertSame(900, $data['break_seconds']);
        self::assertSame(1200, $data['offline_unverified_seconds']); // 600 offline + 600 unclassified
        self::assertSame(600, $data['unknown_seconds']);
        self::assertSame(9540, $data['productive_seconds']); // gross − counted idle − break
        self::assertSame(8940, $data['verified_productive_seconds']); // productive − unknown
        self::assertSame(8180, $data['counted_active_seconds']);
        self::assertSame(360, $data['counted_idle_seconds']);
        self::assertSame(0, $data['excluded_idle_seconds']);
        self::assertSame(96, $data['productivity_percent']); // round(8180 / 8540 × 100)
        self::assertSame(6, $data['synced_interval_count']);
        self::assertFalse($data['active_session_open']);
    }

    public function test_today_summary_requires_a_paired_desktop_device_token(): void
    {
        $this->getJson('https://localhost/api/v1/desktop/today-summary')->assertUnauthorized();

        // A regular (non-companion) Sanctum token is not a device credential.
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'today-summary-web@example.test', 'EEV-TS-02');
        $webToken = $emp['user']->createToken('web-session', ['*'])->plainTextToken;
        $this->withToken($webToken)
            ->getJson('https://localhost/api/v1/desktop/today-summary')
            ->assertUnauthorized();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /** @return array{device_id: int, token: string} */
    private function pairDevice(User $user, int $employeeId): array
    {
        $now = CarbonImmutable::now('UTC');
        $deviceId = (int) DB::table('desktop_devices')->insertGetId([
            'employee_id' => $employeeId, 'registered_by_user_id' => $user->getKey(),
            'client_device_uuid' => (string) Str::uuid(), 'device_name' => 'Today summary test device',
            'platform' => 'windows', 'status' => 'active',
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'last_activity_state' => 'system_active',
        ]);
        $token = $user->createToken('desktop-device-'.$deviceId, ['desktop:companion'], $now->addDays(30));
        DB::table('desktop_devices')->where('id', $deviceId)
            ->update(['access_token_id' => $token->accessToken->getKey()]);

        return ['device_id' => $deviceId, 'token' => $token->plainTextToken];
    }

    private function seedEmp11ShapedDay(User $user, int $employeeId, int $deviceId): void
    {
        $date = '2026-12-14';
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => null, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        // Closed remote session 03:30–06:30 UTC (09:00–12:00 IST).
        $sessionId = (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $date.' 03:30:00', 'check_out_at_utc' => $date.' 06:30:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'remote', 'office_id' => null, 'status' => 'active',
        ]);
        $systemModeId = $this->seedMode($user, $employeeId, $dayId, $sessionId, 'SYSTEM_WORK', $date.' 03:30:00', $date.' 05:00:00');
        // Disconnect gap: NON_SYSTEM_WORK 05:00–05:02:40 (160s).
        $this->seedMode($user, $employeeId, $dayId, $sessionId, 'NON_SYSTEM_WORK', $date.' 05:00:00', $date.' 05:02:40');
        $resumedModeId = $this->seedMode($user, $employeeId, $dayId, $sessionId, 'SYSTEM_WORK', $date.' 05:02:40', $date.' 05:30:00');
        DB::table('attendance_break_sessions')->insert([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => $user->getKey(), 'break_type' => 'scheduled',
            'started_at_utc' => $date.' 05:30:00', 'ended_at_utc' => $date.' 05:45:00', 'status' => 'ended',
        ]);
        $afternoonModeId = $this->seedMode($user, $employeeId, $dayId, $sessionId, 'SYSTEM_WORK', $date.' 05:45:00', $date.' 06:30:00');

        $this->seedInterval($employeeId, $sessionId, $dayId, $systemModeId, $deviceId, 'system_active', 'connected', false, $date.' 03:30:00', $date.' 04:30:00');
        // Retroactive idle episode flipped from active by the desktop.
        $this->seedInterval($employeeId, $sessionId, $dayId, $systemModeId, $deviceId, 'system_idle', 'connected', true, $date.' 04:30:00', $date.' 04:36:00');
        $this->seedInterval($employeeId, $sessionId, $dayId, $systemModeId, $deviceId, 'system_active', 'connected', false, $date.' 04:36:00', $date.' 05:00:00');
        $this->seedInterval($employeeId, $sessionId, $dayId, $resumedModeId, $deviceId, 'system_active', 'connected', false, $date.' 05:02:40', $date.' 05:30:00');
        $this->seedInterval($employeeId, $sessionId, $dayId, $afternoonModeId, $deviceId, 'system_active', 'connected', false, $date.' 05:45:00', $date.' 06:10:00');
        // Offline (buffered) active time; 06:20–06:30 stays unclassified.
        $this->seedInterval($employeeId, $sessionId, $dayId, $afternoonModeId, $deviceId, 'system_active', 'offline', false, $date.' 06:10:00', $date.' 06:20:00');
    }

    private function seedMode(User $user, int $employeeId, int $dayId, int $sessionId, string $mode, string $start, string $end): int
    {
        return (int) DB::table('attendance_work_mode_intervals')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => $user->getKey(), 'mode' => $mode,
            'non_system_category' => $mode === 'NON_SYSTEM_WORK' ? 'desktop_disconnected' : null,
            'description' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'ended_by_user_id' => null, 'ended_reason' => 'session_ended',
        ]);
    }

    private function seedInterval(int $employeeId, int $sessionId, int $dayId, int $modeId, int $deviceId, string $state, string $connectivity, bool $reclassified, string $start, string $end): void
    {
        $intervalId = (int) DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => $deviceId, 'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'attendance_day_id' => $dayId, 'work_mode_interval_id' => $modeId,
            'offline_lease_id' => (string) Str::uuid(), 'client_event_uuid' => (string) Str::uuid(),
            'activity_state' => $state, 'connectivity_state' => $connectivity,
            'client_end_reason' => 'interval_closed', 'reclassified_from_active' => $reclassified,
            'started_at_utc' => $start, 'ended_at_utc' => $end,
            'payload_hash' => hash('sha256', $start.$end.$state.$connectivity), 'received_at_utc' => $end,
        ]);
        DB::table('attendance_policy_decisions')->insert([
            'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'desktop_activity_interval_id' => $intervalId, 'decision_source' => 'test',
            'allowed' => true, 'window_type' => 'in_hours', 'location_status' => 'verified',
            'countable' => true, 'count_reason' => null, 'approval_ref' => null,
            'required_action' => null, 'flags' => null, 'policy_version' => 'test',
            'overtime_status' => null, 'overtime_auto_approved_minutes' => 0,
            'overtime_pending_minutes' => 0, 'evaluated_at_utc' => $end,
        ]);
    }

    /**
     * The shared minimal schema has no device-credential tables/columns;
     * AuthenticateDesktopDevice needs the Sanctum token, the device's
     * access_token_id + credential expiry, and the database cache store
     * (session-handoff binding lookup). dailySummary also selects
     * reclassified_from_active.
     */
    private function extendSchemaForDeviceAuth(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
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
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
        });
        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->boolean('reclassified_from_active')->default(false);
        });
    }
}
