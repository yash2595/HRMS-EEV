<?php

namespace App\Services\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class TaskTimeCalculator
{
    /** @return array{DateTimeImmutable, DateTimeImmutable}|null */
    public function intersection(DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $otherStart, DateTimeImmutable $otherEnd): ?array
    {
        $this->validate($start, $end);
        $this->validate($otherStart, $otherEnd);
        $from = $start > $otherStart ? $start : $otherStart;
        $to = $end < $otherEnd ? $end : $otherEnd;

        return $from < $to ? [$from, $to] : null;
    }

    public function overlaps(DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $otherStart, DateTimeImmutable $otherEnd): bool
    {
        return $this->intersection($start, $end, $otherStart, $otherEnd) !== null;
    }

    /**
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $ranges
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    public function union(array $ranges): array
    {
        return $this->merge($ranges);
    }

    /**
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $authorized
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $breaks
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $tasks
     * @return array{eligible_seconds: int, allocated_seconds: int, unallocated_seconds: int}
     */
    public function durations(array $authorized, array $breaks, array $tasks): array
    {
        $work = $this->merge($authorized);
        $rest = $this->merge($breaks);
        $eligible = $this->subtract($work, $rest);
        $taskRanges = $this->sortAndValidate($tasks);
        $previousEnd = null;
        foreach ($taskRanges as [$start, $end]) {
            if ($previousEnd !== null && $start < $previousEnd) {
                throw new InvalidArgumentException('Task intervals overlap.');
            }
            $previousEnd = $end;
            if ($this->micros([[$start, $end]]) !== $this->micros($this->intersections([[$start, $end]], $eligible))) {
                throw new InvalidArgumentException('Task time falls outside authorized work or overlaps a break.');
            }
        }
        $eligibleMicros = $this->micros($eligible);
        $allocatedMicros = $this->micros($taskRanges);

        return [
            'eligible_seconds' => intdiv($eligibleMicros, 1_000_000),
            'allocated_seconds' => intdiv($allocatedMicros, 1_000_000),
            'unallocated_seconds' => intdiv($eligibleMicros - $allocatedMicros, 1_000_000),
        ];
    }

    /** @return array<string, int> */
    public function splitByLocalDate(DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $timezone): array
    {
        $this->validate($start, $end);
        $result = [];
        $cursor = $start;
        while ($cursor < $end) {
            $date = $cursor->setTimezone($timezone)->format('Y-m-d');
            $next = (new DateTimeImmutable($date.' 00:00:00', $timezone))->modify('+1 day');
            if ($next <= $cursor) {
                throw new InvalidArgumentException('Invalid local day boundary.');
            }
            $segmentEnd = $next < $end ? $next : $end;
            $result[$date] = ($result[$date] ?? 0) + intdiv($this->micros([[$cursor, $segmentEnd]]), 1_000_000);
            $cursor = $segmentEnd;
        }

        return $result;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $ranges
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private function sortAndValidate(array $ranges): array
    {
        foreach ($ranges as [$start, $end]) {
            $this->validate($start, $end);
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $ranges;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $ranges
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private function merge(array $ranges): array
    {
        $merged = [];
        foreach ($this->sortAndValidate($ranges) as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                if ($end > $merged[$last][1]) {
                    $merged[$last][1] = $end;
                }
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $work
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $breaks
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private function subtract(array $work, array $breaks): array
    {
        $remaining = [];
        foreach ($work as [$start, $end]) {
            $cursor = $start;
            foreach ($breaks as [$breakStart, $breakEnd]) {
                if ($breakEnd <= $cursor || $breakStart >= $end) {
                    continue;
                }
                if ($breakStart > $cursor) {
                    $remaining[] = [$cursor, $breakStart];
                }
                $cursor = $breakEnd > $cursor ? $breakEnd : $cursor;
                if ($cursor >= $end) {
                    break;
                }
            }
            if ($cursor < $end) {
                $remaining[] = [$cursor, $end];
            }
        }

        return $remaining;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $a
     * @param  list<array{DateTimeImmutable, DateTimeImmutable}>  $b
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private function intersections(array $a, array $b): array
    {
        $result = [];
        foreach ($a as [$start, $end]) {
            foreach ($b as [$otherStart, $otherEnd]) {
                $overlap = $this->intersection($start, $end, $otherStart, $otherEnd);
                if ($overlap !== null) {
                    $result[] = $overlap;
                }
            }
        }

        return $result;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $ranges */
    private function micros(array $ranges): int
    {
        $total = 0;
        foreach ($ranges as [$start, $end]) {
            $total += (int) $end->format('Uu') - (int) $start->format('Uu');
        }

        return $total;
    }

    private function validate(DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        if ($end <= $start) {
            throw new InvalidArgumentException('An interval must have positive duration.');
        }
    }
}
