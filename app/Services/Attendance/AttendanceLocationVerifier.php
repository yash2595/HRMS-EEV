<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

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
        bool $isClockOut = false,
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
        // Clock-out NEVER requires a location: the user who clocked in must
        // always be able to clock out (Yash's rule). Location at clock-out
        // is evidence, not a gate — a session that started after hours and
        // crosses midnight into the next day's pre-shift window used to
        // demand a fresh GPS fix and block the logout for 45s+
        // (2026-12-14 00:21 IST). A location the client does send is still
        // validated and recorded below.
        if ($isClockOut && $location === null) {
            $effectiveOfficeId = null;
            if ($workMode === 'office') {
                try {
                    $effectiveOfficeId = (int) $this->officeGeofences->effectiveOffice($employee, $nowUtc)->getKey();
                } catch (\Throwable) {
                    $effectiveOfficeId = $employee->office_id === null ? null : (int) $employee->office_id;
                }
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
                'office_id' => $effectiveOfficeId,
            ];
        }

        if ($workMode !== 'remote' && $this->isOutsideShift($employee, $nowUtc)) {
            // After hours no location is needed, but an office-mode session
            // still belongs to the employee's effective office: the
            // attendance_sessions check constraint requires office_id for
            // office work_mode, and the session insert reads it from this
            // payload. A Sunday 22:12 clock-in 500'd on exactly this
            // (office_id null) after the location gate was fixed. Resolve
            // it server-side, the same source the in-shift geofence path
            // uses, instead of trusting the request.
            $effectiveOfficeId = null;
            try {
                $effectiveOfficeId = (int) $this->officeGeofences->effectiveOffice($employee, $nowUtc)->getKey();
            } catch (\Throwable) {
                // Same legacy fallback the office resolver itself uses:
                // an employee with a stored office but no resolvable
                // assignment still belongs to that office.
                $effectiveOfficeId = $employee->office_id === null ? null : (int) $employee->office_id;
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
                'office_id' => $effectiveOfficeId,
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
            $offHours = $this->isOutsideShift($employee, $nowUtc);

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
     * True when the server time is outside the employee's shift — the
     * condition under which NO location is required for any work mode.
     *
     * This mirrors the login gate (LoginLocationDecisionService) exactly,
     * because the two gates must never disagree: if login does not need a
     * location, clock-in must not either.
     *
     * 1. An Admin holiday (global, or the employee's effective office)
     *    means no shift today — whatever window is configured. (Checked
     *    first: the policy context resolver's own holiday query misses
     *    global holidays stored with scope_office_id 0.)
     * 2. When the Admin office-hours window (system_settings `office.hours`)
     *    is stored, it is the authority — weekends are outside by
     *    definition. This is the rehearsal server's state.
     * 3. When NO Admin window is stored — this is the LIVE portal's state;
     *    `office.hours` was never configured there, so the previous code's
     *    fail-closed `false` blocked every after-hours office clock-in —
     *    fall back to the employee's shift schedule, the same context the
     *    policy engine evaluates: weekends are outside; POST_SHIFT,
     *    PRE_SHIFT (before the shift start, less arrival grace — the same
     *    window the login gate uses), non-working days, and working days
     *    with no shift bounds (the policy engine allows those as
     *    NO_SHIFT_ASSIGNED, pending review) are exempt. Only IN_SHIFT
     *    needs a location. Yash's rule is symmetric: outside the Admin
     *    shift there is NO location at all — a Monday 01:24 IST clock-in
     *    (pre-shift, fresh install with no office.hours row) must not be
     *    location-blocked while the same moment's login is exempt
     *    (2026-12-14 role-flow check). When the shift context cannot be
     *    resolved at all, fail closed.
     */
    /**
     * Public entry for callers that must apply the same after-hours rule
     * outside login/clock-in — e.g. the desktop heartbeat must not demand
     * office location samples for collection authorization when the
     * employee is outside the shift (2026-12-13: after-hours clock-in
     * worked, but tracking never started because the lease was withheld
     * pending location verification).
     */
    public function isOutsideShiftNow(Employee $employee, CarbonImmutable $nowUtc): bool
    {
        return $this->isOutsideShift($employee, $nowUtc);
    }

    private function isOutsideShift(Employee $employee, CarbonImmutable $nowUtc): bool
    {
        $officeHours = app(OfficeHoursSetting::class)->get();
        $timezone = $officeHours['timezone'] ?? (string) config('app.business_timezone', 'Asia/Kolkata');

        if ($this->isAdminHoliday($nowUtc, $timezone, $employee)) {
            return true;
        }

        if ($officeHours !== null) {
            return ! app(OfficeHoursSetting::class)->isInsideOfficeHours($nowUtc, $officeHours);
        }

        if ($nowUtc->setTimezone($timezone)->isWeekend()) {
            return true;
        }

        try {
            $input = app(AttendancePolicyContextResolver::class)->forLogin($employee, $nowUtc, 'OUTSIDE');
        } catch (\Throwable) {
            return false;
        }

        if (($input['working_day_info']['is_working_day'] ?? true) === false) {
            return true;
        }

        $start = $input['shift_instance']['start_at_utc'] ?? null;
        $end = $input['shift_instance']['end_at_utc'] ?? null;
        if ($start === null && $end === null) {
            return true;
        }
        if (is_string($end) && $nowUtc->greaterThanOrEqualTo(CarbonImmutable::parse($end)->utc())) {
            return true;
        }
        // Pre-shift: before today's shift start (less arrival grace, the
        // login gate's window) is outside the shift — overtime from
        // anywhere, no location. An overnight shift that started
        // yesterday is resolved as today's context by forInstant(), so
        // its in-shift early-morning hours are not misread as pre-shift.
        if (is_string($start)) {
            $graceMinutes = (int) ($input['shift_instance']['arrival_grace_minutes'] ?? 0);

            return $nowUtc->lessThan(CarbonImmutable::parse($start)->utc()->subMinutes($graceMinutes));
        }

        return false;
    }

    private function isAdminHoliday(CarbonImmutable $nowUtc, string $timezone, Employee $employee): bool
    {
        if (! RequestMemo::hasTable('holidays')) {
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
