<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AutomationControlService
{
    private const TYPES = ['approval_reminders', 'work_summary_reminders', 'attendance_exception_reminders'];

    public function __construct(
        private readonly AdminConfigurationService $admin,
        private readonly OrganizationAudit $audit,
        private readonly ApprovalReminderService $reminders,
    ) {}

    public function types(): array
    {
        return self::TYPES;
    }

    public function rules(): array
    {
        return array_map(function (string $type): array {
            $row = DB::table('automation_rules')->where('event_key', $type)->orderByDesc('version')->first();
            $event = $this->notificationEvent($type);
            $notificationRule = DB::table('notification_rules')->where('event_key', $event)
                ->orderByDesc('version')->first();

            return $this->ruleState($row, $type, $notificationRule);
        }, self::TYPES);
    }

    public function executions(int $limit = 50): array
    {
        return DB::table('automation_executions as executions')
            ->join('automation_rules as rules', 'rules.id', '=', 'executions.automation_rule_id')
            ->whereIn('rules.event_key', self::TYPES)->orderByDesc('executions.id')->limit(min(max($limit, 1), 100))
            ->get(['executions.id', 'rules.event_key', 'executions.status', 'executions.attempt_count',
                'executions.failure_code', 'executions.source_entity_type', 'executions.source_entity_id',
                'executions.triggered_at_utc', 'executions.started_at_utc', 'executions.completed_at_utc'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    public function configure(User $actor, string $type, array $data): array
    {
        $this->assertType($type);
        $this->admin->assertAccess($actor);
        $this->admin->verifyConfigurationProof($actor, $data);

        return DB::transaction(function () use ($actor, $type, $data): array {
            DB::table('roles')->where('name', 'Admin')->where('guard_name', 'web')->lockForUpdate()->firstOrFail();
            $latest = DB::table('automation_rules')->where('event_key', $type)->orderByDesc('version')->lockForUpdate()->first();
            $version = (int) ($latest->version ?? 0);
            abort_unless((int) $data['expected_version'] === $version, 409, 'Automation rule changed. Reload and retry.');
            $now = CarbonImmutable::now('UTC');
            DB::table('automation_rules')->where('event_key', $type)->where('status', 'active')
                ->update(['status' => 'retired', 'updated_at' => $now]);
            $id = DB::table('automation_rules')->insertGetId([
                'created_by_user_id' => $actor->getKey(), 'updated_by_user_id' => $actor->getKey(),
                'rule_code' => 'SYSTEM_'.strtoupper($type), 'version' => $version + 1, 'event_key' => $type,
                // Reminder timings and delivery channels remain authoritative in notification_rules.
                'conditions' => json_encode([], JSON_THROW_ON_ERROR),
                'actions' => json_encode(['notification_event' => $this->notificationEvent($type)], JSON_THROW_ON_ERROR),
                'status' => $data['enabled'] ? 'active' : 'draft', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $state = $this->ruleState(
                DB::table('automation_rules')->where('id', $id)->first(),
                $type,
                DB::table('notification_rules')->where('event_key', $this->notificationEvent($type))
                    ->orderByDesc('version')->first(),
            );
            $this->audit->record($actor, 'automation.rule.configured', 'automation_rule', $id,
                ['previous_version' => $version], [...$state, 'reason' => trim($data['reason'])]);

            return $state;
        }, 3);
    }

    public function runDue(): int
    {
        $processed = $this->runQueuedRetries();
        $rules = DB::table('automation_rules as rules')->whereIn('rules.event_key', self::TYPES)
            ->where('rules.status', 'active')->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('automation_rules as newer')
                    ->whereColumn('newer.event_key', 'rules.event_key')->whereColumn('newer.version', '>', 'rules.version');
            })->orderBy('rules.id')->get();
        foreach ($rules as $rule) {
            $key = hash('sha256', $rule->id.'|'.CarbonImmutable::now('UTC')->format('Y-m-d-H-i'));
            $inserted = DB::table('automation_executions')->insertOrIgnore([
                'automation_rule_id' => $rule->id, 'idempotency_key' => $key, 'status' => 'queued',
                'attempt_count' => 0, 'triggered_at_utc' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            if ($inserted !== 1) {
                continue;
            }
            $id = (int) DB::table('automation_executions')->where('idempotency_key', $key)->value('id');
            if ($this->claim($id)) {
                $processed += (int) $this->perform($rule, $id);
            }
        }

        return $processed;
    }

    public function retry(User $actor, int $executionId, array $proof): array
    {
        $this->admin->assertAccess($actor);
        $this->admin->verifyConfigurationProof($actor, $proof);

        return DB::transaction(function () use ($actor, $executionId): array {
            $target = DB::table('automation_executions')->where('id', $executionId)->firstOrFail();
            $rootId = $target->source_entity_type === 'retry_of'
                ? (int) $target->source_entity_id : $executionId;
            $root = DB::table('automation_executions')->where('id', $rootId)->lockForUpdate()->firstOrFail();
            $execution = DB::table('automation_executions')->where('id', $executionId)->lockForUpdate()->firstOrFail();
            $rule = DB::table('automation_rules')->where('id', $execution->automation_rule_id)->firstOrFail();
            $this->assertType($rule->event_key);
            abort_unless((int) $root->automation_rule_id === (int) $execution->automation_rule_id
                && $execution->status === 'failed' && $execution->attempt_count < 3
                && $rule->status === 'active', 409, 'This execution is not eligible for retry.');
            $retryCount = DB::table('automation_executions')->where('source_entity_type', 'retry_of')
                ->where('source_entity_id', $rootId)->count();
            abort_unless($retryCount < 2, 409, 'The bounded retry limit has been reached.');
            abort_if(DB::table('automation_executions')->where('source_entity_type', 'retry_of')
                ->where('source_entity_id', $rootId)->whereIn('status', ['queued', 'running', 'succeeded'])->exists(),
                409, 'A retry has already been queued or completed.');
            $key = hash('sha256', $rule->id.'|manual-retry|'.$rootId.'|'.($retryCount + 1));
            $id = DB::table('automation_executions')->insertGetId([
                'automation_rule_id' => $rule->id, 'idempotency_key' => $key, 'status' => 'queued',
                'attempt_count' => 0, 'source_entity_type' => 'retry_of', 'source_entity_id' => $rootId,
                'triggered_at_utc' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'automation.execution.retry_queued', 'automation_execution', $id,
                ['retry_of' => $executionId, 'retry_root_id' => $rootId], ['status' => 'queued']);

            return ['id' => $id, 'status' => 'queued'];
        }, 3);
    }

    private function runQueuedRetries(): int
    {
        $rows = DB::table('automation_executions')->where('status', 'queued')
            ->where('source_entity_type', 'retry_of')->orderBy('id')->limit(25)->get();
        $processed = 0;
        foreach ($rows as $row) {
            $rule = DB::table('automation_rules')->where('id', $row->automation_rule_id)->first();
            if ($rule === null || $rule->status !== 'active' || ! in_array($rule->event_key, self::TYPES, true)) {
                DB::table('automation_executions')->where('id', $row->id)->where('status', 'queued')->update([
                    'status' => 'skipped', 'failure_code' => 'rule_inactive',
                    'completed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
                ]);

                continue;
            }
            $id = (int) $row->id;
            if ($this->claim($id)) {
                $processed += (int) $this->perform($rule, $id);
            }
        }

        return $processed;
    }

    private function claim(int $id): bool
    {
        return DB::table('automation_executions')->where('id', $id)->where('status', 'queued')
            ->where('attempt_count', '<', 3)->update([
                'status' => 'running', 'attempt_count' => DB::raw('attempt_count + 1'),
                'started_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]) === 1;
    }

    private function perform(object $rule, int $id): bool
    {
        try {
            $created = $this->reminders->run((string) $rule->event_key);
            DB::table('automation_executions')->where('id', $id)->where('status', 'running')->update([
                'status' => 'succeeded', 'completed_at_utc' => now('UTC'),
                'result_metadata' => json_encode(['notifications_created' => $created], JSON_THROW_ON_ERROR),
                'updated_at' => now('UTC'),
            ]);

            return true;
        } catch (\Throwable) {
            DB::table('automation_executions')->where('id', $id)->where('status', 'running')->update([
                'status' => 'failed', 'failure_code' => 'reminder_execution_failed',
                'completed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            return false;
        }
    }

    private function assertType(string $type): void
    {
        abort_unless(in_array($type, self::TYPES, true), 404);
    }

    private function notificationEvent(string $type): string
    {
        return match ($type) {
            'approval_reminders' => 'approval.reminder',
            'work_summary_reminders' => 'work_summary.reminder',
            'attendance_exception_reminders' => 'attendance_exception.reminder',
        };
    }

    private function ruleState(?object $row, string $type, ?object $notificationRule): array
    {
        $conditions = $notificationRule === null ? [] : json_decode($notificationRule->conditions ?: '{}', true);

        return ['id' => $row === null ? null : (int) $row->id, 'type' => $type,
            'version' => $row === null ? 0 : (int) $row->version,
            'status' => $row?->status ?? 'draft', 'enabled' => $row?->status === 'active',
            'notification_enabled' => (bool) ($notificationRule->enabled ?? false),
            'after_minutes' => $conditions['after_minutes'] ?? null, 'repeat_minutes' => $conditions['repeat_minutes'] ?? null];
    }
}
