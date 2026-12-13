<?php

namespace Tests\Unit;

use App\Services\Attendance\WorkModeSummaryCalculator;

use PHPUnit\Framework\TestCase;

/**
 * Productive Hours (spec §3, audit #12) + system-lock estimate (#8) +
 * manual idle adjustment (#26) on WorkModeSummaryCalculator::calculateActivity.
 *
 * Worked example from the live verification (11 Dec 2026, emp-activity):
 * gross 2167s, active 1800s, idle 361s, unknown 6s as STORED — and, since
 * the backfill-guard fix (Dec 2026, spec-gaps §1 FLAG), as COUNTED too:
 * the 361s idle interval is a complete episode recorded from its start
 * (the desktop backdated it to the last input), so the remote threshold
 * backfill (52e98d0) must NOT project another 300s of no-input time
 * before the 18:51:07 idle start. Spec formula:
 * Login − Idle − Break = 2167 − 361 − 0 = 1806s productive.
 * Strict verified: 2167 − 361 − 0 − 6 = 1800s.
 * (Before the fix the summary reported active 1500s / idle 661s /
 * productive 1506s for this same stored data — the double-count.)
 */
class ProductiveHoursCalculatorTest extends TestCase
{
    private WorkModeSummaryCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new WorkModeSummaryCalculator;
    }

    public function test_live_numbers_yield_named_productive_hours_and_verified_seconds(): void
    {
        // Session 18:21:07–18:57:14 UTC = 2167s gross. Active 1800s, idle
        // 361s, last 6s uncovered (unknown). No break, no schedule.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:57:14Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:57:14Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:51:07Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T18:51:07Z', 'ended_at_utc' => '2026-12-11T18:57:08Z'],
            ],
            null,
            null,
            0,
        );

        self::assertSame(2167, $result['gross_recorded_seconds']);
        self::assertSame(1800, $result['system_active_seconds']);
        self::assertSame(361, $result['system_idle_seconds']);
        self::assertSame(6, $result['unknown_or_unverified_seconds']);
        self::assertSame(0, $result['break_seconds']);
        // Spec formula, literally: 2167 − 361 − 0 = 1806. The 361s idle
        // is a complete episode from its start, so the backfill guard
        // keeps [18:46:07,18:51:07] as active instead of projecting it.
        self::assertSame(1806, $result['productive_hours_seconds']);
        self::assertSame('00:30', $result['productive_hours']);
        // Strict: unverified seconds are NOT productive: 1806 − 6 = 1800.
        self::assertSame(1800, $result['verified_productive_seconds']);
        self::assertSame(0, $result['idle_adjustment_seconds']);
        self::assertSame(0, $result['system_lock_seconds']);
        // Books reconcile: gross = active + idle + unknown + break.
        self::assertSame(2167, $result['system_active_seconds'] + $result['system_idle_seconds']
            + $result['unknown_or_unverified_seconds'] + $result['break_seconds']);
    }

    public function test_formula_with_break_and_unknown(): void
    {
        // Gross 2167s, break 600s, idle 300s stored (a complete episode
        // from its start, so the backfill guard keeps the 300s before the
        // 09:30:57 idle start as active), unknown 10s → active 1257s.
        // Productive = 2167 − 600 − 300 = 1267; verified = 1267 − 10 = 1257.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:36:07Z']],
            [['started_at_utc' => '2026-12-11T09:10:00Z', 'ended_at_utc' => '2026-12-11T09:20:00Z']],
            [
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:10:00Z'],
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T09:20:00Z', 'ended_at_utc' => '2026-12-11T09:36:07Z'],
            ],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:10:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T09:20:00Z', 'ended_at_utc' => '2026-12-11T09:30:57Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T09:30:57Z', 'ended_at_utc' => '2026-12-11T09:35:57Z'],
            ],
            null,
            null,
            0,
        );

        self::assertSame(2167, $result['gross_recorded_seconds']);
        self::assertSame(600, $result['break_seconds']);
        self::assertSame(1257, $result['system_active_seconds']);
        self::assertSame(300, $result['system_idle_seconds']);
        self::assertSame(10, $result['unknown_or_unverified_seconds']);
        self::assertSame(1267, $result['productive_hours_seconds']);
        self::assertSame('00:21', $result['productive_hours']);
        self::assertSame(1257, $result['verified_productive_seconds']);
    }

    public function test_system_lock_gap_after_lock_ended_interval_is_surfaced(): void
    {
        // Active 09:00–09:10 ends with screen_locked; next interval starts
        // 09:15 (desktop resumed on unlock) → 300s locked, still unknown.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:20:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:20:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'client_end_reason' => 'screen_locked', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T09:10:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'client_end_reason' => 'interval_closed', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T09:15:00Z', 'ended_at_utc' => '2026-12-11T09:20:00Z'],
            ],
            null,
            null,
            0,
        );

        self::assertSame(300, $result['system_lock_seconds']);
        self::assertSame(900, $result['system_active_seconds']);
        self::assertSame(300, $result['unknown_or_unverified_seconds']);
        // Lock is informational only: it does not change any bucket.
        self::assertSame(1200, $result['productive_hours_seconds']);
    }

    public function test_idle_adjustment_moves_seconds_between_idle_and_unknown(): void
    {
        $base = [
            [['started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:57:14Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:57:14Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T18:21:07Z', 'ended_at_utc' => '2026-12-11T18:51:07Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-11T18:51:07Z', 'ended_at_utc' => '2026-12-11T18:57:08Z'],
            ],
            null, null, 0,
        ];

        // Admin adds 60s idle, but only 6s of unknown exist → clamped to +6.
        // Merged signature: 8th arg is the idle threshold, 9th is the adjustment.
        // Raw idle is 361s (stored; the backfill guard keeps the 300s
        // window before the idle start as active).
        $added = $this->calculator->calculateActivity(...[...$base, 300, 60]);
        self::assertSame(6, $added['idle_adjustment_seconds']);
        self::assertSame(367, $added['system_idle_seconds']);
        self::assertSame(361, $added['system_idle_seconds_before_adjustment']);
        self::assertSame(0, $added['unknown_or_unverified_seconds']);
        self::assertSame(1800, $added['productive_hours_seconds']);
        self::assertSame(1800, $added['verified_productive_seconds']);

        // Admin removes 61s idle → idle 300, unknown 67.
        $removed = $this->calculator->calculateActivity(...[...$base, 300, -61]);
        self::assertSame(-61, $removed['idle_adjustment_seconds']);
        self::assertSame(300, $removed['system_idle_seconds']);
        self::assertSame(67, $removed['unknown_or_unverified_seconds']);
        self::assertSame(1867, $removed['productive_hours_seconds']);
        self::assertSame(1800, $removed['verified_productive_seconds']);
    }

    public function test_legacy_calculate_still_reports_null_verified_productivity(): void
    {
        // The legacy path has no desktop activity input, so idle is unknown
        // and verified_productive_seconds stays null by design; the live
        // path is calculateActivity()->verified_productive_seconds.
        $result = $this->calculator->calculate(
            [['started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-11T09:00:00Z', 'ended_at_utc' => '2026-12-11T10:00:00Z']],
        );

        self::assertNull($result['verified_productivity_seconds']);
        self::assertSame(3600, $result['recorded_work_seconds']);
    }
}
