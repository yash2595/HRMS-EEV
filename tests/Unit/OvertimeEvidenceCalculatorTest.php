<?php

namespace Tests\Unit;

use App\Services\Attendance\OvertimeEvidenceCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class OvertimeEvidenceCalculatorTest extends TestCase
{
    public function test_recorded_work_outside_an_overnight_shift_excludes_breaks_and_idle_time(): void
    {
        $result = (new OvertimeEvidenceCalculator)->calculate(
            '2026-12-01T20:00:00Z',
            '2026-12-02T04:00:00Z',
            [
                ['check_in_at_utc' => '2026-12-01T19:30:00Z', 'check_out_at_utc' => '2026-12-01T22:00:00Z'],
                ['check_in_at_utc' => '2026-12-02T03:00:00Z', 'check_out_at_utc' => '2026-12-02T04:30:00Z'],
                ['check_in_at_utc' => '2026-12-02T06:00:00Z', 'check_out_at_utc' => '2026-12-02T06:30:00Z'],
            ],
            [['started_at_utc' => '2026-12-02T04:10:00Z', 'ended_at_utc' => '2026-12-02T04:20:00Z']],
        );

        self::assertSame(['before_shift_minutes' => 30, 'after_shift_minutes' => 50, 'total_recorded_minutes' => 80], $result);
    }

    public function test_open_or_overlapping_sessions_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new OvertimeEvidenceCalculator)->calculate('2026-12-01T09:00:00Z', '2026-12-01T17:00:00Z', [
            ['check_in_at_utc' => '2026-12-01T17:00:00Z', 'check_out_at_utc' => '2026-12-01T18:00:00Z'],
            ['check_in_at_utc' => '2026-12-01T17:30:00Z', 'check_out_at_utc' => '2026-12-01T19:00:00Z'],
        ], []);
    }

    public function test_an_open_session_is_not_confirmed_work(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new OvertimeEvidenceCalculator)->calculate('2026-12-01T09:00:00Z', '2026-12-01T17:00:00Z', [
            ['check_in_at_utc' => '2026-12-01T17:00:00Z', 'check_out_at_utc' => null],
        ], []);
    }

    public function test_overlapping_breaks_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new OvertimeEvidenceCalculator)->calculate('2026-12-01T09:00:00Z', '2026-12-01T17:00:00Z', [
            ['check_in_at_utc' => '2026-12-01T17:00:00Z', 'check_out_at_utc' => '2026-12-01T19:00:00Z'],
        ], [
            ['started_at_utc' => '2026-12-01T17:10:00Z', 'ended_at_utc' => '2026-12-01T17:30:00Z'],
            ['started_at_utc' => '2026-12-01T17:20:00Z', 'ended_at_utc' => '2026-12-01T17:40:00Z'],
        ]);
    }
}
