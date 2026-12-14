<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\RequestMemo;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\AdminConfigurationService;
use App\Services\Employees\AutomationControlService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\IdleControlSetting;
use App\Services\Employees\OfficeHoursSetting;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicyDocumentStore;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminConfigurationController extends Controller
{
    public function settings(Request $request, AdminConfigurationService $configuration, EmployeeScopedAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_unless($authorization->hasPermission($actor, 'finance.policy.manage'), 403);
        $row = DB::table('system_settings')->where('setting_key', 'finance.monthly_cost_basis_hours')
            ->first(['setting_value', 'updated_at']);
        $hours = app(OfficeHoursSetting::class)->get();
        $hoursRow = DB::table('system_settings')->where('setting_key', OfficeHoursSetting::KEY)
            ->first(['setting_value', 'updated_at']);
        $idleThreshold = app(IdleControlSetting::class)->threshold();

        return response()->json(['data' => [
            'finance.monthly_cost_basis_hours' => [
                'value' => $row?->setting_value === null ? null : json_decode($row->setting_value, true),
                'updated_at_utc' => $row?->updated_at,
                'update_endpoint' => '/api/v1/finance/policy/monthly-cost-basis-hours',
            ],
            'office.hours' => [
                'value' => $hours,
                'updated_at_utc' => $hoursRow?->updated_at,
                'update_endpoint' => '/api/v1/admin/office-hours',
            ],
            'attendance.idle_threshold_seconds' => [
                'value' => $idleThreshold,
                'updated_at_utc' => $idleThreshold['updated_at_utc'],
                'update_endpoint' => '/api/v1/admin/idle-threshold',
            ],
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: set the single org-wide office-hours window (default 09:00-18:00). */
    public function updateOfficeHours(Request $request, AdminConfigurationService $configuration, OfficeHoursSetting $officeHours, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $data = $request->validate([
            'start' => ['required', 'string', 'date_format:H:i'],
            'end' => ['required', 'string', 'date_format:H:i'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $officeHours->configure(
            $actor, $data['start'], $data['end'], $data['timezone'] ?? OfficeHoursSetting::DEFAULT_TIMEZONE,
            $data['reason'], $audit,
        )])->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: set the org-wide idle threshold (default 300s, 60–3600s). */
    public function updateIdleThreshold(Request $request, AdminConfigurationService $configuration, IdleControlSetting $idle, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $data = $request->validate([
            'idle_threshold_seconds' => ['required', 'integer', 'min:60', 'max:3600'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $idle->configureThreshold(
            $actor, (int) $data['idle_threshold_seconds'], $data['reason'], $audit,
        )])->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: read the manual idle correction for one employee-day. */
    public function getIdleAdjustment(Request $request, string $employee, string $date, AdminConfigurationService $configuration, IdleControlSetting $idle): JsonResponse
    {
        $this->actor($request, $configuration);
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
        $adjustment = $idle->getAdjustment((int) $employee, $date);

        return response()->json(['data' => [
            'employee_id' => (int) $employee, 'work_date' => $date, ...$adjustment,
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: set a manual idle correction for one employee-day (audited, reason mandatory). */
    public function setIdleAdjustment(Request $request, string $employee, string $date, AdminConfigurationService $configuration, IdleControlSetting $idle, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        validator(['work_date' => $date], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
        $data = $request->validate([
            'idle_adjustment_seconds' => ['required', 'integer', 'min:-43200', 'max:43200'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $idle->setAdjustment(
            $actor, (int) $employee, $date, (int) $data['idle_adjustment_seconds'], $data['reason'], $audit,
        )])->header('Cache-Control', 'private, no-store');
    }

    // ------------------------------------------------------------------
    // Admin Policy Settings (Dec 2026, audit #24 + #26). The store is
    // PolicySettings (Worker A); this controller owns the HTTP contract
    // only: grouping into the six Admin sections, delegation of office
    // hours / idle threshold to their existing services (no second copy
    // of either value), and the reference-document endpoints.
    // ------------------------------------------------------------------

    /**
     * PolicySettings store field => [Admin section, short label]. The
     * idle threshold is grouped here but still written by
     * IdleControlSetting; office hours are grouped in `office_time`
     * below and written by OfficeHoursSetting.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const POLICY_FIELD_GROUPS = [
        'login.location_max_age_seconds' => ['office_time', 'Login location max age (seconds)'],
        'login.location_max_accuracy_meters' => ['office_time', 'Login location max accuracy (metres)'],
        'login.location_future_skew_seconds' => ['office_time', 'Login location future skew (seconds)'],
        'login.geofence_max_office_radius_meters' => ['office_time', 'Largest office geofence radius (metres)'],
        'login.geofence_hr_exemption_max_days' => ['office_time', 'HR geofence exemption max days'],
        'login.geofence_hr_exemption_min_reason_length' => ['office_time', 'HR geofence exemption min reason length'],
        // Invitation activation OTP switch (Yash 2026-12-14): OFF by
        // default (code + email only); Admin flips it here once email
        // delivery is fully live — no code/env change needed.
        'auth.activation_otp_required' => ['office_time', 'Invitation activation: require 6-digit email OTP'],
        'attendance.missed_logout_grace_minutes' => ['grace_periods', 'Missed logout grace (minutes)'],
        'desktop.mid_session_heartbeat_grace_seconds' => ['grace_periods', 'Desktop heartbeat grace (seconds)'],
        'desktop.count_grace_period_as_tracked' => ['grace_periods', 'Count heartbeat grace as tracked'],
        'desktop.heartbeat_freshness_seconds' => ['grace_periods', 'Desktop heartbeat freshness (seconds)'],
        'desktop.clock_in_exemption_max_days' => ['grace_periods', 'Desktop clock-in exemption max days'],
        'attendance.idle_threshold_seconds' => ['idle_tracking', 'Idle threshold (seconds)'],
        'desktop.presence_online_seconds' => ['idle_tracking', 'Presence online window (seconds)'],
        'attendance.min_base_shift_percent' => ['attendance_overtime', 'Minimum base-shift percent (%)'],
        'attendance.max_ot_per_day_minutes' => ['attendance_overtime', 'Maximum overtime per day (minutes)'],
        'attendance.max_ot_per_week_minutes' => ['attendance_overtime', 'Maximum overtime per week (minutes)'],
        'attendance.ot_autoclose_minutes_before_next_shift' => ['attendance_overtime', 'Overtime auto-close before next shift (minutes)'],
        'attendance.pending_login_on_unverifiable' => ['attendance_overtime', 'Pending login when location unverifiable'],
        'attendance.pending_login_on_missing_shift' => ['attendance_overtime', 'Pending login when common shift unresolved'],
        'attendance.location_max_age_seconds' => ['attendance_overtime', 'Location sample max age (seconds)'],
        'attendance.location_max_accuracy_meters' => ['attendance_overtime', 'Location sample max accuracy (metres)'],
        'attendance.outside_confirmation_samples' => ['attendance_overtime', 'Outside-geofence confirmation samples'],
        'attendance.location_sample_interval_seconds' => ['attendance_overtime', 'Location sample interval (seconds)'],
        // Configurable attendance policies (flag only, never pay
        // deduction; 0 = disabled except half-day whose default is the
        // historical 240 net minutes).
        'attendance.half_day_threshold_minutes' => ['attendance_overtime', 'Half-day threshold (net worked minutes)'],
        'attendance.min_working_minutes' => ['attendance_overtime', 'Minimum working minutes (flag only, 0 = off)'],
        'attendance.allowed_idle_minutes' => ['idle_tracking', 'Allowed idle minutes per day (flag only, 0 = off)'],
        'attendance.max_break_minutes_per_day' => ['breaks', 'Maximum break minutes per day (flag only, 0 = off)'],
        'attendance.max_breaks_per_day' => ['breaks', 'Maximum breaks per day (flag only, 0 = off)'],
        'tcr.missing_escalation_cutoff_hours' => ['attendance_overtime', 'Missing TCR escalation cutoff (hours, 0 = off)'],
        'approvals.sla_hours' => ['attendance_overtime', 'Approval SLA (hours, 0 = off)'],
    ];

    /** Admin-only: every policy grouped, with effective value, default and source, plus reference documents. */
    public function policySettings(Request $request, AdminConfigurationService $configuration, PolicySettings $policies, PolicyDocumentStore $documents, OfficeHoursSetting $officeHours, IdleControlSetting $idle): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $this->policySettingsPayload($policies, $documents, $officeHours, $idle)])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Admin-only: update policy values.
     *
     * Body: `{"policies": {"<field>": <value>, ...}, "reason": "..."}`.
     * Field names are the PolicySettings suffixes (e.g.
     * `attendance.min_base_shift_percent`), plus the delegated
     * `office_hours_start` / `office_hours_end` / `office_hours_timezone`
     * and `idle_threshold_seconds`. Unknown fields are rejected (422).
     * Every change is audited with the mandatory reason.
     */
    public function updatePolicySettings(Request $request, AdminConfigurationService $configuration, PolicySettings $policies, OfficeHoursSetting $officeHours, IdleControlSetting $idle, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $data = $request->validate([
            'policies' => ['required', 'array', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $values = $data['policies'];
        $reason = $data['reason'];
        $known = array_merge(array_keys(self::POLICY_FIELD_GROUPS),
            ['office_hours_start', 'office_hours_end', 'office_hours_timezone']);
        foreach (array_keys($values) as $key) {
            if (! in_array($key, $known, true)) {
                throw ValidationException::withMessages(["policies.{$key}" => 'Unknown policy field.']);
            }
        }

        $updatedNames = [];
        if (array_intersect_key($values, array_flip(['office_hours_start', 'office_hours_end', 'office_hours_timezone'])) !== []) {
            $stored = $officeHours->get();
            $start = $values['office_hours_start'] ?? $stored['start'] ?? OfficeHoursSetting::DEFAULT_START;
            $end = $values['office_hours_end'] ?? $stored['end'] ?? OfficeHoursSetting::DEFAULT_END;
            $timezone = $values['office_hours_timezone'] ?? $stored['timezone'] ?? OfficeHoursSetting::DEFAULT_TIMEZONE;
            foreach (['start' => $start, 'end' => $end] as $part => $time) {
                if (! is_string($time) || preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $time) !== 1) {
                    throw ValidationException::withMessages(["policies.office_hours_{$part}" => 'Office hours need a valid HH:MM time.']);
                }
            }
            if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw ValidationException::withMessages(['policies.office_hours_timezone' => 'Office timezone must be a valid timezone identifier.']);
            }
            $officeHours->configure($actor, $start, $end, $timezone, $reason, $audit);
            $updatedNames[] = 'office_hours_start';
            $updatedNames[] = 'office_hours_end';
            $updatedNames[] = 'office_hours_timezone';
        }
        // Idle threshold: same name as GET returns; still written by
        // IdleControlSetting (the single owner of that value).
        if (array_key_exists('attendance.idle_threshold_seconds', $values)) {
            $seconds = $values['attendance.idle_threshold_seconds'];
            if (! is_int($seconds)) {
                throw ValidationException::withMessages(['policies.attendance.idle_threshold_seconds' => 'Idle threshold must be a whole number of seconds.']);
            }
            $idle->configureThreshold($actor, $seconds, $reason, $audit);
            $updatedNames[] = 'attendance.idle_threshold_seconds';
        }
        foreach (array_intersect_key($values, array_flip(array_keys(PolicySettings::definitions()))) as $suffix => $value) {
            try {
                $validated = $policies->validateValue($suffix, $value);
            } catch (ValidationException $exception) {
                $messages = $exception->errors()['value'] ?? ['Invalid value.'];
                throw ValidationException::withMessages(["policies.{$suffix}" => $messages]);
            }
            $policies->configure($actor, $suffix, $validated, $reason, $audit);
            $updatedNames[] = $suffix;
        }
        if ($updatedNames === []) {
            throw ValidationException::withMessages(['policies' => 'No policy values were supplied.']);
        }

        $payload = $this->policySettingsPayload($policies, app(PolicyDocumentStore::class), $officeHours, $idle);
        $updated = collect($payload['groups'])
            ->flatMap(static fn (array $group): array => $group['policies'])
            ->filter(static fn (array $entry): bool => in_array($entry['name'], $updatedNames, true))
            ->values()->all();

        return response()->json(['data' => ['updated' => $updated]])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: upload a policy reference document (reference only — never parsed). */
    public function uploadPolicyDocument(Request $request, AdminConfigurationService $configuration, PolicyDocumentStore $documents, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,doc,docx,txt'],
            'policy_group' => ['required', 'string', Rule::in(array_keys(PolicyDocumentStore::GROUPS))],
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);
        $record = $documents->add($actor, $request->file('file'), $data['policy_group'], $data['title'] ?? null, $audit);

        return response()->json(['data' => $record], 201)->header('Cache-Control', 'private, no-store');
    }

    /** Admin-only: download a stored policy reference document. */
    public function downloadPolicyDocument(Request $request, string $document, AdminConfigurationService $configuration, PolicyDocumentStore $documents): BinaryFileResponse
    {
        $this->actor($request, $configuration);
        $record = $documents->find($document);
        abort_if($record === null, 404, 'Reference document not found.');
        $path = $documents->filePath($record);
        abort_if($path === null, 404, 'Reference document file is missing.');

        return response()->download($path, (string) ($record['filename'] ?? 'policy-document'));
    }

    /** Admin-only: delete a stored policy reference document (file + metadata). */
    public function deletePolicyDocument(Request $request, string $document, AdminConfigurationService $configuration, PolicyDocumentStore $documents, OrganizationAudit $audit): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $record = $documents->find($document);
        abort_if($record === null, 404, 'Reference document not found.');
        $deleted = $documents->remove($actor, $document, $audit);

        return response()->json(['data' => $deleted])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{groups: array<int, array{key: string, label: string, policies: array<int, array<string, mixed>>}>, documents: array<int, array<string, mixed>>} */
    private function policySettingsPayload(PolicySettings $policies, PolicyDocumentStore $documents, OfficeHoursSetting $officeHours, IdleControlSetting $idle): array
    {
        $all = $policies->all();
        $updatedAt = $this->policySettingsUpdatedAt();
        $byGroup = [];
        foreach (PolicyDocumentStore::GROUPS as $key => $label) {
            $byGroup[$key] = [];
        }

        $storedHours = $officeHours->get();
        $hoursUpdatedAt = $updatedAt[OfficeHoursSetting::KEY] ?? null;
        foreach ([
            'office_hours_start' => ['Office start', 'time', $storedHours['start'] ?? OfficeHoursSetting::DEFAULT_START, OfficeHoursSetting::DEFAULT_START, 'Start of the org-wide office window — also the start of every employee\'s common shift. Inside these hours, login needs the office geofence (unless approved WFH).'],
            'office_hours_end' => ['Office end', 'time', $storedHours['end'] ?? OfficeHoursSetting::DEFAULT_END, OfficeHoursSetting::DEFAULT_END, 'End of the org-wide office window — also the end of every employee\'s common shift. After this, login from anywhere counts as overtime.'],
            'office_hours_timezone' => ['Office timezone', 'timezone', $storedHours['timezone'] ?? OfficeHoursSetting::DEFAULT_TIMEZONE, OfficeHoursSetting::DEFAULT_TIMEZONE, 'Timezone the office window is evaluated in.'],
        ] as $name => [$label, $type, $value, $default, $description]) {
            $byGroup['office_time'][] = [
                'name' => $name, 'label' => $label, 'description' => $description,
                'group' => 'office_time', 'type' => $type, 'value' => $value, 'default' => $default,
                'source' => $storedHours === null ? 'default' : 'admin', 'updated_at_utc' => $hoursUpdatedAt,
                'editable_here' => true, 'update_endpoint' => '/api/v1/admin/policy-settings',
                'min' => null, 'max' => null, 'managed_by' => 'OfficeHoursSetting',
            ];
        }

        foreach (self::POLICY_FIELD_GROUPS as $suffix => [$group, $label]) {
            $entry = $all[$suffix] ?? null;
            if ($entry === null) {
                continue;
            }
            $key = $suffix === 'attendance.idle_threshold_seconds'
                ? IdleControlSetting::THRESHOLD_KEY
                : PolicySettings::key($suffix);
            $byGroup[$group][] = $this->policyStoreEntry($suffix, $group, $label, $entry, $updatedAt[$key] ?? null);
        }

        // Leave entitlements are versioned per leave type (leave_policy_rules)
        // and managed through the existing leave-policy endpoints — read-only here.
        $byGroup['leave'][] = [
            'name' => 'leave_policy', 'label' => 'Leave entitlements',
            'description' => 'Leave entitlements, accrual and carry-forward are set per leave type in the leave policy (versioned). They are managed in Leave Management, not here.',
            'group' => 'leave', 'type' => 'leave_policy', 'value' => null, 'default' => null,
            'source' => 'managed_elsewhere', 'updated_at_utc' => null,
            'editable_here' => false, 'update_endpoint' => '/api/v1/leave/policies',
            'min' => null, 'max' => null, 'managed_by' => 'LeaveBalanceService',
        ];
        // Break duration is a per-shift field (shifts.break_duration_minutes);
        // there is no org-wide break constant to move — read-only here.
        $byGroup['breaks'][] = [
            'name' => 'break_duration_per_shift', 'label' => 'Break duration (per shift)',
            'description' => 'Break duration is set on each shift, not org-wide. Open Shifts & schedules to change a shift’s break.',
            'group' => 'breaks', 'type' => 'info', 'value' => null, 'default' => null,
            'source' => 'managed_elsewhere', 'updated_at_utc' => null,
            'editable_here' => false, 'update_endpoint' => '/shifts',
            'min' => null, 'max' => null, 'managed_by' => 'Shift',
        ];

        $groups = [];
        foreach (PolicyDocumentStore::GROUPS as $key => $label) {
            $groups[] = ['key' => $key, 'label' => $label, 'policies' => $byGroup[$key]];
        }

        return ['groups' => $groups, 'documents' => $documents->documents()];
    }

    /** @param array<string, mixed> $storeEntry @return array<string, mixed> */
    private function policyStoreEntry(string $suffix, string $group, string $label, array $storeEntry, ?string $updatedAt): array
    {
        return [
            'name' => $suffix, 'label' => $label, 'description' => (string) ($storeEntry['label'] ?? ''),
            'group' => $group, 'type' => (string) ($storeEntry['type'] ?? 'int'),
            'value' => $storeEntry['value'] ?? null, 'default' => $storeEntry['default'] ?? null,
            'source' => ! empty($storeEntry['configured']) ? 'admin' : 'default',
            'updated_at_utc' => $updatedAt, 'editable_here' => true,
            'update_endpoint' => '/api/v1/admin/policy-settings',
            'min' => $storeEntry['min'] ?? null, 'max' => $storeEntry['max'] ?? null,
            'managed_by' => $storeEntry['managed_by'] ?? 'PolicySettings',
        ];
    }

    /** @return array<string, string|null> setting_key => updated_at ISO UTC */
    private function policySettingsUpdatedAt(): array
    {
        if (! RequestMemo::hasTable('system_settings')) {
            return [];
        }
        $keys = [OfficeHoursSetting::KEY, IdleControlSetting::THRESHOLD_KEY];
        foreach (PolicySettings::definitions() as $suffix => $definition) {
            $keys[] = PolicySettings::key($suffix);
        }
        $map = [];
        foreach (DB::table('system_settings')->whereIn('setting_key', $keys)->get(['setting_key', 'updated_at']) as $row) {
            $map[$row->setting_key] = $row->updated_at === null
                ? null
                : CarbonImmutable::parse($row->updated_at)->utc()->toIso8601String();
        }

        return $map;
    }

    public function rules(Request $request, AdminConfigurationService $configuration): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $configuration->rules()])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request, string $event, AdminConfigurationService $configuration): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $configuration->history($event)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $event, AdminConfigurationService $configuration): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        $configuration->assertEvent($event);
        abort_if(array_diff(array_keys($request->all()), [
            'expected_version', 'enabled', 'channels', 'after_minutes', 'repeat_minutes',
            'delay_minutes', 'current_password', 'mfa_code', 'reason',
        ]) !== [], 422, 'Unsupported configuration field.');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'enabled' => ['required', 'boolean'],
            'channels' => ['required', 'array', 'min:1', 'max:2'],
            'channels.*' => ['required', Rule::in(['in_app', 'email']), 'distinct'],
            'after_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'repeat_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'delay_minutes' => ['required', 'integer', 'min:0', 'max:10080'],
            'current_password' => ['required', 'string', 'max:1024'],
            'mfa_code' => ['sometimes', 'digits:6'],
            'reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
        ]);
        abort_unless(in_array('in_app', $data['channels'], true), 422,
            'In-app delivery must remain available.');

        return response()->json(['data' => $configuration->update($actor, $event, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function automations(Request $request, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $this->actor($request, $configuration);

        return response()->json(['data' => $automations->rules()])->header('Cache-Control', 'private, no-store');
    }

    public function automationExecutions(Request $request, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $this->actor($request, $configuration);
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json(['data' => $automations->executions((int) ($data['limit'] ?? 50))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateAutomation(Request $request, string $type, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_if(array_diff(array_keys($request->all()), [
            'expected_version', 'enabled', 'current_password', 'mfa_code', 'reason',
        ]) !== [], 422, 'Unsupported automation configuration field.');
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'], 'enabled' => ['required', 'boolean'],
            'current_password' => ['required', 'string', 'max:1024'], 'mfa_code' => ['sometimes', 'digits:6'],
            'reason' => ['required', 'string', 'min:10', 'max:500', 'not_regex:/\A\s*\z/u'],
        ]);

        return response()->json(['data' => $automations->configure($actor, $type, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function retryAutomation(Request $request, string $execution, AdminConfigurationService $configuration, AutomationControlService $automations): JsonResponse
    {
        $actor = $this->actor($request, $configuration);
        abort_if(array_diff(array_keys($request->all()), ['current_password', 'mfa_code']) !== [], 422);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'], 'mfa_code' => ['sometimes', 'digits:6'],
        ]);

        return response()->json(['data' => $automations->retry($actor, (int) $execution, $data)], 202)
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request, AdminConfigurationService $configuration): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $configuration->assertAccess($actor);

        return $actor;
    }
}
