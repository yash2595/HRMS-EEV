<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PerformanceManagementService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function templates(User $actor): array
    {
        abort_unless($this->scope->hasPermission($actor, 'performance.view.own'), 403);

        $query = DB::table('kpi_templates')->orderBy('name');
        if (! $this->scope->hasPermission($actor, 'performance.kpi.manage')) {
            $query->where('status', 'active');
        }

        return $query->limit(200)
            ->get(['id', 'code', 'name', 'description', 'measurement_type', 'unit', 'default_target', 'status'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    /** @return array<string, mixed> */
    public function createTemplate(User $actor, array $data): array
    {
        $this->requirePermission($actor, 'performance.kpi.manage');
        $id = DB::table('kpi_templates')->insertGetId([
            'code' => strtoupper($data['code']), 'name' => $data['name'], 'description' => $data['description'] ?? null,
            'measurement_type' => $data['measurement_type'], 'unit' => $data['unit'] ?? null,
            'default_target' => $data['default_target'] ?? null, 'status' => 'inactive',
            'created_by_user_id' => $actor->getKey(), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'performance.kpi_template.created', 'kpi_template', $id, null, [
            'code' => strtoupper($data['code']), 'measurement_type' => $data['measurement_type'], 'status' => 'inactive',
        ]);

        return (array) DB::table('kpi_templates')->where('id', $id)->first([
            'id', 'code', 'name', 'description', 'measurement_type', 'unit', 'default_target', 'status',
        ]);
    }

    /** Activate an immutable, uniquely-coded KPI definition after HR confirms its approval. */
    public function activateTemplate(User $actor, int $templateId, string $approvalReason): array
    {
        $this->requirePermission($actor, 'performance.kpi.manage');

        return DB::transaction(function () use ($actor, $templateId, $approvalReason): array {
            $template = DB::table('kpi_templates')->where('id', $templateId)->lockForUpdate()->first();
            abort_if($template === null, 404);
            if ($template->status !== 'inactive') {
                throw new ConflictHttpException('Only an inactive KPI definition can be activated.');
            }
            DB::table('kpi_templates')->where('id', $templateId)->update(['status' => 'active', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'performance.kpi_template.activated', 'kpi_template', $templateId,
                ['status' => 'inactive'], ['status' => 'active', 'approval_reason' => $approvalReason]);

            return (array) DB::table('kpi_templates')->where('id', $templateId)->first([
                'id', 'code', 'name', 'description', 'measurement_type', 'unit', 'default_target', 'status',
            ]);
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function cycles(User $actor): array
    {
        abort_unless($this->scope->hasPermission($actor, 'performance.view.own'), 403);
        $query = DB::table('performance_cycles')->whereIn('status', ['open', 'review', 'closed']);
        if ($this->scope->hasPermission($actor, 'performance.kpi.manage')) {
            $query = DB::table('performance_cycles');
        }

        return $query->orderByDesc('starts_on')->limit(100)->get([
            'id', 'code', 'name', 'starts_on', 'ends_on', 'appraisal_window_starts_on',
            'appraisal_window_ends_on', 'score_component_weights', 'status',
        ])->map(fn (object $row): array => [...(array) $row,
            'score_component_weights' => $row->score_component_weights === null ? null : json_decode($row->score_component_weights, true),
        ])->all();
    }

    /** @param array<string, mixed> $weights
     * @return array<string, mixed>
     */
    public function createCycle(User $actor, array $data, array $weights): array
    {
        $this->requirePermission($actor, 'performance.kpi.manage');
        if ($weights !== []) {
            $weights = $this->validateApprovedWeights($weights);
        }
        $id = DB::table('performance_cycles')->insertGetId([
            'code' => strtoupper($data['code']), 'name' => $data['name'], 'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'], 'appraisal_window_starts_on' => $data['appraisal_window_starts_on'] ?? null,
            'appraisal_window_ends_on' => $data['appraisal_window_ends_on'] ?? null,
            'score_component_weights' => $weights === [] ? null : json_encode($weights, JSON_THROW_ON_ERROR), 'status' => 'draft',
            'created_by_user_id' => $actor->getKey(), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'performance.cycle.draft_created', 'performance_cycle', $id, null, [
            'code' => strtoupper($data['code']), 'status' => 'draft', 'component_count' => count($weights),
        ]);

        return (array) DB::table('performance_cycles')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    public function openCycle(User $actor, int $cycleId, string $approvalReason): array
    {
        $this->requirePermission($actor, 'performance.kpi.manage');

        return DB::transaction(function () use ($actor, $cycleId, $approvalReason): array {
            $cycle = DB::table('performance_cycles')->where('id', $cycleId)->lockForUpdate()->first();
            abort_if($cycle === null, 404);
            if ($cycle->status !== 'draft') {
                throw new ConflictHttpException('Only a draft performance cycle can be opened.');
            }
            $weights = json_decode($cycle->score_component_weights ?? 'null', true);
            $this->validateApprovedWeights(is_array($weights) ? $weights : []);
            DB::table('performance_cycles')->where('id', $cycleId)->update(['status' => 'open', 'updated_at' => now('UTC')]);
            $this->audit->record($actor, 'performance.cycle.opened', 'performance_cycle', $cycleId,
                ['status' => 'draft'], ['status' => 'open', 'approval_reason' => $approvalReason]);

            return (array) DB::table('performance_cycles')->where('id', $cycleId)->first();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function assignKpi(User $actor, array $data): array
    {
        $scopes = $this->managementScopes($actor);
        abort_unless($scopes !== [], 403);
        $employeeId = (int) $data['employee_id'];
        abort_unless($this->scope->containsEmployee($actor, 'performance.manage.'.($scopes === ['organization'] ? 'all' : 'team'),
            $employeeId, $scopes), 403);

        return DB::transaction(function () use ($actor, $data, $employeeId): array {
            $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')
                ->whereHas('user', fn ($query) => $query->where('account_status', 'active')->whereNull('deleted_at'))
                ->lockForUpdate()->first();
            abort_if($employee === null, 404);
            $cycle = DB::table('performance_cycles')->where('id', $data['performance_cycle_id'])
                ->where('status', 'open')->lockForUpdate()->first();
            if ($cycle === null) {
                throw ValidationException::withMessages(['performance_cycle_id' => 'Choose an open performance cycle.']);
            }
            $template = DB::table('kpi_templates')->where('id', $data['kpi_template_id'])->where('status', 'active')->first();
            if ($template === null) {
                throw ValidationException::withMessages(['kpi_template_id' => 'Choose an active KPI template.']);
            }
            $exists = DB::table('employee_kpi_records')->where('employee_id', $employeeId)
                ->where('performance_cycle_id', $cycle->id)->where('kpi_template_id', $template->id)->exists();
            if ($exists) {
                throw new ConflictHttpException('This employee already has this KPI in the selected cycle.');
            }
            $currentWeight = DB::table('employee_kpi_records')->where('employee_id', $employeeId)
                ->where('performance_cycle_id', $cycle->id)->sum('weight_percent');
            if ((int) round(((float) $currentWeight + (float) $data['weight_percent']) * 1000) > 100000) {
                throw ValidationException::withMessages(['weight_percent' => 'Assigned KPI weights cannot exceed 100%.']);
            }
            $id = DB::table('employee_kpi_records')->insertGetId([
                'employee_id' => $employeeId, 'performance_cycle_id' => $cycle->id, 'kpi_template_id' => $template->id,
                'target_value' => $data['target_value'] ?? $template->default_target,
                'weight_percent' => $data['weight_percent'], 'status' => 'draft',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.kpi.assigned', 'employee_kpi_record', $id, null, [
                'employee_id' => $employeeId, 'cycle_id' => (int) $cycle->id, 'template_id' => (int) $template->id,
                'status' => 'draft',
            ]);

            return $this->kpiRecord($id);
        }, 3);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function records(User $actor, int $cycleId, ?int $employeeId): array
    {
        $query = DB::table('employee_kpi_records as records')->join('performance_cycles as cycles', 'cycles.id', '=', 'records.performance_cycle_id')
            ->join('kpi_templates as templates', 'templates.id', '=', 'records.kpi_template_id')->where('cycles.id', $cycleId);
        if ($employeeId !== null) {
            $scopes = $this->reviewScopes($actor);
            if ($scopes === []) {
                $own = $this->scope->activeEmployeeId($actor);
                abort_unless($own !== null && $own === $employeeId
                    && $this->scope->hasPermission($actor, 'performance.view.own'), 404);
            } else {
                abort_unless($this->scope->containsEmployee($actor, 'performance.review.'.($scopes === ['organization'] ? 'all' : 'team'),
                    $employeeId, $scopes), 403);
            }
            $query->where('records.employee_id', $employeeId);
        } else {
            $own = $this->scope->activeEmployeeId($actor);
            if ($own !== null && $this->scope->hasPermission($actor, 'performance.view.own')) {
                $query->where('records.employee_id', $own);
            } else {
                $scopes = $this->reviewScopes($actor);
                abort_unless($scopes !== [], 403);
                $query->whereIn('records.employee_id', $this->scope->employees($actor,
                    'performance.review.'.($scopes === ['organization'] ? 'all' : 'team'), $scopes)->select('employees.id'));
            }
        }
        $rows = $query->orderBy('templates.name')->limit(200)->get([
            'records.id', 'records.employee_id', 'records.performance_cycle_id', 'records.kpi_template_id',
            'templates.code as kpi_code', 'templates.name as kpi_name', 'templates.measurement_type', 'templates.unit',
            'records.target_value', 'records.actual_value', 'records.achievement_score', 'records.weight_percent',
            'records.weighted_score', 'records.reviewer_comments', 'records.status', 'records.reviewed_at_utc',
        ]);

        return ['data' => $rows->map(fn (object $row): array => (array) $row)->all(), 'meta' => ['total' => $rows->count()]];
    }

    /** @return array<string, mixed> */
    public function submitActual(User $actor, int $recordId, mixed $actual): array
    {
        $this->requirePermission($actor, 'performance.kpi.update-own');
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $recordId, $employeeId, $actual): array {
            $employee = Employee::query()->whereKey($employeeId)->active()->lockForUpdate()->first();
            abort_if($employee === null, 403);
            $row = DB::table('employee_kpi_records as records')->join('kpi_templates as templates', 'templates.id', '=', 'records.kpi_template_id')
                ->where('records.id', $recordId)->where('records.employee_id', $employeeId)
                ->lockForUpdate()->first(['records.*', 'templates.measurement_type']);
            abort_if($row === null, 404);
            if ($row->status !== 'draft') {
                throw new ConflictHttpException('Only draft KPI entries can be updated or submitted.');
            }
            $this->validateActual($row->measurement_type, $actual);
            DB::table('employee_kpi_records')->where('id', $recordId)->update([
                'actual_value' => $actual, 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.kpi.actual_updated', 'employee_kpi_record', $recordId, null, ['field' => 'actual_value']);

            return $this->kpiRecord($recordId);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function submitCycleKpis(User $actor, int $cycleId): array
    {
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $cycleId, $employeeId): array {
            Employee::query()->whereKey($employeeId)->active()->lockForUpdate()->firstOrFail();
            $cycle = DB::table('performance_cycles')->where('id', $cycleId)->lockForUpdate()->first();
            abort_if($cycle === null || $cycle->status !== 'open', 404);
            $records = DB::table('employee_kpi_records')->where('employee_id', $employeeId)
                ->where('performance_cycle_id', $cycleId)->orderBy('id')->lockForUpdate()->get();
            if ($records->contains(fn (object $record): bool => $record->status !== 'draft')) {
                throw new ConflictHttpException('This KPI cycle was already submitted.');
            }
            if ($records->isEmpty() || $records->contains(fn (object $record): bool => $record->actual_value === null)) {
                throw ValidationException::withMessages(['records' => 'Complete every assigned KPI before submission.']);
            }
            $weight = (int) $records->sum(fn (object $record): int => (int) round((float) $record->weight_percent * 1000));
            if ($weight !== 100000) {
                throw ValidationException::withMessages(['records' => 'The assigned KPI weights must total exactly 100% before submission.']);
            }
            DB::table('employee_kpi_records')->whereIn('id', $records->pluck('id'))->update([
                'status' => 'submitted', 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.kpi_cycle.submitted', 'performance_cycle', $cycleId,
                null, ['employee_id' => $employeeId, 'record_count' => $records->count(), 'status' => 'submitted']);
            $notifier = app(WorkflowEventNotifier::class);
            $notifier->notifyReviewer($employeeId, 'performance.review.team', 'performance.review.team', 'performance.review.all',
                'performance.kpi_submitted', 'performance', 'performance_cycle', $cycleId,
                'KPI review submitted',
                $notifier->employeeName($employeeId).' submitted '.$records->count().' KPI record(s) for review.',
                'kpi-submitted-'.$cycleId.'-'.$employeeId, (int) $actor->id);

            return ['cycle_id' => $cycleId, 'status' => 'submitted', 'record_count' => $records->count()];
        }, 3);
    }

    /** @return array<string, mixed> */
    public function reviewKpi(User $actor, int $recordId, ?string $comments): array
    {
        $scopes = $this->reviewScopes($actor);
        abort_unless($scopes !== [], 403);

        return DB::transaction(function () use ($actor, $recordId, $comments, $scopes): array {
            $record = DB::table('employee_kpi_records')->where('id', $recordId)->lockForUpdate()->first();
            abort_if($record === null, 404);
            abort_unless($this->scope->containsEmployee($actor, 'performance.review.'.($scopes === ['organization'] ? 'all' : 'team'),
                (int) $record->employee_id, $scopes), 403);
            if ((int) $record->employee_id === (int) $this->scope->activeEmployeeId($actor)) {
                abort(403);
            }
            if ($record->status !== 'submitted') {
                throw new ConflictHttpException('Only submitted KPI entries can be reviewed.');
            }
            $reviewerId = $this->scope->activeEmployeeId($actor);
            abort_if($reviewerId === null, 403);
            DB::table('employee_kpi_records')->where('id', $recordId)->update([
                'reviewer_employee_id' => $reviewerId, 'reviewer_comments' => $comments,
                'status' => 'reviewed', 'reviewed_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->audit->record($actor, 'performance.kpi.reviewed', 'employee_kpi_record', $recordId,
                ['status' => 'submitted'], ['status' => 'reviewed', 'reviewer_employee_id' => $reviewerId]);
            app(WorkflowEventNotifier::class)->notifyEmployee((int) $record->employee_id, 'performance.kpi_reviewed', 'performance',
                'employee_kpi_record', $recordId, 'KPI review decided',
                'Your submitted KPI record was reviewed.'.($comments ? ' Reviewer comments: '.$comments : ''),
                'kpi-reviewed-'.$recordId);

            return $this->kpiRecord($recordId);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function kpiRecord(int $id): array
    {
        $record = DB::table('employee_kpi_records as records')->join('kpi_templates as templates', 'templates.id', '=', 'records.kpi_template_id')
            ->where('records.id', $id)->first(['records.id', 'records.employee_id', 'records.performance_cycle_id',
                'records.kpi_template_id', 'templates.code as kpi_code', 'templates.name as kpi_name',
                'templates.measurement_type', 'templates.unit', 'records.target_value', 'records.actual_value',
                'records.achievement_score', 'records.weight_percent', 'records.weighted_score',
                'records.reviewer_comments', 'records.status', 'records.reviewed_at_utc']);
        abort_if($record === null, 404);

        return (array) $record;
    }

    private function validateActual(string $measurementType, mixed $actual): void
    {
        if (! is_numeric($actual) || (float) $actual < 0
            || ($measurementType === 'percentage' && (float) $actual > 100)
            || ($measurementType === 'boolean' && ! in_array((string) $actual, ['0', '1'], true))) {
            throw ValidationException::withMessages(['actual_value' => 'Enter a valid actual value for this KPI type.']);
        }
    }

    /**
     * Weight names and values come from the HR-approved model supplied for this cycle.
     * No appraisal components or rating scale are invented in application code.
     *
     * @param  array<string, mixed>  $weights
     * @return array<string, float>
     */
    private function validateApprovedWeights(array $weights): array
    {
        if ($weights === [] || count($weights) > 32) {
            throw ValidationException::withMessages(['score_component_weights' => 'Provide the approved scoring components for this cycle.']);
        }

        $normalized = [];
        $total = 0;
        foreach ($weights as $name => $weight) {
            if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{1,47}$/D', $name)
                || ! is_numeric($weight) || (float) $weight < 0 || (float) $weight > 100) {
                throw ValidationException::withMessages(['score_component_weights' => 'Use named approved components with weights from 0 to 100.']);
            }
            $scaled = (int) round((float) $weight * 1000);
            $total += $scaled;
            $normalized[$name] = $scaled / 1000;
        }

        if ($total !== 100000) {
            throw ValidationException::withMessages(['score_component_weights' => 'Approved component weights must total exactly 100%.']);
        }

        return $normalized;
    }

    /** @return list<string> */
    private function managementScopes(User $actor): array
    {
        if ($this->scope->hasPermission($actor, 'performance.manage.all')) {
            return ['organization'];
        }
        if ($this->scope->hasPermission($actor, 'performance.manage.team')) {
            return ['direct_reports', 'shared_teams'];
        }

        return [];
    }

    /** @return list<string> */
    private function reviewScopes(User $actor): array
    {
        if ($this->scope->hasPermission($actor, 'performance.review.all')) {
            return ['organization'];
        }
        if ($this->scope->hasPermission($actor, 'performance.review.team')) {
            return ['direct_reports', 'shared_teams'];
        }

        return [];
    }

    private function requirePermission(User $actor, string $permission): void
    {
        abort_unless($this->scope->hasPermission($actor, $permission), 403);
    }
}
