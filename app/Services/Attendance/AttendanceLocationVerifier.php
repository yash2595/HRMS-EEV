<?php

namespace App\Services\Attendance;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Services\Employees\LoginLocationPolicy;
use App\Services\Employees\OfficeGeofenceService;
use App\Services\Employees\OfficeHoursSetting;
use App\Services\Employees\OfficialDutyEligibilityResolver;
use App\Services\Employees\PolicySettings;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AttendanceLocationVerifier
{
    public function __construct(
        private readonly LoginLocationPolicy $locationPolicy,
        private readonly OfficeGeofenceService $officeGeofences,
        private readonly OfficialDutyEligibilityResolver $officialDuty,
        private readonly SystemAccessSessionService $systemAccessSessions,
        private readonly AttendancePolicyContextResolver $policyContext,
        private readonly AttendancePolicyEngine $policyEngine,
        private readonly WfhEligibilityResolver $wfhEligibility,
    ) {}

    /** @return array<string, mixed> */
    public function validate(
        Employee $employee,
        string $workMode,
        ?int $officeId,
        mixed $location,
        string $workTimezone,
        CarbonImmutable $nowUtc,
        bool $enforceSessionStartPolicy = true,
    ): array {
        $nowUtc = $nowUtc->utc();
        $attendanceExemptions = (array) config('auth.location.attendance_exemption_sources', []);
        $wfhExempt = $workMode === 'remote'
            && in_array('wfh', $attendanceExemptions, true)
            && $this->wfhEligibility->isEligibleForUpdate($employee, $nowUtc);

        // Outside the Admin-specified shift — including weekends and Admin
        // holidays — NO location is required for ANY work mode, and no
        // geofence applies. After-hours work is overtime from anywhere.
        // The Dec 12 fix only exempted the remote branch; office/field
        // clock-ins after hours were still geofenced, which blocked a
        // Sunday 21:07 clock-in 546 m from the office. Inside the shift
        // the per-mode rules below stay in force.
        if ($workMode !== 'remote' && $this->isOutsideOfficeHours($nowUtc, $employee)) {
            return [
                'latitude' => null,
                'longitude' => null,
                'accuracy_meters' => null,
                'captured_at_utc' => $nowUtc,
                'verification_status' => 'not_provided',
                'approved_work_location_id' => null,
                'policy_location_status' => 'OUTSIDE',
                'official_duty_id' => null,
            ];
        }

        if ($workMode === 'remote') {
            if ($enforceSessionStartPolicy) {
                $policyInput = $this->policyContext->forLogin($employee, $nowUtc, 'OUTSIDE');
                $policyInput['policy_config'] = app(PolicySettings::class)->policyConfig();
                $policy = $this->policyEngine->evaluate($policyInput);
                if (! $policy['allowed']) {
                    throw ValidationException::withMessages([
                        'work_mode' => $policy['required_action'] === 'REQUEST_WFH'
                            ? 'An active WFH approval is required for remote work during this shift.'
                            : 'Remote work cannot start under the current attendance policy.',
                    ]);
                }
            }

            // After office hours there is no geofence and no location fetch:
            // the admin-specified office-hours window (same source of truth as
            // the login gate) decides. Outside it, remote/overtime work from
            // anywhere needs no location, approved WFH or not. Inside office
            // hours the location requirement below stays in force.
            $offHours = $this->isOutsideOfficeHours($nowUtc, $employee);

            if ($location === null && ! $wfhExempt && ! $offHours) {
                throw ValidationException::withMessages(['location' => 'A fresh location is required for this work session.']);
            }

            if ($location !== null) {
                $error = $this->locationPolicy->error($location, $nowUtc);
                if ($error !== null) {
                    throw ValidationException::withMessages(['location' => 'The submitted location is invalid or stale.']);
                }
                $this->officeGeofences->assertNotReplayed($employee, $location);
            }

            return [
                'latitude' => null,
                'longitude' => null,
                'accuracy_meters' => null,
                'captured_at_utc' => $nowUtc,
                'verification_status' => 'not_provided',
                'approved_work_location_id' => null,
                'policy_location_status' => 'OUTSIDE',
                'official_duty_id' => null,
            ];
        }

        if ($location === null) {
            throw ValidationException::withMessages(['location' => 'A fresh location is required for this work session.']);
        }

        $error = $this->locationPolicy->error($location, $nowUtc);
        if ($error !== null) {
            throw ValidationException::withMessages(['location' => 'The submitted location is invalid or stale.']);
        }
        $this->officeGeofences->assertNotReplayed($employee, $location);

        if ($workMode === 'field') {
            $officialDutyId = $enforceSessionStartPolicy
                ? $this->officialDuty->approvedFieldAccessId($employee, $nowUtc)
                : null;
            if ($enforceSessionStartPolicy
                && (! in_array('official_duty', $attendanceExemptions, true) || $officialDutyId === null)) {
                throw ValidationException::withMessages(['location' => 'Approved official duty is required for field work.']);
            }

            return [
                'latitude' => (float) $location['latitude'],
                'longitude' => (float) $location['longitude'],
                'accuracy_meters' => (float) $location['accuracy_meters'],
                'captured_at_utc' => CarbonImmutable::parse($location['captured_at'])->utc(),
                'verification_status' => 'pending',
                'approved_work_location_id' => null,
                'policy_location_status' => 'OUTSIDE',
                'official_duty_id' => $officialDutyId,
            ];
        }

        if ($workMode === 'office') {
            $outcome = $this->officeGeofences->verifyAttendance($employee, $location, $nowUtc, $officeId);
            $geofenceTestBypassed = (bool) ($outcome['geofence_test_bypassed'] ?? false);

            return [
                'latitude' => (float) $location['latitude'],
                'longitude' => (float) $location['longitude'],
                'accuracy_meters' => (float) $location['accuracy_meters'],
                'captured_at_utc' => CarbonImmutable::parse($location['captured_at'])->utc(),
                'verification_status' => $geofenceTestBypassed ? 'pending' : 'verified',
                'geofence_test_bypassed' => $geofenceTestBypassed,
                'approved_work_location_id' => null,
                'policy_location_status' => $geofenceTestBypassed ? 'UNVERIFIABLE' : 'INSIDE',
                'office_id' => $outcome['office_id'],
                'distance_meters' => round($outcome['distance_meters'], 2),
                'radius_meters' => $outcome['radius_meters'],
            ];
        }

        $eventDate = $nowUtc->setTimezone($workTimezone)->toDateString();
        $locations = DB::table('approved_work_locations')
            ->where('status', 'approved')
            ->where('location_type', $workMode)
            ->where('effective_from', '<=', $eventDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $eventDate))
            ->when($workMode === 'office', fn ($query) => $query->where('office_id', $officeId)->whereNull('employee_id'))
            ->when($workMode !== 'office', fn ($query) => $query->where('employee_id', $employee->getKey())->whereNull('office_id'))
            ->orderBy('id')
            ->get(['id', 'latitude', 'longitude', 'geofence_radius_meters']);

        $status = 'unavailable';
        $matchedLocationId = null;
        $uncertainMatch = false;

        $maximumAccuracy = app(PolicySettings::class)->loginLocationMaxAccuracyMeters();
        foreach ($locations as $approvedLocation) {
            $distance = $this->distanceMeters(
                (float) $location['latitude'],
                (float) $location['longitude'],
                (float) $approvedLocation->latitude,
                (float) $approvedLocation->longitude,
            );
            $radius = (float) $approvedLocation->geofence_radius_meters;
            $accuracy = (float) $location['accuracy_meters'];

            if ($accuracy <= $maximumAccuracy && $distance <= $radius) {
                $status = 'verified';
                $matchedLocationId = (int) $approvedLocation->id;
                break;
            }

            if ($distance <= $radius || $distance - $accuracy <= $radius) {
                $uncertainMatch = true;
            }
        }

        if ($status !== 'verified') {
            throw ValidationException::withMessages(['location' => $uncertainMatch
                ? 'The reported accuracy cannot verify this work area.'
                : 'No approved work area contains the submitted location.']);
        }

        return [
            'latitude' => (float) $location['latitude'],
            'longitude' => (float) $location['longitude'],
            'accuracy_meters' => (float) $location['accuracy_meters'],
            'captured_at_utc' => CarbonImmutable::parse($location['captured_at'])->utc(),
            'verification_status' => $status,
            'approved_work_location_id' => $matchedLocationId,
        ];
    }

    /** @param array<string, mixed> $location */
    public function record(AttendanceSession $session, Request $request, string $eventType, array $location, CarbonImmutable $nowUtc): void
    {
        $nowUtc = $nowUtc->utc();
        DB::table('attendance_location_records')->insert([
            'employee_id' => $session->employee_id,
            'system_access_session_id' => $this->systemAccessSessions->activeSessionIdForEmployee((int) $session->employee_id, $request),
            'attendance_session_id' => $session->getKey(),
            'approved_work_location_id' => $location['approved_work_location_id'],
            'event_type' => $eventType,
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
            'accuracy_meters' => $location['accuracy_meters'],
            'captured_at_utc' => $location['captured_at_utc'],
            'verification_status' => $location['verification_status'],
            'created_at' => $nowUtc,
            'updated_at' => $nowUtc,
        ]);
    }

    /**
     * True when the server time is outside the admin-specified office-hours
     * window (OfficeHoursSetting, the same source of truth as the login
     * gate). Weekends are always outside office hours, and so is any day
     * the Admin marked as a holiday. When no office-hours setting is
     * stored, returns false so the previous location requirement stays in
     * force instead of silently opening a new exemption.
     */
    private function isOutsideOfficeHours(CarbonImmutable $nowUtc, ?Employee $employee = null): bool
    {
        $officeHours = app(OfficeHoursSetting::class)->get();
        if ($officeHours === null) {
            return false;
        }

        if (! app(OfficeHoursSetting::class)->isInsideOfficeHours($nowUtc, $officeHours)) {
            return true;
        }

        // Inside the time window — but an Admin holiday still means no shift.
        return $employee !== null && $this->isAdminHoliday($nowUtc, $officeHours['timezone'], $employee);
    }

    private function isAdminHoliday(CarbonImmutable $nowUtc, string $timezone, Employee $employee): bool
    {
        if (! Schema::hasTable('holidays')) {
            return false;
        }

        $date = $nowUtc->setTimezone($timezone)->toDateString();
        $officeId = null;
        try {
            $officeId = (int) $this->officeGeofences->effectiveOffice($employee, $nowUtc)->getKey();
        } catch (\Throwable) {
            $officeId = null;
        }

        return DB::table('holidays')
            ->where('status', 'active')
            ->whereDate('holiday_date', $date)
            ->where(function ($query) use ($officeId): void {
                // scope_office_id 0 = global holiday; otherwise the
                // employee's effective office.
                $query->where('scope_office_id', 0);
                if ($officeId !== null) {
                    $query->orWhere('scope_office_id', $officeId);
                }
            })
            ->exists();
    }

    private function distanceMeters(float $latitude, float $longitude, float $siteLatitude, float $siteLongitude): float
    {
        $earthRadius = 6371008.8;
        $latitudeDelta = deg2rad($siteLatitude - $latitude);
        $longitudeDelta = deg2rad($siteLongitude - $longitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($siteLatitude)) * sin($longitudeDelta / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    }
}
