<?php

namespace Tests\Unit;

use App\Services\Attendance\WorkModeSummaryCalculator;
use Tests\TestCase;

/**
 * Backfill double-count fix (Dec 2026, spec-gaps §1 FLAG).
 *
 * The bug: stored active [09:00,09:05] + idle [09:05,09:10] (the desktop
 * already backdated idle to the last input; truth 300 active / 300 idle)
 * computed as active 0 / idle 600, because the remote backfill (52e98d0)
 * projected the 300s no-input window backwards over genuinely active time.
 * The remote backfill is correct for threshold-crossing-shaped data (old
 * desktop / skipped sync: only a sliver of idle recorded) and its tests
 * pin that shape — those tests are NOT touched here and must keep passing.
 *
 * The discriminator (see WorkModeSummaryCalculator::isBackdatedIdleShape):
 * (1) the persisted `reclassified_from_active` flag the sync service sets
 * when the desktop re-sends an interval under `reclassifications`;
 * (2) a stored idle interval already spanning a full threshold from its
 * start; (3) a contiguous active sibling ending exactly at the idle start
 * with a routine checkpoint reason (desktop split / unsynced flip).
 * Deliberately NOT a signal: `client_end_reason` =
 * 'classification_changed' on the preceding active interval — the old
 * engine ends its pre-idle interval that way too (remote checkpoint test).
 */
class WorkModeSummaryBackfillFixTest extends TestCase
{
    private WorkModeSummaryCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new WorkModeSummaryCalculator;
    }

    public function test_reclassified_shape_counts_300_active_300_idle(): void
    {
        // probe-backfill.php shape (a): stored active 300s + stored idle
        // 300s, desktop already backdated idle to the last input.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'classification_changed'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(300, $result['system_active_seconds']);
        self::assertSame(300, $result['system_idle_seconds']);
        self::assertSame(300, $result['observed_system_active_seconds']);
        self::assertSame(300, $result['observed_system_idle_seconds']);
        self::assertSame(300, $result['backfill_guarded_seconds']);
        self::assertSame(50, $result['productivity_percent']);
        self::assertSame(300, $result['productive_hours_seconds']);
    }

    public function test_flagged_reclassified_slices_do_not_backfill(): void
    {
        // Realistic current-desktop episode: last input 09:05:00, idle
        // detected 09:10:00, resume 09:10:30. Checkpoint-sliced active
        // until 09:05:00, flipped idle slices 09:05:00–09:09:58 (flagged —
        // arrived under `reclassifications`), fresh idle 09:09:58–09:10:30.
        // Truth: active 296s (three checkpoint slices: 100 + 98 + 98),
        // idle 326s (100 + 98 + 96 flipped + 32 fresh), unknown 38s
        // (4s of checkpoint gaps + 30s session tail after resume).
        // Without the flag the backfill would project [09:00,09:05] as
        // idle (counted active 0, idle 622).
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:11:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:11:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:01:40Z', 'client_end_reason' => 'heartbeat_checkpoint'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:01:42Z', 'ended_at_utc' => '2026-12-01T09:03:20Z', 'client_end_reason' => 'authorization_renewal_checkpoint'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:03:22Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'synchronization_checkpoint'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:06:40Z', 'client_end_reason' => 'heartbeat_checkpoint', 'reclassified_from_active' => true],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:06:42Z', 'ended_at_utc' => '2026-12-01T09:08:20Z', 'client_end_reason' => 'heartbeat_checkpoint', 'reclassified_from_active' => true],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:08:22Z', 'ended_at_utc' => '2026-12-01T09:09:58Z', 'client_end_reason' => 'heartbeat_checkpoint', 'reclassified_from_active' => true],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:09:58Z', 'ended_at_utc' => '2026-12-01T09:10:30Z', 'client_end_reason' => 'classification_changed'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(296, $result['system_active_seconds']);
        self::assertSame(326, $result['system_idle_seconds']);
        self::assertSame(296, $result['observed_system_active_seconds']);
        self::assertSame(330, $result['observed_system_idle_seconds']);
        self::assertSame(296, $result['backfill_guarded_seconds']);
        // The 2s + 2s checkpoint gaps inside the projected window stay
        // unverified (no telemetry covers them), plus the 30s session
        // tail after the 09:10:30 resume.
        self::assertSame(38, $result['unknown_or_unverified_seconds']);
    }

    public function test_split_idle_part_does_not_backfill(): void
    {
        // Desktop split an unsynced active interval at the last input
        // 09:05:00: active sibling [09:00,09:05] keeps its checkpoint end
        // reason, idle part [09:05,09:05:30] arrives as a fresh interval
        // (no flag — it has a fresh sync_id). The checkpoint-ended
        // sibling marks the idle start as a last input, not a crossing.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'synchronization_checkpoint'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:30Z', 'client_end_reason' => 'synchronization_checkpoint'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(300, $result['system_active_seconds']);
        self::assertSame(30, $result['system_idle_seconds']);
        self::assertSame(300, $result['backfill_guarded_seconds']);
    }

    public function test_threshold_crossing_shape_still_backfills(): void
    {
        // Remote test 5 shape, unchanged: idle starts at the crossing and
        // only 1s was recorded — the backfill recovers the 300s window.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:01Z'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(301, $result['system_idle_seconds']);
        self::assertSame(0, $result['observed_system_active_seconds']);
        self::assertSame(301, $result['observed_system_idle_seconds']);
        self::assertSame(0, $result['backfill_guarded_seconds']);
    }

    public function test_threshold_crossing_with_checkpoint_gaps_still_backfills(): void
    {
        // Remote checkpoint-gap shape, unchanged: the last active slice
        // ends 'classification_changed' and the idle slice is 1s — the
        // backfill still applies (idle 297 after the 4s of checkpoint
        // gaps, observed 301).
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:01:40Z', 'client_end_reason' => 'heartbeat_checkpoint'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:01:42Z', 'ended_at_utc' => '2026-12-01T09:03:20Z', 'client_end_reason' => 'authorization_renewal_checkpoint'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:03:22Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'classification_changed'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:01Z'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(297, $result['system_idle_seconds']);
        self::assertSame(301, $result['observed_system_idle_seconds']);
        self::assertSame(0, $result['backfill_guarded_seconds']);
    }

    public function test_uncountable_reclassified_shape_keeps_remote_observed_projection(): void
    {
        // Same probe shape but nothing is countable (no shift assigned):
        // the counted buckets are 0 either way, and observed_* keeps the
        // legacy backfill projection verbatim — the remote 9aad133 test
        // pins observed idle 600 / unverified 600 for exactly this input.
        $result = $this->calculator->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => false,
                    'policy_count_reason' => 'NO_SHIFT_ASSIGNED',
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => false,
                    'policy_count_reason' => 'NO_SHIFT_ASSIGNED',
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z'],
            ],
            null, null, 0, 300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(0, $result['system_idle_seconds']);
        self::assertSame(0, $result['observed_system_active_seconds']);
        self::assertSame(600, $result['observed_system_idle_seconds']);
        self::assertSame(600, $result['policy_unverified_seconds']);
        self::assertSame(0, $result['backfill_guarded_seconds']);
    }
}
