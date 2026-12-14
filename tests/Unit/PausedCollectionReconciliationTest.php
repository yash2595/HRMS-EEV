<?php

namespace Tests\Unit;

use App\Services\Attendance\WorkModeSummaryCalculator;
use App\Services\Desktop\DesktopPresenceMetricsCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Paused-collection reconciliation (2026-12-14 Yash video): companion
 * showed Idle 0m 00s with last input 317s ago while collection was
 * paused, and paused time had no named bucket, so companion and
 * dashboard figures diverged.
 *
 * This is the server mirror of desktop/test/paused-accounting.test.cjs
 * with the SAME timeline (IST 2026-12-14, UTC = IST-5:30) and the
 * SAME expected totals, proving companion payload == server summary:
 *   09:00-09:10 active 600 | 09:10-09:17 idle 420 (retroactive episode)
 *   09:17-09:22 offline 300 | 09:22-09:32 break 600
 *   09:32-09:52 non-system 1200 (idle detected, NOT counted as idle)
 *   09:52-10:02 lease refused 600 -> unknown/unverified
 *   10:02-10:12 active 600 (lease recovered)
 *   gross 4320 = 1200 + 420 + 300 + 600 + 1200 + 600
 *   4 rejected intervals (164s) never reach the server summary.
 */
class PausedCollectionReconciliationTest extends TestCase
{
    public function test_paused_idle_rejected_sequence_reconciles_server_summary_with_companion_totals(): void
    {
        $at = static fn (string $hhmmss): string => "2026-12-14T{$hhmmss}Z";
        // client_end_reason mirrors the companion sync payload
        // (segment_limit checkpoint splits): without it the server
        // backfill guard cannot tell the idle start is already the
        // last input and would project another threshold window.
        $activity = [
            // 09:00-09:10 IST active (checkpoint slices), 09:10-09:17 idle.
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:30:00'), 'ended_at_utc' => $at('03:33:20')],
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:33:20'), 'ended_at_utc' => $at('03:36:40')],
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:36:40'), 'ended_at_utc' => $at('03:40:00')],
            ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:40:00'), 'ended_at_utc' => $at('03:43:30')],
            ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:43:30'), 'ended_at_utc' => $at('03:47:00')],
            // 09:17-09:22 offline continuation.
            ['activity_state' => 'system_active', 'connection_state' => 'offline', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('03:47:00'), 'ended_at_utc' => $at('03:52:00')],
            // Break / non-system / lease-refused produce NO telemetry;
            // the rejected non-system slices are absent server-side.
            // 10:02-10:12 active after lease recovery.
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('04:32:00'), 'ended_at_utc' => $at('04:35:20')],
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('04:35:20'), 'ended_at_utc' => $at('04:38:40')],
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'client_end_reason' => 'segment_limit', 'started_at_utc' => $at('04:38:40'), 'ended_at_utc' => $at('04:42:00')],
        ];

        $summary = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => $at('03:30:00'), 'ended_at_utc' => $at('04:42:00')]],
            [['started_at_utc' => $at('03:52:00'), 'ended_at_utc' => $at('04:02:00')]],
            [
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => $at('03:30:00'), 'ended_at_utc' => $at('04:02:00')],
                ['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => $at('04:02:00'), 'ended_at_utc' => $at('04:22:00')],
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => $at('04:22:00'), 'ended_at_utc' => $at('04:42:00')],
            ],
            $activity,
            null,
            null,
            0,
        );

        // Exact numbers the companion test asserts from its local store
        // + paused accounting for the identical timeline.
        self::assertSame(4320, $summary['gross_recorded_seconds']);
        self::assertSame(1200, $summary['system_active_seconds']);
        self::assertSame(420, $summary['system_idle_seconds']);
        self::assertSame(300, $summary['offline_seconds']);
        self::assertSame(600, $summary['break_seconds']);
        self::assertSame(1200, $summary['declared_non_system_seconds']);
        self::assertSame(600, $summary['unknown_or_unverified_seconds']);
        self::assertSame(
            $summary['gross_recorded_seconds'],
            $summary['system_active_seconds'] + $summary['system_idle_seconds']
                + $summary['offline_seconds'] + $summary['break_seconds']
                + $summary['declared_non_system_seconds']
                + $summary['unknown_or_unverified_seconds'],
            'Every gross second lands in a named bucket; paused time is never silently lost.',
        );

        // Presence/dashboard today totals for the same synced slices:
        // active/idle/unverified match the companion exactly, and the
        // 4 rejected slices (164s) are in none of them.
        $presence = (new DesktopPresenceMetricsCalculator)->aggregate(array_map(
            static fn (array $row): array => [
                'activity_state' => $row['activity_state'],
                'connectivity_state' => $row['connection_state'],
                'started_at_utc' => $row['started_at_utc'],
                'ended_at_utc' => $row['ended_at_utc'],
            ],
            $activity,
        ));
        self::assertSame(1200, $presence['active_seconds']);
        self::assertSame(420, $presence['idle_seconds']);
        self::assertSame(300, $presence['unverified_seconds']);
        self::assertSame(9, $presence['interval_count']);
    }

    public function test_idle_outside_a_session_is_not_counted_and_paused_session_time_is_named_not_idle(): void
    {
        // No session at all (the 317s video state): nothing is gross,
        // nothing is idle — the companion shows it as not counted with
        // the not-clocked-in reason instead of Idle 0m 00s alone.
        $noSession = (new WorkModeSummaryCalculator)->calculateActivity(
            [],
            [],
            [],
            [],
            null,
            null,
            0,
        );
        self::assertSame(0, $noSession['gross_recorded_seconds']);
        self::assertSame(0, $noSession['system_idle_seconds']);

        // Session open but lease refused for the whole session: the
        // time is Unknown/Unverified, never idle or active.
        $leaseRefused = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-14T04:22:00Z', 'ended_at_utc' => '2026-12-14T04:32:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-14T04:22:00Z', 'ended_at_utc' => '2026-12-14T04:32:00Z']],
            [],
            null,
            null,
            0,
        );
        self::assertSame(600, $leaseRefused['unknown_or_unverified_seconds']);
        self::assertSame(0, $leaseRefused['system_idle_seconds']);
        self::assertSame(0, $leaseRefused['system_active_seconds']);
    }
}
