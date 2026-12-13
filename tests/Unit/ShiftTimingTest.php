<?php

namespace Tests\Unit;

use App\Services\Shifts\ShiftTiming;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShiftTimingTest extends TestCase
{
    #[DataProvider('validShifts')]
    public function test_shift_duration_supports_day_and_overnight_work(string $start, string $end, int $expected): void
    {
        $this->assertSame($expected, ShiftTiming::durationMinutes($start, $end));
    }

    public static function validShifts(): array
    {
        return [
            'day shift' => ['09:00', '17:00', 480],
            'overnight shift' => ['22:00', '06:00', 480],
            'minute precision' => ['08:15', '12:45', 270],
        ];
    }

    public function test_break_is_subtracted_from_work_duration(): void
    {
        $this->assertSame(435, ShiftTiming::paidMinutes('22:00', '06:00', 45));
    }

    #[DataProvider('invalidShifts')]
    public function test_invalid_timing_or_break_is_rejected(string $start, string $end, int $break): void
    {
        $this->expectException(InvalidArgumentException::class);
        ShiftTiming::paidMinutes($start, $end, $break);
    }

    public static function invalidShifts(): array
    {
        return [
            'equal times' => ['08:00', '08:00', 0],
            'break equals duration' => ['09:00', '10:00', 60],
            'negative break' => ['09:00', '17:00', -1],
            'invalid hour' => ['25:00', '06:00', 0],
            'malformed time' => ['9am', '17:00', 0],
        ];
    }
}
