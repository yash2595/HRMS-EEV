<?php

namespace App\Services\Employees;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

class LoginLocationPolicy
{
    public function error(mixed $location, CarbonImmutable $now): ?string
    {
        if (! is_array($location) || count($location) !== 4
            || array_diff(['latitude', 'longitude', 'accuracy_meters', 'captured_at'], array_keys($location)) !== []) {
            return 'invalid_payload';
        }

        foreach (['latitude', 'longitude', 'accuracy_meters'] as $field) {
            if (! is_int($location[$field]) && ! is_float($location[$field])) {
                return 'invalid_coordinates';
            }

            if (! is_finite((float) $location[$field])) {
                return 'invalid_coordinates';
            }
        }

        if ($location['latitude'] < -90 || $location['latitude'] > 90
            || $location['longitude'] < -180 || $location['longitude'] > 180) {
            return 'invalid_coordinates';
        }

        $maximumAccuracy = app(PolicySettings::class)->loginLocationMaxAccuracyMeters();
        if ($maximumAccuracy <= 0 || ! is_finite($maximumAccuracy)
            || $location['accuracy_meters'] <= 0 || $location['accuracy_meters'] > $maximumAccuracy) {
            return 'inaccurate';
        }

        if (! is_string($location['captured_at'])
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $location['captured_at']) !== 1) {
            return 'invalid_timestamp';
        }

        $timestamp = str_ends_with($location['captured_at'], 'Z')
            ? substr($location['captured_at'], 0, -1).'+00:00'
            : $location['captured_at'];
        $format = str_contains($timestamp, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
        $parsed = DateTimeImmutable::createFromFormat($format, $timestamp);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return 'invalid_timestamp';
        }

        $capturedAt = CarbonImmutable::instance($parsed)->utc();

        return $this->timestampError($capturedAt, $now);
    }

    public function timestampError(mixed $capturedAt, CarbonImmutable $now): ?string
    {
        if (! $capturedAt instanceof CarbonImmutable) {
            if (! is_string($capturedAt)) {
                return 'invalid_timestamp';
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $capturedAt) !== 1) {
                return 'invalid_timestamp';
            }

            $timestamp = str_ends_with($capturedAt, 'Z')
                ? substr($capturedAt, 0, -1).'+00:00'
                : $capturedAt;
            $format = str_contains($timestamp, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
            $parsed = DateTimeImmutable::createFromFormat($format, $timestamp);
            $errors = DateTimeImmutable::getLastErrors();

            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return 'invalid_timestamp';
            }

            $capturedAt = CarbonImmutable::instance($parsed)->utc();
        }

        $maxAge = app(PolicySettings::class)->loginLocationMaxAgeSeconds();
        $futureSkew = app(PolicySettings::class)->loginLocationFutureSkewSeconds();
        $age = (float) $now->format('U.u') - (float) $capturedAt->format('U.u');

        return $maxAge < 1 || $futureSkew < 0 || $age < -$futureSkew || $age > $maxAge
            ? 'stale_timestamp'
            : null;
    }
}
