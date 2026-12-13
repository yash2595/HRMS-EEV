<?php

namespace App\Services\Biometrics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class BiometricTimestampNormalizer
{
    public function normalize(string $timestamp, string $timezone): DateTimeImmutable
    {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException('Unrecognized source timezone.');
        }

        $zone = new DateTimeZone($timezone);

        if (preg_match('/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/', $timestamp, $parts) === 1) {
            return $this->normalizeLocalTimestamp($parts[1], $parts[2] ?? '', $zone);
        }

        if (preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\z/', $timestamp, $parts) === 1) {
            return $this->normalizeOffsetTimestamp($parts[1], $parts[2] ?? '', $parts[3], $zone);
        }

        throw new InvalidArgumentException('Timestamp format is not supported.');
    }

    private function normalizeLocalTimestamp(string $local, string $fraction, DateTimeZone $zone): DateTimeImmutable
    {
        $microseconds = str_pad($fraction, 6, '0', STR_PAD_RIGHT);
        $wallTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $local.'.'.$microseconds, new DateTimeZone('UTC'));

        if ($wallTime === false || $this->hasDateParseErrors()) {
            throw new InvalidArgumentException('Timestamp is invalid.');
        }

        $wallString = $wallTime->format('Y-m-d H:i:s.u');
        $wallEpoch = $wallTime->getTimestamp();
        $transitions = $zone->getTransitions($wallEpoch - 172800, $wallEpoch + 172800);
        $offsets = is_array($transitions)
            ? array_unique(array_column($transitions, 'offset'))
            : [(new DateTimeImmutable('@'.$wallEpoch))->setTimezone($zone)->getOffset()];
        $matches = [];

        foreach ($offsets as $offset) {
            $candidateEpoch = $wallEpoch - (int) $offset;
            $candidateUtc = DateTimeImmutable::createFromFormat('U.u', $candidateEpoch.'.'.$microseconds, new DateTimeZone('UTC'));
            if ($candidateUtc === false) {
                continue;
            }
            $candidate = $candidateUtc->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s.u') === $wallString) {
                $matches[$candidate->getTimestamp()] = $candidate;
            }
        }

        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Local timestamp is ambiguous or does not exist in the source timezone.');
        }

        return array_values($matches)[0]->setTimezone(new DateTimeZone('UTC'));
    }

    private function normalizeOffsetTimestamp(string $local, string $fraction, string $offset, DateTimeZone $zone): DateTimeImmutable
    {
        $microseconds = str_pad($fraction, 6, '0', STR_PAD_RIGHT);
        $canonicalOffset = $offset === 'Z' ? '+00:00' : $offset;
        $instant = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s.uP', $local.'.'.$microseconds.$canonicalOffset);

        if ($instant === false || $this->hasDateParseErrors()) {
            throw new InvalidArgumentException('Timestamp is invalid.');
        }

        $providedOffset = $instant->getOffset();
        if ($instant->setTimezone($zone)->getOffset() !== $providedOffset) {
            throw new InvalidArgumentException('Timestamp offset does not match the source timezone.');
        }

        return $instant->setTimezone(new DateTimeZone('UTC'));
    }

    private function hasDateParseErrors(): bool
    {
        $errors = DateTimeImmutable::getLastErrors();

        return is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
    }
}
