<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;
use App\Support\HolidayCalendar;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Applies the server-time login location rule using the employee's effective work schedule. */
class LoginLocationDecisionService
{
    /**
     * @return array{allowed: bool, location_required: bool, reason_code: string, window_state: string,
     *     mode: string, message: string, server_now_utc: string, distance_meters: ?float,
     *     accuracy_meters: ?float, office_id: ?int, is_overtime: bool}
     */
    public function decide(User $user, Request $request, CarbonImmutable $serverNow, mixed $location = null, bool $initialSetup = false): array
    {
        $employee = $user->employee;
        $result = $this->baseResult($serverNow);
        $result['employee_id'] = $employee instanceof Employee ? (int) $employee->getKey() : null;

        if ($initialSetup) {
            $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'role_exempt', 'initial_setup',
                'Initial organization setup does not have an office boundary yet.');
            return $this->audit($user, $employee, $request, $result);
        }

        if ($this->hasConfiguredNonOfficeRole($user)) {
            $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'role_exempt', 'exempt', 'Location is not required for this account.');
            return $this->audit($user, $employee, $request, $result);
        }

        if (! $employee instanceof Employee) {
            $result = $this->exempt($result, 'SHIFT_NOT_CONFIGURED', 'shift_not_configured', 'not_configured', 'No employee record is configured for this account.');
            return $this->audit($user, null, $request, $result);
        }

        try {
            $exemptionSources = (array) config('auth.location.login_exemption_sources', []);
            if (in_array('wfh', $exemptionSources, true) && app(WfhEligibilityResolver::class)->isEligible($employee, $serverNow)) {
                $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'wfh_exempt', 'exempt', 'Approved work-from-home applies now.');
                return $this->audit($user, $employee, $request, $result);
            }
            if (in_array('official_duty', $exemptionSources, true)
                && RequestMemo::hasTable('official_duty_requests') && RequestMemo::hasTable('official_duty_intervals')
                && app(OfficialDutyEligibilityResolver::class)->approvedFieldAccessId($employee, $serverNow) !== null) {
                $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'on_duty_exempt', 'exempt', 'Approved official duty applies now.');
                return $this->audit($user, $employee, $request, $result);
            }
            if ((bool) config('auth.location.login_geofence_exemptions_enabled', false)
                && in_array('hr', $exemptionSources, true)
                && $this->hasActiveHrExemption((int) $employee->getKey(), $serverNow)) {
                $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'hr_exempt', 'exempt', 'An approved location exemption applies now.');
                return $this->audit($user, $employee, $request, $result);
            }

            // Common-shift rule (2026-12-14): every employee's one common
            // shift equals the Admin office hours (default 09:00-18:00
            // Asia/Kolkata when unset) and nobody assigns shifts, so the
            // login gate always evaluates the effective office-hours
            // window: inside it the geofence applies (unless approved
            // WFH/official duty/exemption above), outside it login is
            // allowed from anywhere and the work counts as overtime.
            // There is no NO_SHIFT_ASSIGNED state in this path.
            $officeHours = app(OfficeHoursSetting::class)->effective();
            $insideOfficeHours = app(OfficeHoursSetting::class)->isInsideOfficeHours($serverNow, $officeHours);
            $result['is_overtime'] = ! $insideOfficeHours;
            if (! $insideOfficeHours) {
                $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_OFF_HOURS', 'off_hours', 'off_hours',
                    'Location is not required outside office hours.');
                return $this->audit($user, $employee, $request, $result);
            }
            $officeId = app(EmployeeOfficeAssignmentResolver::class)->officeIdAt($employee, $serverNow->utc());
            $localNow = $serverNow->setTimezone($officeHours['timezone']);
            if ($this->isHoliday($localNow->toDateString(), $officeId)
                || $this->hasApprovedLeave((int) $employee->getKey(), $localNow->toDateString())
                || $this->isWeeklyOff($employee, $localNow->toDateString())) {
                $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_OFF_HOURS', 'off_hours', 'off_hours',
                    'Location is not required on a holiday, weekly-off or approved leave day.');
                return $this->audit($user, $employee, $request, $result);
            }
            $office = app(EmployeeOfficeAssignmentResolver::class)->officeAt($employee, $serverNow->utc());
            if (! $office instanceof Office) {
                $result['allowed'] = false;
                $result['reason_code'] = 'SHIFT_NOT_CONFIGURED';
                $result['mode'] = 'shift_not_configured';
                $result['window_state'] = 'inside_office_hours';
                $result['message'] = 'Your office is not configured. Contact HR before signing in.';
                return $this->audit($user, $employee, $request, $result);
            }
            $result['window_state'] = 'inside_office_hours';
            $result['office_id'] = (int) $office->getKey();
            $result = $this->requireLocation($result, $location, 'inside_office_hours');
            return $this->audit($user, $employee, $request, $result);
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, 'Sign-in location requirements are temporarily unavailable. Try again shortly.');
        }
    }

    private function isWeeklyOff(Employee $employee, string $workDate): bool
    {
        try {
            $resolved = app(WorkScheduleResolver::class)->resolve($employee, $workDate);

            return ($resolved['is_weekly_off'] ?? false) === true;
        } catch (\Throwable) {
            // A schedule lookup failure must not block sign-in with a
            // shift-assignment prompt; the geofence check still applies.
            return false;
        }
    }

    private function isHoliday(string $date, ?int $officeId): bool
    {
        // C3: public/company only, everywhere (HolidayCalendar).
        return HolidayCalendar::isHolidayForOffice($date, $officeId);
    }

    private function hasApprovedLeave(int $employeeId, string $date): bool
    {
        if (! RequestMemo::hasTable('leave_applications')) {
            return false;
        }

        return DB::table('leave_applications')->where('employee_id', $employeeId)->where('status', 'approved')
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();
    }

    private function hasActiveHrExemption(int $employeeId, CarbonImmutable $at): bool
    {
        if (! RequestMemo::hasTable('login_geofence_exemptions')) {
            return false;
        }

        $instant = $at->utc()->format('Y-m-d H:i:s.u');
        return DB::table('login_geofence_exemptions')->where('employee_id', $employeeId)
            ->where('valid_from_utc', '<=', $instant)->where('valid_to_utc', '>', $instant)
            ->where('status', 'approved')->whereNull('revoked_at_utc')->exists();
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function requireLocation(array $result, mixed $location, string $windowState): array
    {
        $result['location_required'] = true;
        $result['allowed'] = false;
        $result['mode'] = 'location';
        $result['window_state'] = $windowState;

        if ($location === null) {
            $result['reason_code'] = 'LOCATION_REQUIRED';
            $result['message'] = 'Allow precise location and retry this sign-in.';
            return $result;
        }

        $now = CarbonImmutable::parse($result['server_now_utc'])->utc();
        $error = app(LoginLocationPolicy::class)->error($location, $now);
        if ($error === 'inaccurate') {
            $result['reason_code'] = 'LOCATION_LOW_ACCURACY';
            $result['accuracy_meters'] = is_array($location) && is_numeric($location['accuracy_meters'] ?? null)
                ? (float) $location['accuracy_meters'] : null;
            $result['message'] = sprintf(
                'Location accuracy is too low: your browser reported ±%d m and the maximum accepted is %d m. Turn on Windows Location services, allow location for this site, keep Wi-Fi on, and retry.',
                (int) round($result['accuracy_meters'] ?? 0),
                (int) round(app(PolicySettings::class)->loginLocationMaxAccuracyMeters()),
            );
            return $result;
        }
        if ($error !== null || ! is_array($location)) {
            $result['reason_code'] = 'LOCATION_DENIED_OR_MISSING';
            $result['message'] = 'A fresh, valid location could not be verified. Retry location.';
            return $result;
        }

        $result['accuracy_meters'] = (float) $location['accuracy_meters'];
        $employee = null;
        // The office is resolved from the employee assignment at the server's current time.
        $officeId = $result['office_id'];
        try {
            $employee = Employee::query()->find($result['employee_id'] ?? null);
            if (! $employee instanceof Employee) {
                throw ValidationException::withMessages(['location' => 'Employee office is not configured.']);
            }
            app(OfficeGeofenceService::class)->assertNotReplayed($employee, $location);
            $office = app(EmployeeOfficeAssignmentResolver::class)->officeAt($employee, $now);
            if (! $office instanceof Office || (int) $office->getKey() !== (int) $officeId
                || $office->latitude === null || $office->longitude === null || $office->geofence_radius_meters === null) {
                throw ValidationException::withMessages(['location' => 'Office geofence configuration is unavailable.']);
            }

            $result['distance_meters'] = app(OfficeGeofenceService::class)->distanceMeters(
                (float) $location['latitude'], (float) $location['longitude'],
                (float) $office->latitude, (float) $office->longitude,
            );
            $result['radius_meters'] = (int) $office->geofence_radius_meters;
            // Uncertainty-aware boundary (default ON): inside when
            // distance - accuracy <= radius; definitely outside only when
            // distance - accuracy > radius. Desktop Wi-Fi/IP fixes are
            // estimates, not GPS points (2026-12-15 in-office lockout).
            $overlap = (bool) config('auth.location.allow_accuracy_overlap', true);
            $distanceForBoundary = $overlap
                ? max(0.0, $result['distance_meters'] - (float) $location['accuracy_meters'])
                : $result['distance_meters'];
            $result['boundary_distance_meters'] = $distanceForBoundary;
            if ($distanceForBoundary > (int) $office->geofence_radius_meters) {
                $result['reason_code'] = 'LOCATION_OUTSIDE_BOUNDARY';
                $result['message'] = sprintf(
                    'You appear to be outside the office area: measured %d m from %s (browser accuracy ±%d m), allowed radius %d m. If you are inside the office, allow precise location for this site, keep Wi-Fi on, and retry; otherwise move inside the office area or use approved WFH.',
                    (int) round($result['distance_meters']), $office->name ?: 'office',
                    (int) round((float) $location['accuracy_meters']), (int) $office->geofence_radius_meters,
                );
                return $result;
            }

            app(OfficeGeofenceService::class)->verify(
                $employee, $location, $now, $officeId, $overlap,
            );
        } catch (ValidationException $exception) {
            $result['reason_code'] = 'LOCATION_DENIED_OR_MISSING';
            $result['message'] = $exception->validator->errors()->first('location')
                ?: 'This office location could not be verified. Contact HR if the problem continues.';
            return $result;
        }

        $result['allowed'] = true;
        $result['reason_code'] = 'LOCATION_OK';
        $result['message'] = 'Office location verified.';

        return $result;
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function exempt(array $result, string $reason, string $mode, string $state, string $message): array
    {
        $result['allowed'] = true;
        $result['location_required'] = false;
        $result['reason_code'] = $reason;
        $result['mode'] = $mode;
        $result['window_state'] = $state;
        $result['message'] = $message;
        $result['distance_meters'] = null;
        $result['boundary_distance_meters'] = null;
        $result['radius_meters'] = null;
        $result['accuracy_meters'] = null;
        $result['office_id'] = null;

        return $result;
    }

    private function hasConfiguredNonOfficeRole(User $user): bool
    {
        // Partial/fresh schema (permission tables not migrated yet) must
        // degrade gracefully, never throw during login (2026-12-19).
        if (! RequestMemo::hasTable('roles') || ! RequestMemo::hasTable('model_has_roles')) {
            return false;
        }
        // Admin is always location-exempt in code (2026-12-19): relying on
        // the LOGIN_GEOFENCE_NON_OFFICE_ROLES env alone locked the live
        // Admin out during office hours when the setting was empty.
        // Employee geofence rules are unchanged.
        foreach ($user->getRoleNames() as $role) {
            if (mb_strtolower(trim((string) $role)) === 'admin') {
                return true;
            }
        }
        $roles = config('auth.location.non_office_bound_roles', []);
        if (! is_array($roles) || $roles === []) {
            return false;
        }

        $configured = array_map(static fn ($role): string => mb_strtolower(trim((string) $role)), $roles);
        foreach ($user->getRoleNames() as $role) {
            if (in_array(mb_strtolower((string) $role), $configured, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function baseResult(CarbonImmutable $serverNow): array
    {
        return [
            'allowed' => false,
            'location_required' => false,
            'reason_code' => 'SHIFT_NOT_CONFIGURED',
            'window_state' => 'not_configured',
            'mode' => 'shift_not_configured',
            'message' => '',
            'server_now_utc' => $serverNow->utc()->toIso8601String(),
            'distance_meters' => null,
            'boundary_distance_meters' => null,
            'radius_meters' => null,
            'accuracy_meters' => null,
            'office_id' => null,
            'employee_id' => null,
            'is_overtime' => false,
        ];
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function audit(User $user, ?Employee $employee, Request $request, array $result): array
    {
        app(AuthenticationSecurityAudit::class)->recordLoginLocationDecision($user, $employee, $request, $result);
        unset($result['employee_id']);

        return $result;
    }
}
