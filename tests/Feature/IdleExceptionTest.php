<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * Idle exceptions + approved idle exclusions (Dec 2026, PDF §8):
 * raise → TL/Admin approve/reject with reason → approved idle is excluded
 * from counted idle and from the productivity deduction (own bucket, never
 * silently active), with the admin idle report reconciling
 * gross idle = counted idle + excluded idle — on a minimal SQLite schema.
 */
class IdleExceptionTest extends TestCase
{
    use IdleExceptionFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    // ------------------------------------------------------------------
    // Monthly analytics (#13c) + weekly score (#13b)
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Idle exceptions + approved exclusions (PDF §8, group 2)
    // ------------------------------------------------------------------

    public function test_employee_raise_and_tl_approval_excludes_idle_from_summary_and_monthly(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp@example.test', 'EEV-IDLE-01');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team', 'attendance.corrections.review.team'], 'idle-tl@example.test', 'EEV-IDLE-02');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin@example.test', 'EEV-IDLE-03');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');

        // Before: 600s counted idle (09:02–09:12), productive 3000s, 83%.
        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_active_seconds', 3000)
            ->assertJsonPath('data.activity.system_idle_seconds', 600)
            ->assertJsonPath('data.activity.approved_excluded_idle_seconds', 0)
            ->assertJsonPath('data.activity.gross_idle_seconds', 600)
            ->assertJsonPath('data.activity.productive_hours_seconds', 3000)
            ->assertJsonPath('data.activity.productivity_percent', 83)
            ->assertJsonPath('data.idle_exclusions', []);

        // Employee raises an exception for the whole idle interval.
        $this->authenticate($emp['user'], 'Employee');
        $raise = $this->postJson('/api/v1/attendance/idle-exceptions', [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
            'reason' => 'Was on a client call, the laptop was idle by design.',
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.employee_id', (int) $emp['employee_id']);
        $exceptionId = (int) $raise->json('data.id');
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_exception.raised')->count());
        self::assertSame(0, DB::table('idle_session_exclusions')->count());

        // Team Leader approves with a reason.
        $this->authenticate($tl['user'], 'Team Leader');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'approved',
            'decision_reason' => 'Verified against the client call log.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_exception.approved')->count());
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_exclusion.created')->count());
        self::assertSame(1, DB::table('idle_session_exclusions')->count());

        // After: the whole 600s idle interval is approved-excluded, so
        // counted idle is 0, excluded 600s, gross still 600s,
        // productive 3600s, productivity 100% — and the report reconciles.
        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_active_seconds', 3000)
            ->assertJsonPath('data.activity.system_idle_seconds', 0)
            ->assertJsonPath('data.activity.approved_excluded_idle_seconds', 600)
            ->assertJsonPath('data.activity.gross_idle_seconds', 600)
            ->assertJsonPath('data.activity.productive_hours_seconds', 3600)
            ->assertJsonPath('data.activity.productivity_percent', 100)
            ->assertJsonPath('data.idle_exclusions.0.applied_seconds', 600)
            ->assertJsonPath('data.idle_exclusions.0.reason', 'Verified against the client call log.');
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/idle-exclusions')
            ->assertOk()
            ->assertJsonPath('data.system_idle_seconds', 0)
            ->assertJsonPath('data.approved_excluded_idle_seconds', 600)
            ->assertJsonPath('data.gross_idle_seconds', 600)
            ->assertJsonPath('data.productivity_percent', 100)
            ->assertJsonCount(1, 'data.idle_exclusions');

        // Monthly analytics reads the same counted idle: 0s, 100%.
        $this->getJson('/api/v1/analytics/monthly?month=2026-12&employee_id='.$emp['employee_id'])
            ->assertOk()
            ->assertJsonPath('data.totals.idle_seconds', 0)
            ->assertJsonPath('data.totals.productive_seconds', 3600)
            ->assertJsonPath('data.totals.productivity_percent', 100);
    }

    public function test_rejected_exception_leaves_idle_counted(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp2@example.test', 'EEV-IDLE-11');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team', 'attendance.corrections.review.team'], 'idle-tl2@example.test', 'EEV-IDLE-12');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin2@example.test', 'EEV-IDLE-13');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');

        $this->authenticate($emp['user'], 'Employee');
        $exceptionId = (int) $this->postJson('/api/v1/attendance/idle-exceptions', [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
            'reason' => 'Was in a meeting, idle should not count.',
        ])->assertCreated()->json('data.id');

        $this->authenticate($tl['user'], 'Team Leader');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'rejected',
            'decision_reason' => 'No meeting on the calendar for that window.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_exception.rejected')->count());
        self::assertSame(0, DB::table('idle_session_exclusions')->count());

        $this->authenticate($admin['user'], 'Admin');
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_idle_seconds', 600)
            ->assertJsonPath('data.activity.approved_excluded_idle_seconds', 0)
            ->assertJsonPath('data.activity.productivity_percent', 83);
    }

    public function test_decide_requires_reason_and_wrong_roles_are_denied(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp3@example.test', 'EEV-IDLE-21');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team', 'attendance.corrections.review.team'], 'idle-tl3@example.test', 'EEV-IDLE-22');
        $other = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-other@example.test', 'EEV-IDLE-23');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin3@example.test', 'EEV-IDLE-24');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');

        // Raising without a reason is a 422; a window with no recorded idle is a 422.
        $this->authenticate($emp['user'], 'Employee');
        $this->postJson('/api/v1/attendance/idle-exceptions', [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
        ])->assertStatus(422);
        $this->postJson('/api/v1/attendance/idle-exceptions', [
            'started_at_utc' => '2026-12-11T02:00:00Z',
            'ended_at_utc' => '2026-12-11T02:10:00Z',
            'reason' => 'No idle was recorded here.',
        ])->assertStatus(422);
        $exceptionId = (int) $this->postJson('/api/v1/attendance/idle-exceptions', [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
            'reason' => 'Was on a client call.',
        ])->assertCreated()->json('data.id');

        // Deciding without a decision reason is a 422.
        $this->authenticate($tl['user'], 'Team Leader');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'approved',
        ])->assertStatus(422);

        // The employee cannot decide their own exception, and an unrelated
        // employee cannot decide it either (403 both).
        $this->authenticate($emp['user'], 'Employee');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'approved', 'decision_reason' => 'Self-approval attempt.',
        ])->assertForbidden();
        $this->authenticate($other['user'], 'Employee');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'approved', 'decision_reason' => 'Outsider approval attempt.',
        ])->assertForbidden();

        // A decided exception cannot be decided again (409).
        $this->authenticate($tl['user'], 'Team Leader');
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'approved', 'decision_reason' => 'Verified.',
        ])->assertOk();
        $this->postJson('/api/v1/attendance/idle-exceptions/'.$exceptionId.'/decision', [
            'decision' => 'rejected', 'decision_reason' => 'Second decision attempt.',
        ])->assertStatus(409);
    }

    public function test_admin_direct_exclusion_and_revoke_restore_the_idle(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp4@example.test', 'EEV-IDLE-31');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team', 'attendance.corrections.review.team'], 'idle-tl4@example.test', 'EEV-IDLE-32');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin4@example.test', 'EEV-IDLE-33');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');

        // Direct exclusion needs a reason (422) and an idle interval (422 for an active one).
        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
        ])->assertStatus(422);
        $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'desktop_activity_interval_id' => $seeded['active_interval_id'],
            'reason' => 'Active time cannot be excluded.',
        ])->assertStatus(422);

        $exclusionId = (int) $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'started_at_utc' => '2026-12-11T09:02:00Z',
            'ended_at_utc' => '2026-12-11T09:07:00Z',
            'reason' => 'Approved: team stand-up, laptop idle.',
        ])->assertCreated()->assertJsonPath('data.idle_exception_id', null)->json('data.id');
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_idle_seconds', 300)
            ->assertJsonPath('data.activity.approved_excluded_idle_seconds', 300);

        // An overlapping exclusion is rejected (422).
        $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'started_at_utc' => '2026-12-11T09:05:00Z',
            'ended_at_utc' => '2026-12-11T09:09:00Z',
            'reason' => 'Overlapping window.',
        ])->assertStatus(422);

        // Revoke restores the idle; a second revoke is a 409.
        $this->postJson('/api/v1/admin/attendance/idle-exclusions/'.$exclusionId.'/revoke', [
            'reason' => 'Wrong window, re-checking.',
        ])->assertOk()->assertJsonPath('data.revoked_at_utc', fn ($value) => $value !== null);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'attendance.idle_exclusion.revoked')->count());
        $this->getJson('/api/v1/attendance/employees/'.$emp['employee_id'].'/days/2026-12-11/work-mode-summary')
            ->assertOk()
            ->assertJsonPath('data.activity.system_idle_seconds', 600)
            ->assertJsonPath('data.activity.approved_excluded_idle_seconds', 0);
        $this->postJson('/api/v1/admin/attendance/idle-exclusions/'.$exclusionId.'/revoke', [
            'reason' => 'Second revoke attempt.',
        ])->assertStatus(409);
    }

    public function test_direct_exclusion_window_fully_inside_a_break_is_rejected(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp6@example.test', 'EEV-IDLE-51');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin6@example.test', 'EEV-IDLE-52');
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');
        // Break 09:00–09:10 covers the 09:06–09:09 window entirely; the
        // window still overlaps the recorded idle interval 09:02–09:12,
        // but the break wins in the summary, so counted idle is 0 there.
        DB::table('attendance_break_sessions')->insert([
            'attendance_day_id' => $seeded['day_id'],
            'attendance_session_id' => $seeded['session_id'],
            'employee_id' => (int) $emp['employee_id'],
            'started_by_user_id' => 1,
            'ended_by_user_id' => 1,
            'break_type' => 'scheduled',
            'started_at_utc' => '2026-12-11 09:00:00',
            'ended_at_utc' => '2026-12-11 09:10:00',
            'status' => 'ended',
        ]);

        $this->authenticate($admin['user'], 'Admin');
        $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'started_at_utc' => '2026-12-11T09:06:00Z',
            'ended_at_utc' => '2026-12-11T09:09:00Z',
            'reason' => 'Window inside a break.',
        ])->assertStatus(422);
        self::assertSame(0, DB::table('idle_session_exclusions')->count());

        // A window that sticks out of the break still has counted idle
        // (09:10–09:11) and is accepted.
        $this->postJson('/api/v1/admin/attendance/idle-exclusions', [
            'employee_id' => (int) $emp['employee_id'],
            'started_at_utc' => '2026-12-11T09:08:00Z',
            'ended_at_utc' => '2026-12-11T09:11:00Z',
            'reason' => 'Partly outside the break.',
        ])->assertCreated();
    }

    public function test_employee_lists_own_exceptions_and_tl_sees_review_queue(): void
    {
        $emp = $this->makeEmployeeUser('Employee', ['attendance.corrections.manage-own', 'attendance.history.view-own'], 'idle-emp5@example.test', 'EEV-IDLE-41');
        $tl = $this->makeEmployeeUser('Team Leader', ['attendance.history.view.team', 'attendance.corrections.review.team'], 'idle-tl5@example.test', 'EEV-IDLE-42');
        $admin = $this->makeEmployeeUser('Admin', ['attendance.history.view.all', 'attendance.corrections.review.all'], 'idle-admin5@example.test', 'EEV-IDLE-43');
        $this->seedTeam((int) $emp['employee_id'], (int) $tl['employee_id'], (int) $admin['user']->getKey());
        $seeded = $this->seedIdleDay((int) $emp['employee_id'], '2026-12-11');

        $this->authenticate($emp['user'], 'Employee');
        $this->postJson('/api/v1/attendance/idle-exceptions', [
            'desktop_activity_interval_id' => $seeded['idle_interval_id'],
            'reason' => 'Was on a client call.',
        ])->assertCreated();
        $this->getJson('/api/v1/attendance/me/idle-exceptions')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'pending');

        $this->authenticate($tl['user'], 'Team Leader');
        $this->getJson('/api/v1/attendance/idle-exceptions/review-queue')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.employee_name', $emp['user']->name)
            ->assertJsonPath('data.0.employee_number', 'EEV-IDLE-41');
        $this->getJson('/api/v1/attendance/idle-exceptions/review-queue?status=approved')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * Idle day: session 09:00–10:00 UTC, SYSTEM_WORK throughout;
     * active 09:00–09:02 (120s), idle 09:02–09:12 (600s), active
     * 09:12–10:00 (2880s). The idle starts under one threshold into the
     * session, so no retroactive backfill applies and the stored idle is
     * exactly 600s.
     *
     * @return array{day_id: int, session_id: int, idle_interval_id: int, active_interval_id: int}
     */








    /**
     * Live-verification day (11 Dec 2026, emp-activity): session 18:21:07–
     * 18:57:14 UTC (2167s), STORED active 1800s, idle 361s, unknown 6s,
     * break 0. Summary/analytics expectations use the MERGED backfilled
     * values (active 1500s, idle 661s) — see the notes on the tests above.
     */


    /** Lock day: active 09:00–09:10 ends screen_locked, resumes 09:15–09:20. */







}
