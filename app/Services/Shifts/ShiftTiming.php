<?php

namespace App\Services\Shifts;

use InvalidArgumentException;

class ShiftTiming
{
    public static function durationMinutes(string $startTime, string $endTime): int
    {
        $start = self::minuteOfDay($startTime);
        $end = self::minuteOfDay($endTime);

        if ($start === $end) {
            throw new InvalidArgumentException('Shift start and end times cannot be equal.');
        }

        return ($end - $start + 1440) % 1440;
    }

    public static function paidMinutes(string $startTime, string $endTime, int $breakMinutes): int
    {
        $duration = self::durationMinutes($startTime, $endTime);

        if ($breakMinutes < 0 || $breakMinutes >= $duration) {
            throw new InvalidArgumentException('Break must be non-negative and shorter than the shift.');
        }

        return $duration - $breakMinutes;
    }

    private static function minuteOfDay(string $time): int
    {
        if (! preg_match('/\A([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?\z/D', $time, $parts)) {
            throw new InvalidArgumentException('Time must use the 24-hour HH:MM or HH:MM:SS format.');
        }

        return ((int) $parts[1] * 60) + (int) $parts[2];
    }
}
