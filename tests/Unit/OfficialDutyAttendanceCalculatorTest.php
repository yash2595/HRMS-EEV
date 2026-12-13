<?php

namespace Tests\Unit;

use App\Services\Attendance\OfficialDutyAttendanceCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class OfficialDutyAttendanceCalculatorTest extends TestCase
{
    public function test_approved_duty_and_portal_overlap_are_counted_once_with_break_deduction(): void
    {
        $calculator = new OfficialDutyAttendanceCalculator;
        $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse('2026-12-03 '.$time, 'UTC');
        $result = $calculator->calculate(
            [['start' => $at('09:00'), 'end' => $at('12:00')], ['start' => $at('13:00'), 'end' => $at('15:00')]],
            [['start' => $at('11:00'), 'end' => $at('14:00')]],
            [['start' => $at('12:00'), 'end' => $at('12:30')]],
            $at('16:00'),
        );

        self::assertSame(['duty_minutes' => 300, 'recognized_minutes' => 330, 'break_minutes' => 30], $result);
    }

    public function test_future_or_missing_evidence_is_not_fabricated(): void
    {
        $calculator = new OfficialDutyAttendanceCalculator;
        $start = CarbonImmutable::parse('2026-12-03 10:00:00', 'UTC');
        $end = $start->addHours(2);

        self::assertSame(['duty_minutes' => 0, 'recognized_minutes' => 0, 'break_minutes' => 0],
            $calculator->calculate([['start' => $start, 'end' => $end]], [], [], $start->subMinute()));
        self::assertSame(['duty_minutes' => 60, 'recognized_minutes' => 60, 'break_minutes' => 0],
            $calculator->calculate([['start' => $start, 'end' => $end]], [], [], $start->addHour()));
    }
}
