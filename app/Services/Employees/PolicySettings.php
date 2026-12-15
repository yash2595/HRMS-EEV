<?php

namespace App\Services\Employees;

use App\Models\User;
use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Single Admin-managed Policy Settings store (Dec 2026, audit #24 — the
 * attendance-rules / admin-policies area was 0.5/3 = 17% because every
 * business policy was an env/code constant).
 *
 * Same pattern as OfficeHoursSetting / IdleControlSetting: values live in
 * the existing system_settings table under keys `policy.<area>.<name>`
 * (JSON `{"value": <scalar>}`), no new tables. Every value falls back to
 * today's config default when unset, so existing behaviour never breaks.
 * Changes require an audit reason (3–1000 chars) and are written to
 * audit_logs as `policy.settings.configured` with before/after values.
 *
 * The idle threshold is deliberately NOT duplicated here: it stays owned
 * by IdleControlSetting (`attendance.idle_threshold_seconds`); this store
 * only surfaces it read-only via all() / idleThresholdSeconds().
 *
 * What stays in code (not in this store) is documented in
 * docs/policy-settings-inventory.md — see PolicySettings::definitions()
 * for the full configurable list:
 * - login/geofence tolerances (location max age / accuracy / future skew,
 *   max office radius, HR-exemption max days + min reason length)
 * - attendance policy engine values (min base-shift %, OT caps, OT
 *   autoclose, pending-login flags, missed-logout grace, location
 *   verification samples)
 * - desktop heartbeat / presence graces (heartbeat freshness, mid-session
 *   grace, count-grace-as-tracked, presence online window, clock-in
 *   exemption max days)
 *
 * Leave accrual / carry-forward / encashment, break duration, weekly-off
 * and per-shift arrival/departure grace are NOT here: leave rules and
 * application rules are already DB-driven (leave_policy_rules +
 * leave_policy application_rules JSON), break duration and shift graces
 * are per-shift DB fields (shifts.break_duration_minutes,
 * arrival/departure_grace_minutes), and weekly-off is a per-day DB field
 * (weekly_work_schedule_days.is_weekly_off). There is no code constant
 * to move for those — an admin already changes them without a deploy.
 */
class PolicySettings
{
    public const PREFIX = 'policy.';

    public const LEGACY_HEARTBEAT_KEY = 'desktop.system_work_required_heartbeat_max_age_seconds';

    public const AUDIT_EVENT = 'policy.settings.configured';

    /** Neutral default location notice — HR must review/replace the wording. */
    public const DEFAULT_LOCATION_NOTICE_TEXT = 'Location notice (draft — pending HR review): '
        .'This portal may capture your device location at login and clock-in to verify office attendance '
        .'against the office geofence and approved work-from-home arrangements, in line with company policy. '
        .'Location is used for attendance verification only. By acknowledging, you confirm this notice was shown to you. '
        .'Acknowledging or not acknowledging does not block clock-in; please contact HR with any questions.';

    /**
     * @return array<string, array{type: string, config: string, default: mixed, min?: int|float, max?: int|float, label: string}>
     */
    public static function definitions(): array
    {
        return [
            // Login / geofence (config/auth.php `location`).
            'login.location_max_age_seconds' => [
                'type' => 'int', 'config' => 'auth.location.max_age_seconds', 'default' => 120,
                'min' => 30, 'max' => 600,
                'label' => 'Login location freshness: how old (seconds) a captured location may be at login.',
            ],
            'login.location_max_accuracy_meters' => [
                'type' => 'float', 'config' => 'auth.location.max_accuracy_meters', 'default' => 1000,
                'min' => 50, 'max' => 5000,
                'label' => 'Login location accuracy: worst accepted GPS accuracy (meters).',
            ],
            'login.location_future_skew_seconds' => [
                'type' => 'int', 'config' => 'auth.location.future_skew_seconds', 'default' => 10,
                'min' => 0, 'max' => 60,
                'label' => 'Login location future skew: how far ahead of server time a captured location may be (seconds).',
            ],
            'login.geofence_max_office_radius_meters' => [
                'type' => 'int', 'config' => 'auth.location.max_office_radius_meters', 'default' => 5000,
                'min' => 100, 'max' => 50000,
                'label' => 'Geofence: largest office radius (meters) an admin may configure.',
            ],
            'login.geofence_hr_exemption_max_days' => [
                'type' => 'int', 'config' => 'auth.location.hr_exemption_max_days', 'default' => 90,
                'min' => 1, 'max' => 365,
                'label' => 'HR geofence exemption: longest exemption period (days).',
            ],
            'login.geofence_hr_exemption_min_reason_length' => [
                'type' => 'int', 'config' => 'auth.location.hr_exemption_min_reason_length', 'default' => 10,
                'min' => 1, 'max' => 100,
                'label' => 'HR geofence exemption: minimum reason length (characters).',
            ],
            // Account lockout (config/auth-security.php `lockout`).
            'auth.lockout_max_attempts' => [
                'type' => 'int', 'config' => 'auth-security.lockout.max_attempts', 'default' => 5,
                'min' => 3, 'max' => 10,
                'label' => 'Account lockout: consecutive failed logins before the account locks.',
            ],
            'auth.lockout_duration_minutes' => [
                'type' => 'int', 'config' => 'auth-security.lockout.duration_minutes', 'default' => 15,
                'min' => 5, 'max' => 120,
                'label' => 'Account lockout: how long (minutes) a locked account stays locked.',
            ],
            // Mandatory MFA for privileged roles (security fix, Dec 2026 —
            // Worker C H5). Roles are a comma-separated list or JSON array;
            // only the five real role names are accepted. Enforcement is a
            // separate switch: grace mode (default, enforcement OFF until
            // Yash decides) audits + flags missing MFA; hard enforcement
            // blocks login for non-enrolled users with a logged-out
            // enrolment token (MfaEnrolmentController) so nobody is
            // locked out — still, switch it on only after every Admin/HR
            // user has enrolled.
            'auth.mfa_required_roles' => [
                'type' => 'roles', 'config' => 'auth-security.mfa.required_roles', 'default' => ['Admin', 'HR'],
                'label' => 'Mandatory MFA: roles that must enrol MFA (comma-separated, e.g. Admin,HR).',
            ],
            'auth.mfa_enforce' => [
                'type' => 'bool', 'config' => 'auth-security.mfa.enforce', 'default' => false,
                'label' => 'Mandatory MFA: hard-enforce at login (block non-enrolled Admin/HR). Keep OFF until every Admin/HR user has enrolled MFA.',
            ],
            // Email OTP at invitation activation. OFF by default per Yash
            // 2026-12-14 (mail not fully live on Render): candidates
            // activate with activation code + email only. Turn ON here to
            // restore the 6-digit email OTP step, no code change needed.
            'auth.activation_otp_required' => [
                'type' => 'bool', 'config' => 'auth-security.otp.required', 'default' => false,
                'label' => 'Invitation activation: require 6-digit email OTP in addition to activation code + email. Keep OFF until email delivery is fully live.',
            ],
            // Attendance policy engine (config/attendance_policy.php).
            'attendance.min_base_shift_percent' => [
                'type' => 'int', 'config' => 'attendance_policy.min_base_shift_percent', 'default' => 100,
                'min' => 0, 'max' => 100,
                'label' => 'Base shift: % of the required shift minutes that must be countable before overtime credits.',
            ],
            'attendance.max_ot_per_day_minutes' => [
                'type' => 'int', 'config' => 'attendance_policy.max_ot_per_day_minutes', 'default' => 180,
                'min' => 0, 'max' => 1440,
                'label' => 'Overtime: maximum overtime minutes per day (enforced at request submission and approval).',
            ],
            'attendance.max_ot_per_week_minutes' => [
                'type' => 'int', 'config' => 'attendance_policy.max_ot_per_week_minutes', 'default' => 900,
                'min' => 0, 'max' => 10080,
                'label' => 'Overtime: maximum overtime minutes per week, Monday to Sunday (enforced at request submission and approval).',
            ],
            'attendance.ot_autoclose_minutes_before_next_shift' => [
                'type' => 'int', 'config' => 'attendance_policy.ot_autoclose_minutes_before_next_shift', 'default' => 60,
                'min' => 0, 'max' => 1440,
                'label' => 'Overtime: minutes before the next shift start at which the previous overtime window closes.',
            ],
            'attendance.pending_login_on_unverifiable' => [
                'type' => 'bool', 'config' => 'attendance_policy.pending_login_on_unverifiable', 'default' => false,
                'label' => 'Allow a login to proceed (pending review, not countable) when location cannot be verified.',
            ],
            'attendance.pending_login_on_missing_shift' => [
                'type' => 'bool', 'config' => 'attendance_policy.pending_login_on_missing_shift', 'default' => true,
                'label' => 'Allow an in-office check-in to proceed (pending review, not countable) when the common shift cannot be resolved.',
            ],
            // Attendance display / reconciliation (config/attendance.php).
            'attendance.missed_logout_grace_minutes' => [
                'type' => 'int', 'config' => 'attendance.missed_logout_grace_minutes', 'default' => 60,
                'min' => 0, 'max' => 1440,
                'label' => 'Missed logout: minutes after shift end before an open session is flagged as a missed logout.',
            ],
            // Attendance location verification (config/attendance_policy.php).
            'attendance.location_max_age_seconds' => [
                'type' => 'int', 'config' => 'attendance_policy.location_max_age_seconds', 'default' => 120,
                'min' => 30, 'max' => 600,
                'label' => 'Attendance location: how old (seconds) a location sample may be when verifying an interval.',
            ],
            'attendance.location_max_accuracy_meters' => [
                'type' => 'float', 'config' => 'attendance_policy.max_location_accuracy_meters', 'default' => 150,
                'min' => 50, 'max' => 5000,
                'label' => 'Attendance location: worst accepted GPS accuracy (meters) for interval verification.',
            ],
            'attendance.outside_confirmation_samples' => [
                'type' => 'int', 'config' => 'attendance_policy.outside_confirmation_samples', 'default' => 3,
                'min' => 1, 'max' => 10,
                'label' => 'Attendance location: consecutive outside samples needed to confirm an employee walked out.',
            ],
            'attendance.location_sample_interval_seconds' => [
                'type' => 'int', 'config' => 'attendance_policy.location_sample_interval_seconds', 'default' => 15,
                'min' => 5, 'max' => 300,
                'label' => 'Attendance location: expected gap (seconds) between continuous location samples.',
            ],
            // Desktop heartbeat / presence (config/desktop.php).
            'desktop.heartbeat_freshness_seconds' => [
                'type' => 'int', 'config' => 'desktop.system_work_required_heartbeat_max_age_seconds', 'default' => 180,
                'min' => 30, 'max' => 600,
                'label' => 'Desktop: how old (seconds) a heartbeat may be before clock-in treats the desktop as not connected.',
            ],
            'desktop.mid_session_heartbeat_grace_seconds' => [
                'type' => 'int', 'config' => 'desktop.mid_session_heartbeat_grace_seconds', 'default' => 180,
                'min' => 0, 'max' => 3600,
                'label' => 'Desktop: mid-session heartbeat grace (seconds) before a live session is treated as stale.',
            ],
            'desktop.count_grace_period_as_tracked' => [
                'type' => 'bool', 'config' => 'desktop.count_grace_period_as_tracked', 'default' => false,
                'label' => 'Desktop: count the mid-session heartbeat grace period as tracked time.',
            ],
            'desktop.presence_online_seconds' => [
                'type' => 'int', 'config' => 'desktop.presence_online_seconds', 'default' => 45,
                'min' => 15, 'max' => 600,
                'label' => 'Desktop: how old (seconds) a heartbeat may be before a device shows offline in presence.',
            ],
            'desktop.clock_in_exemption_max_days' => [
                'type' => 'int', 'config' => 'desktop.clock_in_exemption_max_days', 'default' => 30,
                'min' => 1, 'max' => 90,
                'label' => 'Desktop clock-in exemption: longest exemption period (days).',
            ],
            // Notification automations (spec §10, audit #30).
            'notifications.min_productivity_percent' => [
                'type' => 'int', 'config' => 'notifications.min_productivity_percent', 'default' => 60,
                'min' => 0, 'max' => 100,
                'label' => 'Productivity alerts: a completed day below this productivity % notifies the employee and their team lead.',
            ],
            'notifications.logout_reminder_lead_minutes' => [
                'type' => 'int', 'config' => 'notifications.logout_reminder_lead_minutes', 'default' => 30,
                'min' => 5, 'max' => 240,
                'label' => 'Logout reminders: minutes before shift end at which still-clocked-in employees are reminded to log out.',
            ],
            // TCR monthly flow (Yash spec 2026-12-14): the employee submits
            // the compiled month by this day of the following month.
            'tcr.monthly_submit_deadline_day' => [
                'type' => 'int', 'config' => 'tcr.monthly_submit_deadline_day', 'default' => 3,
                'min' => 1, 'max' => 28,
                'label' => 'Monthly TCR: day of the next month by which the employee must submit the compiled monthly report.',
            ],
            // Probation period (spec-compliance worker 2): default 90 days
            // preserves the historical joining-date + 90 fallback exactly;
            // an explicit per-employee probation_ends_on still wins.
            'employment.probation_period_days' => [
                'type' => 'int', 'config' => 'employment.probation_period_days', 'default' => 90,
                'min' => 1, 'max' => 730,
                'label' => 'Probation period (days from joining) used when no explicit probation end date is set for an employee.',
            ],
            // Location notice (spec-compliance worker 2): neutral default
            // text, marked for HR review. Editing the text changes its
            // derived version and re-prompts employees; acceptance never
            // blocks clock-in or changes geofence rules.
            'location.notice_text' => [
                'type' => 'string', 'config' => 'location.notice_text',
                'default' => self::DEFAULT_LOCATION_NOTICE_TEXT,
                'label' => 'Location notice shown to employees at first login / clock-in (HR to review wording).',
            ],
            // Configurable attendance policies (spec-compliance build,
            // worker 1). Enforcement is FLAG ONLY — a warning/exception
            // flag in attendance views and summaries, never a pay
            // deduction (Director KPI/payroll rules are still pending).
            // Defaults preserve today's behaviour exactly: half-day keeps
            // the historical 240 net minutes; every other rule defaults
            // to 0 = disabled, so nothing flags until Admin sets a value.
            'attendance.half_day_threshold_minutes' => [
                'type' => 'int', 'config' => 'attendance.half_day_threshold_minutes', 'default' => 240,
                'min' => 0, 'max' => 1440,
                'label' => 'Half-day: a completed day with net worked minutes below this counts as Half-day (0 disables the half-day rule).',
            ],
            'attendance.min_working_minutes' => [
                'type' => 'int', 'config' => 'attendance.min_working_minutes', 'default' => 0,
                'min' => 0, 'max' => 1440,
                'label' => 'Minimum working minutes: flag a completed day whose net worked minutes are below this (0 = disabled, flag only — no pay deduction).',
            ],
            'attendance.allowed_idle_minutes' => [
                'type' => 'int', 'config' => 'attendance.allowed_idle_minutes', 'default' => 0,
                'min' => 0, 'max' => 1440,
                'label' => 'Allowed idle minutes: flag a day whose tracked idle minutes exceed this (0 = disabled, flag only).',
            ],
            'attendance.max_break_minutes_per_day' => [
                'type' => 'int', 'config' => 'attendance.max_break_minutes_per_day', 'default' => 0,
                'min' => 0, 'max' => 1440,
                'label' => 'Break policy: flag a day whose total break minutes exceed this (0 = disabled, flag only).',
            ],
            'attendance.max_breaks_per_day' => [
                'type' => 'int', 'config' => 'attendance.max_breaks_per_day', 'default' => 0,
                'min' => 0, 'max' => 50,
                'label' => 'Break policy: flag a day with more breaks than this count (0 = disabled, flag only).',
            ],
            // Missing-TCR escalation: no policy value is invented — the
            // mechanism stays disabled (0) until Admin sets a cutoff.
            'tcr.missing_escalation_cutoff_hours' => [
                'type' => 'int', 'config' => 'tcr.missing_escalation_cutoff_hours', 'default' => 0,
                'min' => 0, 'max' => 720,
                'label' => 'Missing TCR escalation: hours after the work day ends before a still-missing TCR escalates to the reporting manager and HR (0 = disabled).',
            ],
            // Approval centre SLA: overdue flag only, off by default.
            'approvals.sla_hours' => [
                'type' => 'int', 'config' => 'approvals.sla_hours', 'default' => 0,
                'min' => 0, 'max' => 2160,
                'label' => 'Approval SLA: pending approvals older than this many hours are flagged overdue in the approval centre (0 = disabled).',
            ],
        ];
    }

    public static function key(string $suffix): string
    {
        return self::PREFIX.$suffix;
    }

    /** Resolved value for a policy: stored admin value when present and valid, else today's config default. */
    public function get(string $suffix): mixed
    {
        $definition = self::definitions()[$suffix] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException("Unknown policy setting: {$suffix}");
        }

        $stored = $this->storedValue($suffix);
        if ($stored !== null) {
            return $stored;
        }

        return $this->configDefault($definition);
    }

    /** @return int|float|bool|array|null Null when nothing is stored (or the stored value is invalid). */
    public function storedValue(string $suffix): mixed
    {
        // Memoized per request: presence/dashboard paths read the same
        // policy value once per row otherwise.
        return RequestMemo::remember('policy.stored.'.$suffix, function () use ($suffix): mixed {
            if (! RequestMemo::hasTable('system_settings')) {
                return null;
            }

            $raw = DB::table('system_settings')->where('setting_key', self::key($suffix))->value('setting_value');

            return $this->decodeStoredValue($suffix, is_string($raw) ? $raw : null);
        });
    }

    private function decodeStoredValue(string $suffix, ?string $raw): mixed
    {
        $decoded = $raw === null ? null : json_decode($raw, true);
        if (! is_array($decoded) || ! array_key_exists('value', $decoded)) {
            return null;
        }

        try {
            return $this->validateValue($suffix, $decoded['value']);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Prime the per-request memo for every defined policy in ONE query
     * (all() otherwise pays a settings lookup per definition).
     */
    private function primeStoredValues(): void
    {
        $suffixes = array_keys(self::definitions());
        $rows = RequestMemo::hasTable('system_settings')
            ? DB::table('system_settings')
                ->whereIn('setting_key', array_map(static fn (string $suffix): string => self::key($suffix), $suffixes))
                ->pluck('setting_value', 'setting_key')
            : collect();
        foreach ($suffixes as $suffix) {
            $raw = $rows[self::key($suffix)] ?? null;
            RequestMemo::put('policy.stored.'.$suffix,
                $this->decodeStoredValue($suffix, is_string($raw) ? $raw : null));
        }
    }

    /**
     * All policies with their resolved value, whether an admin value is
     * stored, and the default — for the Admin settings read endpoint.
     * The idle threshold is included read-only (managed by IdleControlSetting).
     *
     * @return array<string, array{value: mixed, configured: bool, default: mixed, type: string, min?: int|float, max?: int|float, label: string, managed_by?: string}>
     */
    public function all(): array
    {
        $this->primeStoredValues();
        $result = [];
        foreach (self::definitions() as $suffix => $definition) {
            $stored = $this->storedValue($suffix);
            $entry = [
                'value' => $stored ?? $this->configDefault($definition),
                'configured' => $stored !== null,
                'default' => $this->configDefault($definition),
                'type' => $definition['type'],
                'label' => $definition['label'],
            ];
            if (isset($definition['min'])) {
                $entry['min'] = $definition['min'];
            }
            if (isset($definition['max'])) {
                $entry['max'] = $definition['max'];
            }
            $result[$suffix] = $entry;
        }

        $idle = app(IdleControlSetting::class);
        $result['attendance.idle_threshold_seconds'] = [
            'value' => $idle->effectiveThresholdSeconds(),
            'configured' => $idle->getThreshold() !== null,
            'default' => IdleControlSetting::DEFAULT_THRESHOLD_SECONDS,
            'type' => 'int',
            'min' => IdleControlSetting::MIN_THRESHOLD_SECONDS,
            'max' => IdleControlSetting::MAX_THRESHOLD_SECONDS,
            'label' => 'Idle threshold (seconds of no input before time counts as idle).',
            'managed_by' => 'IdleControlSetting',
        ];

        return $result;
    }

    /**
     * Validate + coerce one value against its definition.
     * Returns the canonical typed value; throws ValidationException otherwise.
     */
    public function validateValue(string $suffix, mixed $value): mixed
    {
        $definition = self::definitions()[$suffix] ?? null;
        if ($definition === null) {
            throw ValidationException::withMessages(['policy' => "Unknown policy setting: {$suffix}"]);
        }

        $type = $definition['type'];
        if ($type === 'string') {
            if (! is_string($value) || mb_strlen(trim($value)) < 20 || mb_strlen($value) > 5000) {
                throw ValidationException::withMessages(['value' => "Policy {$suffix} must be text between 20 and 5000 characters."]);
            }

            return trim($value);
        }
        if ($type === 'bool') {
            if (! is_bool($value)) {
                throw ValidationException::withMessages(['value' => "Policy {$suffix} must be a boolean."]);
            }

            return $value;
        }
        if ($type === 'roles') {
            if (is_string($value)) {
                $value = array_map('trim', explode(',', $value));
            }
            if (! is_array($value)) {
                throw ValidationException::withMessages(['value' => "Policy {$suffix} must be a list of role names."]);
            }
            $allowed = ['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'];
            $roles = [];
            foreach ($value as $role) {
                if (! is_string($role) || ! in_array(trim($role), $allowed, true)) {
                    throw ValidationException::withMessages(['value' => "Policy {$suffix} may only contain: ".implode(', ', $allowed).'.']);
                }
                $roles[] = trim($role);
            }

            return array_values(array_unique($roles));
        }
        if ($type === 'int') {
            if (is_string($value) && preg_match('/\A-?\d+\z/', trim($value)) === 1) {
                $value = (int) $value;
            }
            if (! is_int($value)) {
                throw ValidationException::withMessages(['value' => "Policy {$suffix} must be an integer."]);
            }
        } elseif ($type === 'float') {
            if (is_int($value) || (is_string($value) && is_numeric(trim($value)))) {
                $value = (float) $value;
            }
            if (! is_float($value) || ! is_finite($value)) {
                throw ValidationException::withMessages(['value' => "Policy {$suffix} must be a number."]);
            }
        }
        if (isset($definition['min']) && $value < $definition['min']) {
            throw ValidationException::withMessages(['value' => "Policy {$suffix} must be at least {$definition['min']}."]);
        }
        if (isset($definition['max']) && $value > $definition['max']) {
            throw ValidationException::withMessages(['value' => "Policy {$suffix} must be at most {$definition['max']}."]);
        }

        return $value;
    }

    /** @return array{key: string, value: mixed, updated_at_utc: string} */
    public function configure(User $actor, string $suffix, mixed $value, string $reason, OrganizationAudit $audit): array
    {
        if (! array_key_exists($suffix, self::definitions())) {
            throw ValidationException::withMessages(['policy' => "Unknown policy setting: {$suffix}"]);
        }
        $validated = $this->validateValue($suffix, $value);
        if (mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An audit reason between 3 and 1000 characters is required.']);
        }

        return DB::transaction(function () use ($actor, $suffix, $validated, $reason, $audit): array {
            $key = self::key($suffix);
            $row = DB::table('system_settings')->where('setting_key', $key)->lockForUpdate()->first();
            $before = $row?->setting_value === null ? null : json_decode($row->setting_value, true);
            $beforeValue = is_array($before) && array_key_exists('value', $before) ? $before['value'] : null;
            $now = CarbonImmutable::now('UTC');
            $values = ['category' => 'policy', 'setting_value' => json_encode(['value' => $validated], JSON_THROW_ON_ERROR),
                'external_secret_reference' => null, 'description' => self::definitions()[$suffix]['label'],
                'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
            if ($row === null) {
                DB::table('system_settings')->insert($values + ['setting_key' => $key, 'created_at' => $now]);
            } else {
                DB::table('system_settings')->where('id', $row->id)->update($values);
            }
            $audit->record($actor, self::AUDIT_EVENT, 'system_setting', $row?->id,
                ['policy' => $suffix, 'value' => $beforeValue, 'reason' => trim($reason)],
                ['policy' => $suffix, 'value' => $validated]);
            RequestMemo::forget('policy.stored.'.$suffix);

            return ['key' => $suffix, 'value' => $validated, 'updated_at_utc' => $now->toIso8601String()];
        }, 3);
    }

    /**
     * Full attendance_policy config array with the admin-configured
     * overrides applied. This is what the policy engine receives — the
     * three call sites that used to pass config('attendance_policy')
     * verbatim now pass this instead.
     *
     * @return array<string, mixed>
     */
    public function policyConfig(): array
    {
        $config = config('attendance_policy', []);
        if (! is_array($config)) {
            $config = [];
        }
        $config['min_base_shift_percent'] = $this->attendanceMinBaseShiftPercent();
        $config['max_ot_per_day_minutes'] = $this->attendanceMaxOtPerDayMinutes();
        $config['max_ot_per_week_minutes'] = $this->attendanceMaxOtPerWeekMinutes();
        $config['ot_autoclose_minutes_before_next_shift'] = $this->attendanceOtAutocloseMinutes();
        $config['pending_login_on_unverifiable'] = $this->attendancePendingLoginOnUnverifiable();
        $config['pending_login_on_missing_shift'] = $this->attendancePendingLoginOnMissingShift();

        return $config;
    }

    // -- Typed accessors used by the wired code paths ---------------------

    public function loginLocationMaxAgeSeconds(): int
    {
        return (int) $this->get('login.location_max_age_seconds');
    }

    public function loginLocationMaxAccuracyMeters(): float
    {
        return (float) $this->get('login.location_max_accuracy_meters');
    }

    public function loginLocationFutureSkewSeconds(): int
    {
        return (int) $this->get('login.location_future_skew_seconds');
    }

    public function loginGeofenceMaxOfficeRadiusMeters(): int
    {
        return (int) $this->get('login.geofence_max_office_radius_meters');
    }

    public function loginGeofenceHrExemptionMaxDays(): int
    {
        return (int) $this->get('login.geofence_hr_exemption_max_days');
    }

    public function loginGeofenceHrExemptionMinReasonLength(): int
    {
        return (int) $this->get('login.geofence_hr_exemption_min_reason_length');
    }

    public function authLockoutMaxAttempts(): int
    {
        return (int) $this->get('auth.lockout_max_attempts');
    }

    public function authLockoutDurationMinutes(): int
    {
        return (int) $this->get('auth.lockout_duration_minutes');
    }

    /** @return list<string> */
    public function authMfaRequiredRoles(): array
    {
        $roles = $this->get('auth.mfa_required_roles');

        return is_array($roles) ? array_values($roles) : [];
    }

    public function authMfaEnforce(): bool
    {
        return (bool) $this->get('auth.mfa_enforce');
    }

    public function authActivationOtpRequired(): bool
    {
        return (bool) $this->get('auth.activation_otp_required');
    }

    public function attendanceMinBaseShiftPercent(): int
    {
        return (int) $this->get('attendance.min_base_shift_percent');
    }

    public function attendanceMaxOtPerDayMinutes(): int
    {
        return (int) $this->get('attendance.max_ot_per_day_minutes');
    }

    public function attendanceMaxOtPerWeekMinutes(): int
    {
        return (int) $this->get('attendance.max_ot_per_week_minutes');
    }

    public function attendanceOtAutocloseMinutes(): int
    {
        return (int) $this->get('attendance.ot_autoclose_minutes_before_next_shift');
    }

    public function attendancePendingLoginOnUnverifiable(): bool
    {
        return (bool) $this->get('attendance.pending_login_on_unverifiable');
    }

    public function attendancePendingLoginOnMissingShift(): bool
    {
        return (bool) $this->get('attendance.pending_login_on_missing_shift');
    }

    public function attendanceMissedLogoutGraceMinutes(): int
    {
        return (int) $this->get('attendance.missed_logout_grace_minutes');
    }

    public function attendanceLocationMaxAgeSeconds(): int
    {
        return (int) $this->get('attendance.location_max_age_seconds');
    }

    public function attendanceLocationMaxAccuracyMeters(): float
    {
        return (float) $this->get('attendance.location_max_accuracy_meters');
    }

    public function attendanceOutsideConfirmationSamples(): int
    {
        return (int) $this->get('attendance.outside_confirmation_samples');
    }

    public function attendanceLocationSampleIntervalSeconds(): int
    {
        return (int) $this->get('attendance.location_sample_interval_seconds');
    }

    /**
     * Heartbeat freshness for clock-in readiness. Precedence: admin policy
     * value, then the legacy system_settings key
     * `desktop.system_work_required_heartbeat_max_age_seconds` (written by
     * an earlier build / direct setting; kept so an already-stored value
     * keeps working), then the config default. Legacy values are clamped
     * to the policy range (30–600).
     */
    public function desktopHeartbeatFreshnessSeconds(): int
    {
        $stored = $this->storedValue('desktop.heartbeat_freshness_seconds');
        if ($stored !== null) {
            return (int) $stored;
        }
        if (RequestMemo::hasTable('system_settings')) {
            $raw = DB::table('system_settings')->where('setting_key', self::LEGACY_HEARTBEAT_KEY)->value('setting_value');
            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
            $legacy = is_array($decoded) && array_key_exists('value', $decoded) ? $decoded['value'] : $decoded;
            if (is_int($legacy) || (is_string($legacy) && preg_match('/\A\d+\z/', trim($legacy)) === 1)) {
                return min(600, max(30, (int) $legacy));
            }
        }

        return max(30, (int) config('desktop.system_work_required_heartbeat_max_age_seconds', 180));
    }

    public function desktopMidSessionHeartbeatGraceSeconds(): int
    {
        return (int) $this->get('desktop.mid_session_heartbeat_grace_seconds');
    }

    public function desktopCountGraceAsTracked(): bool
    {
        return (bool) $this->get('desktop.count_grace_period_as_tracked');
    }

    public function desktopPresenceOnlineSeconds(): int
    {
        return (int) $this->get('desktop.presence_online_seconds');
    }

    public function desktopClockInExemptionMaxDays(): int
    {
        return (int) $this->get('desktop.clock_in_exemption_max_days');
    }

    public function notificationsMinProductivityPercent(): int
    {
        return (int) $this->get('notifications.min_productivity_percent');
    }

    public function notificationsLogoutReminderLeadMinutes(): int
    {
        return (int) $this->get('notifications.logout_reminder_lead_minutes');
    }

    public function tcrMonthlySubmitDeadlineDay(): int
    {
        return max(1, min(28, (int) $this->get('tcr.monthly_submit_deadline_day')));
    }

    /** Probation length in days; default 90 preserves the historical fallback. */
    public function employmentProbationPeriodDays(): int
    {
        return max(1, min(730, (int) $this->get('employment.probation_period_days')));
    }

    public function locationNoticeText(): string
    {
        $text = $this->get('location.notice_text');

        return is_string($text) && trim($text) !== '' ? trim($text) : self::DEFAULT_LOCATION_NOTICE_TEXT;
    }

    /** Net worked minutes below this = Half-day. Default 240 (historical rule); 0 disables. */
    public function attendanceHalfDayThresholdMinutes(): int
    {
        return max(0, (int) $this->get('attendance.half_day_threshold_minutes'));
    }

    /** Flag-only minimum working minutes. 0 = disabled. */
    public function attendanceMinWorkingMinutes(): int
    {
        return max(0, (int) $this->get('attendance.min_working_minutes'));
    }

    /** Flag-only allowed idle minutes per day. 0 = disabled. */
    public function attendanceAllowedIdleMinutes(): int
    {
        return max(0, (int) $this->get('attendance.allowed_idle_minutes'));
    }

    /** Flag-only maximum total break minutes per day. 0 = disabled. */
    public function attendanceMaxBreakMinutesPerDay(): int
    {
        return max(0, (int) $this->get('attendance.max_break_minutes_per_day'));
    }

    /** Flag-only maximum breaks per day. 0 = disabled. */
    public function attendanceMaxBreaksPerDay(): int
    {
        return max(0, (int) $this->get('attendance.max_breaks_per_day'));
    }

    /** Hours after work-day end before missing TCR escalates manager→HR. 0 = disabled. */
    public function tcrMissingEscalationCutoffHours(): int
    {
        return max(0, (int) $this->get('tcr.missing_escalation_cutoff_hours'));
    }

    /** Pending-approval SLA in hours for the overdue flag. 0 = disabled. */
    public function approvalsSlaHours(): int
    {
        return max(0, (int) $this->get('approvals.sla_hours'));
    }

    /** Idle threshold stays owned by IdleControlSetting — delegate, do not duplicate. */
    public function idleThresholdSeconds(): int
    {
        return app(IdleControlSetting::class)->effectiveThresholdSeconds();
    }

    /** @param array{type: string, config: string, default: mixed} $definition */
    private function configDefault(array $definition): mixed
    {
        $value = config($definition['config'], $definition['default']);
        if ($definition['type'] === 'bool') {
            return (bool) $value;
        }
        if ($definition['type'] === 'int') {
            return (int) $value;
        }
        if ($definition['type'] === 'float') {
            return (float) $value;
        }
        if ($definition['type'] === 'string') {
            return is_string($value) && trim($value) !== '' ? $value : (string) $definition['default'];
        }
        if ($definition['type'] === 'roles') {
            if (is_array($value)) {
                return array_values(array_filter(array_map('strval', $value), static fn (string $role): bool => $role !== ''));
            }

            return array_values(array_filter(array_map('trim', explode(',', (string) $value)), static fn (string $role): bool => $role !== ''));
        }

        return $value;
    }
}
