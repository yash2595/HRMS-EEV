<?php

namespace App\Services\Desktop;

use Carbon\CarbonImmutable;

class DesktopPresenceMetricsCalculator
{
    /**
     * @param iterable<object|array<string, mixed>> $intervals
     * @return array{active_seconds: int, idle_seconds: int, unverified_seconds: int, interval_count: int}
     */
    public function aggregate(iterable $intervals): array
    {
        $activeMicros = 0;
        $idleMicros = 0;
        $unverifiedMicros = 0;
        $count = 0;

        foreach ($intervals as $interval) {
            $read = static fn (string $key): mixed => is_array($interval) ? ($interval[$key] ?? null) : ($interval->{$key} ?? null);
            $startedAt = $read('started_at_utc');
            $endedAt = $read('ended_at_utc');
            if ($startedAt === null || $endedAt === null) {
                continue;
            }

            $durationMicros = CarbonImmutable::parse($endedAt)->utc()->getPreciseTimestamp(6)
                - CarbonImmutable::parse($startedAt)->utc()->getPreciseTimestamp(6);
            if ($durationMicros <= 0) {
                continue;
            }
            $count++;

            if ($read('connectivity_state') !== 'connected') {
                $unverifiedMicros += $durationMicros;
            } elseif ($read('activity_state') === 'system_active') {
                $activeMicros += $durationMicros;
            } elseif ($read('activity_state') === 'system_idle') {
                $idleMicros += $durationMicros;
            } else {
                $unverifiedMicros += $durationMicros;
            }
        }

        // QA D4 (2026-12-17): largest-remainder allocation (same rule as
        // WorkModeSummaryCalculator) instead of per-bucket truncation, so
        // the three buckets always sum to the floor of the total tracked
        // microseconds and companion vs dashboard cannot differ by a
        // whole second on sub-second boundaries.
        [$activeSeconds, $idleSeconds, $unverifiedSeconds] = self::allocateSeconds(
            [$activeMicros, $idleMicros, $unverifiedMicros],
        );

        return [
            'active_seconds' => $activeSeconds,
            'idle_seconds' => $idleSeconds,
            'unverified_seconds' => $unverifiedSeconds,
            'interval_count' => $count,
        ];
    }

    /**
     * @param  list<int>  $microBuckets
     * @return list<int>
     */
    private static function allocateSeconds(array $microBuckets): array
    {
        $floors = array_map(static fn (int $micros): int => intdiv(max(0, $micros), 1_000_000), $microBuckets);
        $remainder = intdiv(array_sum(array_map(static fn (int $m): int => max(0, $m), $microBuckets)), 1_000_000)
            - array_sum($floors);
        if ($remainder <= 0) {
            return array_values($floors);
        }
        $order = array_keys($microBuckets);
        usort($order, static function (int $a, int $b) use ($microBuckets): int {
            $fractionA = max(0, $microBuckets[$a]) % 1_000_000;
            $fractionB = max(0, $microBuckets[$b]) % 1_000_000;

            return $fractionB <=> $fractionA ?: $a <=> $b;
        });
        foreach ($order as $index) {
            if ($remainder <= 0) {
                break;
            }
            $floors[$index]++;
            $remainder--;
        }

        return array_values($floors);
    }
}
