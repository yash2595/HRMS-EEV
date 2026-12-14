<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\Office;
use App\Models\User;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
                'Initial organization setup does not have an assigned office boundary yet.');
            return $this->audit($user, $employee, $request, $result);
        }

        if ($this->hasConfiguredNonOfficeRole($user)) {
            $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_EXEMPT', 'role_exempt', 'exempt', 'Location is not required for this account.');
            return $this->audit($user, $employee, $request, $result);
        }

        if (! $employee instanceof Employee) {
            $result = $this->exempt($result, 'SHIFT_NOT_CONFIGURED', 'shift_not_configured', 'not_configured', 'No employee shift is configured for this account.');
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

            // Admin-managed office hours (system_settings `office.hours`) replace the
            // per-shift window when present: inside office hours the geofence applies,
            // outside office hours login is allowed from anywhere (overtime).
            $officeHours = app(OfficeHoursSetting::class)->get();
            if ($officeHours !== null) {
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
                    || $this->hasApprovedLeave((int) $employee->getKey(), $localNow->toDateString())) {
                    $result = $this->exempt($result, 'LOCATION_NOT_REQUIRED_OFF_HOURS', 'off_hours', 'off_hours',
                        'Location is not required on a holiday or approved leave day.');
                    return $this->audit($user, $employee, $request, $result);
                }
                if (! $this->hasShiftAssignments($employee)) {
                    // Blocked, not exempted: inside office hours with no shift assigned
                    // (and no approved WFH — checked above) must not sign in.
                    // Reason code is deliberately NOT SHIFT_NOT_CONFIGURED: that code
                    // maps to HTTP 503 in the auth provider, this is a 422 denial.
                    $result['allowed'] = false;
                    $result['location_required'] = false;
                    $result['reason_code'] = 'NO_SHIFT_ASSIGNED';
                    $result['mode'] = 'shift_not_configured';
                    $result['window_state'] = 'inside_office_hours';
                    $result['message'] = 'No shift is assigned for today, so sign-in is blocked during office hours. Ask HR or your team lead to assign a shift.';
                    return $this->audit($user, $employee, $request, $result);
                }
                $office = app(EmployeeOfficeAssignmentResolver::class)->officeAt($employee, $serverNow->utc());
                if (! $office instanceof Office) {
                    $result['allowed'] = false;
                    $result['reason_code'] = 'SHIFT_NOT_CONFIGURED';
                    $result['mode'] = 'shift_not_configured';
                    $result['window_state'] = 'inside_office_hours';
                    $result['message'] = 'Your assigned office is not configured. Contact HR before signing in.';
                    return $this->audit($user, $employee, $request, $result);
                }
                $result['window_state'] = 'inside_office_hours';
                $result['office_id'] = (int) $office->getKey();
                $result = $this->requireLocation($result, $location, 'inside_office_hours');
                return $this->audit($user, $employee, $request, $result);
            }

            $window = $this->currentShiftWindow($employee, $serverNow);
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, 'Sign-in location requirements are temporarily unavailable. Try again shortly.');
        }

        if ($window === null || $window['inside'] === false) {
            $reason = $window === null ? 'SHIFT_NOT_CONFIGURED' : 'LOCATION_NOT_REQUIRED_OFF_HOURS';
            $result['is_overtime'] = $reason === 'LOCATION_NOT_REQUIRED_OFF_HOURS';
            $result = $this->exempt($result, $reason, $window === null ? 'shift_not_configured' : 'off_hours',
                $window === null ? 'not_configured' : 'off_hours',
                $window === null ? 'No active office shift is configured; location is not required.' : 'Location is not required outside the assigned office shift.');
            return $this->audit($user, $employee, $request, $result);
        }

        $result['window_state'] = 'inside_shift';
        $result['office_id'] = $window['office_id'];
        if ($window['office_id'] === null) {
            $result['reason_code'] = 'SHIFT_NOT_CONFIGURED';
            $result['mode'] = 'shift_not_configured';
            $result['message'] = 'Your assigned office is not configured. Contact HR before signing in.';
            return $this->audit($user, $employee, $request, $result);
        }
        $result = $this->requireLocation($result, $location, 'inside_shift');
        if ($result['reason_code'] !== 'LOCATION_OK') {
            return $this->audit($user, $employee, $request, $result);
        }

        return $this->audit($user, $employee, $request, $result);
    }

    /** @return array{timezone: string, inside: bool, office_id: ?int}|null */
    private function currentShiftWindow(Employee $employee, CarbonImmutable $serverNow): ?array
    {
        if (! RequestMemo::hasTable('employee_shift_assignments')) {
            $timezone = (string) config('auth.location.timezone', 'Asia/Kolkata');
            $localNow = $serverNow->setTimezone($timezone);
            if ($localNow->isWeekend() || $this->hasApprovedLeave((int) $employee->getKey(), $localNow->toDateString())) {
                return ['timezone' => $timezone, 'inside' => false, 'office_id' => $employee->office_id === null ? null : (int) $employee->office_id];
            }

            return null;
        }

        $assignments = EmployeeShiftAssignment::query()->with('schedule')
            ->where('employee_id', $employee->getKey())
            ->whereIn('status', ['active', 'scheduled'])
            ->get();

        if ($assignments->isEmpty()) {
            // Common/default shift: no explicit assignment, but the published
            // is_default schedule applies to everyone (same semantics as
            // clock-in via WorkScheduleResolver). Inside its window the
            // geofence applies exactly as for an assigned employee.
            $common = $this->commonShiftWindow($employee, $serverNow);
            if ($common !== null) {
                return $common;
            }
            $timezone = (string) config('auth.location.timezone', 'Asia/Kolkata');
            if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw new \RuntimeException('The configured login location timezone is invalid.');
            }
            $localNow = $serverNow->setTimezone($timezone);
            $officeId = app(EmployeeOfficeAssignmentResolver::class)->officeIdAt($employee, $serverNow->utc());
            if ($localNow->isWeekend() || $this->isHoliday($localNow->toDateString(), $officeId)
                || $this->hasApprovedLeave((int) $employee->getKey(), $localNow->toDateString())) {
                return ['timezone' => $timezone, 'inside' => false, 'office_id' => $officeId];
            }

            return null;
        }

        $foundApplicableAssignment = false;
        $fallback = null;
        foreach ($assignments as $assignment) {
            $schedule = $assignment->schedule;
            if ($schedule === null || $schedule->status !== 'published'
                || ! in_array($schedule->timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                continue;
            }

            $timezone = $schedule->timezone;
            $localNow = $serverNow->setTimezone($timezone);
            $today = $localNow->toDateString();
            $candidateDates = [$today, $localNow->subDay()->toDateString()];
            $effectiveDates = array_filter($candidateDates, static fn (string $date): bool =>
                $assignment->effective_from->toDateString() <= $date
                && ($assignment->effective_to === null || $assignment->effective_to->toDateString() >= $date)
            );
            if ($effectiveDates === []) {
                continue;
            }
            $foundApplicableAssignment = true;
            $fallback ??= ['timezone' => $timezone, 'inside' => false, 'office_id' => null];
            $officeResolver = app(EmployeeOfficeAssignmentResolver::class);
            $officeId = $officeResolver->officeIdAt(
                $employee,
                CarbonImmutable::parse($today.' 12:00:00', $timezone)->utc(),
            );

            // Weekends, holidays and approved leave are full-day off-hours.
            if ($localNow->isWeekend() || $this->isHoliday($today, $officeId)
                || $this->hasApprovedLeave((int) $employee->getKey(), $today)) {
                return ['timezone' => $timezone, 'inside' => false, 'office_id' => $officeId];
            }

            $resolvedSchedule = app(WorkScheduleResolver::class);
            foreach ($candidateDates as $workDate) {
                $day = $resolvedSchedule->resolve($employee, $workDate, (int) $assignment->getKey());
                if ($day === null || $day['is_weekly_off']) {
                    continue;
                }

                if ($this->isHoliday($workDate, $officeId) || $this->hasApprovedLeave((int) $employee->getKey(), $workDate)) {
                    continue;
                }

                $intervals = $day['shift_intervals'] ?? [[
                    'shift' => $day['shift'],
                    'start_at_utc' => $day['start_at_utc'],
                    'end_at_utc' => $day['end_at_utc'],
                ]];
                foreach ($intervals as $interval) {
                    if (! is_array($interval) || ! is_array($interval['shift'] ?? null)
                        || ! is_string($interval['start_at_utc'] ?? null) || ! is_string($interval['end_at_utc'] ?? null)) {
                        continue;
                    }

                    $start = CarbonImmutable::parse($interval['start_at_utc'])->utc()
                        ->subMinutes((int) ($interval['shift']['arrival_grace_minutes'] ?? 0));
                    $end = CarbonImmutable::parse($interval['end_at_utc'])->utc()
                        ->addMinutes((int) ($interval['shift']['departure_grace_minutes'] ?? 0));
                    if ($serverNow->utc()->greaterThanOrEqualTo($start) && $serverNow->utc()->lessThanOrEqualTo($end)) {
                        $office = app(EmployeeOfficeAssignmentResolver::class)->officeAt($employee, $serverNow->utc());
                        if (! $office instanceof Office) {
                            return ['timezone' => $timezone, 'inside' => true, 'office_id' => null];
                        }

                        return ['timezone' => $timezone, 'inside' => true, 'office_id' => (int) $office->getKey()];
                    }
                }
            }

            $fallback = ['timezone' => $timezone, 'inside' => false, 'office_id' => $officeId];
        }

        if ($foundApplicableAssignment) {
            return $fallback;
        }

        // Assignments exist but none covers today (e.g. a future-dated
        // assignment): the resolver falls back to the common shift for
        // uncovered dates, and the login gate must agree with clock-in.
        return $this->commonShiftWindow($employee, $serverNow);
    }

    /**
     * Login window from the published common/default schedule, or null when
     * no common shift is configured / resolvable for this employee.
     *
     * @return array{timezone: string, inside: bool, office_id: ?int}|null
     */
    private function commonShiftWindow(Employee $employee, CarbonImmutable $serverNow): ?array
    {
        $resolver = app(WorkScheduleResolver::class);
        $commonSchedule = $resolver->commonSchedule();
        if ($commonSchedule === null) {
            return null;
        }
        $timezone = in_array($commonSchedule->timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            ? $commonSchedule->timezone
            : (string) config('auth.location.timezone', 'Asia/Kolkata');
        $localNow = $serverNow->setTimezone($timezone);
        $today = $localNow->toDateString();
        $officeId = app(EmployeeOfficeAssignmentResolver::class)->officeIdAt($employee, $serverNow->utc());
        if ($localNow->isWeekend() || $this->isHoliday($today, $officeId)
            || $this->hasApprovedLeave((int) $employee->getKey(), $today)) {
            return ['timezone' => $timezone, 'inside' => false, 'office_id' => $officeId];
        }
        foreach ([$today, $localNow->subDay()->toDateString()] as $workDate) {
            $day = $resolver->resolve($employee, $workDate);
            if ($day === null || $day['is_weekly_off']) {
                continue;
            }
            $timezone = (string) ($day['schedule']['timezone'] ?? $timezone);
            foreach (($day['shift_intervals'] ?? []) as $interval) {
                if (! is_array($interval) || ! is_array($interval['shift'] ?? null)
                    || ! is_string($interval['start_at_utc'] ?? null) || ! is_string($interval['end_at_utc'] ?? null)) {
                    continue;
                }
                $start = CarbonImmutable::parse($interval['start_at_utc'])->utc()
                    ->subMinutes((int) ($interval['shift']['arrival_grace_minutes'] ?? 0));
                $end = CarbonImmutable::parse($interval['end_at_utc'])->utc()
                    ->addMinutes((int) ($interval['shift']['departure_grace_minutes'] ?? 0));
                if ($serverNow->utc()->greaterThanOrEqualTo($start) && $serverNow->utc()->lessThanOrEqualTo($end)) {
                    $office = app(EmployeeOfficeAssignmentResolver::class)->officeAt($employee, $serverNow->utc());

                    return ['timezone' => $timezone, 'inside' => true,
                        'office_id' => $office instanceof Office ? (int) $office->getKey() : null];
                }
            }
        }

        return ['timezone' => $timezone, 'inside' => false, 'office_id' => $officeId];
    }

    private function hasShiftAssignments(Employee $employee): bool
    {
        if (RequestMemo::hasTable('employee_shift_assignments')
            && EmployeeShiftAssignment::query()->where('employee_id', $employee->getKey())
                ->whereIn('status', ['active', 'scheduled'])->exists()) {
            return true;
        }

        // Common/default shift (Admin-marked published is_default schedule)
        // counts as having a shift — clock-in already resolves it for
        // everyone, so inside-hours login must apply the geofence instead
        // of blocking with NO_SHIFT_ASSIGNED (2026-12-14 role-flow check).
        return app(WorkScheduleResolver::class)->commonSchedule() !== null;
    }

    private function isHoliday(string $date, ?int $officeId): bool
    {
        if (! RequestMemo::hasTable('holidays')) {
            return false;
        }

        return DB::table('holidays')->where('holiday_date', $date)->where('status', 'active')
            ->whereIn('holiday_type', ['public', 'company'])
            ->where(fn ($query) => $query->whereNull('office_id')->when($officeId !== null,
                fn ($scoped) => $scoped->orWhere('office_id', $officeId)))->exists();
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
            $result['message'] = 'Location accuracy is too low. Retry location and try again.';
            $result['accuracy_meters'] = is_array($location) && is_numeric($location['accuracy_meters'] ?? null)
                ? (float) $location['accuracy_meters'] : null;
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
            $distanceForBoundary = (bool) config('auth.location.allow_accuracy_overlap', false)
                ? max(0, $result['distance_meters'] - (float) $location['accuracy_meters'])
                : $result['distance_meters'];
            if ($distanceForBoundary > (int) $office->geofence_radius_meters) {
                $result['reason_code'] = 'LOCATION_OUTSIDE_BOUNDARY';
                $result['message'] = 'You are outside the assigned office area. Move inside the office area and retry.';
                return $result;
            }

            app(OfficeGeofenceService::class)->verify(
                $employee, $location, $now, $officeId,
                (bool) config('auth.location.allow_accuracy_overlap', false),
            );
        } catch (ValidationException) {
            $result['reason_code'] = 'LOCATION_DENIED_OR_MISSING';
            $result['message'] = 'This office location could not be verified. Contact HR if the problem continues.';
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
        $result['accuracy_meters'] = null;
        $result['office_id'] = null;

        return $result;
    }

    private function hasConfiguredNonOfficeRole(User $user): bool
    {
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
