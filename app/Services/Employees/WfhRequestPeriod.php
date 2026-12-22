<?php

namespace App\Services\Employees;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use InvalidArgumentException;

final readonly class WfhRequestPeriod
{
    private function __construct(
        public string $type,
        public CarbonImmutable $startsAtUtc,
        public CarbonImmutable $endsAtUtc,
        private int $startOffsetSeconds,
        private int $endOffsetSeconds,
    ) {}

    public static function fromInput(string $type, string $start, string $end, CarbonInterface $now): self
    {
        if (! in_array($type, ['full_day', 'partial_day', 'multi_day'], true)) {
            throw new InvalidArgumentException('The WFH period type is invalid.');
        }

        try {
            $startInput = CarbonImmutable::parse($start);
            $endInput = CarbonImmutable::parse($end);
        } catch (\Throwable) {
            throw new InvalidArgumentException('The WFH period boundaries are invalid.');
        }

        $startsAtUtc = $startInput->utc();
        $endsAtUtc = $endInput->utc();
        if (! $endsAtUtc->greaterThan($startsAtUtc)) {
            throw new InvalidArgumentException('The WFH period end must be after its start.');
        }
        $nowUtc = CarbonImmutable::instance($now)->utc();
        if ($startsAtUtc->lessThan($nowUtc)) {
            // Same-day emergency WFH: a full-day request for TODAY may
            // be submitted after the shift has already started (its
            // start is this morning, in the past), as long as the
            // period still ends in the future. Past days, and
            // partial/multi-day periods starting in the past, stay
            // rejected.
            $sameLocalDay = $startInput->toDateString()
                === $nowUtc->setTimezone($startInput->getTimezone())->toDateString();
            if ($type !== 'full_day' || ! $sameLocalDay || ! $endsAtUtc->greaterThan($nowUtc)) {
                throw new InvalidArgumentException('A WFH request must start now or in the future. Only a same-day full-day emergency WFH request may start earlier today.');
            }
        }

        return new self($type, $startsAtUtc, $endsAtUtc, $startInput->getOffset(), $endInput->getOffset());
    }

    public function matchesTimezone(DateTimeZone $timezone): bool
    {
        return $this->startsAtUtc->setTimezone($timezone)->getOffset() === $this->startOffsetSeconds
            && $this->endsAtUtc->setTimezone($timezone)->getOffset() === $this->endOffsetSeconds;
    }

    public function overlaps(self $other): bool
    {
        return $this->startsAtUtc->lessThan($other->endsAtUtc)
            && $this->endsAtUtc->greaterThan($other->startsAtUtc);
    }
}
