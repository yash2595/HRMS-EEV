<?php

namespace Tests\Unit;

use App\Services\Attendance\AttendanceSummaryCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class AttendanceSummaryCalculatorTest extends TestCase
{
    public function test_fractional_boundaries_are_summed_before_flooring_to_minutes(): void
    {
        $sessions = [];
        for ($index = 0; $index < 60; $index++) {
            $start = CarbonImmutable::parse('2026-12-09T09:00:00.900000Z')->addSeconds($index * 2);
            $sessions[] = [
                'check_in_at_utc' => $start,
                'check_out_at_utc' => $start->addMilliseconds(200),
            ];
        }

        $summary = (new AttendanceSummaryCalculator)->calculate(
            null,
            $sessions,
            [],
            CarbonImmutable::parse('2026-12-09T12:00:00Z'),
        );

        // 60 × 0.2 second = 12 seconds, so whole-minute work stays zero.
        // Truncating each endpoint to Unix seconds first incorrectly produced 60 seconds.
        self::assertSame(0, $summary['actual_working_minutes']);
    }

    public function test_late_and_early_minutes_include_fractional_time_past_grace_boundary(): void
    {
        $summary = (new AttendanceSummaryCalculator)->calculate(
            [
                'start_at_utc' => '2026-12-09T09:00:00.000000Z',
                'end_at_utc' => '2026-12-09T17:00:00.000000Z',
                'shift' => [
                    'expected_working_minutes' => 450,
                    'break_duration_minutes' => 30,
                    'arrival_grace_minutes' => 5,
                    'departure_grace_minutes' => 2,
                ],
            ],
            [[
                'check_in_at_utc' => '2026-12-09T09:05:00.900000Z',
                'check_out_at_utc' => '2026-12-09T16:57:59.100000Z',
            ]],
            [],
            CarbonImmutable::parse('2026-12-09T18:00:00Z'),
        );

        self::assertSame(1, $summary['late_minutes']);
        self::assertSame(1, $summary['early_departure_minutes']);
    }

    public function test_net_working_minutes_subtract_exact_break_microseconds_before_rounding(): void
    {
        $summary = (new AttendanceSummaryCalculator)->calculate(
            null,
            [[
                'check_in_at_utc' => '2026-12-09T09:00:00.000000Z',
                'check_out_at_utc' => '2026-12-09T09:02:00.000000Z',
            ]],
            [[
                'started_at_utc' => '2026-12-09T09:00:00.000000Z',
                'ended_at_utc' => '2026-12-09T09:01:00.100000Z',
            ]],
            CarbonImmutable::parse('2026-12-09T12:00:00Z'),
        );

        // 120 seconds of attendance minus 60.1 seconds of break is 59.9,
        // which rounds down to zero whole working minutes.
        self::assertSame(1, $summary['recorded_break_minutes']);
        self::assertSame(0, $summary['actual_working_minutes']);
    }

    public function test_shift_summary_uses_recorded_break_union_without_double_deduction(): void
    {
        $summary = (new AttendanceSummaryCalculator)->calculate(
            [
                'start_at_utc' => '2026-12-01T09:00:00+00:00',
                'end_at_utc' => '2026-12-01T17:00:00+00:00',
                'shift' => [
                    'expected_working_minutes' => 450,
                    'break_duration_minutes' => 30,
                    'arrival_grace_minutes' => 5,
                    'departure_grace_minutes' => 2,
                ],
            ],
            [[
                'check_in_at_utc' => '2026-12-01 09:08:00',
                'check_out_at_utc' => '2026-12-01 16:54:00',
            ]],
            [
                ['started_at_utc' => '2026-12-01 12:00:00', 'ended_at_utc' => '2026-12-01 12:30:00'],
                ['started_at_utc' => '2026-12-01 12:15:00', 'ended_at_utc' => '2026-12-01 12:45:00'],
            ],
            CarbonImmutable::parse('2026-12-01 18:00:00', 'UTC'),
        );

        $this->assertSame(450, $summary['expected_working_minutes']);
        $this->assertSame(45, $summary['recorded_break_minutes']);
        $this->assertSame(421, $summary['actual_working_minutes']);
        $this->assertSame(3, $summary['late_minutes']);
        $this->assertSame(4, $summary['early_departure_minutes']);
        $this->assertTrue($summary['conflicting_intervals']);
    }

    public function test_overnight_open_session_reports_elapsed_time_and_missing_boundary_without_absence(): void
    {
        $summary = (new AttendanceSummaryCalculator)->calculate(
            [
                'start_at_utc' => '2026-12-01T16:30:00+00:00',
                'end_at_utc' => '2026-12-02T00:30:00+00:00',
                'is_weekly_off' => false,
                'shift' => [
                    'expected_working_minutes' => 450,
                    'break_duration_minutes' => 30,
                    'arrival_grace_minutes' => 0,
                    'departure_grace_minutes' => 0,
                ],
            ],
            [['check_in_at_utc' => '2026-12-01 16:30:00', 'check_out_at_utc' => null]],
            [],
            CarbonImmutable::parse('2026-12-01 17:30:00', 'UTC'),
        );

        $this->assertSame(60, $summary['actual_working_minutes']);
        $this->assertSame(1, $summary['open_session_count']);
        $this->assertSame(1, $summary['missing_boundary_count']);
        $this->assertSame(0, $summary['late_minutes']);
        $this->assertFalse($summary['is_weekly_off']);
        $this->assertArrayNotHasKey('absence', $summary);
    }
}
