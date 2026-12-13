<?php

namespace Tests\Unit;

use App\Services\Attendance\WeeklyProductivityScore;
use PHPUnit\Framework\TestCase;

/**
 * Weekly productivity SCORE formula (spec-gaps G1, PDF §3 + §9).
 *
 * score = round(100 * Σ active / Σ (active+idle)) over the week's worked
 * days — the worked-seconds-weighted mean of the daily productivity %.
 * This is the PDF's own productivity %, not a KPI; no KPI scoring here.
 */
class WeeklyProductivityScoreTest extends TestCase
{
    public function test_score_is_the_worked_seconds_weighted_mean_of_daily_percent(): void
    {
        // Day 1: 1800 active / 200 idle = 90%. Day 2: 300 active / 300 idle
        // = 50%. A plain mean of the daily % would be 70; weighting each day
        // by its worked seconds (active+idle) gives (1800+300)/(2000+600)
        // = 2100/2600 = 80.77 -> 81.
        $score = WeeklyProductivityScore::score([
            ['active_seconds' => 1800, 'idle_seconds' => 200],
            ['active_seconds' => 300, 'idle_seconds' => 300],
        ]);
        self::assertSame(81, $score);
    }

    public function test_score_matches_the_merged_live_day_numbers(): void
    {
        // Merged backfilled day: active 1500s, idle 661s -> 1500/2161 = 69%.
        self::assertSame(69, WeeklyProductivityScore::score([
            ['active_seconds' => 1500, 'idle_seconds' => 661],
        ]));
    }

    public function test_score_is_null_when_nothing_was_recorded(): void
    {
        self::assertNull(WeeklyProductivityScore::score([]));
        self::assertNull(WeeklyProductivityScore::score([
            ['active_seconds' => 0, 'idle_seconds' => 0],
        ]));
        self::assertNull(WeeklyProductivityScore::score([
            ['active_seconds' => 0, 'idle_seconds' => 0],
            ['active_seconds' => 0, 'idle_seconds' => 0],
        ]));
    }

    public function test_score_bounds_are_zero_and_one_hundred(): void
    {
        self::assertSame(100, WeeklyProductivityScore::score([
            ['active_seconds' => 3600, 'idle_seconds' => 0],
        ]));
        self::assertSame(0, WeeklyProductivityScore::score([
            ['active_seconds' => 0, 'idle_seconds' => 3600],
        ]));
    }

    public function test_week_bounds_snap_any_date_to_its_monday_to_sunday_week(): void
    {
        // 2026-12-11 is a Friday; its week is Mon 2026-12-07 – Sun 2026-12-13.
        self::assertSame(
            ['week_start' => '2026-12-07', 'week_end' => '2026-12-13'],
            WeeklyProductivityScore::weekBounds('2026-12-11', 'Asia/Kolkata'),
        );
        self::assertSame(
            ['week_start' => '2026-12-07', 'week_end' => '2026-12-13'],
            WeeklyProductivityScore::weekBounds('2026-12-07', 'Asia/Kolkata'),
        );
        self::assertSame(
            ['week_start' => '2026-12-07', 'week_end' => '2026-12-13'],
            WeeklyProductivityScore::weekBounds('2026-12-13', 'Asia/Kolkata'),
        );
    }
}
