<?php

namespace Tests\Unit;

use App\Services\Employees\LoginLocationPolicy;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class LoginLocationPolicyTest extends TestCase
{
    public function test_valid_boundaries_and_key_order_are_accepted(): void
    {
        $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');
        $payload = [
            'captured_at' => '2026-12-01T09:58:00Z',
            'accuracy_meters' => 100,
            'longitude' => 180,
            'latitude' => -90,
        ];

        $this->assertNull(app(LoginLocationPolicy::class)->error($payload, $now));
    }

    public function test_invalid_coordinates_accuracy_and_shape_are_rejected(): void
    {
        $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');
        $valid = ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20, 'captured_at' => '2026-12-01T09:59:00Z'];
        $policy = app(LoginLocationPolicy::class);

        foreach ([
            null,
            array_replace($valid, ['latitude' => 90.001]),
            array_replace($valid, ['longitude' => -180.001]),
            array_replace($valid, ['latitude' => '19.076']),
            array_replace($valid, ['accuracy_meters' => 0]),
            array_replace($valid, ['accuracy_meters' => 1001]),
            array_replace($valid, ['accuracy_meters' => INF]),
            array_diff_key($valid, ['captured_at' => true]),
            $valid + ['exempt' => true],
        ] as $invalid) {
            $this->assertNotNull($policy->error($invalid, $now));
        }
    }

    public function test_stale_future_and_malformed_timestamps_are_rejected(): void
    {
        $now = CarbonImmutable::parse('2026-12-01T10:00:00Z');
        $valid = ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20, 'captured_at' => '2026-12-01T10:00:00Z'];
        $policy = app(LoginLocationPolicy::class);

        foreach (['2026-12-01T09:57:59Z', '2026-12-01T10:00:11Z', 'not-a-date', '2026-12-01', '2026-02-30T10:00:00Z'] as $timestamp) {
            $this->assertNotNull($policy->error(array_replace($valid, ['captured_at' => $timestamp]), $now));
        }
    }
}
