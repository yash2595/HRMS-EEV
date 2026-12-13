<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

class AttendanceSummaryCalculator
{
    /**
     * @param  array<string, mixed>|null  $schedule
     * @param  list<array{check_in_at_utc: DateTimeInterface|string|null, check_out_at_utc: DateTimeInterface|string|null}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string|null}>  $breaks
     * @return array<string, int|bool|null>
     */
    public function calculate(?array $schedule, array $sessions, array $breaks, CarbonImmutable $asOfUtc): array
    {
        $asOfUtc = $asOfUtc->utc();
        $intervals = [];
        $firstCheckIn = null;
        $lastCheckOut = null;
        $missingBoundaries = 0;

        foreach ($sessions as $session) {
            $checkIn = $this->utc($session['check_in_at_utc']);
            $checkOut = $this->utc($session['check_out_at_utc']);
            if ($checkIn === null || $checkOut === null) {
                $missingBoundaries++;
            }

            if ($checkIn !== null) {
                $firstCheckIn = $firstCheckIn === null || $checkIn < $firstCheckIn ? $checkIn : $firstCheckIn;
                $intervals[] = [$checkIn, $checkOut !== null && $checkOut < $asOfUtc ? $checkOut : $asOfUtc];
            }

            if ($checkOut !== null) {
                $lastCheckOut = $lastCheckOut === null || $checkOut > $lastCheckOut ? $checkOut : $lastCheckOut;
            }
        }

        $sessionOverlap = $this->hasOverlap($intervals);
        $sessionMicroseconds = $this->unionMicroseconds($intervals);

        $breakIntervals = [];
        foreach ($breaks as $break) {
            $start = $this->utc($break['started_at_utc']);
            $end = $this->utc($break['ended_at_utc']) ?? $asOfUtc;
            if ($start !== null && $end > $start) {
                $breakIntervals[] = [$start, $end < $asOfUtc ? $end : $asOfUtc];
            }
        }

        $breakOverlap = $this->hasOverlap($breakIntervals);
        $recordedBreakMicroseconds = $this->intersectionUnionMicroseconds($breakIntervals, $intervals);
        $scheduledBreak = (int) ($schedule['shift']['break_duration_minutes'] ?? 0);
        $expected = $schedule['shift']['expected_working_minutes'] ?? null;
        $scheduledStart = isset($schedule['start_at_utc']) ? $this->utc($schedule['start_at_utc']) : null;
        $scheduledEnd = isset($schedule['end_at_utc']) ? $this->utc($schedule['end_at_utc']) : null;
        $arrivalGrace = (int) ($schedule['shift']['arrival_grace_minutes'] ?? 0);
        $departureGrace = (int) ($schedule['shift']['departure_grace_minutes'] ?? 0);

        return [
            'session_count' => count($sessions),
            'open_session_count' => count(array_filter($sessions, static fn (array $session): bool => $session['check_in_at_utc'] !== null && $session['check_out_at_utc'] === null)),
            'missing_boundary_count' => $missingBoundaries,
            'expected_working_minutes' => is_numeric($expected) ? (int) $expected : null,
            'scheduled_break_minutes' => $schedule === null ? null : $scheduledBreak,
            'recorded_break_minutes' => intdiv($recordedBreakMicroseconds, 60_000_000),
            'actual_working_minutes' => intdiv(max(0, $sessionMicroseconds - $recordedBreakMicroseconds), 60_000_000),
            'late_minutes' => $scheduledStart !== null && $firstCheckIn !== null
                ? max(0, (int) ceil(($this->timestampMicroseconds($firstCheckIn) - $this->timestampMicroseconds($scheduledStart)
                    - ($arrivalGrace * 60 * 1_000_000)) / 60_000_000))
                : null,
            'early_departure_minutes' => $scheduledEnd !== null && $lastCheckOut !== null
                ? max(0, (int) ceil(($this->timestampMicroseconds($scheduledEnd) - $this->timestampMicroseconds($lastCheckOut)
                    - ($departureGrace * 60 * 1_000_000)) / 60_000_000))
                : null,
            'is_weekly_off' => (bool) ($schedule['is_weekly_off'] ?? false),
            'conflicting_intervals' => $sessionOverlap || $breakOverlap,
        ];
    }

    /** @param list<array{0: DateTimeImmutable, 1: DateTimeImmutable}> $intervals */
    private function hasOverlap(array $intervals): bool
    {
        usort($intervals, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $end = null;
        foreach ($intervals as [$start, $finish]) {
            if ($end !== null && $start < $end) {
                return true;
            }
            $end = $finish;
        }

        return false;
    }

    /** @param list<array{0: DateTimeImmutable, 1: DateTimeImmutable}> $intervals */
    private function unionMicroseconds(array $intervals): int
    {
        if ($intervals === []) {
            return 0;
        }

        usort($intervals, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $microseconds = 0;
        [$start, $end] = array_shift($intervals);
        foreach ($intervals as [$nextStart, $nextEnd]) {
            if ($nextStart <= $end) {
                if ($nextEnd > $end) {
                    $end = $nextEnd;
                }

                continue;
            }
            $microseconds += max(0, $this->timestampMicroseconds($end) - $this->timestampMicroseconds($start));
            [$start, $end] = [$nextStart, $nextEnd];
        }
        $microseconds += max(0, $this->timestampMicroseconds($end) - $this->timestampMicroseconds($start));

        return $microseconds;
    }

    /** @param list<array{0: DateTimeImmutable, 1: DateTimeImmutable}> $breaks
     * @param  list<array{0: DateTimeImmutable, 1: DateTimeImmutable}>  $sessions
     */
    private function intersectionUnionMicroseconds(array $breaks, array $sessions): int
    {
        $intersections = [];
        foreach ($breaks as [$breakStart, $breakEnd]) {
            foreach ($sessions as [$sessionStart, $sessionEnd]) {
                $start = $breakStart > $sessionStart ? $breakStart : $sessionStart;
                $end = $breakEnd < $sessionEnd ? $breakEnd : $sessionEnd;
                if ($end > $start) {
                    $intersections[] = [$start, $end];
                }
            }
        }

        return $this->unionMicroseconds($intersections);
    }

    private function utc(DateTimeInterface|string|null $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->toDateTimeImmutable();
    }

    private function timestampMicroseconds(DateTimeImmutable $value): int
    {
        return ($value->getTimestamp() * 1_000_000) + (int) $value->format('u');
    }
}
