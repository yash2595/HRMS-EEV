<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\Office;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OfficeGeofenceService
{
    private const ATTENDANCE_TEST_MAX_DISTANCE_METERS = 1000;

    public function __construct(private readonly EmployeeOfficeAssignmentResolver $assignments) {}

    public function effectiveOffice(Employee $employee, CarbonImmutable $at): Office
    {
        $office = $this->assignments->officeAt($employee, $at);
        if ($office === null) {
            throw ValidationException::withMessages(['location' => 'No active office assignment is effective at this time.']);
        }

        return $office;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int}
     */
    public function verify(Employee $employee, array $location, CarbonImmutable $at, ?int $requestedOfficeId = null, ?bool $allowAccuracyOverlap = null): array
    {
        $office = $this->effectiveOffice($employee, $at);
        if ($requestedOfficeId !== null && $requestedOfficeId !== (int) $office->getKey()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not effective for this employee.']);
        }

        $result = $this->measureAgainstOffice($office, $location, false, $allowAccuracyOverlap);

        return $result;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int, geofence_test_bypassed?: bool}
     */
    public function verifyAttendance(Employee $employee, array $location, CarbonImmutable $at, ?int $requestedOfficeId = null): array
    {
        $office = $this->effectiveOffice($employee, $at);
        if ($requestedOfficeId !== null && $requestedOfficeId !== (int) $office->getKey()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not effective for this employee.']);
        }

        $bypassUntil = $this->attendanceTestBypassExpiry($at);
        $result = $this->measureAgainstOffice($office, $location, $bypassUntil !== null);

        if ($bypassUntil !== null && $result['boundary_distance_meters'] > $result['radius_meters']) {
            if ($result['distance_meters'] > self::ATTENDANCE_TEST_MAX_DISTANCE_METERS) {
                throw ValidationException::withMessages([
                    'location' => $this->outsideMessage($office, $result['distance_meters'], (float) $location['accuracy_meters'], $result['radius_meters']),
                ]);
            }

            $result['geofence_test_bypassed'] = true;
            Log::warning('attendance.office_geofence_test_bypass_used', [
                'employee_id' => (int) $employee->getKey(),
                'office_id' => (int) $office->getKey(),
                'distance_meters' => (int) round($result['distance_meters']),
                'radius_meters' => $result['radius_meters'],
                'expires_at_utc' => $bypassUntil->toIso8601String(),
            ]);
        }

        return $result;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int}
     */
    public function verifyAgainstOffice(Office $office, array $location): array
    {
        return $this->measureAgainstOffice($office, $location, false);
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int, location_status: 'INSIDE'|'OUTSIDE'}
     */
    public function classify(Employee $employee, array $location, CarbonImmutable $at, ?int $requestedOfficeId = null): array
    {
        $office = $this->effectiveOffice($employee, $at);
        if ($requestedOfficeId !== null && $requestedOfficeId !== (int) $office->getKey()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not effective for this employee.']);
        }

        $result = $this->measureAgainstOffice($office, $location, true);
        $result['location_status'] = $result['boundary_distance_meters'] <= $result['radius_meters'] ? 'INSIDE' : 'OUTSIDE';

        return $result;
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location
     * @return array{office_id: int, distance_meters: float, radius_meters: int}
     */
    private function measureAgainstOffice(Office $office, array $location, bool $allowOutsideRadiusForTest, ?bool $allowAccuracyOverlap = null): array
    {
        if ($office->status !== 'active' || $office->trashed()) {
            throw ValidationException::withMessages(['office_id' => 'The selected office is not active.']);
        }
        if ($office->latitude === null || $office->longitude === null || $office->geofence_radius_meters === null) {
            throw ValidationException::withMessages(['location' => 'The assigned office has no approved geofence.']);
        }
        $maximumRadius = app(PolicySettings::class)->loginGeofenceMaxOfficeRadiusMeters();
        if ($maximumRadius < 1 || $maximumRadius > 100000
            || (int) $office->geofence_radius_meters < 1 || (int) $office->geofence_radius_meters > $maximumRadius) {
            throw ValidationException::withMessages(['location' => 'The assigned office geofence is not valid.']);
        }

        $maximumAccuracy = app(PolicySettings::class)->loginLocationMaxAccuracyMeters();
        $accuracy = $location['accuracy_meters'] ?? null;
        if (! is_numeric($accuracy) || ! is_finite((float) $accuracy)
            || $maximumAccuracy <= 0 || ! is_finite($maximumAccuracy)
            || (float) $accuracy <= 0 || (float) $accuracy > $maximumAccuracy) {
            throw ValidationException::withMessages(['location' => sprintf(
                'Location accuracy is too low: your browser reported ±%d m and the maximum accepted is %d m. Turn on Windows Location services, allow location for this site, keep Wi-Fi on, and retry.',
                is_numeric($accuracy) ? (int) round((float) $accuracy) : 0, (int) round($maximumAccuracy),
            )]);
        }

        $distance = $this->distanceMeters((float) $location['latitude'], (float) $location['longitude'],
            (float) $office->latitude, (float) $office->longitude);
        $radius = (int) $office->geofence_radius_meters;
        // Uncertainty-aware boundary (default ON, env
        // LOGIN_LOCATION_ALLOW_ACCURACY_OVERLAP=false disables): a desktop
        // browser fix is an estimate ±accuracy, so the employee is inside
        // when distance - accuracy <= radius and definitely outside only
        // when distance - accuracy > radius. Accuracy stays capped above,
        // so this cannot be stretched beyond the configured cap.
        $overlap = $allowAccuracyOverlap ?? (bool) config('auth.location.allow_accuracy_overlap', true);
        $distanceForBoundary = $overlap ? max(0.0, $distance - (float) $accuracy) : $distance;
        if ($distanceForBoundary > $radius && ! $allowOutsideRadiusForTest) {
            throw ValidationException::withMessages([
                'location' => $this->outsideMessage($office, $distance, (float) $accuracy, $radius),
            ]);
        }

        return [
            'office_id' => (int) $office->getKey(),
            'distance_meters' => $distance,
            'boundary_distance_meters' => $distanceForBoundary,
            'accuracy_meters' => (float) $accuracy,
            'radius_meters' => $radius,
        ];
    }

    private function outsideMessage(Office $office, float $distance, float $accuracy, int $radius): string
    {
        return sprintf(
            'You appear to be outside the office area: measured %d m from %s (browser accuracy ±%d m), allowed radius %d m. If you are inside the office, allow precise location for this site, keep Wi-Fi on, and retry; otherwise move inside the office area or use approved WFH.',
            (int) round($distance), $office->name ?: 'office', (int) round($accuracy), $radius,
        );
    }

    private function attendanceTestBypassExpiry(CarbonImmutable $now): ?CarbonImmutable
    {
        if ((string) config('app.env') !== 'production') {
            return null;
        }

        $value = config('auth.location.attendance_test_geofence_bypass_until');
        if (! is_string($value) || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:Z|[+-]\\d{2}:\\d{2})$/D', trim($value)) !== 1) {
            return null;
        }

        try {
            $expiresAt = CarbonImmutable::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }

        $now = $now->utc();
        if ($expiresAt->lessThanOrEqualTo($now) || $expiresAt->greaterThan($now->addHours(24))) {
            return null;
        }

        return $expiresAt;
    }

    public function distanceMeters(float $latitude, float $longitude, float $siteLatitude, float $siteLongitude): float
    {
        $latitudeDelta = deg2rad($siteLatitude - $latitude);
        $longitudeDelta = deg2rad($siteLongitude - $longitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($siteLatitude)) * sin($longitudeDelta / 2) ** 2;

        return 6371008.8 * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string} $location */
    public function assertNotReplayed(Employee $employee, array $location): void
    {
        $capturedAt = CarbonImmutable::parse($location['captured_at'])->utc()->startOfSecond();
        if (DB::table('attendance_location_records')->where('employee_id', $employee->getKey())
            ->where('captured_at_utc', '>=', $capturedAt->format('Y-m-d H:i:s'))
            ->where('captured_at_utc', '<', $capturedAt->addSecond()->format('Y-m-d H:i:s'))
            ->where('latitude', $location['latitude'])->where('longitude', $location['longitude'])->exists()) {
            throw ValidationException::withMessages(['location' => 'A fresh independent location reading is required.']);
        }

        // M8 (logging-only): identical coordinates re-presented within the
        // freshness window but with a nudged timestamp pass the replay
        // check above. That is not blocked — a real user standing at their
        // desk legitimately re-reads the same fix — but it is logged so a
        // GPS-spoof replay pattern is visible in the audit trail.
        $freshnessSeconds = (int) config('auth.location.max_age_seconds', 120);
        $repeated = DB::table('attendance_location_records')->where('employee_id', $employee->getKey())
            ->where('latitude', $location['latitude'])->where('longitude', $location['longitude'])
            ->where('captured_at_utc', '>=', $capturedAt->subSeconds($freshnessSeconds)->format('Y-m-d H:i:s'))
            ->where('captured_at_utc', '<', $capturedAt->format('Y-m-d H:i:s'))
            ->exists();
        if ($repeated) {
            Log::warning('auth.location_replay_suspect: identical coordinates repeated within the freshness window.', [
                'employee_id' => $employee->getKey(),
            ]);
        }
    }
}
