<?php

namespace App\Support\Attendance;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AttendanceSessionWindow
{
    private function __construct(
        public ?DateTimeImmutable $checkInAtUtc,
        public ?DateTimeImmutable $checkOutAtUtc,
    ) {}

    public static function fromUtc(DateTimeInterface|string|null $checkInAtUtc, DateTimeInterface|string|null $checkOutAtUtc): self
    {
        $utc = new DateTimeZone('UTC');
        $checkIn = self::parse($checkInAtUtc, $utc);
        $checkOut = self::parse($checkOutAtUtc, $utc);

        if ($checkIn === null && $checkOut === null) {
            throw new InvalidArgumentException('A session requires at least one timestamp.');
        }

        if ($checkIn !== null && $checkOut !== null && $checkOut <= $checkIn) {
            throw new InvalidArgumentException('The check-out timestamp must follow check-in.');
        }

        return new self($checkIn, $checkOut);
    }

    public function overlaps(self $other): bool
    {
        // A missing boundary is open-ended, not "no overlap": a null
        // check-in reaches back to -infinity (e.g. a punch-out-only
        // biometric row) and a null check-out runs to +infinity (an
        // open session). Returning false for nulls let such sessions
        // silently overlap anything. Touching endpoints still do not
        // overlap (strict <, same as complete windows).
        $startsBeforeOtherEnds = $this->checkInAtUtc === null
            || $other->checkOutAtUtc === null
            || $this->checkInAtUtc < $other->checkOutAtUtc;
        $otherStartsBeforeThisEnds = $other->checkInAtUtc === null
            || $this->checkOutAtUtc === null
            || $other->checkInAtUtc < $this->checkOutAtUtc;

        return $startsBeforeOtherEnds && $otherStartsBeforeThisEnds;
    }

    private static function parse(DateTimeInterface|string|null $value, DateTimeZone $utc): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
        }

        if (! preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\z/', $value)) {
            throw new InvalidArgumentException('UTC timestamps must use the database datetime format.');
        }

        $normalized = str_contains($value, '.')
            ? $value.str_repeat('0', 6 - strlen(substr($value, strpos($value, '.') + 1)))
            : $value.'.000000';
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, $utc);
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d H:i:s.u') !== $normalized) {
            throw new InvalidArgumentException('The UTC timestamp is invalid.');
        }

        return $parsed;
    }
}
