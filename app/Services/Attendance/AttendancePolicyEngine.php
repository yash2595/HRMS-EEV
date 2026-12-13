<?php

namespace App\Services\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Pure, deterministic location/shift decision rules. Callers resolve records and
 * configuration before invoking this class; this class performs no I/O.
 */
class AttendancePolicyEngine
{
    /** @param array<string, mixed> $input
     *  @return array{allowed: bool, window_type: string, location_status: string, countable: bool, count_reason: ?string, approval_ref: ?string, required_action: ?string, flags: list<string>, policy_version: string, overtime_status: ?string, overtime_auto_approved_minutes: int, overtime_pending_minutes: int}
     */
    public function evaluate(array $input): array
    {
        $now = $this->instant($input['server_time_utc'] ?? null);
        $shift = is_array($input['shift_instance'] ?? null) ? $input['shift_instance'] : [];
        $workingDay = is_array($input['working_day_info'] ?? null) ? $input['working_day_info'] : [];
        $evidence = is_array($input['evidence'] ?? null) ? $input['evidence'] : [];
        $base = is_array($input['base_shift_status'] ?? null) ? $input['base_shift_status'] : [];
        $standing = is_array($input['overtime_standing'] ?? null) ? $input['overtime_standing'] : [];
        $device = is_array($input['device_info'] ?? null) ? $input['device_info'] : [];
        $session = is_array($input['session_state'] ?? null) ? $input['session_state'] : [];
        $config = is_array($input['policy_config'] ?? null) ? $input['policy_config'] : [];
        $location = strtoupper((string) ($evidence['location_status'] ?? 'UNVERIFIABLE'));
        $wfh = ($input['wfh_active'] ?? false) === true;
        $outing = ($input['outing_active'] ?? false) === true;
        $sessionActive = ($device['session_active'] ?? false) === true;
        $policyVersion = is_string($config['policy_version'] ?? null) && $config['policy_version'] !== ''
            ? $config['policy_version'] : 'unversioned';

        if (! $this->validConfig($config)) {
            return $this->decision(false, 'UNKNOWN', $location, false, 'POLICY_CONFIGURATION_INVALID', null, 'CONTACT_HR',
                ['POLICY_CONFIGURATION_INVALID'], $policyVersion);
        }

        if ($now === null) {
            return $this->decision(false, 'UNKNOWN', $location, false, 'INVALID_SERVER_TIME', null, 'CONTACT_SUPPORT', ['INVALID_SERVER_TIME'], $policyVersion);
        }

        $hasIntervalStart = array_key_exists('interval_start_at_utc', $input);
        $hasIntervalEnd = array_key_exists('interval_end_at_utc', $input);
        $intervalStart = $hasIntervalStart ? $this->instant($input['interval_start_at_utc']) : null;
        $intervalEnd = $hasIntervalEnd ? $this->instant($input['interval_end_at_utc']) : null;
        if ($hasIntervalStart !== $hasIntervalEnd
            || ($hasIntervalStart && ($intervalStart === null || $intervalEnd === null || $intervalEnd <= $intervalStart))) {
            return $this->decision(false, 'UNKNOWN', $location, false, 'INVALID_INTERVAL_BOUNDS', null,
                'CONTACT_SUPPORT', ['INVALID_INTERVAL_BOUNDS'], $policyVersion);
        }

        $start = $this->instant($shift['start_at_utc'] ?? null);
        $end = $this->instant($shift['end_at_utc'] ?? null);
        $isWorkingDay = ($workingDay['is_working_day'] ?? false) === true
            && ($workingDay['is_holiday'] ?? false) !== true
            && ($workingDay['approved_leave'] ?? false) !== true;

        if (! $isWorkingDay) {
            $window = 'NON_WORKING_DAY';
        } elseif ($start === null || $end === null || $end <= $start) {
            if (($input['attendance_session_start'] ?? false) === true
                && $location === 'INSIDE'
                && ($config['pending_login_on_missing_shift'] ?? false) === true) {
                return $this->decision(true, 'UNKNOWN', $location, false, 'NO_SHIFT_ASSIGNED', null, 'ASSIGN_SHIFT',
                    ['NO_SHIFT_ASSIGNED', 'PENDING_REVIEW'], $policyVersion);
            }

            return $this->decision(false, 'UNKNOWN', $location, false, 'NO_SHIFT_ASSIGNED', null, 'CONTACT_HR', ['NO_SHIFT_ASSIGNED'], $policyVersion);
        } elseif ($now < $start) {
            $window = 'PRE_SHIFT';
        } elseif ($now < $end) {
            $window = 'IN_SHIFT';
        } else {
            $window = 'POST_SHIFT';
        }

        $previousCutoff = $this->instant($shift['previous_overtime_cutoff_at_utc'] ?? null);
        $previousShiftEnd = $this->instant($shift['previous_shift_end_at_utc'] ?? null);
        if ($window === 'PRE_SHIFT' && $previousCutoff !== null && $now < $previousCutoff) {
            if ($previousShiftEnd === null || $now < $previousShiftEnd) {
                return $this->decision(false, 'UNKNOWN', $location, false, 'PREVIOUS_OVERTIME_WINDOW_UNRESOLVED', null, 'CONTACT_HR',
                    ['PREVIOUS_OVERTIME_WINDOW_UNRESOLVED'], $policyVersion);
            }
            $window = 'POST_SHIFT';
        }

        $cutoff = $this->instant($shift['overtime_cutoff_at_utc'] ?? null);
        if ($cutoff !== null && $now >= $cutoff && in_array($window, ['POST_SHIFT', 'NON_WORKING_DAY'], true)) {
            return $this->decision(false, $window, $location, false, 'OVERTIME_CUTOFF_REACHED', null, 'START_NEW_SESSION', [], $policyVersion);
        }

        $approvalRef = $this->approvalRef($input, $wfh, $outing);
        $flags = [];
        $outsideConfirmed = ($session['outside_confirmation_complete'] ?? false) === true;
        $unverifiableAllowed = $config['pending_login_on_unverifiable'];
        $locationKnown = in_array($location, ['INSIDE', 'OUTSIDE', 'CONFLICT'], true);

        $crossedPolicyBoundary = ($input['interval_policy_boundary_crossed'] ?? false) === true;
        if ($intervalStart !== null && $intervalEnd !== null) {
            foreach ([$start, $end, $previousCutoff, $previousShiftEnd, $cutoff] as $boundary) {
                if ($boundary !== null && $boundary > $intervalStart && $boundary < $intervalEnd) {
                    $crossedPolicyBoundary = true;
                    break;
                }
            }
        }
        if ($crossedPolicyBoundary) {
            return $this->decision(true, $window, $location, false, 'POLICY_BOUNDARY_CROSSED', $approvalRef,
                'REVIEW_TIME_INTERVAL', ['POLICY_BOUNDARY_CROSSED'], $policyVersion);
        }

        if ($location === 'CONFLICT') {
            $flags[] = 'POSSIBLE_VPN_OR_SPOOF';
            $location = 'OUTSIDE';
        }

        if (! $locationKnown && ! $wfh && ! $outing && in_array($window, ['POST_SHIFT', 'NON_WORKING_DAY'], true)) {
            // Geofencing does not apply after shift or on non-working days.
            $location = 'OUTSIDE';
            $locationKnown = true;
        }

        if (! $locationKnown && ! $wfh && ! $outing) {
            if ($sessionActive) {
                return $this->decision(true, $window, 'UNVERIFIABLE', false, 'LOCATION_UNVERIFIABLE', null, 'RETRY_LOCATION', ['LOCATION_UNVERIFIABLE'], $policyVersion, extraFlags: $flags);
            }
            if (! $unverifiableAllowed) {
                return $this->decision(false, $window, 'UNVERIFIABLE', false, 'LOCATION_UNVERIFIABLE', null, 'RETRY_LOCATION', ['LOCATION_UNVERIFIABLE'], $policyVersion, extraFlags: $flags);
            }

            return $this->decision(true, $window, 'UNVERIFIABLE', false, 'LOCATION_UNVERIFIABLE', null, 'SYNC_LOCATION', ['LOCATION_UNVERIFIABLE'], $policyVersion, extraFlags: $flags);
        }

        if ($sessionActive && in_array($window, ['PRE_SHIFT', 'IN_SHIFT'], true)
            && $location === 'OUTSIDE' && ! $wfh && ! $outing) {
            if (! $outsideConfirmed) {
                return $this->decision(true, $window, 'OUTSIDE_PENDING_CONFIRMATION', true, null, null, null, [], $policyVersion, extraFlags: $flags);
            }

            return $this->decision(true, $window, 'OUTSIDE', false, 'OUTSIDE_OFFICE', null, 'RETURN_TO_OFFICE_OR_REQUEST_WFH', ['OUTSIDE_OFFICE'], $policyVersion, extraFlags: $flags);
        }

        if ($window === 'IN_SHIFT' && $location === 'OUTSIDE' && ! $wfh && ! $outing) {
            $reason = 'IN_SHIFT_NO_WFH';

            return $this->decision(false, $window, 'OUTSIDE', false, $reason, null, 'REQUEST_WFH', [$reason], $policyVersion, extraFlags: $flags);
        }

        if ($window === 'PRE_SHIFT' && $location === 'OUTSIDE' && ! $wfh && ! $outing) {
            $reason = 'PRE_SHIFT_NO_WFH';

            return $this->decision(false, $window, 'OUTSIDE', false, $reason, null, 'REQUEST_WFH', [$reason], $policyVersion, extraFlags: $flags);
        }

        if ($window === 'IN_SHIFT') {
            return $this->decision(true, $window, $location, true, null, $approvalRef, null, [], $policyVersion, extraFlags: $flags);
        }

        if ($window === 'PRE_SHIFT') {
            return $this->decision(true, $window, $location, true, 'PRE_SHIFT_EARLY', $approvalRef, 'REVIEW_EARLY_OVERTIME', [], $policyVersion,
                overtimeStatus: 'pending', extraFlags: $flags);
        }

        $requiredMinutes = max(0, (int) ($base['required_minutes'] ?? 0));
        $countableMinutes = max(0, (int) ($base['countable_minutes'] ?? 0));
        $baseComplete = ($base['approved_leave'] ?? false) === true
            || ($requiredMinutes > 0 && $countableMinutes >= (int) ceil($requiredMinutes * $config['min_base_shift_percent'] / 100));
        if (! $baseComplete) {
            return $this->decision(true, $window, $location, true, 'BASE_SHIFT_INCOMPLETE', $approvalRef, 'OVERTIME_NOT_CREDITED', ['BASE_SHIFT_INCOMPLETE'], $policyVersion,
                overtimeStatus: 'not_credited', extraFlags: $flags);
        }

        $dailyCap = max(0, (int) ($standing['daily_cap_minutes'] ?? $config['max_ot_per_day_minutes']));
        $weeklyCap = max(0, (int) ($standing['weekly_cap_minutes'] ?? $config['max_ot_per_week_minutes']));
        $dailyUsed = max(0, (int) ($standing['used_daily_minutes'] ?? 0));
        $weeklyUsed = max(0, (int) ($standing['used_weekly_minutes'] ?? 0));
        $standingApproved = ($standing['approved'] ?? false) === true;
        $weekendOrHoliday = $window === 'NON_WORKING_DAY';
        $activeMinutes = max(0, (int) ($input['active_minutes'] ?? 0));
        $remainingCap = min(max(0, $dailyCap - $dailyUsed), max(0, $weeklyCap - $weeklyUsed));
        $autoApprovedMinutes = $standingApproved && ! $weekendOrHoliday ? min($activeMinutes, $remainingCap) : 0;
        $pendingMinutes = max(0, $activeMinutes - $autoApprovedMinutes);
        $overtimeStatus = $pendingMinutes > 0 || $activeMinutes === 0 ? 'pending' : 'auto_approved';
        $reason = $location === 'OUTSIDE' && ! $wfh && ! $outing ? 'OVERTIME_REMOTE' : 'OVERTIME';
        $action = $overtimeStatus === 'pending' ? 'REQUEST_OVERTIME_APPROVAL' : null;
        if ($dailyUsed >= $dailyCap || $weeklyUsed >= $weeklyCap) {
            $flags[] = 'STANDING_OVERTIME_CAP_EXCEEDED';
        }

        return $this->decision(true, $window, $location, true, $reason, $approvalRef, $action, $flags, $policyVersion,
            overtimeStatus: $overtimeStatus, autoApprovedMinutes: $autoApprovedMinutes, pendingMinutes: $pendingMinutes);
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }

        try {
            $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1).'+00:00' : $value;
            $format = str_contains($normalized, '.') ? '!Y-m-d\TH:i:s.uP' : '!Y-m-d\TH:i:sP';
            $instant = DateTimeImmutable::createFromFormat($format, $normalized);
            $errors = DateTimeImmutable::getLastErrors();
            if ($instant === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                return null;
            }

            return $instant->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $config */
    private function validConfig(array $config): bool
    {
        return is_string($config['policy_version'] ?? null)
            && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/D', $config['policy_version']) === 1
            && is_bool($config['pending_login_on_unverifiable'] ?? null)
            && is_bool($config['pending_login_on_missing_shift'] ?? null)
            && is_int($config['min_base_shift_percent'] ?? null)
            && $config['min_base_shift_percent'] >= 0 && $config['min_base_shift_percent'] <= 100
            && is_int($config['max_ot_per_day_minutes'] ?? null)
            && $config['max_ot_per_day_minutes'] >= 0 && $config['max_ot_per_day_minutes'] <= 1440
            && is_int($config['max_ot_per_week_minutes'] ?? null)
            && $config['max_ot_per_week_minutes'] >= 0 && $config['max_ot_per_week_minutes'] <= 10080;
    }

    /** @param array<string, mixed> $input */
    private function approvalRef(array $input, bool $wfh, bool $outing): ?string
    {
        $type = $outing ? 'outing' : ($wfh ? 'wfh' : null);
        if ($type === null) {
            return null;
        }
        $id = $input[$type.'_approval_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? $type.':'.$id : $type;
    }

    /** @param list<string> $flags
     *  @param list<string> $extraFlags
     *  @return array{allowed: bool, window_type: string, location_status: string, countable: bool, count_reason: ?string, approval_ref: ?string, required_action: ?string, flags: list<string>, policy_version: string, overtime_status: ?string, overtime_auto_approved_minutes: int, overtime_pending_minutes: int}
     */
    private function decision(bool $allowed, string $window, string $location, bool $countable, ?string $reason, ?string $approvalRef, ?string $action,
        array $flags, string $version, ?string $overtimeStatus = null, int $autoApprovedMinutes = 0, int $pendingMinutes = 0, array $extraFlags = []): array
    {
        return [
            'allowed' => $allowed,
            'window_type' => $window,
            'location_status' => $location,
            'countable' => $countable,
            'count_reason' => $reason,
            'approval_ref' => $approvalRef,
            'required_action' => $action,
            'flags' => array_values(array_unique([...$flags, ...$extraFlags])),
            'policy_version' => $version,
            'overtime_status' => $overtimeStatus,
            'overtime_auto_approved_minutes' => $autoApprovedMinutes,
            'overtime_pending_minutes' => $pendingMinutes,
        ];
    }
}
