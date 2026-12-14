<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PerformanceRecordService
{
    /** DAP/CAP/TAP/PIP plans plus warning/appraisal/promotion letter records. */
    public const PLAN_TYPES = ['pip', 'dap', 'cap', 'tap', 'warning_letter', 'appraisal_letter', 'promotion_letter'];

    public const PLAN_LABELS = [
        'pip' => 'PIP', 'dap' => 'DAP', 'cap' => 'CAP', 'tap' => 'TAP',
        'warning_letter' => 'Warning letter', 'appraisal_letter' => 'Appraisal letter',
        'promotion_letter' => 'Promotion letter',
    ];

    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly EmployeeDocumentService $documents,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function index(User $actor, ?int $employeeId): array
    {
        $query = DB::table('employee_action_plans as plans')->join('employees', 'employees.id', '=', 'plans.employee_id')
            ->select('plans.*');
        $activeEmployeeId = $this->scope->activeEmployeeId($actor);
        $isSelfView = false;

        if ($employeeId !== null && $activeEmployeeId !== null && $employeeId === $activeEmployeeId) {
            abort_unless($this->scope->containsEmployee($actor, 'performance.records.view.own', $employeeId, ['self']), 403);
            $query->where('plans.employee_id', $employeeId);
            $isSelfView = true;
        } elseif ($this->scope->hasPermission($actor, 'performance.records.manage.all')) {
            if ($employeeId !== null) {
                abort_unless($this->scope->containsEmployee($actor, 'performance.records.manage.all', $employeeId, ['organization']), 404);
                $query->where('plans.employee_id', $employeeId);
            }
        } elseif ($this->scope->hasPermission($actor, 'performance.records.manage.team')) {
            $employees = $this->scope->employees($actor, 'performance.records.manage.team', ['direct_reports', 'shared_teams'])->select('employees.id');
            $query->whereIn('plans.employee_id', $employees);
            if ($employeeId !== null) {
                abort_unless($this->scope->containsEmployee($actor, 'performance.records.manage.team', $employeeId,
                    ['direct_reports', 'shared_teams']), 404);
                $query->where('plans.employee_id', $employeeId);
            }
        } elseif ($employeeId === null && $activeEmployeeId !== null && $this->scope->containsEmployee($actor, 'performance.records.view.own', $activeEmployeeId, ['self'])) {
            $query->where('plans.employee_id', $activeEmployeeId);
            $isSelfView = true;
        } else {
            abort(403);
        }

        if ($isSelfView) {
            $query->where('plans.status', '!=', 'draft');
            if (RequestMemo::hasColumn('employee_action_plans', 'released_to_employee')) {
                $query->where('plans.released_to_employee', true);
            }
        }

        $page = $query->orderByDesc('plans.issued_on')->orderByDesc('plans.id')->paginate(50);

        if ($isSelfView && $activeEmployeeId !== null) {
            $this->audit->record($actor, 'performance.records_viewed', 'employee', $activeEmployeeId, null, [
                'count' => $page->total(),
            ]);
        }

        return ['data' => collect($page->items())->map(fn (object $row): array => [
            'id' => (int) $row->id, 'employee_id' => (int) $row->employee_id, 'plan_type' => $row->plan_type,
            'issued_on' => $row->issued_on, 'description' => $row->description,
            'supporting_document_id' => $row->supporting_document_id === null ? null : (int) $row->supporting_document_id,
            'acknowledged_at_utc' => $row->acknowledged_at_utc, 'review_on' => $row->review_on,
            'status' => $row->status, 'closure_remarks' => $row->closure_remarks,
            'closed_at_utc' => $row->closed_at_utc,
        ])->all(), 'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function issue(User $actor, array $data): array
    {
        $scopes = $this->managementScopes($actor);
        abort_unless($scopes !== [], 403);
        $employeeId = (int) $data['employee_id'];
        abort_unless($this->scope->containsEmployee($actor,
            'performance.records.manage.'.($scopes === ['organization'] ? 'all' : 'team'), $employeeId, $scopes), 403);

        return DB::transaction(function () use ($actor, $data, $employeeId): array {
            $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')
                ->lockForUpdate()->first();
            abort_if($employee === null, 404);
            if (isset($data['supporting_document_id'])) {
                $document = EmployeeDocument::query()->whereKey($data['supporting_document_id'])
                    ->where('employee_id', $employeeId)->where('verification_status', 'verified')->first();
                if ($document === null) {
                    throw ValidationException::withMessages(['supporting_document_id' => 'Choose verified evidence belonging to this employee.']);
                }
                $this->documents->assertAvailableForLink($actor, $employee, $document);
            }
            $id = DB::table('employee_action_plans')->insertGetId([
                'employee_id' => $employeeId, 'issued_by_user_id' => $actor->id,
                'supporting_document_id' => $data['supporting_document_id'] ?? null, 'plan_type' => $data['plan_type'],
                'issued_on' => $data['issued_on'], 'description' => trim($data['description']), 'review_on' => $data['review_on'] ?? null,
                'status' => 'issued', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.action_plan.issued', 'employee_action_plan', $id, null,
                ['employee_id' => $employeeId, 'plan_type' => $data['plan_type'], 'status' => 'issued']);
            $label = self::PLAN_LABELS[$data['plan_type']] ?? strtoupper((string) $data['plan_type']);
            app(WorkflowEventNotifier::class)->notifyEmployee($employeeId, 'performance.plan_issued', 'performance',
                'employee_action_plan', $id, $label.' issued',
                'A '.$label.' record was issued to you effective '.$data['issued_on'].'. Please review and acknowledge it.',
                'plan-issued-'.$id);

            return $this->record($id);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function acknowledge(User $actor, int $recordId): array
    {
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $recordId, $employeeId): array {
            $record = DB::table('employee_action_plans')->where('id', $recordId)->where('employee_id', $employeeId)->lockForUpdate()->first();
            abort_if($record === null, 404);
            abort_unless($this->scope->hasPermission($actor, 'performance.records.acknowledge-own'), 403);
            if ($record->status !== 'issued') {
                throw new ConflictHttpException('Only an issued record can be acknowledged.');
            }
            DB::table('employee_action_plans')->where('id', $recordId)->update([
                'status' => 'acknowledged', 'acknowledged_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.action_plan.acknowledged', 'employee_action_plan', $recordId,
                ['status' => 'issued'], ['status' => 'acknowledged']);
            $notifier = app(WorkflowEventNotifier::class);
            $label = self::PLAN_LABELS[$record->plan_type] ?? strtoupper((string) $record->plan_type);
            $notifier->notifyUser(isset($record->issued_by_user_id) ? (int) $record->issued_by_user_id : null,
                'performance.plan_acknowledged', 'performance', 'employee_action_plan', $recordId,
                $label.' acknowledged',
                $notifier->employeeName($employeeId).' acknowledged the '.$label.' record.',
                'plan-acknowledged-'.$recordId);

            return $this->record($recordId);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function transition(User $actor, int $recordId, string $status, ?string $remarks): array
    {
        $record = DB::table('employee_action_plans')->where('id', $recordId)->first();
        abort_if($record === null, 404);
        $permission = $this->permissionForEmployee($actor, (int) $record->employee_id);
        abort_unless($permission !== null, 404);

        return DB::transaction(function () use ($actor, $recordId, $status, $remarks): array {
            $record = DB::table('employee_action_plans')->where('id', $recordId)->lockForUpdate()->first();
            abort_if($record === null, 404);
            abort_unless($this->permissionForEmployee($actor, (int) $record->employee_id) !== null, 404);
            $allowed = match ($record->status) {
                'issued', 'acknowledged' => ['in_progress', 'under_review', 'closed', 'cancelled'],
                'in_progress' => ['under_review', 'closed', 'cancelled'],
                'under_review' => ['in_progress', 'closed', 'cancelled'],
                default => [],
            };
            if (! in_array($status, $allowed, true)) {
                throw new ConflictHttpException('This action-plan status transition is not allowed.');
            }
            if (in_array($status, ['closed', 'cancelled'], true) && trim((string) $remarks) === '') {
                throw ValidationException::withMessages(['closure_remarks' => 'A reason is required for closing or cancelling this record.']);
            }
            DB::table('employee_action_plans')->where('id', $recordId)->update([
                'status' => $status, 'closure_remarks' => in_array($status, ['closed', 'cancelled'], true)
                    ? trim((string) $remarks) : $record->closure_remarks,
                'closed_at_utc' => $status === 'closed' ? now('UTC') : null, 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.action_plan.status_changed', 'employee_action_plan', $recordId,
                ['status' => $record->status], ['status' => $status, 'closure_remarks_present' => $status === 'closed']);
            $label = self::PLAN_LABELS[$record->plan_type] ?? strtoupper((string) $record->plan_type);
            app(WorkflowEventNotifier::class)->notifyEmployee((int) $record->employee_id, 'performance.plan_updated', 'performance',
                'employee_action_plan', $recordId, $label.' updated',
                'Your '.$label.' record status changed from '.$record->status.' to '.$status.'.',
                'plan-updated-'.$recordId.'-'.$status);

            return $this->record($recordId);
        }, 3);
    }

    /** @return list<string> */
    private function managementScopes(User $actor): array
    {
        if ($this->scope->hasPermission($actor, 'performance.records.manage.all')) {
            return ['organization'];
        }
        if ($this->scope->hasPermission($actor, 'performance.records.manage.team')) {
            return ['direct_reports', 'shared_teams'];
        }

        return [];
    }

    private function permissionForEmployee(User $actor, int $employeeId): ?string
    {
        foreach ([['performance.records.manage.all', ['organization']], ['performance.records.manage.team', ['direct_reports', 'shared_teams']]] as [$permission, $scopes]) {
            if ($this->scope->containsEmployee($actor, $permission, $employeeId, $scopes)) {
                return $permission;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function record(int $id): array
    {
        $record = DB::table('employee_action_plans')->where('id', $id)->first([
            'id', 'employee_id', 'issued_by_user_id', 'supporting_document_id', 'plan_type', 'issued_on', 'description',
            'acknowledged_at_utc', 'review_on', 'status', 'closure_remarks', 'closed_at_utc',
        ]);
        abort_if($record === null, 404);

        return (array) $record;
    }
}
