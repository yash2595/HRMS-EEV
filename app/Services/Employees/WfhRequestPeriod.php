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
        if ($startsAtUtc->lessThan(CarbonImmutable::instance($now)->utc())) {
            throw new InvalidArgumentException('A WFH request must start now or in the future.');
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
