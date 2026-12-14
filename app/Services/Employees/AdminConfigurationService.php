<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

class AdminConfigurationService
{
    private const EVENTS = [
        'approval.reminder' => ['reporting_manager'],
        'work_summary.reminder' => ['owner'],
        'attendance_exception.reminder' => ['owner'],
        // Attendance alert automations (spec §10, audit #30). The
        // after/repeat minutes on these rules are not used by the
        // evaluator — each automation's timing lives in its own policy
        // (shift grace, idle threshold, logout lead, productivity
        // minimum) — the rule governs enabled + channels (in_app/email).
        'attendance.late_login' => ['employee', 'team_lead', 'reporting_manager'],
        'attendance.idle_alert' => ['employee', 'team_lead'],
        'attendance.logout_reminder' => ['employee'],
        'attendance.low_productivity' => ['employee', 'team_lead'],
        // Attendance warnings + missing-TCR escalation (worker 1 build).
        'attendance.absent' => ['employee', 'team_lead', 'reporting_manager'],
        'attendance.missing_clock_in' => ['employee', 'team_lead'],
        'attendance.missing_clock_out' => ['employee', 'team_lead', 'reporting_manager'],
        'tcr.missing_escalation' => ['reporting_manager', 'hr'],
        // Spec-compliance workflow events (worker 2, 2026-12-14): seeded
        // active with in_app + email by migration; Admin can retune
        // channels/enabled here like every other rule.
        'onboarding.policy_accepted' => ['hr'],
        'onboarding.orientation_completed' => ['employee', 'hr'],
        'performance.plan_issued' => ['employee'],
        'performance.plan_updated' => ['employee'],
        'performance.plan_acknowledged' => ['issuer'],
        'incentive.decided' => ['employee', 'requester'],
        'salary.slip_uploaded' => ['employee'],
        'employee.exit_initiated' => ['employee', 'hr', 'reporting_manager'],
        'employee.exit_completed' => ['hr', 'reporting_manager'],
        'performance.kpi_submitted' => ['reporting_manager'],
        'performance.kpi_reviewed' => ['employee'],
        'work_task.due_reminder' => ['assignee'],
        'work_task.overdue' => ['assignee', 'assigner', 'team_lead'],
    ];

    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly WorkspaceContext $workspaces,
        private readonly OrganizationAudit $audit,
    ) {}

    public function assertAccess(User $actor): void
    {
        abort_unless($actor->canCompleteAuthentication()
            && $this->workspaces->activeRoleName($actor) === 'Admin'
            && $this->authorization->hasPermission($actor, 'system.configuration.manage'), 403);
    }

    public function events(): array
    {
        return array_keys(self::EVENTS);
    }

    public function assertEvent(string $event): void
    {
        abort_unless(array_key_exists($event, self::EVENTS), 404);
    }

    public function verifyConfigurationProof(User $actor, array $data): void
    {
        $current = User::query()->whereKey($actor->getKey())->firstOrFail();
        $this->assertAccess($current);
        if (! Hash::check((string) ($data['current_password'] ?? ''), $current->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }
        if (! $current->hasEnabledTwoFactorAuthentication()) {
            return;
        }
        $code = $data['mfa_code'] ?? null;
        try {
            $valid = is_string($code) && preg_match('/\\A[0-9]{6}\\z/D', $code) === 1
                && app(TwoFactorAuthenticationProvider::class)->verify(
                    Fortify::currentEncrypter()->decrypt($current->two_factor_secret), $code);
        } catch (\Throwable) {
            $valid = false;
        }
        if (! $valid) {
            throw ValidationException::withMessages(['mfa_code' => 'MFA proof is invalid or required.']);
        }
        try {
            if (! Cache::add('security:admin-configuration-reauth:'.$current->getKey().':'.hash('sha256', $code), true, 90)) {
                throw ValidationException::withMessages(['mfa_code' => 'MFA proof has already been used.']);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            abort(503, 'Secure re-authentication is unavailable.');
        }
    }

    public function rules(): array
    {
        return array_map(fn (string $event): array => $this->current($event), $this->events());
    }

    public function current(string $event): array
    {
        $this->assertEvent($event);
        $row = DB::table('notification_rules')->where('event_key', $event)
            ->orderByDesc('version')->orderByDesc('id')->first();

        return $row === null ? [
            'event_key' => $event, 'version' => 0, 'enabled' => false,
            'channels' => ['in_app'], 'after_minutes' => 60,
            'repeat_minutes' => 1440, 'delay_minutes' => 0,
        ] : $this->state($row);
    }

    public function history(string $event): array
    {
        $this->assertEvent($event);

        return DB::table('notification_rules')->where('event_key', $event)
            ->orderByDesc('version')->orderByDesc('id')->limit(100)->get()
            ->map(fn (object $row): array => $this->state($row))->all();
    }

    public function update(User $actor, string $event, array $data): array
    {
        $this->assertEvent($event);
        $this->assertAccess($actor);
        $this->verifyProof($actor, $data);

        return DB::transaction(function () use ($actor, $event, $data): array {
            // All Admin writers serialize on the same existing row, including first creation.
            DB::table('roles')->where('name', 'Admin')->where('guard_name', 'web')->lockForUpdate()->firstOrFail();
            $previous = DB::table('notification_rules')->where('event_key', $event)
                ->orderByDesc('version')->orderByDesc('id')->lockForUpdate()->first();
            $version = (int) ($previous?->version ?? 0);
            abort_unless((int) $data['expected_version'] === $version, 409, 'Configuration changed. Reload and retry.');
            $now = CarbonImmutable::now('UTC');
            DB::table('notification_rules')->where('event_key', $event)->where('status', 'active')
                ->update(['status' => 'retired', 'updated_at' => $now]);
            $code = 'ADMIN_'.strtoupper(str_replace('.', '_', $event));
            $id = DB::table('notification_rules')->insertGetId([
                'code' => $code, 'version' => $version + 1, 'event_key' => $event,
                'channels' => json_encode($data['channels'], JSON_THROW_ON_ERROR),
                'recipient_rules' => json_encode(self::EVENTS[$event], JSON_THROW_ON_ERROR),
                'conditions' => json_encode([
                    'after_minutes' => (int) $data['after_minutes'],
                    'repeat_minutes' => (int) $data['repeat_minutes'],
                ], JSON_THROW_ON_ERROR),
                'delay_minutes' => (int) $data['delay_minutes'],
                'enabled' => (bool) $data['enabled'], 'status' => 'active',
                'updated_by_user_id' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $state = $this->state(DB::table('notification_rules')->where('id', $id)->first());
            $this->audit->record($actor, 'system.notification_rule.configured', 'notification_rule', $id,
                ['previous_version' => $version, 'reason' => trim($data['reason'])], $state);

            return $state;
        }, 3);
    }

    private function verifyProof(User $actor, array $data): void
    {
        $current = User::query()->whereKey($actor->getKey())->firstOrFail();
        $this->assertAccess($current);
        if (! Hash::check($data['current_password'], $current->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }
        if (! $current->hasEnabledTwoFactorAuthentication()) {
            return;
        }
        if (! isset($data['mfa_code'])) {
            throw ValidationException::withMessages(['mfa_code' => 'MFA proof is required.']);
        }
        try {
            $secret = Fortify::currentEncrypter()->decrypt($current->two_factor_secret);
            $valid = app(TwoFactorAuthenticationProvider::class)->verify($secret, $data['mfa_code']);
        } catch (\Throwable) {
            $valid = false;
        }
        if (! $valid) {
            throw ValidationException::withMessages(['mfa_code' => 'MFA proof is invalid.']);
        }
        try {
            $key = 'security:admin-configuration-reauth:'.$current->getKey().':'.hash('sha256', $data['mfa_code']);
            if (! Cache::add($key, true, 90)) {
                throw ValidationException::withMessages(['mfa_code' => 'MFA proof has already been used.']);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            abort(503, 'Secure re-authentication is unavailable.');
        }
    }

    private function state(object $row): array
    {
        $conditions = json_decode($row->conditions ?: '{}', true);

        return [
            'event_key' => $row->event_key, 'version' => (int) $row->version,
            'enabled' => (bool) $row->enabled, 'status' => $row->status,
            'channels' => json_decode($row->channels, true),
            'after_minutes' => $conditions['after_minutes'] ?? null,
            'repeat_minutes' => $conditions['repeat_minutes'] ?? null,
            'delay_minutes' => (int) $row->delay_minutes,
            'updated_at_utc' => $row->updated_at,
        ];
    }
}
