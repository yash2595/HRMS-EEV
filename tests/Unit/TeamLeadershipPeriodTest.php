<?php

namespace Tests\Unit;

use App\Services\Employees\TeamLeadershipPeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class TeamLeadershipPeriodTest extends TestCase
{
    public function test_adjacent_periods_do_not_overlap(): void
    {
        $first = new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-01T09:00:00+05:30'),
            CarbonImmutable::parse('2026-12-01T10:00:00+05:30'),
        );
        $second = new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-01T10:00:00+05:30'),
            CarbonImmutable::parse('2026-12-01T11:00:00+05:30'),
        );

        $this->assertFalse($first->overlaps($second));
        $this->assertSame('2026-12-01T03:30:00+00:00', $first->from->toIso8601String());
    }

    public function test_future_overlapping_periods_are_detected(): void
    {
        $first = new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-02T09:00:00Z'),
            CarbonImmutable::parse('2026-12-02T12:00:00Z'),
        );
        $second = new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-02T11:59:59Z'),
            CarbonImmutable::parse('2026-12-02T13:00:00Z'),
        );

        $this->assertTrue($first->overlaps($second));
        $this->assertTrue($second->overlaps($first));
    }

    public function test_open_ended_period_overlaps_future_assignments(): void
    {
        $openEnded = new TeamLeadershipPeriod(CarbonImmutable::parse('2026-12-01T00:00:00Z'));
        $future = new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-20T00:00:00Z'),
            CarbonImmutable::parse('2026-12-21T00:00:00Z'),
        );

        $this->assertTrue($openEnded->overlaps($future));
    }

    public function test_zero_length_or_reversed_period_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TeamLeadershipPeriod(
            CarbonImmutable::parse('2026-12-01T10:00:00Z'),
            CarbonImmutable::parse('2026-12-01T10:00:00Z'),
        );
    }
}
