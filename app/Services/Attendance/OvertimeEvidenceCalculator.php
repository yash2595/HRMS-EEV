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
     * @return array{before_shift_minutes: int, after_shift_minutes: int, total_recorded_minutes: int}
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

        $beforeMinutes = intdiv($before, 60);
        $afterMinutes = intdiv($after, 60);

        return [
            'before_shift_minutes' => $beforeMinutes,
            'after_shift_minutes' => $afterMinutes,
            'total_recorded_minutes' => $beforeMinutes + $afterMinutes,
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
