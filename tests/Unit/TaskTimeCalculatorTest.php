<?php

namespace Tests\Unit;

use App\Services\Attendance\TaskTimeCalculator;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TaskTimeCalculatorTest extends TestCase
{
    public function test_intersection_and_touching_boundaries(): void
    {
        $calculator = new TaskTimeCalculator;
        self::assertSame(['10:30', '11:00'], array_map(
            static fn (DateTimeImmutable $time): string => $time->format('H:i'),
            $calculator->intersection($this->time('10:00'), $this->time('11:00'), $this->time('10:30'), $this->time('12:00')),
        ));
        self::assertFalse($calculator->overlaps($this->time('10:00'), $this->time('11:00'), $this->time('11:00'), $this->time('12:00')));
    }

    public function test_overlapping_breaks_are_subtracted_once_and_unknown_time_stays_unallocated(): void
    {
        $result = (new TaskTimeCalculator)->durations(
            [[$this->time('09:00'), $this->time('12:00')], [$this->time('11:00'), $this->time('13:00')]],
            [[$this->time('10:00'), $this->time('10:30')], [$this->time('10:15'), $this->time('10:45')]],
            [[$this->time('09:00'), $this->time('10:00')], [$this->time('10:45'), $this->time('11:45')]],
        );
        self::assertSame(['eligible_seconds' => 11700, 'allocated_seconds' => 7200, 'unallocated_seconds' => 4500], $result);
    }

    public function test_task_overlap_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TaskTimeCalculator)->durations([[$this->time('09:00'), $this->time('12:00')]], [], [
            [$this->time('09:00'), $this->time('10:00')], [$this->time('09:59'), $this->time('11:00')],
        ]);
    }

    public function test_break_overlap_and_outside_authorization_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TaskTimeCalculator)->durations([[$this->time('09:00'), $this->time('12:00')]],
            [[$this->time('10:00'), $this->time('10:30')]], [[$this->time('09:30'), $this->time('10:15')]]);
    }

    public function test_zero_duration_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TaskTimeCalculator)->durations([[$this->time('09:00'), $this->time('09:00')]], [], []);
    }

    public function test_reversed_interval_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TaskTimeCalculator)->intersection($this->time('10:00'), $this->time('09:00'), $this->time('09:00'), $this->time('11:00'));
    }

    public function test_overnight_work_splits_at_local_midnight(): void
    {
        self::assertSame(['2026-12-01' => 1800, '2026-12-02' => 1800],
            (new TaskTimeCalculator)->splitByLocalDate(
                new DateTimeImmutable('2026-12-01T18:00:00Z'), new DateTimeImmutable('2026-12-01T19:00:00Z'),
                new DateTimeZone('Asia/Kolkata'),
            ));
    }

    public function test_daylight_saving_transition_uses_actual_elapsed_time(): void
    {
        self::assertSame(['2026-03-08' => 7200],
            (new TaskTimeCalculator)->splitByLocalDate(
                new DateTimeImmutable('2026-03-08T06:30:00Z'), new DateTimeImmutable('2026-03-08T08:30:00Z'),
                new DateTimeZone('America/New_York'),
            ));
    }

    public function test_repeated_autumn_hour_is_counted_once_per_actual_second(): void
    {
        self::assertSame(['2026-11-01' => 7200],
            (new TaskTimeCalculator)->splitByLocalDate(
                new DateTimeImmutable('2026-11-01T05:30:00Z'), new DateTimeImmutable('2026-11-01T07:30:00Z'),
                new DateTimeZone('America/New_York'),
            ));
    }

    public function test_microsecond_intersection_keeps_the_exact_boundary(): void
    {
        $result = (new TaskTimeCalculator)->intersection(
            new DateTimeImmutable('2026-12-01T09:00:00.123456Z'),
            new DateTimeImmutable('2026-12-01T09:00:02.654321Z'),
            new DateTimeImmutable('2026-12-01T09:00:01.000001Z'),
            new DateTimeImmutable('2026-12-01T09:00:03.000000Z'),
        );
        self::assertSame('09:00:01.000001', $result[0]->format('H:i:s.u'));
        self::assertSame('09:00:02.654321', $result[1]->format('H:i:s.u'));
    }

    private function time(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01T'.$time.':00Z');
    }
}
