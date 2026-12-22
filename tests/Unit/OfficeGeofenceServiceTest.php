<?php

namespace Tests\Unit;

use App\Models\Office;
use App\Models\Employee;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\OfficeGeofenceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class OfficeGeofenceServiceTest extends TestCase
{
    public function test_acceptable_accuracy_is_checked_separately_from_the_configured_radius(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 7,
            'status' => 'active',
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'geofence_radius_meters' => 100,
        ]);
        $location = [
            'latitude' => 28.6146168,
            'longitude' => 77.3671,
            'accuracy_meters' => 95,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        $result = app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);

        $this->assertSame(7, $result['office_id']);
        $this->assertLessThan(100, $result['distance_meters']);
        $this->assertSame(100, $result['radius_meters']);
    }

    public function test_published_noida_office_pin_is_inside_the_default_geofence(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 8,
            'status' => 'active',
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'geofence_radius_meters' => 100,
        ]);
        $location = [
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'accuracy_meters' => 97,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        $result = app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);

        $this->assertSame(8, $result['office_id']);
        $this->assertSame(0.0, $result['distance_meters']);
        $this->assertSame(100, $result['radius_meters']);
    }

    public function test_inaccurate_and_outside_radius_locations_are_still_rejected(): void
    {
        $office = new Office;
        $office->forceFill([
            'id' => 7,
            'status' => 'active',
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'geofence_radius_meters' => 100,
        ]);
        $service = app(OfficeGeofenceService::class);
        $validLocation = [
            'latitude' => 28.6146168,
            'longitude' => 77.3668152,
            'accuracy_meters' => 95,
            'captured_at' => now('UTC')->toIso8601String(),
        ];

        try {
            $service->verifyAgainstOffice($office, array_replace($validLocation, ['accuracy_meters' => 1001]));
            $this->fail('Location accuracy above the configured maximum must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }

        try {
            $service->verifyAgainstOffice($office, array_replace($validLocation, ['longitude' => 77.369]));
            $this->fail('A location outside the configured office radius must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }
    }

    public function test_uncertainty_aware_boundary_accepts_inaccurate_but_overlapping_fix(): void
    {
        // Desktop Wi-Fi/IP fix estimated ~545 m from the office pin with
        // ±400 m accuracy while physically inside: distance - accuracy
        // (145 m) <= radius (250 m), so it must pass by default.
        config(['auth.location.max_accuracy_meters' => 1000]);
        $office = $this->office();
        $location = $this->location(['latitude' => 28.619579, 'accuracy_meters' => 400]);

        $result = app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);

        $this->assertGreaterThan(250, $result['distance_meters']);
        $this->assertLessThanOrEqual(250, $result['boundary_distance_meters']);
        $this->assertSame(400.0, $result['accuracy_meters']);
    }

    public function test_definitely_outside_fix_is_rejected_with_exact_numbers(): void
    {
        // Same ~545 m estimate with ±100 m accuracy: 545 - 100 = 445 m
        // > 250 m radius, definitely outside.
        config(['auth.location.max_accuracy_meters' => 1000]);
        $office = $this->office();
        $location = $this->location(['latitude' => 28.619579, 'accuracy_meters' => 100]);

        try {
            app(OfficeGeofenceService::class)->verifyAgainstOffice($office, $location);
            $this->fail('A definitely-outside location must be rejected.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['location'][0];
            $this->assertStringContainsString('outside the office area', $message);
            $this->assertStringContainsString('browser accuracy ±100 m', $message);
            $this->assertStringContainsString('allowed radius 250 m', $message);
        }
    }

    public function test_expiry_limited_production_attendance_test_bypass_only_allows_nearby_locations_and_logs_without_coordinates(): void
    {
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $office = $this->office();
        $employee = new Employee;
        $employee->forceFill(['id' => 42]);
        $location = $this->location(['latitude' => 28.619679]); // About 556 m from the office pin.
        $assignments = Mockery::mock(EmployeeOfficeAssignmentResolver::class);
        $assignments->shouldReceive('officeAt')->once()->with($employee, $now)->andReturn($office);
        $service = new OfficeGeofenceService($assignments);

        config([
            'app.env' => 'production',
            'auth.location.max_accuracy_meters' => 100,
            'auth.location.attendance_test_geofence_bypass_until' => '2026-12-08T13:00:00Z',
        ]);
        Log::spy();

        $result = $service->verifyAttendance($employee, $location, $now, 7);

        $this->assertSame(7, $result['office_id']);
        $this->assertGreaterThan(250, $result['distance_meters']);
        $this->assertLessThanOrEqual(1000, $result['distance_meters']);
        $this->assertTrue($result['geofence_test_bypassed']);
        Log::shouldHaveReceived('warning')->once()->with('attendance.office_geofence_test_bypass_used', Mockery::on(
            fn (array $context): bool => $context['employee_id'] === 42
                && $context['office_id'] === 7
                && $context['distance_meters'] > 250
                && ! array_key_exists('latitude', $context)
                && ! array_key_exists('longitude', $context),
        ));
    }

    public function test_attendance_test_bypass_fails_closed_outside_production_when_expired_or_over_24_hours(): void
    {
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $location = $this->location(['latitude' => 28.619679]);

        foreach ([
            ['testing', '2026-12-08T13:00:00Z'],
            ['production', '2026-12-08T11:59:59Z'],
            ['production', '2026-12-09T12:00:01Z'],
            ['production', 'not-an-iso-timestamp'],
        ] as [$environment, $expiry]) {
            $office = $this->office();
            $employee = new Employee;
            $employee->forceFill(['id' => 42]);
            $assignments = Mockery::mock(EmployeeOfficeAssignmentResolver::class);
            $assignments->shouldReceive('officeAt')->once()->andReturn($office);
            $service = new OfficeGeofenceService($assignments);
            config([
                'app.env' => $environment,
                'auth.location.max_accuracy_meters' => 100,
                'auth.location.attendance_test_geofence_bypass_until' => $expiry,
            ]);

            try {
                $service->verifyAttendance($employee, $location, $now, 7);
                $this->fail('A disabled or invalid test bypass must keep enforcing the office radius.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('location', $exception->errors());
            }
        }
    }

    public function test_attendance_test_bypass_keeps_accuracy_checks_and_rejects_locations_beyond_one_kilometer(): void
    {
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $office = $this->office();
        $employee = new Employee;
        $employee->forceFill(['id' => 42]);
        $assignments = Mockery::mock(EmployeeOfficeAssignmentResolver::class);
        $assignments->shouldReceive('officeAt')->twice()->andReturn($office);
        $service = new OfficeGeofenceService($assignments);
        config([
            'app.env' => 'production',
            'auth.location.max_accuracy_meters' => 100,
            'auth.location.attendance_test_geofence_bypass_until' => '2026-12-08T13:00:00Z',
        ]);

        foreach ([
            $this->location(['latitude' => 28.619679, 'accuracy_meters' => 101]),
            $this->location(['latitude' => 28.629679]), // More than 1 km from the office pin.
        ] as $location) {
            try {
                $service->verifyAttendance($employee, $location, $now, 7);
                $this->fail('The temporary distance exception must not bypass accuracy or the 1 km cap.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('location', $exception->errors());
            }
        }
    }

    /** @param array<string, mixed> $overrides */
    private function location(array $overrides = []): array
    {
        return array_replace([
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'accuracy_meters' => 50,
            'captured_at' => '2026-12-08T12:00:00Z',
        ], $overrides);
    }

    private function office(): Office
    {
        $office = new Office;
        $office->forceFill([
            'id' => 7,
            'name' => 'E2V Headquarters',
            'status' => 'active',
            'latitude' => 28.614679,
            'longitude' => 77.366101,
            'geofence_radius_meters' => 250,
        ]);

        return $office;
    }
}
