<?php

namespace Tests\Unit;

use App\Services\Attendance\WorkModeSummaryCalculator;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Approved idle exclusions (Dec 2026, PDF §8): an approved idle window is
 * removed from counted idle and from the productivity deduction, into its
 * own `approved_excluded_idle_seconds` bucket — never silently as active.
 * These tests pin the exact seconds, including the composition with the
 * retroactive backfill (exclusion applies to the summary's own idle
 * segments, backfill-projected seconds included) and with the manual idle
 * adjustment (exclusion applies after the adjustment, clamped).
 */
class IdleExclusionCalculatorTest extends TestCase
{
    private WorkModeSummaryCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new WorkModeSummaryCalculator;
    }

    public function test_301s_episode_stays_full_301s_idle_without_an_exclusion(): void
    {
        $result = $this->episode301();

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(301, $result['system_idle_seconds']);
        self::assertSame(0, $result['approved_excluded_idle_seconds']);
        self::assertSame(301, $result['gross_idle_seconds']);
        self::assertSame(3299, $result['productive_hours_seconds']);
        self::assertSame(0, $result['productivity_percent']);
        self::assertSame([], $result['idle_exclusion_breakdown']);
    }

    public function test_fully_excluding_the_301s_episode_removes_it_from_idle_and_productivity(): void
    {
        $result = $this->episode301([[
            'id' => 7,
            'started_at_utc' => '2026-12-01T09:00:00Z',
            'ended_at_utc' => '2026-12-01T09:05:01Z',
        ]]);

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(0, $result['system_idle_seconds']);
        self::assertSame(301, $result['approved_excluded_idle_seconds']);
        self::assertSame(301, $result['gross_idle_seconds']);
        self::assertSame(3600, $result['productive_hours_seconds']);
        self::assertNull($result['productivity_percent']);
        self::assertSame([['id' => 7, 'seconds' => 301]], $result['idle_exclusion_breakdown']);
        // Observed telemetry is untouched: the exclusion is a reporting
        // decision, not a rewrite of what the desktop recorded.
        self::assertSame(301, $result['observed_system_idle_seconds']);
    }

    public function test_partial_exclusion_splits_idle_and_reconciles_gross(): void
    {
        // Session 09:00–10:00; active 120s, stored idle 600s (09:02–09:12,
        // no backfill: the idle start is under one threshold inside the
        // session), active 2880s. Exclude the first 300s of the idle.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:02:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:12:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:12:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z'],
            ],
            null, null, 0, 300, 0,
            [['id' => 11, 'started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:07:00Z']],
        );

        self::assertSame(3000, $result['system_active_seconds']);
        self::assertSame(300, $result['system_idle_seconds']);
        self::assertSame(300, $result['approved_excluded_idle_seconds']);
        self::assertSame(600, $result['gross_idle_seconds']);
        self::assertSame(3300, $result['productive_hours_seconds']);
        self::assertSame(91, $result['productivity_percent']);
        self::assertSame([['id' => 11, 'seconds' => 300]], $result['idle_exclusion_breakdown']);
        self::assertSame(600, $result['observed_system_idle_seconds']);
        // Reconciliation: gross = active + counted idle + excluded idle +
        // offline + non-system + unknown + break.
        self::assertSame(3600, $result['system_active_seconds'] + $result['system_idle_seconds']
            + $result['approved_excluded_idle_seconds'] + $result['offline_seconds']
            + $result['declared_non_system_seconds'] + $result['unknown_or_unverified_seconds']
            + $result['break_seconds']);
    }

    public function test_microsecond_exclusion_window_excludes_the_full_300s(): void
    {
        // Regression (Dec 2026, data-accuracy audit): the stored exclusion
        // window 16:49:19.997189–16:54:19.997189 is exactly 300.000s, but
        // WorkModeService formatted it with toIso8601String(), which drops
        // the fraction — the calculator then saw a 299.002811s overlap and
        // excluded only 299s. Windows must arrive microsecond-precise.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-12T16:40:00Z', 'ended_at_utc' => '2026-12-12T17:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-12T16:40:00Z', 'ended_at_utc' => '2026-12-12T17:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-12T16:40:00Z', 'ended_at_utc' => '2026-12-12T16:49:19.997189Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-12T16:49:19.997189Z', 'ended_at_utc' => '2026-12-12T16:54:19.997189Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-12T16:54:19.997189Z', 'ended_at_utc' => '2026-12-12T17:00:00Z'],
            ],
            null, null, 0, 300, 0,
            [['id' => 1, 'started_at_utc' => '2026-12-12T16:49:19.997189Z', 'ended_at_utc' => '2026-12-12T16:54:19.997189Z']],
        );

        self::assertSame(300, $result['approved_excluded_idle_seconds']);
        self::assertSame([['id' => 1, 'seconds' => 300]], $result['idle_exclusion_breakdown']);
        self::assertSame(0, $result['system_idle_seconds']);
        self::assertSame(300, $result['gross_idle_seconds']);
        self::assertSame(300, $result['observed_system_idle_seconds']);
    }

    public function test_exclusion_window_outside_idle_is_a_noop(): void
    {
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:02:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:12:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:12:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z'],
            ],
            null, null, 0, 300, 0,
            [['id' => 12, 'started_at_utc' => '2026-12-01T09:40:00Z', 'ended_at_utc' => '2026-12-01T09:50:00Z']],
        );

        self::assertSame(600, $result['system_idle_seconds']);
        self::assertSame(0, $result['approved_excluded_idle_seconds']);
        self::assertSame([], $result['idle_exclusion_breakdown']);
    }

    public function test_exclusion_composes_with_backfill_on_reclassified_shaped_data(): void
    {
        // probe-backfill.php shape: stored active 300s + stored idle 300s.
        // Backfill-guard fix (Dec 2026, spec-gaps §1 FLAG): the summary
        // no longer backfills the 300s no-input window over the genuinely
        // active 300s, so it reports active 300 / idle 300 (not 0 / 600).
        // Excluding the whole episode removes what the summary reports
        // (300s) — the exclusion composes with the corrected summary.
        $activity = [
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'classification_changed'],
            ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z'],
        ];
        $before = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            $activity, null, null, 0, 300,
        );
        self::assertSame(300, $before['system_active_seconds']);
        self::assertSame(300, $before['system_idle_seconds']);
        self::assertSame(300, $before['backfill_guarded_seconds']);

        $after = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            $activity, null, null, 0, 300, 0,
            [['id' => 21, 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
        );
        self::assertSame(0, $after['system_idle_seconds']);
        self::assertSame(300, $after['approved_excluded_idle_seconds']);
        self::assertSame(300, $after['gross_idle_seconds']);
        self::assertSame(600, $after['productive_hours_seconds']);
        self::assertSame([['id' => 21, 'seconds' => 300]], $after['idle_exclusion_breakdown']);
    }

    public function test_exclusion_applies_after_the_manual_idle_adjustment(): void
    {
        // Active 120s, stored idle 600s, then 2880s with no telemetry
        // (unknown). A +120s manual adjustment moves 120s unknown → idle
        // (effective idle 720s); excluding 300s of the stored idle then
        // leaves counted idle 420s and excluded 300s.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:02:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:12:00Z'],
            ],
            null, null, 0, 300, 120,
            [['id' => 31, 'started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:07:00Z']],
        );

        self::assertSame(120, $result['idle_adjustment_seconds']);
        self::assertSame(420, $result['system_idle_seconds']);
        self::assertSame(300, $result['approved_excluded_idle_seconds']);
        self::assertSame(720, $result['gross_idle_seconds']);
        self::assertSame(2760, $result['unknown_or_unverified_seconds']);
        self::assertSame(3180, $result['productive_hours_seconds']);
        self::assertSame(3600, $result['system_active_seconds'] + $result['system_idle_seconds']
            + $result['approved_excluded_idle_seconds'] + $result['offline_seconds']
            + $result['declared_non_system_seconds'] + $result['unknown_or_unverified_seconds']
            + $result['break_seconds']);
    }

    public function test_invalid_exclusion_window_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->episode301([[
            'id' => 99,
            'started_at_utc' => '2026-12-01T09:05:01Z',
            'ended_at_utc' => '2026-12-01T09:00:00Z',
        ]]);
    }

    /** @param list<array{id?: int, started_at_utc: string, ended_at_utc: string}> $exclusions */
    private function episode301(array $exclusions = []): array
    {
        return $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:01Z'],
            ],
            null, null, 0, 300, 0, $exclusions,
        );
    }
}
