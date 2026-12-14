<?php

namespace App\Services\Employees;

use App\Models\AttendanceCorrectionRequest;
use App\Models\EmployeeWfhRequest;
use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\OfficialDutyService;
use App\Services\Attendance\OvertimeRequestService;
use App\Services\Attendance\TcrWorkflowService;
use App\Services\Projects\ProjectFinanceAuthorization;
use App\Services\Projects\ProjectFinanceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class CentralApprovalService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeWfhRequestService $wfh,
        private readonly OvertimeRequestService $overtime,
        private readonly AttendanceCorrectionService $corrections,
        private readonly TcrWorkflowService $tcr,
        private readonly CompensationManagementService $compensation,
        private readonly LeaveApplicationService $leaveApplications,
        private readonly ProjectFinanceAuthorization $financeAuthorization,
        private readonly ProjectFinanceService $finance,
        private readonly OfficialDutyService $officialDuty,
        private readonly PolicySettings $policies,
        private readonly OrganizationAudit $audit,
    ) {}

    /** Categories added by the spec-compliance approval-centre completion. */
    public const CATEGORIES = [
        'wfh', 'official_duty', 'overtime', 'attendance_correction', 'tcr', 'incentive', 'leave',
        'finance_expense', 'finance_invoice', 'finance_revenue',
        'document_verification', 'performance_review', 'salary_adjustment',
    ];

    /** @param array<string, mixed> $filters */
    public function queue(User $actor, array $filters): array
    {
        $query = $this->scopedQuery($actor);
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['overdue'])) {
            $slaHours = $this->policies->approvalsSlaHours();
            // Overdue filter with SLA disabled matches nothing (nothing
            // can be overdue), it never silently shows everything.
            $query->where('status', 'pending')
                ->where('submitted_at_utc', '<', $slaHours > 0
                    ? CarbonImmutable::now('UTC')->subHours($slaHours)
                    : CarbonImmutable::createFromTimestamp(0, 'UTC'));
        }
        // Same IST->UTC conversion as counts(): from/to are business
        // dates, submitted_at_utc is UTC. The queue previously treated
        // them as UTC days, so queue and counts disagreed by 5.5 hours.
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if (isset($filters['from'])) {
            $query->where('submitted_at_utc', '>=', CarbonImmutable::parse((string) $filters['from'], $timezone)->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where('submitted_at_utc', '<', CarbonImmutable::parse((string) $filters['to'], $timezone)->addDay()->startOfDay()->utc());
        }

        $page = $query->orderByDesc('submitted_at_utc')->orderByDesc('request_id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ['data' => collect($page->items())->map(fn (object $row): array => $this->payload($row))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    /** @param array<string, mixed> $filters */
    public function counts(User $actor, array $filters = []): array
    {
        $query = $this->scopedQuery($actor)->where('status', 'pending');
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if (isset($filters['from'])) {
            $from = CarbonImmutable::parse((string) $filters['from'], $timezone)->startOfDay()->utc();
            $query->where('submitted_at_utc', '>=', $from);
        }
        if (isset($filters['to'])) {
            $to = CarbonImmutable::parse((string) $filters['to'], $timezone)->endOfDay()->utc();
            $query->where('submitted_at_utc', '<=', $to);
        }
        if (isset($filters['project_id']) || isset($filters['department_id'])) {
            $membershipStart = CarbonImmutable::parse((string) ($filters['from'] ?? now($timezone)->toDateString()), $timezone)
                ->startOfDay()->utc();
            $membershipEnd = CarbonImmutable::parse((string) ($filters['to'] ?? now($timezone)->toDateString()), $timezone)
                ->endOfDay()->utc();
            $memberships = DB::table('project_members as memberships')
                ->whereIn('memberships.status', config('admin_dashboard.active_membership_statuses', ['active', 'scheduled']))
                ->where('memberships.effective_from_utc', '<=', $membershipEnd)
                ->where(fn (Builder $period) => $period->whereNull('memberships.effective_to_utc')->orWhere('memberships.effective_to_utc', '>', $membershipStart))
                ->when(isset($filters['project_id']), fn (Builder $members) => $members->where('memberships.project_id', (int) $filters['project_id']))
                ->when(isset($filters['department_id']), function (Builder $members) use ($filters): void {
                    $members->join('employees as scoped_employees', 'scoped_employees.id', '=', 'memberships.employee_id')
                        ->whereIn('scoped_employees.designation_id', DB::table('designations')
                            ->where('department_id', (int) $filters['department_id'])->select('id'));
                });
            $projectScope = (clone $memberships)->select('memberships.project_id')->distinct();
            $employeeScope = (clone $memberships)->select('memberships.employee_id')->distinct();
            $query->where(fn (Builder $scope) => $scope->whereIn('project_id', $projectScope)
                ->orWhereIn('employee_id', $employeeScope));
        }
        $slaHours = $this->policies->approvalsSlaHours();
        $overdueRows = $slaHours > 0
            ? (clone $query)
                ->where('submitted_at_utc', '<', CarbonImmutable::now('UTC')->subHours($slaHours))
                ->select('category')->selectRaw('COUNT(*) AS total')->groupBy('category')->get()
            : collect();
        $rows = $query
            ->select('category')->selectRaw('COUNT(*) AS total')->groupBy('category')->get();

        return [
            'total' => (int) $rows->sum('total'),
            'by_category' => $rows->pluck('total', 'category')->map(fn ($count) => (int) $count)->all(),
            // Overdue = pending longer than the Admin SLA (0 = disabled,
            // counts stay zero and nothing is flagged).
            'sla_hours' => $slaHours,
            'overdue_total' => (int) $overdueRows->sum('total'),
            'overdue_by_category' => $overdueRows->pluck('total', 'category')->map(fn ($count) => (int) $count)->all(),
        ];
    }

    public function detail(User $actor, string $category, int $id): array
    {
        $row = $this->scopedQuery($actor)->where('category', $category)->where('request_id', $id)->first();
        abort_if($row === null, 404);

        $detail = $this->payload($row);
        if (in_array($category, ['document_verification', 'performance_review', 'salary_adjustment'], true)) {
            $detail['stage'] = 1;
            $detail['assigned_to_user_id'] = null;
            $detail['request'] = match ($category) {
                'document_verification' => DB::table('employee_documents')->where('id', $id)->first([
                    'document_type', 'original_filename', 'verification_status', 'uploaded_at_utc',
                    'reviewed_at_utc', 'review_notes',
                ]),
                'performance_review' => DB::table('performance_reviews')->where('id', $id)->first([
                    'performance_cycle_id', 'reviewer_employee_id', 'weighted_kpi_score',
                    'manager_evaluation_score', 'final_score', 'reviewer_comments', 'status', 'reviewed_at_utc',
                ]),
                'salary_adjustment' => DB::table('salary_adjustment_requests')->where('id', $id)->first([
                    'adjustment_type', 'amount', 'currency', 'effective_on', 'reason', 'status',
                    'reviewed_at_utc', 'decided_at_utc', 'decision_reason',
                ]),
            };
            abort_if($detail['request'] === null, 404);
            $entityType = match ($category) {
                'document_verification' => 'employee_document',
                'performance_review' => 'performance_review',
                'salary_adjustment' => 'salary_adjustment_request',
            };
            $detail['history'] = DB::table('audit_logs')->where('entity_type', $entityType)
                ->where('entity_id', $id)->orderBy('occurred_at_utc')
                ->get(['action', 'occurred_at_utc'])->all();

            return $detail;
        }
        if ($category === 'leave') {
            return [...$detail, ...$this->leaveApplications->reviewDetail($actor, $id)];
        }
        if ($category === 'tcr') {
            $detail['stage'] = 1;
            $detail['assigned_to_user_id'] = null;
            $report = DB::table('daily_tcr_reports')->where('id', $id)->first([
                'work_date', 'work_timezone', 'version', 'status', 'revision_reason', 'submitted_at_utc', 'approved_at_utc',
            ]);
            abort_if($report === null, 404);
            $report->total_minutes = (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $id)->sum('duration_minutes');
            $report->entries = DB::table('tcr_entries as entries')
                ->leftJoin('projects', 'projects.id', '=', 'entries.project_id')
                ->leftJoin('project_tasks as tasks', 'tasks.id', '=', 'entries.project_task_id')
                ->where('entries.daily_tcr_report_id', $id)->orderBy('entries.entry_number')
                ->get(['entries.id', 'entries.entry_number', 'entries.project_id', 'projects.name as project_name',
                    'entries.project_task_id', 'tasks.title as task_title', 'entries.work_description',
                    'entries.work_completed', 'entries.duration_minutes', 'entries.additional_allocation', 'entries.remarks'])
                ->all();
            $detail['request'] = $report;
            $detail['history'] = DB::table('tcr_approvals')->where('daily_tcr_report_id', $id)
                ->orderBy('decision_number')->get(['reviewed_by_user_id', 'decision_number', 'decision', 'reason',
                    'reported_minutes_before', 'reported_minutes_after', 'decided_at_utc'])->all();

            return $detail;
        }

        if ($category !== 'attendance_correction') {
            $type = match ($category) {
                'wfh' => 'employee_wfh',
                'official_duty' => 'official_duty',
                'overtime' => 'overtime_request',
                'incentive' => 'incentive_request',
                'finance_expense' => 'project_expense',
                'finance_invoice' => 'project_invoice',
                'finance_revenue' => 'project_revenue',
                default => abort(404),
            };
            $approval = DB::table('approval_records')->where('request_type', $type)
                ->where('request_id', $id)->orderByDesc('step_number')->first();
            $detail['stage'] = $approval?->step_number === null ? null : (int) $approval->step_number;
            $detail['assigned_to_user_id'] = $approval?->assigned_to_user_id === null ? null : (int) $approval->assigned_to_user_id;
            $detail['history'] = DB::table('approval_records as approvals')
                ->join('approval_record_history as history', 'history.approval_record_id', '=', 'approvals.id')
                ->where('approvals.request_type', $type)->where('approvals.request_id', $id)
                ->orderBy('approvals.step_number')->orderBy('history.event_number')
                ->get(['approvals.step_number', 'history.event_type', 'history.to_decision', 'history.reason', 'history.occurred_at_utc'])
                ->all();
            if ($category === 'official_duty') {
                $detail['audit_history'] = DB::table('audit_logs')->where('entity_type', 'official_duty_request')
                    ->where('entity_id', $id)->orderBy('occurred_at_utc')
                    ->get(['action', 'before_state', 'after_state', 'occurred_at_utc'])->all();
            }
        } else {
            $detail['stage'] = 1;
            $detail['assigned_to_user_id'] = null;
            $detail['history'] = DB::table('audit_logs')->where('entity_type', 'attendance_correction_request')
                ->where('entity_id', $id)->where('action', 'like', 'attendance.correction.%')
                ->orderBy('occurred_at_utc')->get(['action', 'occurred_at_utc'])->all();
        }

        $detail['request'] = match ($category) {
            'wfh' => EmployeeWfhRequest::query()->whereKey($id)->firstOrFail()
                ->only(['period_type', 'starts_at_utc', 'ends_at_utc', 'work_timezone', 'reason', 'decision_reason']),
            'official_duty' => $this->officialDutyRequestDetail($id),
            'overtime' => OvertimeRequest::query()->whereKey($id)->firstOrFail()
                ->only(['work_date', 'requested_minutes', 'eligible_minutes', 'approved_minutes', 'reason']),
            'attendance_correction' => AttendanceCorrectionRequest::query()->whereKey($id)->firstOrFail()
                ->only(['attendance_day_id', 'attendance_session_id', 'boundary', 'action', 'original_at_utc', 'proposed_at_utc', 'reason', 'resolution_note']),
            'incentive' => $this->compensation->incentive($id),
            'finance_expense' => DB::table('project_expenses')->where('id', $id)->first([
                'project_id', 'expense_category_id', 'vendor_id', 'description', 'vendor_invoice_number', 'expense_date', 'amount', 'currency', 'approval_status',
            ]),
            'finance_invoice' => DB::table('project_invoices')->where('id', $id)->first([
                'project_id', 'invoice_number', 'issued_on', 'due_on', 'amount_before_tax', 'tax_amount', 'currency', 'status',
            ]),
            'finance_revenue' => DB::table('project_revenue_records')->where('id', $id)->first([
                'project_id', 'revenue_type', 'financial_bucket', 'amount_direction', 'amount', 'currency', 'recognized_on', 'reference', 'description', 'status', 'reverses_revenue_record_id',
            ]),
        };

        return $detail;
    }

    private function officialDutyRequestDetail(int $id): array
    {
        $request = DB::table('official_duty_requests')->where('id', $id)->first([
            'id', 'employee_id', 'period_type', 'duty_date', 'work_timezone', 'purpose', 'work_description',
            'supporting_document_id', 'origin', 'field_access_approved', 'status', 'decision_reason',
        ]);
        abort_if($request === null, 404);

        $requestData = (array) $request;
        $requestData['intervals'] = DB::table('official_duty_intervals')
            ->where('official_duty_request_id', $id)->where('employee_id', $request->employee_id)
            ->orderBy('starts_at_utc')->get([
                'id', 'starts_at_utc', 'ends_at_utc', 'visit_location', 'work_description',
            ])->map(static fn (object $interval): array => (array) $interval)->all();

        return $requestData;
    }

    public function decide(User $actor, string $category, int $id, string $decision, ?string $reason,
        ?int $approvedMinutes, array $entryAdjustments = [], bool $fieldAccess = false): array
    {
        abort_unless($this->scopedQuery($actor)->where('category', $category)->where('request_id', $id)
            ->where('status', 'pending')->exists(), 404);

        if ($category === 'tcr') {
            return $this->tcr->review($actor, $id, $decision, $reason, $entryAdjustments);
        }
        if ($category === 'leave') {
            return $this->leaveApplications->decide($actor, $id, $decision, (string) $reason);
        }

        if ($decision === 'rejected' && trim((string) $reason) === '') {
            throw new ConflictHttpException('A rejection reason is required.');
        }
        if ($category === 'incentive') {
            return $this->compensation->decideIncentive($actor, $id, $decision, (string) $reason);
        }
        if (in_array($category, ['document_verification', 'performance_review', 'salary_adjustment'], true)) {
            $this->decideCompletedCategory($actor, $category, $id, $decision, (string) $reason);

            return $this->detail($actor, $category, $id);
        }

        match ($category) {
            'wfh' => $decision === 'approved'
                ? $this->wfh->approve($actor, $id, $reason)
                : $this->wfh->reject($actor, $id, (string) $reason),
            'official_duty' => $this->officialDuty->decide($actor, $id, $decision, $reason, $fieldAccess),
            'overtime' => $this->overtime->decide($actor, $id, $decision, $approvedMinutes, $reason),
            'attendance_correction' => $this->corrections->review($actor, $id, $decision, $reason),
            'finance_expense', 'finance_invoice', 'finance_revenue' => $this->finance->decideApproval($actor, $category, $id, $decision, (string) $reason),
            default => abort(404),
        };

        return $this->detail($actor, $category, $id);
    }

    /**
     * Decide flow for the three completed categories, consistent with
     * the other categories: the scoped-pending check in decide() has
     * already enforced hierarchy scope + self-approval denial (own
     * requests never enter the scoped query); here the row is locked,
     * its pending state re-verified, the decision written and audited.
     * Salary adjustment approval records the decision only — applying
     * it to payroll waits for Director Sir's payroll rules.
     */
    private function decideCompletedCategory(User $actor, string $category, int $id, string $decision, string $reason): void
    {
        $now = CarbonImmutable::now('UTC');
        DB::transaction(function () use ($actor, $category, $id, $decision, $reason, $now): void {
            if ($category === 'document_verification') {
                $row = DB::table('employee_documents')->where('id', $id)->lockForUpdate()->first();
                abort_if($row === null, 404);
                abort_unless($row->verification_status === 'pending', 409, 'This document has already been reviewed.');
                $status = $decision === 'approved' ? 'verified' : 'rejected';
                DB::table('employee_documents')->where('id', $id)->update([
                    'verification_status' => $status,
                    'reviewed_by_user_id' => $actor->getKey(),
                    'reviewed_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'review_notes' => $reason,
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                $this->audit->record($actor, 'employee_document.'.$status, 'employee_document', $id,
                    ['verification_status' => 'pending'],
                    ['verification_status' => $status, 'employee_id' => (int) $row->employee_id,
                        'document_type' => $row->document_type, 'via' => 'approval_centre', 'reason' => $reason]);
            } elseif ($category === 'performance_review') {
                $row = DB::table('performance_reviews')->where('id', $id)->lockForUpdate()->first();
                abort_if($row === null, 404);
                abort_unless(in_array($row->status, ['submitted', 'pending_approval'], true), 409, 'This performance review is not awaiting approval.');
                DB::table('performance_reviews')->where('id', $id)->update([
                    'status' => $decision,
                    'reviewed_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                $this->audit->record($actor, 'performance_review.'.$decision, 'performance_review', $id,
                    ['status' => $row->status],
                    ['status' => $decision, 'employee_id' => (int) $row->employee_id,
                        'via' => 'approval_centre', 'reason' => $reason]);
            } else {
                $row = DB::table('salary_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
                abort_if($row === null, 404);
                abort_unless(in_array($row->status, ['submitted', 'hr_review', 'pending_approval'], true), 409, 'This salary adjustment is not awaiting approval.');
                DB::table('salary_adjustment_requests')->where('id', $id)->update([
                    'status' => $decision,
                    'reviewed_by_user_id' => $actor->getKey(),
                    'approved_by_user_id' => $decision === 'approved' ? $actor->getKey() : null,
                    'reviewed_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'decided_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'decision_reason' => $reason,
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                $this->audit->record($actor, 'salary_adjustment.'.$decision, 'salary_adjustment_request', $id,
                    ['status' => $row->status],
                    ['status' => $decision, 'employee_id' => (int) $row->employee_id,
                        'adjustment_type' => $row->adjustment_type, 'via' => 'approval_centre', 'reason' => $reason]);
            }
        }, 3);
    }

    private function scopedQuery(User $actor): Builder
    {
        abort_unless($actor->account_status === 'active' && ! $actor->trashed(), 403);
        $queries = [];
        if ($this->scope->hasPermission($actor, 'wfh.requests.decide') || $this->scope->hasPermission($actor, 'wfh.requests.decide.all')) {
            $employees = $this->scope->hasPermission($actor, 'wfh.requests.decide.all')
                ? $this->scope->employees($actor, 'wfh.requests.decide.all', ['organization'])->select('employees.id')
                : $this->scope->employees($actor, 'wfh.requests.decide', ['direct_reports'])->select('employees.id');
            $queries[] = DB::table('employee_wfh_requests')->whereIn('employee_id', $employees)
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'employee_wfh')->whereColumn('request_id', 'employee_wfh_requests.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'wfh' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, status, requested_at_utc AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'official-duty.requests.decide') || $this->scope->hasPermission($actor, 'official-duty.requests.decide.all')) {
            // reviewableEmployees returns organisation scope for .all holders.
            $employees = $this->officialDuty->reviewableEmployees($actor)->select('employees.id');
            $queries[] = DB::table('official_duty_requests as duty')->whereIn('duty.employee_id', $employees)
                ->where('duty.requested_by_user_id', '!=', $actor->getKey())
                ->where('duty.employee_user_id', '!=', $actor->getKey())
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'official_duty')->whereColumn('request_id', 'duty.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'official_duty' AS category, duty.id AS request_id, duty.employee_id, NULL AS project_id, duty.requested_by_user_id, duty.status, duty.requested_at_utc AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'overtime.requests.review.direct') || $this->scope->hasPermission($actor, 'overtime.requests.review.team') || $this->scope->hasPermission($actor, 'overtime.requests.review.all')) {
            $direct = $this->scope->employees($actor, 'overtime.requests.review.direct', ['direct_reports', 'indirect_reports'])->select('employees.id');
            $team = $this->scope->employees($actor, 'overtime.requests.review.team', ['shared_teams'])->select('employees.id');
            $all = $this->scope->employees($actor, 'overtime.requests.review.all', ['organization'])->select('employees.id');
            $queries[] = DB::table('overtime_requests')->where('requested_by_user_id', '!=', $actor->getKey())
                ->where(fn (Builder $query) => $query->whereIn('employee_id', $direct)->orWhereIn('employee_id', $team)->orWhereIn('employee_id', $all))
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('approval_records')
                    ->where('request_type', 'overtime_request')->whereColumn('request_id', 'overtime_requests.id')
                    ->where(fn (Builder $assignee) => $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey())))
                ->selectRaw("'overtime' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, CASE WHEN status = 'submitted' THEN 'pending' ELSE status END AS status, created_at AS submitted_at_utc");
        }
        if ($this->hasCorrectionPermission($actor)) {
            $employees = $this->attendance->reviewableEmployees($actor)->select('employees.id');
            $queries[] = DB::table('attendance_correction_requests')->whereIn('employee_id', $employees)
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->selectRaw("'attendance_correction' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, status, created_at AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'finance.approvals.review')) {
            $projects = $this->financeAuthorization->visibleProjects($actor, 'finance.approvals.review')->select('projects.id');
            $canReviewShared = $this->scope->hasPermission($actor, 'finance.organization.manage');
            $financialQueue = function (string $table, string $requestType, string $category, string $requesterColumn, string $statusColumn, string $pendingStatus) use ($actor, $projects, $canReviewShared): Builder {
                return DB::table($table.' as source')
                    ->where('source.'.$requesterColumn, '!=', $actor->getKey())
                    ->where(function (Builder $scope) use ($projects, $canReviewShared): void {
                        $scope->whereIn('source.project_id', $projects);
                        if ($canReviewShared) {
                            $scope->orWhereNull('source.project_id');
                        }
                    })
                    ->whereExists(fn (Builder $approval) => $approval->selectRaw('1')->from('approval_records')
                        ->where('approval_records.request_type', $requestType)
                        ->whereColumn('approval_records.request_id', 'source.id')
                        ->whereIn('approval_records.decision', ['pending', 'approved', 'rejected'])
                        ->where(fn (Builder $assigned) => $assigned->whereNull('approval_records.assigned_to_user_id')
                            ->orWhere('approval_records.assigned_to_user_id', $actor->getKey())))
                    ->selectRaw("'{$category}' AS category, source.id AS request_id, NULL AS employee_id, source.project_id, source.{$requesterColumn} AS requested_by_user_id, CASE WHEN source.{$statusColumn} = '{$pendingStatus}' THEN 'pending' WHEN source.{$statusColumn} = 'issued' THEN 'approved' ELSE source.{$statusColumn} END AS status, source.created_at AS submitted_at_utc");
            };
            $queries[] = $financialQueue('project_expenses', 'project_expense', 'finance_expense', 'requested_by_user_id', 'approval_status', 'pending');
            $queries[] = $financialQueue('project_invoices', 'project_invoice', 'finance_invoice', 'created_by_user_id', 'status', 'pending_approval');
            $queries[] = $financialQueue('project_revenue_records', 'project_revenue', 'finance_revenue', 'recorded_by_user_id', 'status', 'pending');
        }
        $tcrScopes = [];
        if ($this->scope->hasPermission($actor, 'tcr.review.direct')) {
            $tcrScopes[] = $this->scope->employees($actor, 'tcr.review.direct', ['direct_reports', 'indirect_reports'])->select('employees.id');
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.team')) {
            $tcrScopes[] = $this->scope->employees($actor, 'tcr.review.team', ['shared_teams'])->select('employees.id');
        }
        if ($this->scope->hasPermission($actor, 'tcr.review.all')) {
            $tcrScopes[] = $this->scope->employees($actor, 'tcr.review.all', ['organization'])->select('employees.id');
        }
        if ($tcrScopes !== []) {
            $queries[] = DB::table('daily_tcr_reports')->whereIn('status', [
                'submitted', 'pending_review', 'clarification_requested', 'approved', 'rejected', 'locked',
            ])
                ->whereNotNull('submitted_by_user_id')->where('submitted_by_user_id', '!=', $actor->getKey())
                ->where(function (Builder $query) use ($tcrScopes): void {
                    foreach ($tcrScopes as $index => $employeeScope) {
                        $method = $index === 0 ? 'whereIn' : 'orWhereIn';
                        $query->{$method}('employee_id', $employeeScope);
                    }
                })->selectRaw("'tcr' AS category, id AS request_id, employee_id, NULL AS project_id, submitted_by_user_id AS requested_by_user_id, CASE WHEN status IN ('submitted','pending_review') THEN 'pending' ELSE status END AS status, submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'incentives.review')) {
            $queries[] = DB::table('incentive_requests')->where('status', 'submitted')
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->selectRaw("'incentive' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, 'pending' AS status, created_at AS submitted_at_utc");
        }
        if ($this->scope->hasPermission($actor, 'incentives.approve')) {
            $queries[] = DB::table('incentive_requests')->where('status', 'pending_authorized_approval')
                ->where('requested_by_user_id', '!=', $actor->getKey())
                ->where('reviewed_by_user_id', '!=', $actor->getKey())
                ->selectRaw("'incentive' AS category, id AS request_id, employee_id, NULL AS project_id, requested_by_user_id, 'pending' AS status, created_at AS submitted_at_utc");
        }
        $leaveScope = $this->scope->hasPermission($actor, 'leave.applications.review.all')
            ? $this->scope->employees($actor, 'leave.applications.review.all', ['organization'])->select('employees.id')
            : ($this->scope->hasPermission($actor, 'leave.applications.review.direct')
                ? $this->scope->employees($actor, 'leave.applications.review.direct', ['direct_reports'])->select('employees.id') : null);
        if ($leaveScope !== null) {
            $queries[] = DB::table('leave_applications as applications')
                ->join('employees as leave_employees', 'leave_employees.id', '=', 'applications.employee_id')
                ->whereIn('applications.employee_id', $leaveScope)
                ->where('leave_employees.user_id', '!=', $actor->getKey())
                ->whereIn('applications.status', ['pending', 'approved'])
                ->whereExists(function (Builder $query) use ($actor): void {
                    $query->selectRaw('1')->from('approval_records')
                        ->whereIn('request_type', ['leave_application', 'leave_cancellation'])
                        ->whereColumn('request_id', 'applications.id')->where('decision', 'pending')
                        ->where(function (Builder $assignee) use ($actor): void {
                            $assignee->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->getKey());
                            if (app(EmployeeScopedAuthorization::class)->hasPermission($actor, 'leave.applications.review.all')) {
                                $assignee->orWhereNotNull('assigned_to_user_id');
                            }
                        });
                })
                ->selectRaw("'leave' AS category, applications.id AS request_id, applications.employee_id, NULL AS project_id, leave_employees.user_id AS requested_by_user_id, 'pending' AS status, applications.submitted_at_utc");
        }
        // Document verification (Admin/HR, org-wide). Salary-evidence
        // document types stay hidden unless the actor also holds the
        // salary-documents permission — same guard as the dedicated
        // document review queue/policy. Own documents and documents the
        // actor uploaded never enter their queue (self-approval denied).
        if ($this->scope->hasPermission($actor, 'employees.documents.review.all')) {
            $employees = $this->scope->employees($actor, 'employees.documents.review.all', ['organization'])->select('employees.id');
            $salaryTypes = config('employee-documents.salary_evidence_types', []);
            $canSeeSalaryDocs = $this->scope->hasPermission($actor, 'employees.documents.salary.manage');
            $actorEmployeeId = $this->scope->activeEmployeeId($actor);
            $queries[] = DB::table('employee_documents as documents')
                ->join('employees as doc_employees', 'doc_employees.id', '=', 'documents.employee_id')
                ->whereIn('documents.employee_id', $employees)
                ->where('doc_employees.user_id', '!=', $actor->getKey())
                ->where(fn (Builder $query) => $query->whereNull('documents.uploaded_by_user_id')
                    ->orWhere('documents.uploaded_by_user_id', '!=', $actor->getKey()))
                ->when($actorEmployeeId !== null, fn (Builder $query) => $query->where('documents.employee_id', '!=', $actorEmployeeId))
                ->when(! $canSeeSalaryDocs && is_array($salaryTypes) && $salaryTypes !== [],
                    fn (Builder $query) => $query->whereNotIn('documents.document_type', $salaryTypes))
                ->selectRaw("'document_verification' AS category, documents.id AS request_id, documents.employee_id, NULL AS project_id, documents.uploaded_by_user_id AS requested_by_user_id, CASE WHEN documents.verification_status = 'pending' THEN 'pending' WHEN documents.verification_status = 'verified' THEN 'approved' ELSE documents.verification_status END AS status, documents.uploaded_at_utc AS submitted_at_utc");
        }
        // Performance reviews: Admin/HR org-wide, Manager/TL their teams.
        // The reviewer and the reviewed employee can never decide it.
        $performanceScopes = [];
        if ($this->scope->hasPermission($actor, 'performance.review.all')) {
            $performanceScopes[] = $this->scope->employees($actor, 'performance.review.all', ['organization'])->select('employees.id');
        }
        if ($this->scope->hasPermission($actor, 'performance.review.team')) {
            $performanceScopes[] = $this->scope->employees($actor, 'performance.review.team', ['shared_teams'])->select('employees.id');
        }
        if ($performanceScopes !== []) {
            $actorEmployeeId = $this->scope->activeEmployeeId($actor);
            $queries[] = DB::table('performance_reviews as reviews')
                ->join('employees as review_employees', 'review_employees.id', '=', 'reviews.employee_id')
                ->whereIn('reviews.status', ['submitted', 'pending_approval', 'approved', 'rejected'])
                ->where('review_employees.user_id', '!=', $actor->getKey())
                ->when($actorEmployeeId !== null, fn (Builder $query) => $query
                    ->where('reviews.employee_id', '!=', $actorEmployeeId)
                    ->where('reviews.reviewer_employee_id', '!=', $actorEmployeeId))
                ->where(function (Builder $query) use ($performanceScopes): void {
                    foreach ($performanceScopes as $index => $employeeScope) {
                        $method = $index === 0 ? 'whereIn' : 'orWhereIn';
                        $query->{$method}('reviews.employee_id', $employeeScope);
                    }
                })
                ->selectRaw("'performance_review' AS category, reviews.id AS request_id, reviews.employee_id, NULL AS project_id, NULL AS requested_by_user_id, CASE WHEN reviews.status IN ('submitted','pending_approval') THEN 'pending' ELSE reviews.status END AS status, reviews.created_at AS submitted_at_utc");
        }
        // Salary adjustments (Admin/HR with salary management, org-wide).
        // Requester and the employee concerned can never decide it.
        if ($this->scope->hasPermission($actor, 'salary.records.manage')) {
            $employees = $this->scope->employees($actor, 'salary.records.manage', ['organization'])->select('employees.id');
            $actorEmployeeId = $this->scope->activeEmployeeId($actor);
            $queries[] = DB::table('salary_adjustment_requests as adjustments')
                ->join('employees as adjustment_employees', 'adjustment_employees.id', '=', 'adjustments.employee_id')
                ->whereIn('adjustments.employee_id', $employees)
                ->whereIn('adjustments.status', ['submitted', 'hr_review', 'pending_approval', 'approved', 'rejected'])
                ->where('adjustments.requested_by_user_id', '!=', $actor->getKey())
                ->where('adjustment_employees.user_id', '!=', $actor->getKey())
                ->when($actorEmployeeId !== null, fn (Builder $query) => $query->where('adjustments.employee_id', '!=', $actorEmployeeId))
                ->selectRaw("'salary_adjustment' AS category, adjustments.id AS request_id, adjustments.employee_id, NULL AS project_id, adjustments.requested_by_user_id, CASE WHEN adjustments.status IN ('submitted','hr_review','pending_approval') THEN 'pending' ELSE adjustments.status END AS status, adjustments.created_at AS submitted_at_utc");
        }
        abort_if($queries === [], 403);

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return DB::query()->fromSub($union, 'approvals');
    }

    private function hasCorrectionPermission(User $actor): bool
    {
        foreach (['all', 'department', 'team'] as $scope) {
            if ($this->scope->hasPermission($actor, 'attendance.corrections.review.'.$scope)) {
                return true;
            }
        }

        return false;
    }

    private function payload(object $row): array
    {
        $slaHours = $this->policies->approvalsSlaHours();
        $submittedAt = $row->submitted_at_utc === null ? null : CarbonImmutable::parse((string) $row->submitted_at_utc, 'UTC');
        $ageHours = $submittedAt === null ? null : round($submittedAt->diffInMinutes(CarbonImmutable::now('UTC')) / 60, 2);

        return ['category' => $row->category, 'request_id' => (int) $row->request_id,
            'employee_id' => $row->employee_id === null ? null : (int) $row->employee_id,
            'project_id' => $row->project_id === null ? null : (int) $row->project_id,
            'status' => $row->status, 'submitted_at_utc' => $row->submitted_at_utc,
            'age_hours' => $ageHours,
            // Overdue flag only; SLA disabled (0) flags nothing.
            'is_overdue' => $slaHours > 0 && $row->status === 'pending'
                && $submittedAt !== null
                && $submittedAt->lessThan(CarbonImmutable::now('UTC')->subHours($slaHours))];
    }
}
