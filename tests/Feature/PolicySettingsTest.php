<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Attendance\AttendancePolicyEngine;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Admin Policy Settings store (Dec 2026, audit #24): single `policy.*`
 * store in system_settings with validation + audit reason, wired into
 * login grace, the attendance policy engine, desktop heartbeat grace
 * and presence. Minimal SQLite schema; no routes are touched here
 * (Worker B owns the Admin API endpoints).
 */
class PolicySettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        // OrganizationAudit reads the workspace role from the request when
        // present; set it so audit recording never touches Spatie roles
        // tables (not part of this minimal schema).
        app('request')->attributes->set('workspace.role_name', 'Admin');
    }

    // ------------------------------------------------------------------
    // Store: defaults, validation, fallback, audit
    // ------------------------------------------------------------------

    public function test_defaults_come_from_config_when_nothing_is_stored(): void
    {
        $settings = app(PolicySettings::class);

        $this->assertSame(120, $settings->loginLocationMaxAgeSeconds());
        // The worktree .env sets LOGIN_LOCATION_MAX_ACCURACY_METERS=100,
        // overriding the config-file default of 500; the store follows config.
        $this->assertSame((float) config('auth.location.max_accuracy_meters'), $settings->loginLocationMaxAccuracyMeters());
        $this->assertSame(100.0, $settings->loginLocationMaxAccuracyMeters());
        $this->assertSame(10, $settings->loginLocationFutureSkewSeconds());
        $this->assertSame(100, $settings->attendanceMinBaseShiftPercent());
        $this->assertSame(180, $settings->attendanceMaxOtPerDayMinutes());
        $this->assertSame(900, $settings->attendanceMaxOtPerWeekMinutes());
        $this->assertSame(60, $settings->attendanceOtAutocloseMinutes());
        $this->assertFalse($settings->attendancePendingLoginOnUnverifiable());
        $this->assertTrue($settings->attendancePendingLoginOnMissingShift());
        $this->assertSame(60, $settings->attendanceMissedLogoutGraceMinutes());
        $this->assertSame(120, $settings->attendanceLocationMaxAgeSeconds());
        $this->assertSame(150.0, $settings->attendanceLocationMaxAccuracyMeters());
        $this->assertSame(3, $settings->attendanceOutsideConfirmationSamples());
        $this->assertSame(15, $settings->attendanceLocationSampleIntervalSeconds());
        $this->assertSame(180, $settings->desktopHeartbeatFreshnessSeconds());
        $this->assertSame(180, $settings->desktopMidSessionHeartbeatGraceSeconds());
        $this->assertFalse($settings->desktopCountGraceAsTracked());
        $this->assertSame(45, $settings->desktopPresenceOnlineSeconds());
        $this->assertSame(30, $settings->desktopClockInExemptionMaxDays());
        $this->assertSame(300, $settings->idleThresholdSeconds());
        $this->assertNull($settings->storedValue('attendance.max_ot_per_day_minutes'));

        $all = $settings->all();
        $this->assertCount(count(PolicySettings::definitions()) + 1, $all); // +1: idle threshold (read-only)
        $this->assertFalse($all['attendance.max_ot_per_day_minutes']['configured']);
        $this->assertSame(180, $all['attendance.max_ot_per_day_minutes']['default']);
        $this->assertSame('IdleControlSetting', $all['attendance.idle_threshold_seconds']['managed_by']);
    }

    public function test_configure_stores_value_and_writes_audit_with_reason(): void
    {
        $actor = $this->makeUser('policy-admin@example.test');
        $settings = app(PolicySettings::class);

        $result = $settings->configure($actor, 'attendance.max_ot_per_day_minutes', 60, 'Demo cap for Sunday', app(OrganizationAudit::class));

        $this->assertSame('attendance.max_ot_per_day_minutes', $result['key']);
        $this->assertSame(60, $result['value']);
        $this->assertSame(60, $settings->attendanceMaxOtPerDayMinutes());
        $this->assertSame(60, $settings->storedValue('attendance.max_ot_per_day_minutes'));
        $this->assertSame(60, $settings->all()['attendance.max_ot_per_day_minutes']['value']);
        $this->assertTrue($settings->all()['attendance.max_ot_per_day_minutes']['configured']);

        $audit = DB::table('audit_logs')->where('action', PolicySettings::AUDIT_EVENT)->first();
        $this->assertNotNull($audit);
        $after = json_decode((string) $audit->after_state, true);
        $this->assertSame('attendance.max_ot_per_day_minutes', $after['policy']);
        $this->assertSame(60, $after['value']);
        $before = json_decode((string) $audit->before_state, true);
        $this->assertSame('Demo cap for Sunday', $before['reason']);
        $this->assertNull($before['value']);
    }

    public function test_configure_rejects_unknown_key_bad_value_and_missing_reason(): void
    {
        $actor = $this->makeUser('policy-admin2@example.test');
        $settings = app(PolicySettings::class);
        $audit = app(OrganizationAudit::class);

        foreach ([
            ['attendance.no_such_policy', 1, 'valid reason'],
            ['attendance.max_ot_per_day_minutes', 1441, 'valid reason'], // max 1440
            ['attendance.max_ot_per_day_minutes', -1, 'valid reason'],
            ['attendance.max_ot_per_day_minutes', 'sixty', 'valid reason'],
            ['attendance.max_ot_per_day_minutes', 1.5, 'valid reason'],
            ['attendance.pending_login_on_unverifiable', 1, 'valid reason'], // bool, not int
            ['attendance.min_base_shift_percent', 101, 'valid reason'], // max 100
            ['login.location_max_accuracy_meters', 49, 'valid reason'], // min 50
        ] as [$key, $value, $reason]) {
            try {
                $settings->configure($actor, $key, $value, $reason, $audit);
                $this->fail("configure({$key}, ".var_export($value, true).') should have thrown.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['', '  ', 'ab'] as $badReason) {
            try {
                $settings->configure($actor, 'attendance.max_ot_per_day_minutes', 60, $badReason, $audit);
                $this->fail('configure() with a short reason should have thrown.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Nothing was stored by the rejected attempts.
        $this->assertSame(180, $settings->attendanceMaxOtPerDayMinutes());
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_configure_accepts_bool_and_float_and_coerces_numeric_strings(): void
    {
        $actor = $this->makeUser('policy-admin3@example.test');
        $settings = app(PolicySettings::class);
        $audit = app(OrganizationAudit::class);

        $settings->configure($actor, 'attendance.pending_login_on_unverifiable', true, 'Allow pending logins', $audit);
        $this->assertTrue($settings->attendancePendingLoginOnUnverifiable());

        $settings->configure($actor, 'login.location_max_accuracy_meters', '250', 'Tighter accuracy', $audit);
        $this->assertSame(250.0, $settings->loginLocationMaxAccuracyMeters());

        // A corrupt stored value falls back to the default instead of breaking reads.
        DB::table('system_settings')->where('setting_key', 'policy.attendance.max_ot_per_day_minutes')
            ->update(['setting_value' => json_encode(['value' => 'not-a-number'])]);
        $this->assertSame(180, $settings->attendanceMaxOtPerDayMinutes());
    }

    public function test_policy_config_overrides_engine_values_but_keeps_version(): void
    {
        $actor = $this->makeUser('policy-admin4@example.test');
        $settings = app(PolicySettings::class);
        $audit = app(OrganizationAudit::class);

        $before = $settings->policyConfig();
        $this->assertSame(100, $before['min_base_shift_percent']);
        $this->assertSame(180, $before['max_ot_per_day_minutes']);
        $this->assertSame('location-shift-v1', $before['policy_version']);

        $settings->configure($actor, 'attendance.max_ot_per_day_minutes', 60, 'Demo cap', $audit);
        $settings->configure($actor, 'attendance.min_base_shift_percent', 50, 'Half shift counts', $audit);

        $after = $settings->policyConfig();
        $this->assertSame(60, $after['max_ot_per_day_minutes']);
        $this->assertSame(50, $after['min_base_shift_percent']);
        $this->assertSame('location-shift-v1', $after['policy_version']);
    }

    // ------------------------------------------------------------------
    // Behaviour: login grace
    // ------------------------------------------------------------------

    public function test_login_location_max_age_change_flips_stale_decision(): void
    {
        $actor = $this->makeUser('policy-admin5@example.test');
        $settings = app(PolicySettings::class);
        $policy = app(LoginLocationPolicy::class);
        $now = CarbonImmutable::parse('2026-12-12T10:00:00Z');

        // Location captured 150s ago: stale under the 120s default.
        $this->assertSame('stale_timestamp', $policy->timestampError('2026-12-12T09:57:30Z', $now));
        // A location 20s in the future: beyond the 10s future-skew default.
        $this->assertSame('stale_timestamp', $policy->timestampError('2026-12-12T10:00:20Z', $now));

        $settings->configure($actor, 'login.location_max_age_seconds', 300, 'Looser login grace for demo', app(OrganizationAudit::class));
        $settings->configure($actor, 'login.location_future_skew_seconds', 30, 'Looser clock skew', app(OrganizationAudit::class));

        $this->assertNull($policy->timestampError('2026-12-12T09:57:30Z', $now));
        $this->assertNull($policy->timestampError('2026-12-12T10:00:20Z', $now));
    }

    public function test_login_location_accuracy_change_flips_accuracy_decision(): void
    {
        $actor = $this->makeUser('policy-admin6@example.test');
        $settings = app(PolicySettings::class);
        $policy = app(LoginLocationPolicy::class);
        $now = CarbonImmutable::parse('2026-12-12T10:00:00Z');
        $payload = ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 600, 'captured_at' => '2026-12-12T09:59:00Z'];

        $this->assertSame('inaccurate', $policy->error($payload, $now));

        $settings->configure($actor, 'login.location_max_accuracy_meters', 1000, 'Rural GPS tolerance', app(OrganizationAudit::class));

        $this->assertNull($policy->error($payload, $now));
    }

    // ------------------------------------------------------------------
    // Behaviour: overtime caps + base-shift percent via the policy engine
    // ------------------------------------------------------------------

    public function test_overtime_daily_cap_change_caps_auto_approved_minutes(): void
    {
        $actor = $this->makeUser('policy-admin7@example.test');
        $settings = app(PolicySettings::class);
        $engine = new AttendancePolicyEngine;
        $input = $this->engineInput([
            'base_shift_status' => ['required_minutes' => 480, 'countable_minutes' => 480, 'approved_leave' => false],
            // No per-standing caps: the real resolver passes none, so the
            // policy-config caps govern (engine: standing ?? config).
            'overtime_standing' => ['approved' => true, 'used_daily_minutes' => 0, 'used_weekly_minutes' => 0],
            'active_minutes' => 120,
        ]);

        $input['policy_config'] = $settings->policyConfig();
        $decision = $engine->evaluate($input);
        $this->assertSame(120, $decision['overtime_auto_approved_minutes']);
        $this->assertSame(0, $decision['overtime_pending_minutes']);

        $settings->configure($actor, 'attendance.max_ot_per_day_minutes', 60, 'Cap OT at one hour', app(OrganizationAudit::class));

        $input['policy_config'] = $settings->policyConfig();
        $decision = $engine->evaluate($input);
        $this->assertSame(60, $decision['overtime_auto_approved_minutes']);
        $this->assertSame(60, $decision['overtime_pending_minutes']);
    }

    public function test_min_base_shift_percent_change_credits_overtime_earlier(): void
    {
        $actor = $this->makeUser('policy-admin8@example.test');
        $settings = app(PolicySettings::class);
        $engine = new AttendancePolicyEngine;
        $input = $this->engineInput([
            'base_shift_status' => ['required_minutes' => 480, 'countable_minutes' => 300, 'approved_leave' => false],
            'overtime_standing' => ['approved' => true, 'used_daily_minutes' => 0, 'used_weekly_minutes' => 0],
            'active_minutes' => 120,
        ]);

        // Default 100%: 300 of 480 countable minutes is not a complete base shift.
        $input['policy_config'] = $settings->policyConfig();
        $decision = $engine->evaluate($input);
        $this->assertSame('BASE_SHIFT_INCOMPLETE', $decision['count_reason']);
        $this->assertSame('not_credited', $decision['overtime_status']);

        $settings->configure($actor, 'attendance.min_base_shift_percent', 50, 'Half shift counts as base', app(OrganizationAudit::class));

        // 50%: 300 >= 240, so the base shift is complete and overtime credits.
        $input['policy_config'] = $settings->policyConfig();
        $decision = $engine->evaluate($input);
        $this->assertSame('OVERTIME_REMOTE', $decision['count_reason']);
        $this->assertSame(120, $decision['overtime_auto_approved_minutes']);
    }

    // ------------------------------------------------------------------
    // Behaviour: desktop heartbeat freshness (legacy key + policy key)
    // ------------------------------------------------------------------

    public function test_heartbeat_freshness_uses_policy_value_then_legacy_key_then_default(): void
    {
        $actor = $this->makeUser('policy-admin9@example.test');
        $settings = app(PolicySettings::class);
        $handoffs = app(DesktopSessionHandoffService::class);

        // Default is 180s: a 90s window flipped connected desktops to
        // stale when one heartbeat request took 40-90s on a slow DB.
        $this->assertSame(180, $handoffs->heartbeatMaxAgeSeconds());

        // Legacy key (pre-policy-store) still works when no policy value exists.
        DB::table('system_settings')->insert([
            'setting_key' => PolicySettings::LEGACY_HEARTBEAT_KEY, 'category' => 'desktop',
            'setting_value' => json_encode(200), 'external_secret_reference' => null,
            'description' => 'legacy', 'updated_by_user_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(200, $handoffs->heartbeatMaxAgeSeconds());
        $this->assertSame(200, $settings->desktopHeartbeatFreshnessSeconds());

        // The admin policy value wins over the legacy key in the store,
        // but the effective clock-in window is floored at 180s so a stored
        // stricter value cannot reintroduce the slow-DB disconnect flip.
        $settings->configure($actor, 'desktop.heartbeat_freshness_seconds', 120, 'Stricter heartbeat', app(OrganizationAudit::class));
        $this->assertSame(120, $settings->desktopHeartbeatFreshnessSeconds());
        $this->assertSame(180, $handoffs->heartbeatMaxAgeSeconds());
    }

    public function test_missed_logout_grace_and_presence_window_follow_the_store(): void
    {
        $actor = $this->makeUser('policy-admin10@example.test');
        $settings = app(PolicySettings::class);
        $audit = app(OrganizationAudit::class);

        $settings->configure($actor, 'attendance.missed_logout_grace_minutes', 30, 'Flag missed logouts sooner', $audit);
        $this->assertSame(30, $settings->attendanceMissedLogoutGraceMinutes());

        $settings->configure($actor, 'desktop.presence_online_seconds', 120, 'Longer online window', $audit);
        $this->assertSame(120, $settings->desktopPresenceOnlineSeconds());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function makeUser(string $email): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'name' => 'Policy Admin', 'email' => $email, 'password' => 'secret',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->whereKey($id)->firstOrFail();
    }

    /** POST_SHIFT engine input (shift 03:30–12:30 UTC, 2026-12-09), policy_config filled by the caller. */
    private function engineInput(array $overrides = []): array
    {
        return array_replace_recursive([
            'server_time_utc' => '2026-12-09T12:30:00Z',
            'shift_instance' => [
                'start_at_utc' => '2026-12-09T03:30:00Z',
                'end_at_utc' => '2026-12-09T12:30:00Z',
                'previous_overtime_cutoff_at_utc' => '2026-12-09T03:00:00Z',
            ],
            'working_day_info' => ['is_working_day' => true, 'is_holiday' => false, 'approved_leave' => false],
            'evidence' => ['location_status' => 'OUTSIDE'],
            'wfh_active' => false,
            'outing_active' => false,
            'base_shift_status' => ['required_minutes' => 480, 'countable_minutes' => 480, 'approved_leave' => false],
            'overtime_standing' => ['approved' => false],
            'device_info' => ['session_active' => false],
            'session_state' => ['outside_confirmation_complete' => false],
            'active_minutes' => 0,
        ], $overrides);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key')->unique();
            $table->string('category')->nullable();
            $table->text('setting_value')->nullable();
            $table->string('external_secret_reference')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
