<?php

namespace Tests\Unit;

use App\Services\Attendance\WorkModeSummaryCalculator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class WorkModeSummaryCalculatorTest extends TestCase
{
    public function test_one_hour_and_eight_hour_synthetic_replays_reconcile_every_tracked_bucket_to_elapsed_time(): void
    {
        foreach ([1, 8] as $hours) {
            $start = CarbonImmutable::parse('2026-12-09T09:00:00Z');
            $end = $start->addHours($hours);
            $breaks = $modes = $activity = [];
            for ($hour = 0; $hour < $hours; $hour++) {
                $base = $start->addHours($hour);
                $at = static fn (int $minute): string => $base->addMinutes($minute)->format('Y-m-d\\TH:i:s\\Z');
                $breaks[] = ['started_at_utc' => $at(20), 'ended_at_utc' => $at(25)];
                $modes[] = ['mode' => 'SYSTEM_WORK', 'started_at_utc' => $at(0), 'ended_at_utc' => $at(20)];
                $modes[] = ['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => $at(25), 'ended_at_utc' => $at(45)];
                $modes[] = ['mode' => 'SYSTEM_WORK', 'started_at_utc' => $at(45), 'ended_at_utc' => $at(60)];
                $activity[] = ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => $at(0), 'ended_at_utc' => $at(10)];
                $activity[] = ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => $at(10), 'ended_at_utc' => $at(15)];
                $activity[] = ['activity_state' => 'system_active', 'connection_state' => 'offline', 'policy_countable' => true, 'started_at_utc' => $at(15), 'ended_at_utc' => $at(20)];
                $activity[] = ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => $at(45), 'ended_at_utc' => $at(50)];
                $activity[] = ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => $at(50), 'ended_at_utc' => $at(53)];
                $activity[] = ['activity_state' => 'system_active', 'connection_state' => 'unknown', 'started_at_utc' => $at(53), 'ended_at_utc' => $at(55)];
            }

            $result = (new WorkModeSummaryCalculator)->calculateActivity(
                [['started_at_utc' => $start, 'ended_at_utc' => $end]],
                $breaks,
                $modes,
                $activity,
                null,
                null,
                0,
            );

            self::assertSame($hours * 3600, $result['gross_recorded_seconds']);
            self::assertSame($hours * 300, $result['break_seconds']);
            // Backfill-guard fix (Dec 2026, spec-gaps §1 FLAG): the 300s
            // idle [10,15] is a complete episode recorded from its start,
            // so its 300s window [05,10] stays active (was backfilled:
            // active 300/hr). The 180s idle [50,53] is still a
            // threshold-crossing slice, so [45,50] is still backfilled.
            self::assertSame($hours * 600, $result['system_active_seconds']);
            self::assertSame($hours * 780, $result['system_idle_seconds']);
            self::assertSame($hours * 300, $result['offline_seconds']);
            self::assertSame($hours * 1200, $result['declared_non_system_seconds']);
            self::assertSame($hours * 420, $result['unknown_or_unverified_seconds']);
            self::assertSame(
                $result['gross_recorded_seconds'],
                $result['system_active_seconds'] + $result['system_idle_seconds'] + $result['offline_seconds']
                    + $result['declared_non_system_seconds'] + $result['unknown_or_unverified_seconds'] + $result['break_seconds'],
            );
        }
    }

    public function test_activity_summary_keeps_overnight_work_breaks_and_overtime_evidence_separate(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [
                ['started_at_utc' => '2026-12-01T22:00:00Z', 'ended_at_utc' => '2026-12-02T02:00:00Z'],
                ['started_at_utc' => '2026-12-02T03:00:00Z', 'ended_at_utc' => '2026-12-02T04:00:00Z'],
            ],
            [['started_at_utc' => '2026-12-02T00:00:00Z', 'ended_at_utc' => '2026-12-02T00:30:00Z']],
            [
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T22:00:00Z', 'ended_at_utc' => '2026-12-02T02:00:00Z'],
                ['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-02T03:00:00Z', 'ended_at_utc' => '2026-12-02T04:00:00Z'],
            ],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T22:00:00Z', 'ended_at_utc' => '2026-12-01T23:00:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T23:00:00Z', 'ended_at_utc' => '2026-12-01T23:30:00Z'],
            ],
            '2026-12-01T22:00:00Z',
            '2026-12-02T02:00:00Z',
            20,
        );

        self::assertSame(18000, $result['gross_recorded_seconds']);
        self::assertSame(16200, $result['net_recorded_seconds']);
        self::assertSame(1800, $result['break_seconds']);
        // Backfill-guard fix (Dec 2026, spec-gaps §1 FLAG): the 1800s idle
        // [23:00,23:30] is a complete episode recorded from its start, so
        // [22:55,23:00] stays active (was backfilled: active 3300).
        self::assertSame(3600, $result['system_active_seconds']);
        self::assertSame(1800, $result['system_idle_seconds']);
        self::assertSame(3600, $result['declared_non_system_seconds']);
        self::assertSame(7200, $result['unknown_or_unverified_seconds']);
        self::assertSame(12600, $result['regular_work_seconds']);
        self::assertSame(3600, $result['recorded_outside_schedule_seconds']);
        self::assertSame(1200, $result['approved_overtime_seconds']);
    }

    public function test_duplicate_and_conflicting_telemetry_is_counted_once_or_left_unverified(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:30:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:30:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T09:15:00Z', 'ended_at_utc' => '2026-12-01T09:45:00Z'],
            ],
            null,
            null,
            0,
        );

        // Backfill-guard fix (Dec 2026, spec-gaps §1 FLAG): the 1800s idle
        // [09:15,09:45] is a complete episode recorded from its start, so
        // [09:10,09:15] stays active (was backfilled: active 600). The
        // overlapping [09:15,09:30] active/idle conflict is still left
        // unverified, and the duplicate active rows are still counted once.
        self::assertSame(900, $result['system_active_seconds']);
        self::assertSame(900, $result['system_idle_seconds']);
        self::assertSame(1800, $result['unknown_or_unverified_seconds']);
        self::assertNull($result['regular_work_seconds']);
        self::assertNull($result['recorded_outside_schedule_seconds']);
    }

    public function test_offline_telemetry_is_separate_from_idle_active_and_unknown_time(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:20:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'offline', 'policy_countable' => true, 'started_at_utc' => '2026-12-01T09:20:00Z', 'ended_at_utc' => '2026-12-01T09:40:00Z'],
            ],
            null,
            null,
            0,
        );

        self::assertSame(1200, $result['system_active_seconds']);
        self::assertSame(0, $result['system_idle_seconds']);
        self::assertSame(1200, $result['offline_seconds']);
        self::assertSame(1200, $result['unknown_or_unverified_seconds']);
    }

    public function test_policy_unverified_activity_does_not_reach_countable_work_totals(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:30:00Z'],
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => false,
                    'started_at_utc' => '2026-12-01T09:30:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z'],
            ],
            null,
            null,
            0,
        );

        self::assertSame(1800, $result['system_work_seconds']);
        self::assertSame(1800, $result['system_active_seconds']);
        self::assertSame(1800, $result['unknown_or_unverified_seconds']);
    }

    public function test_threshold_crossing_backfills_the_full_no_input_window_into_idle_time(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                    'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:01Z'],
            ],
            null,
            null,
            0,
            300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(301, $result['system_idle_seconds']);
        self::assertSame(0, $result['observed_system_active_seconds']);
        self::assertSame(301, $result['observed_system_idle_seconds']);
    }

    public function test_threshold_backfill_bridges_small_checkpoint_gaps_from_electron(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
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
            null,
            null,
            0,
            300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(297, $result['system_idle_seconds']);
        self::assertSame(301, $result['observed_system_idle_seconds']);
    }

    public function test_threshold_backfill_does_not_bridge_offline_or_oversized_gaps(): void
    {
        $session = [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']];
        $modes = [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']];
        $activePrefix = [
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:01:40Z', 'client_end_reason' => 'heartbeat_checkpoint'],
        ];
        $activeSuffix = [
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:01:42Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'classification_changed'],
            ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:05:01Z'],
        ];
        $offlineGap = [
            ...$activePrefix,
            ['activity_state' => 'system_active', 'connection_state' => 'offline', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:01:40Z', 'ended_at_utc' => '2026-12-01T09:01:42Z'],
            ...$activeSuffix,
        ];
        $largeGap = [
            ...$activePrefix,
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:01:47Z', 'ended_at_utc' => '2026-12-01T09:05:00Z', 'client_end_reason' => 'classification_changed'],
            $activeSuffix[1],
        ];
        $calculator = new WorkModeSummaryCalculator;
        $offlineResult = $calculator->calculateActivity($session, [], $modes, $offlineGap, null, null, 0, 300);
        $largeGapResult = $calculator->calculateActivity($session, [], $modes, $largeGap, null, null, 0, 300);

        self::assertSame(1, $offlineResult['system_idle_seconds']);
        self::assertSame(1, $largeGapResult['system_idle_seconds']);
        self::assertSame(1, $offlineResult['observed_system_idle_seconds']);
        self::assertSame(1, $largeGapResult['observed_system_idle_seconds']);
    }

    public function test_observed_activity_remains_visible_when_hrms_policy_does_not_count_it(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => false,
                    'policy_count_reason' => 'NO_SHIFT_ASSIGNED', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => false,
                    'policy_count_reason' => 'NO_SHIFT_ASSIGNED', 'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:10:00Z'],
            ],
            null,
            null,
            0,
            300,
        );

        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(0, $result['system_idle_seconds']);
        self::assertSame(0, $result['system_work_seconds']);
        self::assertSame(600, $result['observed_system_idle_seconds']);
        self::assertSame(600, $result['policy_unverified_seconds']);
        self::assertSame(600, $result['policy_exclusion_reasons']['NO_SHIFT_ASSIGNED']);
    }

    public function test_threshold_backfill_does_not_cross_a_break_or_activity_gap(): void
    {
        $calculator = new WorkModeSummaryCalculator;
        $sessions = [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']];
        $modes = [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']];
        $activity = [
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T09:04:00Z'],
            ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:05:00Z', 'ended_at_utc' => '2026-12-01T09:06:00Z'],
        ];
        $withGap = $calculator->calculateActivity($sessions, [], $modes, $activity, null, null, 0, 300);
        $withBreak = $calculator->calculateActivity($sessions, [
            ['started_at_utc' => '2026-12-01T09:02:00Z', 'ended_at_utc' => '2026-12-01T09:03:00Z'],
        ], $modes, [
            ...$activity,
            ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true,
                'started_at_utc' => '2026-12-01T09:04:00Z', 'ended_at_utc' => '2026-12-01T09:05:00Z'],
        ], null, null, 0, 300);

        self::assertSame(60, $withGap['observed_system_idle_seconds']);
        self::assertSame(60, $withBreak['observed_system_idle_seconds']);
    }

    public function test_activity_without_a_policy_decision_is_not_countable(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            [['activity_state' => 'system_active', 'connection_state' => 'connected',
                'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']],
            null,
            null,
            0,
        );

        self::assertSame(0, $result['system_work_seconds']);
        self::assertSame(0, $result['system_active_seconds']);
        self::assertSame(3600, $result['unknown_or_unverified_seconds']);
    }

    public function test_breaks_and_declared_non_system_work_remain_separate_from_idle_and_productivity(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculate(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T18:00:00Z']],
            [['started_at_utc' => '2026-12-01T12:00:00Z', 'ended_at_utc' => '2026-12-01T13:00:00Z']],
            [
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T12:00:00Z'],
                ['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-01T13:00:00Z', 'ended_at_utc' => '2026-12-01T14:00:00Z'],
            ],
        );

        self::assertSame(28800, $result['recorded_work_seconds']);
        self::assertSame(3600, $result['break_seconds']);
        self::assertSame(10800, $result['system_work_seconds']);
        self::assertSame(3600, $result['declared_non_system_seconds']);
        self::assertSame(14400, $result['unclassified_seconds']);
        self::assertSame(3600, $result['computer_idle_excluded_seconds']);
        self::assertNull($result['verified_productivity_seconds']);
    }

    public function test_legacy_attendance_without_mode_history_remains_unclassified(): void
    {
        $result = (new WorkModeSummaryCalculator)->calculate(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T10:00:00Z']], [], [],
        );

        self::assertSame(3600, $result['unclassified_seconds']);
        self::assertSame(0, $result['declared_non_system_seconds']);
    }

    public function test_overlapping_modes_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new WorkModeSummaryCalculator)->calculate(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T18:00:00Z']], [],
            [
                ['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-01T10:00:00Z', 'ended_at_utc' => '2026-12-01T12:00:00Z'],
                ['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-01T11:00:00Z', 'ended_at_utc' => '2026-12-01T13:00:00Z'],
            ],
        );
    }

    public function test_work_mode_cannot_overlap_a_break(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new WorkModeSummaryCalculator)->calculate(
            [['started_at_utc' => '2026-12-01T09:00:00Z', 'ended_at_utc' => '2026-12-01T18:00:00Z']],
            [['started_at_utc' => '2026-12-01T12:00:00Z', 'ended_at_utc' => '2026-12-01T13:00:00Z']],
            [['mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-01T11:00:00Z', 'ended_at_utc' => '2026-12-01T12:30:00Z']],
        );
    }

    public function test_system_work_seconds_uses_post_adjustment_idle(): void
    {
        // QA D3: system_work must equal active + counted idle + excluded
        // idle + offline AFTER the admin idle adjustment, not the raw
        // pre-adjustment idle total.
        $result = (new WorkModeSummaryCalculator)->calculateActivity(
            [['started_at_utc' => '2026-12-09T09:00:00Z', 'ended_at_utc' => '2026-12-09T11:00:00Z']],
            [],
            [['mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-09T09:00:00Z', 'ended_at_utc' => '2026-12-09T11:00:00Z']],
            [
                ['activity_state' => 'system_active', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-09T09:00:00Z', 'ended_at_utc' => '2026-12-09T10:00:00Z'],
                ['activity_state' => 'system_idle', 'connection_state' => 'connected', 'policy_countable' => true, 'started_at_utc' => '2026-12-09T10:00:00Z', 'ended_at_utc' => '2026-12-09T10:10:00Z'],
            ],
            null,
            null,
            0,
            300,
            600,
        );

        self::assertSame(600, $result['idle_adjustment_seconds']);
        self::assertSame(
            $result['system_active_seconds'] + $result['system_idle_seconds']
                + $result['approved_excluded_idle_seconds'] + $result['offline_seconds'],
            $result['system_work_seconds'],
        );
        self::assertSame(3600 + 1200, $result['system_work_seconds']);
    }
}
