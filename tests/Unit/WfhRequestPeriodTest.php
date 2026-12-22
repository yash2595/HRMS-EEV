<?php

namespace Tests\Unit;

use App\Models\EmployeeWfhRequest;
use App\Services\Employees\WfhRequestPeriod;
use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WfhRequestPeriodTest extends TestCase
{
    public function test_interval_uses_exclusive_end_boundaries_and_normalizes_to_utc(): void
    {
        $period = WfhRequestPeriod::fromInput(
            'partial_day',
            '2027-01-04T09:00:00+05:30',
            '2027-01-04T13:00:00+05:30',
            CarbonImmutable::parse('2027-01-01T00:00:00Z'),
        );

        $this->assertSame('2027-01-04 03:30:00', $period->startsAtUtc->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-04 07:30:00', $period->endsAtUtc->format('Y-m-d H:i:s'));
        $this->assertTrue($period->matchesTimezone(new DateTimeZone('Asia/Kolkata')));
        $this->assertFalse($period->matchesTimezone(new DateTimeZone('UTC')));
    }

    public function test_iana_timezone_offsets_follow_daylight_saving_boundaries(): void
    {
        $period = WfhRequestPeriod::fromInput(
            'multi_day',
            '2027-03-28T00:30:00+00:00',
            '2027-03-28T03:30:00+01:00',
            CarbonImmutable::parse('2027-03-01T00:00:00Z'),
        );

        $this->assertTrue($period->matchesTimezone(new DateTimeZone('Europe/London')));
        $this->assertEquals(2, $period->startsAtUtc->diffInHours($period->endsAtUtc));
    }

    public function test_touching_period_boundaries_do_not_overlap(): void
    {
        $now = CarbonImmutable::parse('2027-01-01T00:00:00Z');
        $first = WfhRequestPeriod::fromInput('full_day', '2027-01-04T00:00:00Z', '2027-01-05T00:00:00Z', $now);
        $next = WfhRequestPeriod::fromInput('full_day', '2027-01-05T00:00:00Z', '2027-01-06T00:00:00Z', $now);

        $this->assertFalse($first->overlaps($next));
        $this->assertTrue($first->overlaps(WfhRequestPeriod::fromInput('partial_day', '2027-01-04T23:59:00Z', '2027-01-05T01:00:00Z', $now)));
    }

    #[DataProvider('invalidWindows')]
    public function test_invalid_periods_are_rejected(string $type, string $start, string $end): void
    {
        $this->expectException(InvalidArgumentException::class);

        WfhRequestPeriod::fromInput($type, $start, $end, CarbonImmutable::parse('2027-01-01T00:00:00Z'));
    }

    public static function invalidWindows(): array
    {
        return [
            'unknown period type' => ['daily', '2027-01-04T09:00:00Z', '2027-01-04T10:00:00Z'],
            'zero length' => ['partial_day', '2027-01-04T09:00:00Z', '2027-01-04T09:00:00Z'],
            'negative duration' => ['partial_day', '2027-01-04T10:00:00Z', '2027-01-04T09:00:00Z'],
            'past start' => ['full_day', '2026-12-31T23:00:00Z', '2027-01-01T01:00:00Z'],
        ];
    }

    public function test_same_day_full_day_emergency_wfh_may_start_earlier_today(): void
    {
        // Emergency at 10:30 IST: full-day WFH for today starts at the
        // 09:00 shift start (already past) and ends 18:00 today.
        $period = WfhRequestPeriod::fromInput(
            'full_day',
            '2026-12-19T09:00:00+05:30',
            '2026-12-19T18:00:00+05:30',
            CarbonImmutable::parse('2026-12-19T10:30:00+05:30'),
        );
        $this->assertSame('2026-12-19 03:30:00', $period->startsAtUtc->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-19 12:30:00', $period->endsAtUtc->format('Y-m-d H:i:s'));

        // Past-day full-day, same-day partial-day with a past start,
        // and a same-day full-day that already ended stay rejected.
        foreach ([
            ['full_day', '2026-12-18T09:00:00+05:30', '2026-12-18T18:00:00+05:30'],
            ['partial_day', '2026-12-19T09:00:00+05:30', '2026-12-19T13:00:00+05:30'],
            ['multi_day', '2026-12-19T09:00:00+05:30', '2026-12-21T18:00:00+05:30'],
            ['full_day', '2026-12-19T09:00:00+05:30', '2026-12-19T10:00:00+05:30'],
        ] as [$type, $start, $end]) {
            try {
                WfhRequestPeriod::fromInput($type, $start, $end,
                    CarbonImmutable::parse('2026-12-19T10:30:00+05:30'));
                $this->fail("Expected {$type} {$start} to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_valid_status_transitions_are_allowed(): void
    {
        $request = new EmployeeWfhRequest;
        $request->status = 'pending';
        $this->assertTrue($request->allowsTransitionTo('approved'));
        $this->assertTrue($request->allowsTransitionTo('rejected'));
        $this->assertTrue($request->allowsTransitionTo('cancelled'));
        $this->assertFalse($request->allowsTransitionTo('revoked'));

        $request->status = 'approved';
        $this->assertTrue($request->allowsTransitionTo('revoked'));
        $this->assertFalse($request->allowsTransitionTo('cancelled'));

        $request->status = 'rejected';
        $this->assertFalse($request->allowsTransitionTo('approved'));
    }
}
