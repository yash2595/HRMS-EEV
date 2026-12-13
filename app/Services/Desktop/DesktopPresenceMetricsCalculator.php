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

        return [
            'active_seconds' => intdiv($activeMicros, 1_000_000),
            'idle_seconds' => intdiv($idleMicros, 1_000_000),
            'unverified_seconds' => intdiv($unverifiedMicros, 1_000_000),
            'interval_count' => $count,
        ];
    }
}
