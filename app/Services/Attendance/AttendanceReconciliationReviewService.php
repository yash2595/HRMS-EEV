<?php

namespace App\Services\Attendance;

use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class AttendanceReconciliationReviewService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceReconciliationRuleEngine $rules,
        private readonly OrganizationAudit $audit,
    ) {}

    public function decide(User $actor, int $id, string $finalStatus, ?string $reason, int $expectedVersion): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.review'), 403);

        return DB::transaction(function () use ($actor, $id, $finalStatus, $reason, $expectedVersion): object {
            $record = DB::table('attendance_reconciliations')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $this->assertScopedReviewer($actor, (int) $record->employee_id, 'attendance.reconciliation.review');
            abort_if($this->isOwnEmployee($actor, (int) $record->employee_id), 403);
            if ((int) $record->decision_version !== $expectedVersion) {
                throw new ConflictHttpException('This review changed in another session. Reload before deciding.');
            }
            if ($record->locked_at_utc !== null) {
                throw new ConflictHttpException('This reconciliation is locked. An authorized higher role must unlock it first.');
            }

            $computed = $record->system_status ?? $record->result_status;
            if ($finalStatus !== $computed && mb_strlen(trim((string) $reason)) < 10) {
                throw new UnprocessableEntityHttpException('A reason of at least 10 characters is required when overriding the computed status.');
            }
            $before = ['system_status' => $computed, 'final_status' => $record->final_status,
                'decision_version' => (int) $record->decision_version];
            $now = CarbonImmutable::now('UTC');
            DB::table('attendance_reconciliations')->where('id', $id)->update([
                'final_status' => $finalStatus,
                'final_reason' => $reason,
                'finalized_by_user_id' => $actor->getKey(),
                'finalized_at_utc' => $now,
                'locked_by_user_id' => $actor->getKey(),
                'locked_at_utc' => $now,
                'decision_version' => $expectedVersion + 1,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, $finalStatus === $computed ? 'attendance.reconciliation.approved' : 'attendance.reconciliation.overridden',
                'attendance_reconciliation', $id, $before, [
                    'system_status' => $computed, 'final_status' => $finalStatus, 'reason' => $reason,
                    'locked' => true, 'decision_version' => $expectedVersion + 1,
                ]);

            return DB::table('attendance_reconciliations')->where('id', $id)->first();
        }, 3);
    }

    public function unlock(User $actor, int $id, string $reason, int $expectedVersion): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.unlock'), 403);

        return DB::transaction(function () use ($actor, $id, $reason, $expectedVersion): object {
            $record = DB::table('attendance_reconciliations')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $this->assertScopedReviewer($actor, (int) $record->employee_id, 'attendance.reconciliation.unlock');
            abort_if($this->isOwnEmployee($actor, (int) $record->employee_id), 403);
            if ((int) $record->decision_version !== $expectedVersion) {
                throw new ConflictHttpException('This review changed in another session. Reload before unlocking.');
            }
            if ($record->locked_at_utc === null) {
                throw new ConflictHttpException('This reconciliation is not locked.');
            }
            $now = CarbonImmutable::now('UTC');
            DB::table('attendance_reconciliations')->where('id', $id)->update([
                'locked_by_user_id' => null, 'locked_at_utc' => null,
                'decision_version' => $expectedVersion + 1, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'attendance.reconciliation.unlocked', 'attendance_reconciliation', $id,
                ['final_status' => $record->final_status, 'locked' => true, 'decision_version' => $expectedVersion],
                ['final_status' => $record->final_status, 'locked' => false, 'reason' => $reason,
                    'decision_version' => $expectedVersion + 1]);

            return DB::table('attendance_reconciliations')->where('id', $id)->first();
        }, 3);
    }

    public function acknowledgeException(User $actor, int $id): object
    {
        return $this->updateException($actor, $id, 'under_review', null);
    }

    public function resolveException(User $actor, int $id, string $reason): object
    {
        return $this->updateException($actor, $id, 'resolved', $reason);
    }

    /** @param array<mixed> $rules */
    public function publishRules(User $actor, array $rules, ?int $lateGraceMinutes = null): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.rules.manage'), 403);
        $validated = $this->rules->validate($rules);

        return DB::transaction(function () use ($actor, $validated, $lateGraceMinutes): object {
            $activeVersions = DB::table('attendance_reconciliation_rule_sets')->where('status', 'active')
                ->orderByDesc('version')->lockForUpdate()->get(['id', 'version']);
            $version = ((int) ($activeVersions->first()->version ?? 0)) + 1;
            if ($version > 65535) {
                throw new ConflictHttpException('The reconciliation rule version limit has been reached.');
            }
            if ($activeVersions->isNotEmpty()) {
                DB::table('attendance_reconciliation_rule_sets')->whereIn('id', $activeVersions->pluck('id'))
                    ->update(['status' => 'archived', 'updated_at' => now('UTC')]);
            }
            $activeGrace = DB::table('attendance_reconciliation_rule_sets')->where('version', $version - 1)
                ->value('tcr_late_grace_minutes');
            $graceMinutes = $lateGraceMinutes ?? (int) ($activeGrace ?? 30);
            $id = DB::table('attendance_reconciliation_rule_sets')->insertGetId([
                'version' => $version,
                'rules' => json_encode($validated, JSON_THROW_ON_ERROR),
                'tcr_late_grace_minutes' => $graceMinutes,
                'status' => 'active',
                'published_by_user_id' => $actor->getKey(),
                'published_at_utc' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'attendance.reconciliation.rules.published', 'attendance_reconciliation_rule_set', $id,
                $activeVersions->isEmpty() ? null : ['versions' => $activeVersions->pluck('version')->all()],
                ['version' => $version, 'rule_count' => count($validated), 'tcr_late_grace_minutes' => $graceMinutes]);

            return DB::table('attendance_reconciliation_rule_sets')->where('id', $id)->first();
        }, 3);
    }

    private function updateException(User $actor, int $id, string $status, ?string $reason): object
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.reconciliation.review'), 403);

        return DB::transaction(function () use ($actor, $id, $status, $reason): object {
            $exception = DB::table('attendance_exceptions')->where('id', $id)->lockForUpdate()->first();
            abort_if($exception === null, 404);
            $this->assertScopedReviewer($actor, (int) $exception->employee_id, 'attendance.reconciliation.review');
            abort_if($this->isOwnEmployee($actor, (int) $exception->employee_id), 403);
            if ($status === 'under_review' && $exception->status === 'under_review') {
                return $exception;
            }
            if (! in_array($exception->status, ['open', 'under_review'], true)) {
                throw new ConflictHttpException('This discrepancy is already closed.');
            }
            $now = CarbonImmutable::now('UTC');
            $before = ['status' => $exception->status];
            DB::table('attendance_exceptions')->where('id', $id)->update([
                'status' => $status,
                'resolved_by_user_id' => $status === 'resolved' ? $actor->getKey() : null,
                'resolved_at_utc' => $status === 'resolved' ? $now : null,
                'resolution_notes' => $reason,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, $status === 'resolved' ? 'attendance.exception.resolved' : 'attendance.exception.acknowledged',
                'attendance_exception', $id, $before, ['status' => $status === 'under_review' ? 'acknowledged' : $status, 'reason' => $reason]);

            return DB::table('attendance_exceptions')->where('id', $id)->first();
        }, 3);
    }

    private function assertScopedReviewer(User $actor, int $employeeId, string $permission): void
    {
        abort_unless($this->authorization->containsEmployee($actor, $permission, $employeeId, ['organization']), 404);
    }

    private function isOwnEmployee(User $actor, int $employeeId): bool
    {
        return DB::table('employees')->where('id', $employeeId)->where('user_id', $actor->getKey())->exists();
    }
}
