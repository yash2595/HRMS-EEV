<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CompensationManagementService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly EmployeeDocumentService $documents,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function salaryHistory(User $actor, ?int $employeeId): array
    {
        if ($employeeId === null) {
            $this->requirePermission($actor, 'salary.records.view.own');
            $employeeId = $this->scope->activeEmployeeId($actor);
            abort_if($employeeId === null, 403);
        } elseif ($employeeId === $this->scope->activeEmployeeId($actor)) {
            $this->requirePermission($actor, 'salary.records.view.own');
        } else {
            abort_unless($this->scope->containsEmployee($actor, 'salary.records.view.all', $employeeId, ['organization']), 404);
        }

        $rows = DB::table('employee_salary_records')->where('employee_id', $employeeId)
            ->orderByDesc('effective_from')->limit(100)->get();
        $componentsByRecord = DB::table('employee_salary_components as records')
            ->join('salary_components as components', 'components.id', '=', 'records.salary_component_id')
            ->whereIn('records.employee_salary_record_id', $rows->pluck('id')->all())
            ->orderBy('components.name')
            ->get(['records.employee_salary_record_id', 'components.code', 'components.name',
                'components.component_type', 'records.amount', 'records.currency'])
            ->groupBy('employee_salary_record_id');

        return ['data' => $rows->map(function (object $row) use ($employeeId, $componentsByRecord): array {
            $components = collect($componentsByRecord->get($row->id, []))
                ->map(fn (object $component): array => [
                    'code' => $component->code, 'name' => $component->name,
                    'component_type' => $component->component_type,
                    'amount' => $component->amount, 'currency' => $component->currency,
                ])->all();

            return [
                'id' => (int) $row->id, 'employee_id' => $employeeId, 'effective_from' => $row->effective_from,
                'effective_to' => $row->effective_to, 'pay_frequency' => $row->pay_frequency,
                'gross_amount' => $row->gross_amount, 'currency' => $row->currency, 'status' => $row->status,
                'components' => $components,
            ];
        })->all(), 'meta' => ['total' => $rows->count()]];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createSalaryDraft(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'salary.records.manage');
        $employeeId = (int) $data['employee_id'];

        return DB::transaction(function () use ($actor, $data, $employeeId): array {
            Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')->lockForUpdate()->firstOrFail();
            $components = DB::table('salary_components')->whereIn('id', collect($data['components'])->pluck('salary_component_id'))
                ->where('status', 'active')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($components->count() !== count($data['components'])) {
                throw ValidationException::withMessages(['components' => 'Choose only active salary components.']);
            }
            $exists = DB::table('employee_salary_records')->where('employee_id', $employeeId)
                ->where('effective_from', $data['effective_from'])->exists();
            if ($exists) {
                throw new ConflictHttpException('A salary history record already exists for that effective date.');
            }
            $id = DB::table('employee_salary_records')->insertGetId([
                'employee_id' => $employeeId, 'created_by_user_id' => $actor->id,
                'effective_from' => $data['effective_from'], 'pay_frequency' => $data['pay_frequency'],
                'gross_amount' => $data['gross_amount'], 'currency' => strtoupper($data['currency']), 'status' => 'draft',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            foreach ($data['components'] as $component) {
                DB::table('employee_salary_components')->insert([
                    'employee_salary_record_id' => $id, 'employee_id' => $employeeId,
                    'salary_component_id' => (int) $component['salary_component_id'],
                    'amount' => $component['amount'], 'currency' => strtoupper($data['currency']),
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
            }
            $this->audit->record($actor, 'salary.record.draft_created', 'employee_salary_record', $id, null,
                ['employee_id' => $employeeId, 'effective_from' => $data['effective_from'], 'status' => 'draft']);

            return $this->salaryRecord($id);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function activateSalaryRecord(User $actor, int $recordId, string $approvalReason): array
    {
        $this->requirePermission($actor, 'salary.records.manage');

        return DB::transaction(function () use ($actor, $recordId, $approvalReason): array {
            $record = DB::table('employee_salary_records')->where('id', $recordId)->lockForUpdate()->first();
            abort_if($record === null, 404);
            if ($record->status !== 'draft') {
                throw new ConflictHttpException('Only a draft salary record can be approved.');
            }
            abort_if((int) $record->created_by_user_id === (int) $actor->id, 403);
            $employee = Employee::query()->whereKey($record->employee_id)->lockForUpdate()->firstOrFail();
            // A-1: creator separation is not enough — the beneficiary
            // cannot activate a salary record for themselves either.
            abort_if((int) $employee->user_id === (int) $actor->id, 403,
                'You cannot activate your own salary record.');
            $previous = DB::table('employee_salary_records')->where('employee_id', $employee->id)
                ->where('status', 'active')->lockForUpdate()->first();
            if ($previous !== null) {
                if ($previous->effective_from >= $record->effective_from) {
                    throw new ConflictHttpException('A new salary record must start after the current approved record.');
                }
                DB::table('employee_salary_records')->where('id', $previous->id)->update([
                    'status' => 'superseded', 'effective_to' => CarbonImmutable::parse($record->effective_from)->subDay()->toDateString(),
                    'updated_at' => now('UTC'),
                ]);
                DB::table('employee_salary_records')->where('id', $recordId)->update([
                    'supersedes_salary_record_id' => $previous->id, 'updated_at' => now('UTC'),
                ]);
            }
            DB::table('employee_salary_records')->where('id', $recordId)->update(['status' => 'active', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'salary.record.activated', 'employee_salary_record', $recordId,
                ['status' => 'draft'], ['status' => 'active', 'approval_reason' => $approvalReason]);

            return $this->salaryRecord($recordId);
        }, 3);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function requestIncentive(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'incentives.request.team');
        $employeeId = (int) $data['employee_id'];
        abort_unless($this->scope->containsEmployee($actor, 'incentives.request.team', $employeeId,
            ['direct_reports', 'shared_teams']), 403);
        abort_unless($employeeId !== $this->scope->activeEmployeeId($actor), 403);

        return DB::transaction(function () use ($actor, $data, $employeeId): array {
            $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')->lockForUpdate()->first();
            abort_if($employee === null, 404);
            if (isset($data['project_id'])) {
                $member = DB::table('project_members')->where('employee_id', $employeeId)
                    ->where('project_id', $data['project_id'])->where('status', 'active')->exists();
                if (! $member) {
                    throw ValidationException::withMessages(['project_id' => 'Choose a project assigned to this employee.']);
                }
            }
            if (isset($data['supporting_document_id'])) {
                $document = EmployeeDocument::query()->whereKey($data['supporting_document_id'])
                    ->where('employee_id', $employeeId)->where('verification_status', 'verified')->first();
                if ($document === null) {
                    throw ValidationException::withMessages(['supporting_document_id' => 'Choose verified evidence belonging to this employee.']);
                }
                $this->documents->assertAvailableForLink($actor, $employee, $document);
            }
            $duplicate = DB::table('incentive_requests')->where('employee_id', $employeeId)
                ->where('project_id', $data['project_id'] ?? null)->whereRaw('LOWER(achievement) = ?', [mb_strtolower(trim($data['achievement']))])
                ->whereIn('status', ['submitted', 'hr_review', 'pending_authorized_approval', 'approved'])->exists();
            if ($duplicate) {
                throw new ConflictHttpException('A matching active or approved incentive request already exists.');
            }
            $id = DB::table('incentive_requests')->insertGetId([
                'employee_id' => $employeeId, 'project_id' => $data['project_id'] ?? null,
                'requested_by_user_id' => $actor->id, 'supporting_document_id' => $data['supporting_document_id'] ?? null,
                'requested_amount' => $data['requested_amount'], 'currency' => strtoupper($data['currency']),
                'achievement' => trim($data['achievement']), 'justification' => trim($data['justification']),
                'performance_metrics' => isset($data['performance_metrics']) ? json_encode($data['performance_metrics'], JSON_THROW_ON_ERROR) : null,
                'status' => 'submitted', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->createApprovalStep($id, $actor->id, 1, null, 'created', null, 'pending');
            $this->audit->record($actor, 'incentive.requested', 'incentive_request', $id, null,
                ['employee_id' => $employeeId, 'project_id' => $data['project_id'] ?? null, 'status' => 'submitted']);

            return $this->incentive($id);
        }, 3);
    }

    /** Called by the shared approval queue only. */
    public function decideIncentive(User $actor, int $requestId, string $decision, string $reason): array
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose approval or rejection.']);
        }

        return DB::transaction(function () use ($actor, $requestId, $decision, $reason): array {
            $request = DB::table('incentive_requests')->where('id', $requestId)->lockForUpdate()->first();
            abort_if($request === null, 404);
            abort_if((int) $request->requested_by_user_id === (int) $actor->id, 403);
            $stage = match ($request->status) {
                'submitted' => 1,
                'pending_authorized_approval' => 2,
                default => null,
            };
            abort_if($stage === null, 404);
            $permission = $stage === 1 ? 'incentives.review' : 'incentives.approve';
            $this->requirePermission($actor, $permission);
            if ($stage === 2 && (int) $request->reviewed_by_user_id === (int) $actor->id) {
                abort(403);
            }
            $approval = DB::table('approval_records')->where('request_type', 'incentive_request')
                ->where('request_id', $requestId)->where('step_number', $stage)->lockForUpdate()->first();
            abort_if($approval === null || $approval->decision !== 'pending', 404);
            $event = $decision === 'approved' ? 'approved' : 'rejected';
            $this->appendApprovalDecision($approval, $actor, $event, trim($reason));

            if ($stage === 1 && $decision === 'approved') {
                $this->createApprovalStep($requestId, (int) $request->requested_by_user_id, 2,
                    null, 'created', 'pending', 'pending');
                DB::table('incentive_requests')->where('id', $requestId)->update([
                    'status' => 'pending_authorized_approval', 'reviewed_by_user_id' => $actor->id,
                    'reviewed_at_utc' => now('UTC'), 'decision_reason' => trim($reason), 'updated_at' => now('UTC'),
                ]);
            } else {
                DB::table('incentive_requests')->where('id', $requestId)->update([
                    'status' => $decision, 'reviewed_by_user_id' => $stage === 1 ? $actor->id : $request->reviewed_by_user_id,
                    'approved_by_user_id' => $stage === 2 && $decision === 'approved' ? $actor->id : null,
                    'reviewed_at_utc' => $stage === 1 ? now('UTC') : $request->reviewed_at_utc,
                    'decided_at_utc' => now('UTC'), 'decision_reason' => trim($reason), 'updated_at' => now('UTC'),
                ]);
            }
            $this->audit->record($actor, 'incentive.'.$event, 'incentive_request', $requestId,
                ['status' => $request->status], ['status' => $stage === 1 && $decision === 'approved' ? 'pending_authorized_approval' : $decision]);
            $notifier = app(WorkflowEventNotifier::class);
            $final = ! ($stage === 1 && $decision === 'approved');
            $amount = $request->currency.' '.$request->requested_amount;
            if ($final) {
                $notifier->notifyEmployee((int) $request->employee_id, 'incentive.decided', 'incentive',
                    'incentive_request', $requestId, 'Incentive '.$decision,
                    'Your incentive ('.$amount.') was '.$decision.'. Reason: '.trim($reason),
                    'incentive-decided-'.$requestId.'-'.$decision);
            }
            $notifier->notifyUser((int) $request->requested_by_user_id, 'incentive.decided', 'incentive',
                'incentive_request', $requestId, 'Incentive '.($final ? $decision : 'review approved'),
                $final
                    ? 'The incentive you requested for '.$notifier->employeeName((int) $request->employee_id).' ('.$amount.') was '.$decision.'.'
                    : 'HR review approved the incentive for '.$notifier->employeeName((int) $request->employee_id).' ('.$amount.'); it now awaits authorized approval.',
                'incentive-decided-'.$requestId.'-stage'.$stage.'-'.$decision);

            return $this->incentive($requestId);
        }, 3);
    }

    /**
     * The signed-in employee's own APPROVED incentives, for their salary
     * page. Strictly self-scoped: there is no employee_id input, and
     * pending/rejected requests are never exposed here. Admin/HR views
     * (approval queue) are unchanged.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{total: int}}
     */
    public function ownApprovedIncentives(User $actor): array
    {
        $this->requirePermission($actor, 'salary.records.view.own');
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);
        $rows = DB::table('incentive_requests')->where('employee_id', $employeeId)
            ->where('status', 'approved')->orderByDesc('decided_at_utc')->orderByDesc('id')->limit(100)
            ->get(['id', 'project_id', 'requested_amount', 'currency', 'achievement', 'status',
                'reviewed_at_utc', 'decided_at_utc', 'created_at']);

        return ['data' => $rows->map(fn (object $row): array => [
            'id' => (int) $row->id, 'project_id' => $row->project_id === null ? null : (int) $row->project_id,
            'amount' => $row->requested_amount, 'currency' => $row->currency,
            'achievement' => $row->achievement, 'status' => $row->status,
            'decided_at_utc' => $row->decided_at_utc, 'created_at' => $row->created_at,
        ])->all(), 'meta' => ['total' => $rows->count()]];
    }

    public function incentive(int $id): array
    {
        $row = DB::table('incentive_requests')->where('id', $id)->first([
            'id', 'employee_id', 'project_id', 'requested_by_user_id', 'supporting_document_id', 'requested_amount',
            'currency', 'achievement', 'justification', 'performance_metrics', 'status', 'reviewed_by_user_id',
            'approved_by_user_id', 'reviewed_at_utc', 'decided_at_utc', 'decision_reason', 'created_at',
        ]);
        abort_if($row === null, 404);

        return [...(array) $row, 'performance_metrics' => $row->performance_metrics === null ? null : json_decode($row->performance_metrics, true)];
    }

    private function createApprovalStep(int $id, int $requestedBy, int $step, ?int $assignee,
        string $event, ?string $from, string $to): void
    {
        $approvalId = DB::table('approval_records')->insertGetId([
            'request_type' => 'incentive_request', 'request_id' => $id, 'step_number' => $step,
            'requested_by_user_id' => $requestedBy, 'assigned_to_user_id' => $assignee, 'decision' => 'pending',
            'requested_at_utc' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        DB::table('approval_record_history')->insert([
            'approval_record_id' => $approvalId, 'event_number' => 1, 'event_type' => $event,
            'from_decision' => $from, 'to_decision' => $to, 'occurred_at_utc' => now('UTC'), 'created_at' => now('UTC'),
        ]);
    }

    private function appendApprovalDecision(object $approval, User $actor, string $event, string $reason): void
    {
        DB::table('approval_records')->where('id', $approval->id)->update([
            'decision' => $event, 'decided_by_user_id' => $actor->id, 'reason' => $reason,
            'decided_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $last = (int) DB::table('approval_record_history')->where('approval_record_id', $approval->id)->max('event_number');
        DB::table('approval_record_history')->insert([
            'approval_record_id' => $approval->id, 'event_number' => $last + 1, 'acted_by_user_id' => $actor->id,
            'event_type' => $event, 'from_decision' => 'pending', 'to_decision' => $event,
            'reason' => $reason, 'occurred_at_utc' => now('UTC'), 'created_at' => now('UTC'),
        ]);
    }

    private function salaryRecord(int $id): array
    {
        $row = DB::table('employee_salary_records')->where('id', $id)->first();
        abort_if($row === null, 404);

        return (array) $row;
    }

    private function requirePermission(User $actor, string $permission): void
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
    }
}
