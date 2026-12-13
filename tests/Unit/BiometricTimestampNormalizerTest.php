<?php

namespace Tests\Unit;

use App\Services\Biometrics\BiometricTimestampNormalizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BiometricTimestampNormalizerTest extends TestCase
{
    public function test_local_timestamp_is_normalized_to_utc_with_microseconds(): void
    {
        $actual = (new BiometricTimestampNormalizer)->normalize('2026-01-15 09:15:30.123456', 'Asia/Kolkata');

        $this->assertSame('2026-01-15 03:45:30.123456', $actual->format('Y-m-d H:i:s.u'));
        $this->assertSame('UTC', $actual->getTimezone()->getName());
    }

    public function test_offset_timestamp_must_agree_with_source_timezone(): void
    {
        $normalizer = new BiometricTimestampNormalizer;
        $valid = $normalizer->normalize('2026-01-15T09:15:30.1+05:30', 'Asia/Kolkata');

        $this->assertSame('2026-01-15 03:45:30.100000', $valid->format('Y-m-d H:i:s.u'));
        $this->expectException(InvalidArgumentException::class);
        $normalizer->normalize('2026-01-15T09:15:30+00:00', 'Asia/Kolkata');
    }

    #[DataProvider('invalidLocalTimes')]
    public function test_ambiguous_nonexistent_and_malformed_local_times_are_rejected(string $timestamp, string $timezone): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BiometricTimestampNormalizer)->normalize($timestamp, $timezone);
    }

    public static function invalidLocalTimes(): array
    {
        return [
            'spring DST gap' => ['2025-03-09 02:30:00', 'America/New_York'],
            'fall DST overlap' => ['2025-11-02 01:30:00', 'America/New_York'],
            'invalid calendar date' => ['2025-02-30 10:00:00', 'Asia/Kolkata'],
            'unsupported format' => ['15/01/2026 09:15', 'Asia/Kolkata'],
            'unknown timezone' => ['2026-01-15 09:15:30', 'Mars/Olympus_Mons'],
        ];
    }

    public function test_dst_timestamp_with_explicit_valid_offset_is_accepted(): void
    {
        $actual = (new BiometricTimestampNormalizer)->normalize('2025-11-02T01:30:00-04:00', 'America/New_York');

        $this->assertSame('2025-11-02 05:30:00.000000', $actual->format('Y-m-d H:i:s.u'));
    }
}
