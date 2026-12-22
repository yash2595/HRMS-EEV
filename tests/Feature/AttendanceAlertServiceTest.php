<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotificationEmail;
use App\Mail\WorkflowNotificationMail;
use App\Models\User;
use App\Services\Employees\AttendanceAlertService;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\PolicySettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Attendance alert automations (Dec 2026, spec §10 audit #30): late-login
 * alerts, idle alerts, logout reminders and low-productivity alerts —
 * each evaluated from real attendance/telemetry rows, deduped, and
 * delivered in_app (+ email when the rule enables it).
 */
class AttendanceAlertServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Late login
    // ------------------------------------------------------------------

    public function test_late_login_alerts_employee_team_lead_and_manager_once_per_day(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp@example.test', 'EEV-ALT-01');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl@example.test', 'EEV-ALT-02');
        $mgr = $this->makeEmployeeUser('Manager', ['attendance.history.view.team'], 'alert-mgr@example.test', 'EEV-ALT-03');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $mgr['user']->getKey());
        $this->seedManager((int) $emp['employee_id'], (int) $mgr['employee_id']);
        // Shift 09:00–18:00 IST, grace 15 min. Check-in 09:30 IST = 04:00 UTC.
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '04:00:00', '12:00:00');
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(3, $created[AttendanceAlertService::EVENT_LATE_LOGIN]);
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LATE_LOGIN)->get();
        self::assertCount(3, $rows);
        self::assertSame(
            [(int) $emp['user']->getKey(), (int) $tl['user']->getKey(), (int) $mgr['user']->getKey()],
            $rows->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );
        foreach ($rows as $row) {
            $data = json_decode($row->data, true);
            self::assertSame('attendance_day', $row->reference_type);
            self::assertSame((int) $emp['employee_id'], (int) $data['employee_id']);
            self::assertSame('attendance.late_login', $data['event_key']);
            self::assertStringContainsString('15 minute(s)', $data['body']);
            self::assertSame('in_app', $row->channel);
            self::assertSame('delivered', $row->delivery_status);
        }

        // Second run: dedupe — one alert per employee per day.
        $again = app(AttendanceAlertService::class)->evaluate();
        self::assertSame(0, $again[AttendanceAlertService::EVENT_LATE_LOGIN]);
        self::assertSame(3, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LATE_LOGIN)->count());
    }

    public function test_login_within_grace_creates_no_late_alert(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp2@example.test', 'EEV-ALT-04');
        // Check-in 09:05 IST = 03:35 UTC, inside the 15-minute grace.
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '03:35:00', '12:00:00');
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(0, $created[AttendanceAlertService::EVENT_LATE_LOGIN]);
        // Scoped to late-login: the absent warning for yesterday
        // (worker 1 build) legitimately notifies this employee.
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LATE_LOGIN)->count());
    }

    public function test_disabled_late_login_rule_suppresses_the_automation(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp3@example.test', 'EEV-ALT-05');
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '04:00:00', '12:00:00');
        $this->seedRule(AttendanceAlertService::EVENT_LATE_LOGIN, ['in_app'], false);
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(0, $created[AttendanceAlertService::EVENT_LATE_LOGIN]);
        // Scoped to late-login: the absent warning for yesterday
        // (worker 1 build) legitimately notifies this employee.
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LATE_LOGIN)->count());
    }

    // ------------------------------------------------------------------
    // Idle alerts
    // ------------------------------------------------------------------

    public function test_idle_alert_fires_once_per_episode_and_ignores_short_idle(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp4@example.test', 'EEV-ALT-06');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl2@example.test', 'EEV-ALT-07');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
        $dayId = $this->seedDay((int) $emp['employee_id'], '2026-12-11');
        $sessionId = $this->seedSession($dayId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        $modeId = $this->seedMode($dayId, $sessionId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        // 400s idle episode (threshold 300s) + a 200s idle stretch that must not alert.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:06:40');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 10:00:00', '2026-12-11 10:03:20');
        $this->freeze('2026-12-11 12:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(2, $created[AttendanceAlertService::EVENT_IDLE]);
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->get();
        self::assertCount(2, $rows);
        self::assertSame(
            [(int) $emp['user']->getKey(), (int) $tl['user']->getKey()],
            $rows->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );
        foreach ($rows as $row) {
            $data = json_decode($row->data, true);
            self::assertSame((int) $emp['employee_id'], (int) $data['employee_id']);
            self::assertStringContainsString('6m 40s', $data['body']);
        }

        // Re-evaluation must not re-fire for the same episode.
        $again = app(AttendanceAlertService::class)->evaluate();
        self::assertSame(0, $again[AttendanceAlertService::EVENT_IDLE]);
        self::assertSame(2, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());
    }

    public function test_idle_alert_falls_back_to_reporting_line_lead_without_a_team(): void
    {
        // Regression: idle recipients were employee + team lead(s) only,
        // so an employee with no team/team-lead assignment alerted
        // nobody but themselves. The primary reporting-line lead is
        // the fallback TL (ReportingHierarchy definition).
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp-idle-fallback@example.test', 'EEV-ALT-30');
        $lead = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-lead-idle-fallback@example.test', 'EEV-ALT-31');
        // No seedTeam(): only the reporting line connects them.
        $this->seedManager((int) $emp['employee_id'], (int) $lead['employee_id']);
        $dayId = $this->seedDay((int) $emp['employee_id'], '2026-12-11');
        $sessionId = $this->seedSession($dayId, (int) $emp['employee_id'], '2026-12-11 08:00:00', null);
        $modeId = $this->seedMode($dayId, $sessionId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:06:40');
        $this->freeze('2026-12-11 12:00:00');

        self::assertSame(2, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->get();
        self::assertSame(
            [(int) $emp['user']->getKey(), (int) $lead['user']->getKey()],
            $rows->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );

        // Fallback only: with a real team lead, the reporting-line
        // manager is NOT added to idle recipients.
        $teamed = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp-idle-teamed@example.test', 'EEV-ALT-32');
        $teamLead = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl-idle-teamed@example.test', 'EEV-ALT-33');
        $manager = $this->makeEmployeeUser('Manager', ['attendance.history.view.team'], 'alert-mgr-idle-teamed@example.test', 'EEV-ALT-34');
        $this->seedTeam((int) $teamed['employee_id'], (int) $teamLead['employee_id'], (int) $teamLead['user']->getKey());
        $this->seedManager((int) $teamed['employee_id'], (int) $manager['employee_id']);
        $teamedDayId = $this->seedDay((int) $teamed['employee_id'], '2026-12-11');
        $teamedSessionId = $this->seedSession($teamedDayId, (int) $teamed['employee_id'], '2026-12-11 08:00:00', null);
        $teamedModeId = $this->seedMode($teamedDayId, $teamedSessionId, (int) $teamed['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        $this->seedActivityInterval((int) $teamed['employee_id'], $teamedSessionId, $teamedDayId, $teamedModeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:06:40');

        self::assertSame(2, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $teamed['employee_id']));
        $teamedRows = DB::table('notifications')
            ->where('data->event_key', AttendanceAlertService::EVENT_IDLE)
            ->where('data->employee_id', (int) $teamed['employee_id'])
            ->get();
        self::assertSame(
            [(int) $teamed['user']->getKey(), (int) $teamLead['user']->getKey()],
            $teamedRows->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );
    }

    public function test_split_idle_slices_summing_past_threshold_fire_exactly_one_alert_per_recipient(): void
    {
        // Live bug shape (2026-12-14): the companion checkpoints every
        // heartbeat (~15s) and caps segments at 240s, so a real idle
        // episode arrives as many short slices, none >= 300s alone.
        // 240s + 61s contiguous = 301s (retroactive full-duration rule)
        // must alert employee + TL exactly once via the near-real-time
        // per-employee evaluation the sync/heartbeat paths call.
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp-idle-split@example.test', 'EEV-ALT-20');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl-idle-split@example.test', 'EEV-ALT-21');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
        $dayId = $this->seedDay((int) $emp['employee_id'], '2026-12-11');
        $sessionId = $this->seedSession($dayId, (int) $emp['employee_id'], '2026-12-11 08:00:00', null);
        $modeId = $this->seedMode($dayId, $sessionId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:04:00');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:04:00', '2026-12-11 09:05:01');
        $this->freeze('2026-12-11 09:05:30');

        $created = app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']);

        self::assertSame(2, $created);
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->get();
        self::assertCount(2, $rows);
        self::assertSame(
            [(int) $emp['user']->getKey(), (int) $tl['user']->getKey()],
            $rows->pluck('notifiable_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        );
        foreach ($rows as $row) {
            $data = json_decode($row->data, true);
            self::assertSame(301, (int) $data['idle_seconds']);
            self::assertStringContainsString('5m 01s', $data['body']);
        }

        // Duplicate sync / heartbeat + scheduler all re-evaluate the
        // same episode: still exactly one alert per recipient.
        self::assertSame(0, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_IDLE]);

        // The episode keeps growing (another contiguous slice syncs):
        // no second alert for the same episode.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:05:01', '2026-12-11 09:06:01');
        $this->freeze('2026-12-11 09:06:30');
        self::assertSame(0, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(2, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());
    }

    public function test_split_idle_slices_below_threshold_do_not_alert_until_crossing(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp-idle-below@example.test', 'EEV-ALT-22');
        $dayId = $this->seedDay((int) $emp['employee_id'], '2026-12-11');
        $sessionId = $this->seedSession($dayId, (int) $emp['employee_id'], '2026-12-11 08:00:00', null);
        $modeId = $this->seedMode($dayId, $sessionId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        // 240s + 59s contiguous = 299s: below the 300s threshold.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:04:00');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:04:00', '2026-12-11 09:04:59');
        $this->freeze('2026-12-11 09:05:30');

        self::assertSame(0, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());

        // Exactly 300s is still not idle (retroactive rule: idle only
        // after 301s at the 300s threshold): no alert yet.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:04:59', '2026-12-11 09:05:00');
        self::assertSame(0, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());

        // One more contiguous 1s slice crosses to 301s: now it fires.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:05:00', '2026-12-11 09:05:01');
        self::assertSame(1, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(1, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());
    }

    public function test_idle_slices_separated_by_a_real_gap_are_not_merged_into_one_episode(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp-idle-gap@example.test', 'EEV-ALT-23');
        $dayId = $this->seedDay((int) $emp['employee_id'], '2026-12-11');
        $sessionId = $this->seedSession($dayId, (int) $emp['employee_id'], '2026-12-11 08:00:00', null);
        $modeId = $this->seedMode($dayId, $sessionId, (int) $emp['employee_id'], '2026-12-11 08:00:00', '2026-12-11 12:00:00');
        // Two 200s idle stretches 10 minutes apart: 400s in total, but
        // neither episode reaches the threshold on its own.
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:00:00', '2026-12-11 09:03:20');
        $this->seedActivityInterval((int) $emp['employee_id'], $sessionId, $dayId, $modeId, 'system_idle', '2026-12-11 09:13:20', '2026-12-11 09:16:40');
        $this->freeze('2026-12-11 09:17:00');

        self::assertSame(0, app(AttendanceAlertService::class)->evaluateIdleForEmployee((int) $emp['employee_id']));
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_IDLE)->count());
    }

    // ------------------------------------------------------------------
    // Logout reminders
    // ------------------------------------------------------------------

    public function test_logout_reminder_only_inside_the_window_and_only_to_the_employee(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp5@example.test', 'EEV-ALT-08');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl3@example.test', 'EEV-ALT-09');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
        // Shift ends 18:00 IST = 12:30 UTC; session still open.
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '03:30:00', null);

        // Too early (11:00 UTC, 90 min before end): nothing.
        $this->freeze('2026-12-11 11:00:00');
        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOGOUT_REMINDER]);

        // Inside the window (12:15 UTC, 15 min before end): one reminder, employee only.
        $this->freeze('2026-12-11 12:15:00');
        $created = app(AttendanceAlertService::class)->evaluate();
        self::assertSame(1, $created[AttendanceAlertService::EVENT_LOGOUT_REMINDER]);
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LOGOUT_REMINDER)->get();
        self::assertCount(1, $rows);
        self::assertSame((int) $emp['user']->getKey(), (int) $rows->first()->notifiable_id);
        self::assertStringContainsString('18:00', json_decode($rows->first()->data, true)['body']);

        // Second run in the window: dedupe, one per day.
        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOGOUT_REMINDER]);

        // Past the missed-logout grace (13:45 UTC, end + 75 min): no (new) reminder.
        $this->freeze('2026-12-11 13:45:00');
        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOGOUT_REMINDER]);
        self::assertSame(1, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LOGOUT_REMINDER)->count());
    }

    public function test_clocked_out_employee_gets_no_logout_reminder(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp6@example.test', 'EEV-ALT-10');
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '03:30:00', '12:00:00');
        $this->freeze('2026-12-11 12:15:00');

        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOGOUT_REMINDER]);
    }

    // ------------------------------------------------------------------
    // Low-productivity alerts
    // ------------------------------------------------------------------

    public function test_low_productivity_alerts_employee_and_team_lead_at_day_end(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp7@example.test', 'EEV-ALT-11');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team'], 'alert-tl4@example.test', 'EEV-ALT-12');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $tl['user']->getKey());
        // Completed day 2026-12-10: session 09:00–10:00 UTC, active 600s,
        // idle 3000s. The 3000s idle is a complete episode from its start,
        // so the backfill guard keeps the 300s before it as active: the
        // portal figure is active 600 / idle 3000 = 17% (< 60% minimum).
        // (Before the guard fix the backfill moved 300s active→idle:
        // active 300 / idle 3300 = 8%.)
        $this->seedProductivityDay((int) $emp['employee_id'], '2026-12-10', '09:00:00', '09:10:00', '09:10:00', '10:00:00');
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(2, $created[AttendanceAlertService::EVENT_LOW_PRODUCTIVITY]);
        $rows = DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LOW_PRODUCTIVITY)->get();
        self::assertCount(2, $rows);
        self::assertStringContainsString('17%', json_decode($rows->first()->data, true)['body']);
        self::assertStringContainsString('minimum 60%', json_decode($rows->first()->data, true)['body']);

        $again = app(AttendanceAlertService::class)->evaluate();
        self::assertSame(0, $again[AttendanceAlertService::EVENT_LOW_PRODUCTIVITY]);
    }

    public function test_productivity_above_minimum_and_open_sessions_do_not_alert(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp8@example.test', 'EEV-ALT-13');
        // Above minimum: active 3000s, idle 600s — the 600s idle is a
        // complete episode from its start, so the backfill guard keeps
        // the 300s before it as active: 3000/600 = 83%.
        $this->seedProductivityDay((int) $emp['employee_id'], '2026-12-10', '09:00:00', '09:50:00', '09:50:00', '10:00:00');
        // Open session today (mid-day, incomplete): must never alert.
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '03:30:00', null);
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();

        self::assertSame(0, $created[AttendanceAlertService::EVENT_LOW_PRODUCTIVITY]);
        self::assertSame(0, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LOW_PRODUCTIVITY)->count());
    }

    public function test_productivity_minimum_is_admin_configurable(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp9@example.test', 'EEV-ALT-14');
        $this->seedProductivityDay((int) $emp['employee_id'], '2026-12-10', '09:00:00', '09:10:00', '09:10:00', '10:00:00');
        $this->freeze('2026-12-11 05:00:00');

        self::assertSame(60, app(PolicySettings::class)->notificationsMinProductivityPercent());
        DB::table('system_settings')->insert([
            'setting_key' => 'policy.notifications.min_productivity_percent',
            'category' => 'policy', 'setting_value' => json_encode(['value' => 5]),
            'external_secret_reference' => null, 'description' => 'test',
            'updated_by_user_id' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        self::assertSame(5, app(PolicySettings::class)->notificationsMinProductivityPercent());

        // 8% is above the configured 5% minimum: no alert.
        self::assertSame(0, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOW_PRODUCTIVITY]);

        // Back to the default 60%: the same day alerts.
        DB::table('system_settings')->where('setting_key', 'policy.notifications.min_productivity_percent')->delete();
        self::assertSame(1, app(AttendanceAlertService::class)->evaluate()[AttendanceAlertService::EVENT_LOW_PRODUCTIVITY]);
    }

    // ------------------------------------------------------------------
    // Command, inbox, admin log, email
    // ------------------------------------------------------------------

    public function test_evaluate_command_inbox_filter_and_admin_log(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp10@example.test', 'EEV-ALT-15');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'system.configuration.manage'], 'alert-admin@example.test', 'EEV-ALT-16');
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '04:00:00', '12:00:00');
        $this->freeze('2026-12-11 05:00:00');

        $exitCode = Artisan::call('notifications:evaluate');
        self::assertSame(0, $exitCode);
        $output = Artisan::output();
        self::assertStringContainsString('attendance.late_login: 1 notification(s) created.', $output);
        // Total includes the worker-1 warnings (absent yesterday for
        // both users + missing clock-in for the admin today).
        self::assertStringContainsString('attendance.absent: 2 notification(s) created.', $output);
        self::assertStringContainsString('attendance.missing_clock_in: 1 notification(s) created.', $output);
        self::assertStringContainsString('Total: 4 notification(s) created.', $output);

        // Employee inbox, filtered by event. (The `data` column is a JSON
        // string in the response, so it is decoded here to assert on it.)
        $this->authenticate($emp['user'], 'Employee');
        $inbox = $this->getJson('/api/v1/notifications?event_key=attendance.late_login')
            ->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $payload = json_decode($inbox[0]['data'], true);
        self::assertSame('attendance.late_login', $payload['event_key']);
        self::assertSame((int) $emp['employee_id'], (int) $payload['employee_id']);
        $this->getJson('/api/v1/notifications?event_key=attendance.idle_alert')
            ->assertOk()->assertJsonPath('meta.total', 0);

        // Admin notification log sees the row with trigger + employee + time.
        $this->authenticate($admin['user'], 'Admin');
        $log = $this->getJson('/api/v1/admin/notifications?event_key=attendance.late_login')
            ->assertOk()->assertJsonPath('meta.total', 1)->json('data');
        $logPayload = json_decode($log[0]['data'], true);
        self::assertSame('attendance.late_login', $logPayload['event_key']);
        self::assertSame((int) $emp['employee_id'], (int) $logPayload['employee_id']);
        self::assertSame((int) $emp['user']->getKey(), (int) $log[0]['notifiable_id']);
        self::assertSame('in_app', $log[0]['channel']);
        self::assertNotEmpty($log[0]['created_at']);
        // Late-login + yesterday's absent warning (worker 1 build).
        $this->getJson('/api/v1/admin/notifications?employee_id='.(int) $emp['employee_id'])
            ->assertOk()->assertJsonPath('meta.total', 2);

        // A non-admin cannot open the log.
        $this->authenticate($emp['user'], 'Employee');
        $this->getJson('/api/v1/admin/notifications')->assertForbidden();

        // Admin can configure the four new rules (they are registered events).
        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/admin/notification-rules')->assertOk()
            ->assertJsonFragment(['event_key' => 'attendance.late_login'])
            ->assertJsonFragment(['event_key' => 'attendance.idle_alert'])
            ->assertJsonFragment(['event_key' => 'attendance.logout_reminder'])
            ->assertJsonFragment(['event_key' => 'attendance.low_productivity']);
    }

    public function test_late_login_email_is_queued_and_delivered_via_mail_fake(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.history.view-own'], 'alert-emp11@example.test', 'EEV-ALT-17');
        $this->seedDayWithSession((int) $emp['employee_id'], '2026-12-11', '09:00:00', '18:00:00', 15, '04:00:00', '12:00:00');
        $this->seedRule(AttendanceAlertService::EVENT_LATE_LOGIN, ['in_app', 'email'], true);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'test.invalid',
            'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
            'mail.from.address' => 'test@example.invalid']);
        Mail::fake();
        $this->freeze('2026-12-11 05:00:00');

        $created = app(AttendanceAlertService::class)->evaluate();
        // One recipient → one publish call; it creates two rows (in_app + email).
        self::assertSame(1, $created[AttendanceAlertService::EVENT_LATE_LOGIN]);
        self::assertSame(2, DB::table('notifications')->where('data->event_key', AttendanceAlertService::EVENT_LATE_LOGIN)->count());

        $emailId = DB::table('notifications')->where('channel', 'email')
            ->where('notifiable_id', (int) $emp['user']->getKey())->value('id');
        self::assertNotNull($emailId);
        self::assertSame('pending', DB::table('notifications')->where('id', $emailId)->value('delivery_status'));

        DB::table('notifications')->where('id', $emailId)
            ->update(['next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        (new DeliverNotificationEmail((string) $emailId))->handle(app(NotificationPublisher::class));

        Mail::assertSent(WorkflowNotificationMail::class, 1);
        self::assertSame('delivered', DB::table('notifications')->where('id', $emailId)->value('delivery_status'));
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function makeEmployeeUser(string $roleName, array $permissions, string $email, string $employeeNumber): array
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);

        return ['user' => $user, 'employee_id' => $employeeId];
    }

    private function authenticate(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function seedRule(string $eventKey, array $channels, bool $enabled): void
    {
        DB::table('notification_rules')->insert([
            'code' => 'ADMIN_'.strtoupper(str_replace('.', '_', $eventKey)), 'version' => 1,
            'event_key' => $eventKey, 'channels' => json_encode($channels),
            'recipient_rules' => json_encode(['employee']), 'conditions' => json_encode([]),
            'delay_minutes' => 0, 'enabled' => $enabled, 'status' => 'active',
            'updated_by_user_id' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedShift(string $start, string $end, int $grace): int
    {
        return (int) DB::table('shifts')->insertGetId([
            'code' => 'ALT-SHF-'.strtoupper(Str::random(6)), 'version' => 1, 'name' => 'Alert test shift',
            'start_time' => $start, 'end_time' => $end, 'break_duration_minutes' => 0,
            'arrival_grace_minutes' => $grace, 'departure_grace_minutes' => 0,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedDay(int $employeeId, string $date, ?int $shiftId = null): int
    {
        return (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $employeeId, 'shift_id' => $shiftId, 'office_id' => null,
            'work_date' => $date, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedSession(int $dayId, int $employeeId, string $checkInUtc, ?string $checkOutUtc): int
    {
        return (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $employeeId, 'session_number' => 1,
            'check_in_at_utc' => $checkInUtc, 'check_out_at_utc' => $checkOutUtc,
            'check_in_source' => 'manual_entry', 'check_out_source' => $checkOutUtc === null ? null : 'manual_entry',
            'work_mode' => 'office', 'office_id' => null, 'status' => 'active',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedMode(int $dayId, int $sessionId, int $employeeId, string $start, string $end): int
    {
        return (int) DB::table('attendance_work_mode_intervals')->insertGetId([
            'attendance_day_id' => $dayId, 'attendance_session_id' => $sessionId, 'employee_id' => $employeeId,
            'started_by_user_id' => 1, 'mode' => 'SYSTEM_WORK', 'non_system_category' => null,
            'description' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'ended_by_user_id' => null, 'ended_reason' => 'session_ended',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }

    private function seedDayWithSession(int $employeeId, string $date, string $shiftStart, string $shiftEnd, int $grace, string $checkInUtc, ?string $checkOutUtc): int
    {
        $shiftId = $this->seedShift($shiftStart, $shiftEnd, $grace);
        $dayId = $this->seedDay($employeeId, $date, $shiftId);
        $this->seedSession($dayId, $employeeId, $date.' '.$checkInUtc, $checkOutUtc === null ? null : $date.' '.$checkOutUtc);

        return $dayId;
    }

    private function seedActivityInterval(int $employeeId, int $sessionId, int $dayId, int $modeId, string $state, string $start, string $end): void
    {
        $intervalId = (int) DB::table('desktop_activity_intervals')->insertGetId([
            'desktop_device_id' => 1, 'employee_id' => $employeeId, 'attendance_session_id' => $sessionId,
            'attendance_day_id' => $dayId, 'work_mode_interval_id' => $modeId,
            'offline_lease_id' => (string) Str::uuid(), 'client_event_uuid' => (string) Str::uuid(),
            'activity_state' => $state, 'connectivity_state' => 'connected',
            'client_end_reason' => null, 'started_at_utc' => $start, 'ended_at_utc' => $end,
            'payload_hash' => hash('sha256', $start.$end.$state), 'received_at_utc' => $end,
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

    /** Completed day with one active + one idle interval, for productivity. */
    private function seedProductivityDay(int $employeeId, string $date, string $activeStart, string $activeEnd, string $idleStart, string $idleEnd): void
    {
        $dayId = $this->seedDay($employeeId, $date);
        $sessionId = $this->seedSession($dayId, $employeeId, $date.' '.$activeStart, $date.' '.$idleEnd);
        $modeId = $this->seedMode($dayId, $sessionId, $employeeId, $date.' '.$activeStart, $date.' '.$idleEnd);
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_active', $date.' '.$activeStart, $date.' '.$activeEnd);
        $this->seedActivityInterval($employeeId, $sessionId, $dayId, $modeId, 'system_idle', $date.' '.$idleStart, $date.' '.$idleEnd);
    }

    private function seedTeam(int $employeeId, int $leaderEmployeeId, int $assignedByUserId): int
    {
        $deptId = (int) DB::table('departments')->insertGetId(['code' => 'ALT-DEPT-'.strtoupper(Str::random(6)), 'name' => 'Alert test dept']);
        $officeId = (int) DB::table('offices')->insertGetId(['code' => 'ALT-OFF-'.strtoupper(Str::random(6)), 'name' => 'Alert test office', 'latitude' => 19.076, 'longitude' => 72.8777, 'geofence_radius_meters' => 500]);
        $teamId = (int) DB::table('teams')->insertGetId([
            'department_id' => $deptId, 'office_id' => $officeId, 'code' => 'ALT-TEAM-'.strtoupper(Str::random(6)), 'name' => 'Alert test team', 'status' => 'active',
        ]);
        // Fixed past date: the evaluator runs under a frozen test-now that
        // predates the real wall clock, so "now minus a day" would not be
        // effective yet at evaluation time.
        $now = '2026-12-01 00:00:00';
        foreach ([$employeeId, $leaderEmployeeId] as $memberId) {
            DB::table('team_members')->insert([
                'employee_id' => $memberId, 'team_id' => $teamId, 'membership_type' => 'primary',
                'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
            ]);
        }
        DB::table('team_lead_assignments')->insert([
            'team_id' => $teamId, 'employee_id' => $leaderEmployeeId, 'assigned_by_user_id' => $assignedByUserId,
            'status' => 'active', 'effective_from' => $now, 'effective_to' => null,
        ]);

        return $teamId;
    }

    private function seedManager(int $employeeId, int $managerEmployeeId): void
    {
        DB::table('reporting_relationships')->insert([
            'employee_id' => $employeeId, 'reports_to_employee_id' => $managerEmployeeId,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => '2026-12-01 00:00:00',
            'effective_to' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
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
            $table->boolean('initial_setup_required')->default(false);
            $table->timestamp('temporary_password_expires_at')->nullable();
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
        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->integer('geofence_radius_meters')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('office_id');
            $table->string('code')->unique();
            $table->string('name');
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
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('team_lead_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->integer('version')->default(1);
            $table->string('name')->nullable();
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->integer('break_duration_minutes')->default(0);
            $table->integer('arrival_grace_minutes')->default(0);
            $table->integer('departure_grace_minutes')->default(0);
            $table->timestamps();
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
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('work_date');
            $table->string('work_timezone', 64);
            $table->string('status')->default('open');
            $table->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedSmallInteger('session_number');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->string('check_in_source')->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->string('check_out_source')->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->string('work_mode')->default('office');
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('started_by_user_id');
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('break_type')->default('scheduled');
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
            $table->unsignedBigInteger('started_by_user_id');
            $table->string('mode');
            $table->string('non_system_category')->nullable();
            $table->text('description')->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('ended_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('work_mode_interval_id');
            $table->string('offline_lease_id');
            $table->string('client_event_uuid');
            $table->string('activity_state');
            $table->string('connectivity_state')->default('unknown');
            $table->string('client_end_reason', 64)->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->string('payload_hash', 64);
            $table->dateTime('received_at_utc', 6);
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
            $table->timestamps();
        });
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('status')->default('requested');
            $table->integer('approved_minutes')->nullable();
            $table->integer('requested_minutes')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 255);
            $table->string('notifiable_type', 255);
            $table->unsignedBigInteger('notifiable_id');
            $table->json('data');
            $table->dateTime('read_at')->nullable();
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->string('category', 64)->nullable();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel', 16)->default('in_app');
            $table->string('delivery_status', 16)->default('delivered');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->timestamps(6);
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->unsignedSmallInteger('version');
            $table->string('event_key', 100);
            $table->json('channels');
            $table->json('recipient_rules');
            $table->json('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('enabled')->default(false);
            $table->string('status')->default('draft');
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps(6);
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key', 100);
            $table->string('channel', 16);
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestamps(6);
        });
    }
}
