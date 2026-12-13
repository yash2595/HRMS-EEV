<?php

namespace App\Services\Employees;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final readonly class TeamLeadershipPeriod
{
    public CarbonImmutable $from;

    public ?CarbonImmutable $to;

    public function __construct(CarbonInterface $from, ?CarbonInterface $to = null)
    {
        $this->from = CarbonImmutable::instance($from)->utc();
        $this->to = $to === null ? null : CarbonImmutable::instance($to)->utc();

        if ($this->to !== null && $this->to->lessThanOrEqualTo($this->from)) {
            throw new InvalidArgumentException('The end time must be later than the start time.');
        }
    }

    public function overlaps(self $other): bool
    {
        return ($this->to === null || $this->to->greaterThan($other->from))
            && ($other->to === null || $other->to->greaterThan($this->from));
    }
}
