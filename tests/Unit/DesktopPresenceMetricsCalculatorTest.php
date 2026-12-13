<?php

namespace Tests\Unit;

use App\Services\Desktop\DesktopPresenceMetricsCalculator;
use PHPUnit\Framework\TestCase;

class DesktopPresenceMetricsCalculatorTest extends TestCase
{
    public function test_only_connected_activity_is_counted_as_active_or_idle_and_rounding_happens_after_summing(): void
    {
        $totals = (new DesktopPresenceMetricsCalculator)->aggregate([
            [
                'activity_state' => 'system_active', 'connectivity_state' => 'connected',
                'started_at_utc' => '2026-12-09T09:00:00.000000Z', 'ended_at_utc' => '2026-12-09T09:00:01.500000Z',
            ],
            [
                'activity_state' => 'system_active', 'connectivity_state' => 'connected',
                'started_at_utc' => '2026-12-09T09:00:01.500000Z', 'ended_at_utc' => '2026-12-09T09:00:03.000000Z',
            ],
            [
                'activity_state' => 'system_idle', 'connectivity_state' => 'offline',
                'started_at_utc' => '2026-12-09T09:00:03.000000Z', 'ended_at_utc' => '2026-12-09T09:00:13.000000Z',
            ],
            [
                'activity_state' => 'system_idle', 'connectivity_state' => 'connected',
                'started_at_utc' => '2026-12-09T09:00:13.000000Z', 'ended_at_utc' => '2026-12-09T09:00:18.000000Z',
            ],
        ]);

        self::assertSame([
            'active_seconds' => 3,
            'idle_seconds' => 5,
            'unverified_seconds' => 10,
            'interval_count' => 4,
        ], $totals);
    }
}
