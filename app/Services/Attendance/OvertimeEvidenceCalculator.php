<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

class OvertimeEvidenceCalculator
{
    /**
     * Calculate recorded work outside a scheduled interval. These minutes are evidence,
     * not an entitlement or an approved overtime amount.
     *
     * @param  list<array{check_in_at_utc: DateTimeInterface|string|null, check_out_at_utc: DateTimeInterface|string|null}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string|null}>  $breaks
     * C5 (2026-12-16 hardening): seconds are aggregated BEFORE flooring.
     * before/after minutes are each floored for display, but
     * total_recorded_minutes floors the summed seconds once — 30s
     * before + 30s after is 1 recorded minute, not 0. The *_seconds
     * fields let callers aggregate across sessions the same way.
     *
     * @return array{before_shift_minutes: int, after_shift_minutes: int, total_recorded_minutes: int, before_shift_seconds: int, after_shift_seconds: int, total_recorded_seconds: int}
     */
    public function calculate(string $shiftStartUtc, string $shiftEndUtc, array $sessions, array $breaks): array
    {
        $start = CarbonImmutable::parse($shiftStartUtc)->utc()->getTimestamp();
        $end = CarbonImmutable::parse($shiftEndUtc)->utc()->getTimestamp();
        if ($end <= $start) {
            throw new InvalidArgumentException('The scheduled interval is invalid.');
        }

        $work = $this->intervals($sessions, 'check_in_at_utc', 'check_out_at_utc');
        $rest = $this->intervals($breaks, 'started_at_utc', 'ended_at_utc');
        $before = 0;
        $after = 0;
        foreach ($work as [$in, $out]) {
            $before += max(0, min($out, $start) - $in);
            $after += max(0, $out - max($in, $end));
            foreach ($rest as [$breakStart, $breakEnd]) {
                $before -= max(0, min($out, $start, $breakEnd) - max($in, $breakStart));
                $after -= max(0, min($out, $breakEnd) - max($in, $end, $breakStart));
            }
        }

        $before = max(0, $before);
        $after = max(0, $after);

        return [
            'before_shift_minutes' => intdiv($before, 60),
            'after_shift_minutes' => intdiv($after, 60),
            'total_recorded_minutes' => intdiv($before + $after, 60),
            'before_shift_seconds' => $before,
            'after_shift_seconds' => $after,
            'total_recorded_seconds' => $before + $after,
        ];
    }

    /** @param array<int, array<string, DateTimeInterface|string|null>> $rows
     * @return list<array{0: int, 1: int}>
     */
    private function intervals(array $rows, string $startKey, string $endKey): array
    {
        $intervals = [];
        foreach ($rows as $row) {
            if (! isset($row[$startKey], $row[$endKey])) {
                throw new InvalidArgumentException('Only verified, closed intervals can be counted.');
            }
            $start = CarbonImmutable::parse($row[$startKey])->utc()->getTimestamp();
            $end = CarbonImmutable::parse($row[$endKey])->utc()->getTimestamp();
            if ($end <= $start) {
                throw new InvalidArgumentException('An interval has invalid boundaries.');
            }
            $intervals[] = [$start, $end];
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $previousEnd = null;
        foreach ($intervals as [$start, $end]) {
            if ($previousEnd !== null && $start < $previousEnd) {
                throw new InvalidArgumentException('Overlapping intervals require reconciliation.');
            }
            $previousEnd = $end;
        }

        return $intervals;
    }
}
