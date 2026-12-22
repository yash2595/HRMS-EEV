<?php

namespace App\Services\Attendance;

use App\Jobs\PublishWorkflowNotification;
use App\Models\DailyTcrReport;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TcrWorkflowService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return array<string, mixed> */
    public function submit(User $actor, int $reportId): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');

        return DB::transaction(function () use ($actor, $employeeId, $reportId): array {
            $this->lockActiveEmployee($employeeId);
            $report = DailyTcrReport::query()->whereKey($reportId)->where('employee_id', $employeeId)
                ->lockForUpdate()->firstOrFail();
            $this->assertLatestVersion($report);
            $this->assertMonthNotLocked($employeeId, $report);
            if ($report->status !== 'draft') {
                throw new ConflictHttpException('Only the current draft can be submitted.');
            }
            $entries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())->count();
            if ($entries === 0) {
                throw ValidationException::withMessages(['entries' => 'Add at least one work entry before submitting the daily TCR.']);
            }
            $totalMinutes = $this->totalMinutes((int) $report->getKey());
            $now = CarbonImmutable::now('UTC');
            $report->forceFill([
                'status' => 'submitted', 'submitted_by_user_id' => $actor->getKey(),
                'submitted_at_utc' => $now, 'updated_at' => $now,
            ])->save();
            $this->audit->record($actor, 'tcr.submitted', 'daily_tcr_report', (int) $report->getKey(),
                ['status' => 'draft'], ['status' => 'submitted', 'version' => (int) $report->version,
                    'entry_count' => $entries, 'total_minutes' => $totalMinutes]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, $employeeId, $report->work_date->toDateString()));
            // PRD §6.2: the submitted report goes to the Reporting Manager.
            // The leaf reviewer is the Team Leader (tcr.review.team); a
            // Manager holds tcr.review.direct for direct reports, and an
            // Admin/HR reporting manager holds tcr.review.all. Resolving
            // only tcr.review.direct notified nobody for leaf employees.
            DB::afterCommit(function () use ($actor, $employeeId, $report, $totalMinutes): void {
                try {
                    $reviewer = app(NotificationPublisher::class)
                        ->assignedTeamOrDirectReviewer($employeeId, 'tcr.review.team', 'tcr.review.direct', 'tcr.review.all');
                    if ($reviewer === null || $reviewer['user_id'] === (int) $actor->getKey()) {
                        return;
                    }
                    PublishWorkflowNotification::dispatch(
                        $reviewer['user_id'],
                        'tcr.submitted',
                        'tcr',
                        'daily_tcr_report',
                        (int) $report->getKey(),
                        'TCR submitted for review',
                        $actor->name.' submitted the daily TCR for '.$report->work_date->toDateString()
                            .' ('.$totalMinutes.' minutes). Please review it.',
                        'tcr-submit-'.$report->getKey().'-'.(int) $report->version,
                        $reviewer['permission'],
                    );
                } catch (\Throwable $exception) {
                    Log::warning('TCR submission notification could not be queued after commit.', [
                        'event_key' => 'tcr.submitted',
                        'reference_id' => (int) $report->getKey(),
                        'error' => $exception->getMessage(),
                    ]);
                }
            });

            return $this->reportPayload($report->fresh());
        }, 3);
    }

    /** @return array<string, mixed> */
    public function revise(User $actor, int $reportId, string $reason): array
    {
        $employeeId = $this->requireEmployee($actor, 'tcr.manage.own');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'A revision reason between 3 and 2000 characters is required.']);
        }

        return DB::transaction(function () use ($actor, $employeeId, $reportId, $reason): array {
            $this->lockActiveEmployee($employeeId);
            $previous = DailyTcrReport::query()->whereKey($reportId)->where('employee_id', $employeeId)
                ->lockForUpdate()->firstOrFail();
            $this->assertLatestVersion($previous);
            $this->assertMonthNotLocked($employeeId, $previous);
            if (! in_array($previous->status, ['rejected', 'clarification_requested', 'approved', 'locked'], true)) {
                throw new ConflictHttpException('A new version can be created only after a review decision or an approved report.');
            }
            $nextVersion = (int) $previous->version + 1;
            if ($nextVersion > 65535) {
                throw new ConflictHttpException('The TCR version limit has been reached.');
            }
            $now = CarbonImmutable::now('UTC');
            $revision = DailyTcrReport::query()->forceCreate([
                'employee_id' => $employeeId, 'work_date' => $previous->work_date->toDateString(),
                'work_timezone' => $previous->work_timezone, 'version' => $nextVersion,
                'status' => 'draft', 'supersedes_report_id' => $previous->getKey(),
                'supersedes_version' => $previous->version, 'revision_reason' => $reason,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->copyEntries((int) $previous->getKey(), (int) $revision->getKey(), []);
            $this->audit->record($actor, 'tcr.revision.created', 'daily_tcr_report', (int) $revision->getKey(),
                ['supersedes_report_id' => (int) $previous->getKey(), 'version' => (int) $previous->version],
                ['version' => $nextVersion, 'entry_count' => DB::table('tcr_entries')->where('daily_tcr_report_id', $revision->getKey())->count()]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, $employeeId, $revision->work_date->toDateString()));

            return $this->reportPayload($revision);
        }, 3);
    }

    /** @param list<array{entry_id: int, hours: int, minutes: int}> $adjustments
     * @return array<string, mixed>
     */
    public function review(User $actor, int $reportId, string $decision, ?string $reason, array $adjustments = []): array
    {
        if (! in_array($decision, ['approved', 'rejected', 'clarification_requested', 'modified'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose an allowed TCR review decision.']);
        }
        $reason = $reason === null ? null : trim($reason);
        if (in_array($decision, ['rejected', 'clarification_requested', 'modified'], true)
            && ($reason === null || mb_strlen($reason) < 3 || mb_strlen($reason) > 2000)) {
            throw ValidationException::withMessages(['reason' => 'This decision requires a reason between 3 and 2000 characters.']);
        }
        if ($decision !== 'modified' && $adjustments !== []) {
            throw ValidationException::withMessages(['entry_adjustments' => 'Entry adjustments are allowed only for a modified decision.']);
        }

        return DB::transaction(function () use ($actor, $reportId, $decision, $reason, $adjustments): array {
            $identity = DailyTcrReport::query()->whereKey($reportId)->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            $report = DailyTcrReport::query()->whereKey($reportId)->lockForUpdate()->firstOrFail();
            abort_if($employee->user_id !== null && (int) $employee->user_id === (int) $actor->getKey(), 403);
            abort_if($identity->submitted_by_user_id !== null && (int) $identity->submitted_by_user_id === (int) $actor->getKey(), 403);
            $this->assertReviewerScope($actor, (int) $employee->getKey());
            $this->assertLatestVersion($report);
            $this->assertMonthNotLocked((int) $employee->getKey(), $report);
            if (! in_array($report->status, ['submitted', 'pending_review'], true)) {
                throw new ConflictHttpException('This TCR is no longer awaiting review.');
            }

            $entries = DB::table('tcr_entries')->where('daily_tcr_report_id', $report->getKey())
                ->orderBy('entry_number')->lockForUpdate()->get();
            $before = (int) $entries->sum('duration_minutes');
            if ($entries->isEmpty()) {
                throw new ConflictHttpException('A submitted TCR without entries cannot be reviewed.');
            }
            $now = CarbonImmutable::now('UTC');
            $after = $before;
            $successor = null;

            if ($decision === 'modified') {
                [$adjusted, $after] = $this->adjustEntries($entries, $adjustments);
                if ($after >= $before) {
                    throw ValidationException::withMessages(['entry_adjustments' => 'A modified review must reduce the claimed total.']);
                }
                $nextVersion = (int) $report->version + 1;
                if ($nextVersion > 65535) {
                    throw new ConflictHttpException('The TCR version limit has been reached.');
                }
                $successor = DailyTcrReport::query()->forceCreate([
                    'employee_id' => $report->employee_id, 'work_date' => $report->work_date->toDateString(),
                    'work_timezone' => $report->work_timezone, 'version' => $nextVersion,
                    'status' => 'approved', 'submitted_by_user_id' => $report->submitted_by_user_id,
                    'submitted_at_utc' => $report->submitted_at_utc, 'approved_at_utc' => $now,
                    'supersedes_report_id' => $report->getKey(), 'supersedes_version' => $report->version,
                    'revision_reason' => $reason, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->copyEntries((int) $report->getKey(), (int) $successor->getKey(), $adjusted);
                $report->forceFill(['status' => 'locked', 'updated_at' => $now])->save();
            } else {
                $report->forceFill([
                    'status' => $decision, 'approved_at_utc' => $decision === 'approved' ? $now : null,
                    'updated_at' => $now,
                ])->save();
            }

            $decisionNumber = (int) DB::table('tcr_approvals')->where('daily_tcr_report_id', $report->getKey())
                ->lockForUpdate()->max('decision_number') + 1;
            if ($decisionNumber > 65535) {
                throw new ConflictHttpException('The TCR decision history limit has been reached.');
            }
            DB::table('tcr_approvals')->insert([
                'daily_tcr_report_id' => $report->getKey(), 'reviewed_by_user_id' => $actor->getKey(),
                'decision_number' => $decisionNumber, 'decision' => $decision,
                'reason' => $reason, 'reported_minutes_before' => $before,
                'reported_minutes_after' => $decision === 'modified' ? $after : ($decision === 'approved' ? $before : null),
                'decided_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'tcr.review.'.$decision, 'daily_tcr_report', (int) $report->getKey(),
                ['status' => 'submitted', 'total_minutes' => $before],
                ['status' => $decision === 'modified' ? 'locked' : $decision,
                    'total_minutes_after' => $decision === 'modified' ? $after : $before,
                    'successor_report_id' => $successor?->getKey()]);
            DB::afterCommit(fn () => app(AttendanceReconciliationService::class)->refreshFromSource(
                $actor, (int) $report->employee_id, $report->work_date->toDateString()));

            return [
                'reviewed_report' => $this->reportPayload($report->fresh()),
                'approved_version' => $successor === null ? null : $this->reportPayload($successor),
            ];
        }, 3);
    }

    private function requireEmployee(User $actor, string $permission): int
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return $employeeId;
    }

    private function lockActiveEmployee(int $employeeId): Employee
    {
        $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')
            ->lockForUpdate()->first();
        abort_if($employee === null, 403);

        return $employee;
    }

    /**
     * Submitted-month lock: once the monthly TCR is submitted, daily
     * submit/revise/review must not mutate that month — corrections go
     * through the TL-approved monthly correction request (422
     * TCR_MONTH_LOCKED). Callers hold the employee row lock, matching
     * submitMonth's lock order, so the check cannot race a submit.
     */
    private function assertMonthNotLocked(int $employeeId, DailyTcrReport $report): void
    {
        app(TcrMonthlyService::class)->assertDayEditable(
            $employeeId, $report->work_date->toDateString());
    }

    private function assertLatestVersion(DailyTcrReport $report): void
    {
        $latestId = DailyTcrReport::query()->where('employee_id', $report->employee_id)
            ->whereDate('work_date', $report->work_date->toDateString())
            ->orderByDesc('version')->orderByDesc('id')->value('id');
        if ((int) $latestId !== (int) $report->getKey()) {
            throw new ConflictHttpException('A newer TCR version exists. Refresh before continuing.');
        }
    }

    private function assertReviewerScope(User $actor, int $employeeId): void
    {
        $scopes = [];
        if ($this->scope->hasPermission($actor, 'tcr.review.direct')) {
            $scopes[] = ['tcr.review.direct', ['direct_reports', 'indirect_reports']];
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.team')) {
            $scopes[] = ['tcr.review.team', ['shared_teams']];
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.all')) {
            $scopes[] = ['tcr.review.all', ['organization']];
        }
        foreach ($scopes as [$permission, $employeeScopes]) {
            if ($this->scope->containsEmployee($actor, $permission, $employeeId, $employeeScopes)) {
                return;
            }
        }
        abort(404);
    }

    /** @param list<array{entry_id: int, hours: int, minutes: int}> $adjustments
     * @return array{array<int, int>, int}
     */
    private function adjustEntries($entries, array $adjustments): array
    {
        if ($adjustments === [] || count($adjustments) > $entries->count()) {
            throw ValidationException::withMessages(['entry_adjustments' => 'Specify one or more existing entries to reduce.']);
        }
        $byId = [];
        foreach ($adjustments as $index => $adjustment) {
            $entryId = (int) ($adjustment['entry_id'] ?? 0);
            $minutes = ((int) ($adjustment['hours'] ?? -1) * 60) + (int) ($adjustment['minutes'] ?? -1);
            if ($entryId < 1 || array_key_exists($entryId, $byId)) {
                throw ValidationException::withMessages(["entry_adjustments.$index.entry_id" => 'Each entry may be adjusted once.']);
            }
            $byId[$entryId] = $minutes;
        }
        $allowedIds = $entries->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if (array_diff(array_keys($byId), $allowedIds) !== []) {
            throw ValidationException::withMessages(['entry_adjustments' => 'An adjusted entry does not belong to this TCR.']);
        }
        $after = 0;
        $adjusted = [];
        foreach ($entries as $entry) {
            $old = (int) $entry->duration_minutes;
            $new = $byId[(int) $entry->id] ?? $old;
            if ($new < 1 || $new > $old) {
                throw ValidationException::withMessages(['entry_adjustments' => 'Approved changes may reduce an entry but cannot increase it or remove it.']);
            }
            $adjusted[(int) $entry->id] = $new;
            $after += $new;
        }

        return [$adjusted, $after];
    }

    /** @param array<int, int> $durationOverrides */
    private function copyEntries(int $fromReportId, int $toReportId, array $durationOverrides): void
    {
        $now = CarbonImmutable::now('UTC');
        $entries = DB::table('tcr_entries')->where('daily_tcr_report_id', $fromReportId)->orderBy('entry_number')->get();
        foreach ($entries as $entry) {
            DB::table('tcr_entries')->insert([
                'daily_tcr_report_id' => $toReportId, 'employee_id' => $entry->employee_id,
                'project_id' => $entry->project_id, 'project_task_id' => $entry->project_task_id,
                'allocated_by_user_id' => $entry->allocated_by_user_id, 'entry_number' => $entry->entry_number,
                'work_description' => $entry->work_description, 'work_completed' => $entry->work_completed,
                'started_at_utc' => $entry->started_at_utc,
                'duration_minutes' => $durationOverrides[(int) $entry->id] ?? $entry->duration_minutes,
                'additional_allocation' => $entry->additional_allocation, 'remarks' => $entry->remarks,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function totalMinutes(int $reportId): int
    {
        return (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $reportId)->sum('duration_minutes');
    }

    /** @return array<string, mixed> */
    private function reportPayload(DailyTcrReport $report): array
    {
        return [
            'id' => (int) $report->getKey(), 'employee_id' => (int) $report->employee_id,
            'work_date' => $report->work_date->toDateString(), 'work_timezone' => $report->work_timezone,
            'version' => (int) $report->version, 'status' => $report->status,
            'supersedes_report_id' => $report->supersedes_report_id === null ? null : (int) $report->supersedes_report_id,
            'revision_reason' => $report->revision_reason, 'entry_count' => $report->entries()->count(),
            'total_minutes' => $this->totalMinutes((int) $report->getKey()),
            'submitted_at_utc' => $report->submitted_at_utc?->utc()->toIso8601String(),
            'approved_at_utc' => $report->approved_at_utc?->utc()->toIso8601String(),
        ];
    }
}
