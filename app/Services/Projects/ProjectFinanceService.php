<?php

namespace App\Services\Projects;

use App\Support\RequestMemo;

use App\Models\Project;
use App\Models\ProjectExpense;
use App\Models\ProjectInvoice;
use App\Models\ProjectInvoicePayment;
use App\Models\ProjectRevenueRecord;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProjectFinanceService
{
    public function __construct(
        private readonly ProjectFinanceAuthorization $authorization,
        private readonly OrganizationAudit $audit,
        private readonly NotificationPublisher $notifications,
    ) {}

    /** @return array<string, mixed> */
    public function report(User $actor, Project $project, ?string $from = null, ?string $to = null): array
    {
        $this->authorization->assertProject($actor, (int) $project->getKey());
        $projectId = (int) $project->getKey();
        $currency = (string) $project->currency;
        $contractValue = $project->contract_value === null ? '0.00' : FinancialDecimal::amount((string) $project->contract_value, true);

        $revenue = $this->earnedRevenueByProjects([$projectId], $from, $to)[$projectId] ?? ['amount' => '0.00', 'unknown_adjustments' => 0];
        $earnedRevenue = $revenue['amount'];
        $unknownAdjustments = $revenue['unknown_adjustments'];
        $invoicedRevenue = $this->invoicedRevenueByProjects([$projectId], $from, $to)[$projectId] ?? '0.00';
        $cashReceived = $this->cashReceivedByProjects([$projectId], $from, $to)[$projectId] ?? '0.00';
        $expenses = $this->expenseTotalsByProjects([$projectId], $from, $to)[$projectId];
        $fixedExpenses = $expenses['fixed'];
        $vendorExpenses = $expenses['vendor'];
        $otherExpenses = $expenses['other'];

        $expenseAllocationIncompleteCount = $this->incompleteSharedExpenseCount($project, $from, $to);
        [$employeeCost, $unallocatedTcrEntries] = $this->employeeCosts($project, $from, $to);
        $budget = $project->approved_budget === null ? null : FinancialDecimal::amount((string) $project->approved_budget, true);
        $summary = $this->financialSummary($earnedRevenue, $employeeCost, $fixedExpenses, $vendorExpenses, $otherExpenses, $budget);

        $report = [
            'project' => ['id' => (int) $project->getKey(), 'code' => $project->project_code, 'name' => $project->name],
            'period' => ['from' => $from, 'to' => $to],
            'currency' => $currency,
            'contract_value' => $contractValue,
            'approved_budget' => $budget,
            'work_completed_percent' => max(0, min(100, (int) ($project->completion_percent ?? 0))),
            'earned_revenue' => $earnedRevenue,
            'invoiced_revenue' => FinancialDecimal::amount((string) $invoicedRevenue, true),
            'cash_received' => FinancialDecimal::amount((string) $cashReceived, true),
            'employee_cost' => $employeeCost,
            'fixed_expenses' => $fixedExpenses,
            'vendor_expenses' => $vendorExpenses,
            'other_expenses' => $otherExpenses,
            'total_project_cost' => $summary['total_project_cost'],
            'profit' => $summary['profit'],
            'profit_margin_percent' => $summary['profit_margin_percent'],
            'profit_margin_status' => bccomp($earnedRevenue, '0', 2) === 0 ? 'not_applicable_zero_earned_revenue' : 'available',
            'outstanding_receivables' => $this->outstandingReceivablesByProjects([$projectId], $from, $to)[$projectId] ?? '0.00',
            'receivables_aging' => $this->receivablesAging($project, $from, $to),
            'budget_utilization_percent' => $summary['budget_utilization_percent'],
            'budget_utilization_status' => $summary['budget_utilization_status'],
            'over_budget' => $summary['over_budget'],
            'costing_complete' => $unallocatedTcrEntries === 0,
            'unallocated_approved_tcr_entries' => $unallocatedTcrEntries,
            'expense_allocations_complete' => $expenseAllocationIncompleteCount === 0,
            'unreconciled_shared_expenses' => $expenseAllocationIncompleteCount,
            'revenue_complete' => $unknownAdjustments === 0,
            'unclassified_legacy_adjustments' => $unknownAdjustments,
            'employee_cost_details_available' => $this->authorization->canViewSalaryCosts($actor),
        ];

        return $report;
    }

    /**
     * Build organization-level finance rows with bounded aggregate queries.
     * The shared financialSummary() and earnedRevenue() methods keep this report
     * aligned with the individual Section 9 project report.
     *
     * @param list<Project> $projects
     * @return list<array<string, mixed>>
     */
    public function organizationDashboardRows(User $actor, array $projects, ?string $from, ?string $to): array
    {
        $this->authorization->assertCanViewOrganization($actor);
        if ($projects === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(static fn (Project $project): int => (int) $project->getKey(), $projects)));
        $revenueByProject = $this->earnedRevenueByProjects($ids, $from, $to);

        $invoicedByProject = $this->invoicedRevenueByProjects($ids, $from, $to);
        $cashByProject = $this->cashReceivedByProjects($ids, $from, $to);

        $expenseByProject = $this->expenseTotalsByProjects($ids, $from, $to);

        $employeeCostByProject = $this->employeeCostAllocationQuery($ids, $from, $to)
            ->select('allocations.project_id')->selectRaw('COALESCE(SUM(allocations.allocated_cost), 0) AS total')
            ->groupBy('allocations.project_id')->get()->mapWithKeys(fn ($row) => [(int) $row->project_id => (string) $row->total])->all();

        $receivablesByProject = $this->outstandingReceivablesByProjects($ids, $from, $to);
        $vendorPaymentsByProject = $this->vendorPaymentsByProjects($ids, $from, $to);

        $rows = [];
        foreach ($projects as $project) {
            $id = (int) $project->getKey();
            $revenue = $revenueByProject[$id] ?? ['amount' => '0.00', 'unknown_adjustments' => 0];
            $employeeCost = FinancialDecimal::amount($employeeCostByProject[$id] ?? '0.00', true);
            $expenses = $expenseByProject[$id] ?? ['fixed' => '0.00', 'vendor' => '0.00', 'other' => '0.00'];
            $fixed = FinancialDecimal::amount($expenses['fixed'], true);
            $vendor = FinancialDecimal::amount($expenses['vendor'], true);
            $other = FinancialDecimal::amount($expenses['other'], true);
            $budget = $project->approved_budget === null ? null : FinancialDecimal::amount((string) $project->approved_budget, true);
            $summary = $this->financialSummary($revenue['amount'], $employeeCost, $fixed, $vendor, $other, $budget);
            $rows[] = [
                'project' => ['id' => $id, 'code' => (string) $project->project_code, 'name' => (string) $project->name,
                    'client_or_partner' => $project->client_or_partner, 'status' => (string) $project->status,
                    'ends_on' => $project->ends_on],
                'period' => ['from' => $from, 'to' => $to], 'currency' => (string) $project->currency,
                'earned_revenue' => $revenue['amount'],
                'invoiced_revenue' => FinancialDecimal::amount($invoicedByProject[$id] ?? '0.00', true),
                'cash_received' => FinancialDecimal::amount($cashByProject[$id] ?? '0.00', true),
                'employee_cost' => $employeeCost, 'fixed_expenses' => $fixed, 'vendor_expenses' => $vendor,
                'vendor_payments' => FinancialDecimal::amount($vendorPaymentsByProject[$id] ?? '0.00', true),
                'other_expenses' => $other, 'total_project_cost' => $summary['total_project_cost'], 'profit' => $summary['profit'],
                'approved_budget' => $budget, 'work_completed_percent' => max(0, min(100, (int) ($project->completion_percent ?? 0))),
                'outstanding_receivables' => FinancialDecimal::amount($receivablesByProject[$id] ?? '0.00', true),
                'budget_utilization_percent' => $summary['budget_utilization_percent'],
                'budget_utilization_status' => $summary['budget_utilization_status'], 'over_budget' => $summary['over_budget'],
                'revenue_complete' => $revenue['unknown_adjustments'] === 0,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function organizationReport(User $actor, array $filters): array
    {
        $this->authorization->assertCanViewOrganization($actor);
        $page = Project::query()->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderBy('project_code')->paginate((int) ($filters['per_page'] ?? 20));

        return ['data' => $page->getCollection()->map(fn (Project $project): array => $this->report($actor, $project, $filters['from'] ?? null, $filters['to'] ?? null))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    /** @param iterable<object> $rows @return array{amount: string, unknown_adjustments: int} */
    private function earnedRevenue(iterable $rows): array
    {
        $earned = '0.00';
        $unknownAdjustments = 0;
        foreach ($rows as $row) {
            if ($row->revenue_type === 'earned') {
                $earned = FinancialDecimal::add($earned, (string) $row->amount);

                continue;
            }
            if ($row->revenue_type !== 'adjustment') {
                continue;
            }
            if ($row->amount_direction === 'legacy_unknown' || $row->financial_bucket === null) {
                $unknownAdjustments++;

                continue;
            }
            if ($row->financial_bucket === 'earned') {
                $delta = (string) $row->amount;
                $earned = $row->amount_direction === 'debit'
                    ? FinancialDecimal::subtract($earned, $delta)
                    : FinancialDecimal::add($earned, $delta);
            }
        }

        return ['amount' => FinancialDecimal::amount($earned, true), 'unknown_adjustments' => $unknownAdjustments];
    }

    /** @param list<int> $projectIds @return array<int,array{amount:string,unknown_adjustments:int}> */
    private function earnedRevenueByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        if ($projectIds === []) {
            return [];
        }

        $records = DB::table('project_revenue_records')->whereIn('project_id', $projectIds)->where('status', 'approved')
            ->whereIn('revenue_type', ['earned', 'adjustment'])
            ->when($from, fn (Builder $query) => $query->where('recognized_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('recognized_on', '<=', $to))
            ->get(['project_id', 'revenue_type', 'financial_bucket', 'amount_direction', 'amount']);
        $result = [];
        foreach ($records->groupBy('project_id') as $projectId => $rows) {
            $result[(int) $projectId] = $this->earnedRevenue($rows);
        }

        return $result;
    }

    /** @param list<int> $projectIds @return array<int,string> */
    private function invoicedRevenueByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        return $projectIds === [] ? [] : DB::table('project_invoices')->whereIn('project_id', $projectIds)
            ->whereIn('status', ['issued', 'partially_paid', 'paid', 'overdue'])
            ->when($from, fn (Builder $query) => $query->where('issued_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('issued_on', '<=', $to))
            ->select('project_id')->selectRaw('COALESCE(SUM(amount_before_tax + tax_amount), 0) AS total')
            ->groupBy('project_id')->get()->mapWithKeys(fn ($row) => [(int) $row->project_id => (string) $row->total])->all();
    }

    /** @param list<int> $projectIds @return array<int,string> */
    private function cashReceivedByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        return $projectIds === [] ? [] : DB::table('project_invoice_payments as payments')
            ->join('project_invoices as invoices', 'invoices.id', '=', 'payments.project_invoice_id')
            ->whereIn('invoices.project_id', $projectIds)
            ->when($from, fn (Builder $query) => $query->where('payments.paid_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('payments.paid_on', '<=', $to))
            ->select('invoices.project_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN payments.entry_type = 'reversal' THEN -payments.amount ELSE payments.amount END), 0) AS total")
            ->groupBy('invoices.project_id')->get()->mapWithKeys(fn ($row) => [(int) $row->project_id => (string) $row->total])->all();
    }

    /** @param list<int> $projectIds @return array<int,array{fixed:string,vendor:string,other:string}> */
    private function expenseTotalsByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        $totals = [];
        foreach ($projectIds as $projectId) {
            $totals[$projectId] = ['fixed' => '0.00', 'vendor' => '0.00', 'other' => '0.00'];
        }
        if ($projectIds === []) {
            return $totals;
        }

        $direct = DB::table('project_expenses as expenses')
            ->join('expense_categories as categories', 'categories.id', '=', 'expenses.expense_category_id')
            ->whereIn('expenses.project_id', $projectIds)->where('expenses.approval_status', 'approved')
            ->when($from, fn (Builder $query) => $query->where('expenses.expense_date', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('expenses.expense_date', '<=', $to))
            ->select('expenses.project_id')->addSelect('categories.cost_class')
            ->selectRaw('COALESCE(SUM(expenses.amount), 0) AS total')->groupBy('expenses.project_id', 'categories.cost_class')->get();
        foreach ($direct as $row) {
            $id = (int) $row->project_id;
            $this->addExpenseClass($row->cost_class, (string) $row->total,
                $totals[$id]['fixed'], $totals[$id]['vendor'], $totals[$id]['other']);
        }

        $allocated = DB::table('project_expense_allocations as allocations')
            ->join('project_expenses as expenses', 'expenses.id', '=', 'allocations.project_expense_id')
            ->join('expense_categories as categories', 'categories.id', '=', 'expenses.expense_category_id')
            ->whereIn('allocations.project_id', $projectIds)->whereNull('expenses.project_id')->where('expenses.approval_status', 'approved')
            ->when($from, fn (Builder $query) => $query->where('expenses.expense_date', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('expenses.expense_date', '<=', $to))
            ->select('allocations.project_id')->addSelect('categories.cost_class')
            ->selectRaw('COALESCE(SUM(allocations.allocated_amount), 0) AS total')
            ->groupBy('allocations.project_id', 'categories.cost_class')->get();
        foreach ($allocated as $row) {
            $id = (int) $row->project_id;
            $this->addExpenseClass($row->cost_class, (string) $row->total,
                $totals[$id]['fixed'], $totals[$id]['vendor'], $totals[$id]['other']);
        }

        return $totals;
    }

    /** @return array{total_project_cost: string, profit: string, profit_margin_percent: ?string, budget_utilization_percent: ?string, budget_utilization_status: string, over_budget: bool} */
    private function financialSummary(string $earned, string $employeeCost, string $fixed, string $vendor, string $other, ?string $budget): array
    {
        $totalCost = '0.00';
        foreach ([$employeeCost, $fixed, $vendor, $other] as $amount) {
            $totalCost = FinancialDecimal::add($totalCost, $amount);
        }
        $profit = FinancialDecimal::subtract($earned, $totalCost);
        $budgetStatus = $budget === null ? 'budget_not_configured'
            : (bccomp($budget, '0', 2) === 0 ? 'not_applicable_zero_budget' : 'available');

        return [
            'total_project_cost' => $totalCost,
            'profit' => $profit,
            'profit_margin_percent' => FinancialDecimal::percent($profit, $earned),
            'budget_utilization_percent' => $budgetStatus === 'available' ? FinancialDecimal::percent($totalCost, $budget) : null,
            'budget_utilization_status' => $budgetStatus,
            'over_budget' => $budget !== null && bccomp($totalCost, $budget, 2) > 0,
        ];
    }

    public function updateBudget(User $actor, Project $project, ?string $budget, string $reason, string|null|false $expectedRevenue = false): Project
    {
        abort_unless($this->authorization->has($actor, 'finance.revenue.manage'), 403);
        $this->authorization->assertProject($actor, (int) $project->getKey(), 'finance.revenue.manage');
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000, 422);
        $amount = $budget === null ? null : FinancialDecimal::amount($budget, true);
        $revenue = $expectedRevenue === false ? false : ($expectedRevenue === null ? null : FinancialDecimal::amount($expectedRevenue, true));

        return DB::transaction(function () use ($actor, $project, $amount, $revenue, $reason): Project {
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $before = [
                'approved_budget' => $locked->approved_budget,
                'expected_revenue' => $locked->expected_revenue,
                'currency' => $locked->currency,
            ];
            $locked->approved_budget = $amount;
            if ($revenue !== false) {
                $locked->expected_revenue = $revenue;
            }
            $locked->save();
            $this->audit->record($actor, 'finance.project_budget.updated', 'project', (int) $locked->getKey(),
                $before + ['reason' => trim($reason)],
                ['approved_budget' => $amount, 'expected_revenue' => $locked->expected_revenue, 'currency' => $locked->currency]);

            return $locked->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function submitRevenue(User $actor, Project $project, array $data): ProjectRevenueRecord
    {
        abort_unless($this->authorization->has($actor, 'finance.revenue.manage'), 403);
        $this->authorization->assertProject($actor, (int) $project->getKey(), 'finance.revenue.manage');
        $this->assertPeriodUnlocked((string) ($data['recognized_on'] ?? ''));
        $amount = FinancialDecimal::amount($data['amount'] ?? null);
        $type = (string) ($data['revenue_type'] ?? '');
        abort_unless(in_array($type, ['contract_value', 'earned', 'adjustment'], true), 422);
        $bucket = $type === 'adjustment' ? ($data['financial_bucket'] ?? null) : null;
        if ($type === 'adjustment') {
            abort_unless(in_array($bucket, ['contract', 'earned'], true), 422);
        }
        if ($type !== 'adjustment' && ($data['amount_direction'] ?? 'credit') !== 'credit') {
            abort(422);
        }
        $direction = $type === 'adjustment' ? (string) ($data['amount_direction'] ?? '') : 'credit';
        abort_unless(in_array($direction, ['credit', 'debit'], true), 422);

        return DB::transaction(function () use ($actor, $project, $data, $type, $bucket, $direction, $amount): ProjectRevenueRecord {
            $lockedProject = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $reversesId = isset($data['reverses_revenue_record_id']) ? (int) $data['reverses_revenue_record_id'] : null;
            if ($reversesId !== null) {
                $original = ProjectRevenueRecord::query()->whereKey($reversesId)->lockForUpdate()->firstOrFail();
                if ((int) $original->project_id !== (int) $lockedProject->getKey() || $original->status !== 'approved'
                    || DB::table('project_revenue_records')->where('reverses_revenue_record_id', $original->getKey())->exists()) {
                    throw new ConflictHttpException('Only an unreversed, approved revenue record for this project can be reversed.');
                }
                $originalBucket = $original->revenue_type === 'adjustment' ? $original->financial_bucket
                    : ($original->revenue_type === 'contract_value' ? 'contract' : 'earned');
                abort_unless($type === 'adjustment' && $bucket === $originalBucket
                    && bccomp($amount, (string) $original->amount, 2) === 0, 422);
                $direction = $original->amount_direction === 'debit' ? 'credit' : 'debit';
            }

            $record = ProjectRevenueRecord::query()->create([
                'project_id' => $lockedProject->getKey(), 'recorded_by_user_id' => $actor->getKey(), 'revenue_type' => $type,
                'amount' => $amount, 'currency' => $lockedProject->currency, 'recognized_on' => $data['recognized_on'],
                'reference' => $data['reference'] ?? null, 'description' => trim((string) ($data['description'] ?? '')),
                'status' => 'pending', 'financial_bucket' => $bucket, 'amount_direction' => $direction,
                'reverses_revenue_record_id' => $reversesId,
            ]);
            $this->createApproval($actor, 'project_revenue', (int) $record->getKey(), 'finance_revenue', (int) $lockedProject->getKey());
            $this->audit->record($actor, 'finance.revenue.submitted', 'project_revenue_record', (int) $record->getKey(), null,
                ['project_id' => (int) $lockedProject->getKey(), 'revenue_type' => $type, 'amount' => $amount, 'currency' => $lockedProject->currency]);

            return $record;
        }, 3);
    }

    public function reverseRevenueRecord(User $actor, Project $project, int $recordId, string $recognizedOn, string $reason): ProjectRevenueRecord
    {
        abort_unless($this->authorization->has($actor, 'finance.revenue.manage'), 403);
        $this->authorization->assertProject($actor, (int) $project->getKey(), 'finance.revenue.manage');
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 2000, 422);

        return DB::transaction(function () use ($actor, $project, $recordId, $recognizedOn, $reason): ProjectRevenueRecord {
            Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $original = ProjectRevenueRecord::query()->whereKey($recordId)->lockForUpdate()->firstOrFail();
            if ((int) $original->project_id !== (int) $project->getKey() || $original->status !== 'approved'
                || $original->amount_direction === 'legacy_unknown'
                || DB::table('project_revenue_records')->where('reverses_revenue_record_id', $recordId)->exists()) {
                throw new ConflictHttpException('Only a known, unreversed, approved record for this project can be reversed.');
            }
            $bucket = $original->revenue_type === 'adjustment' ? $original->financial_bucket
                : ($original->revenue_type === 'contract_value' ? 'contract' : 'earned');
            $direction = $original->amount_direction === 'debit' ? 'credit' : 'debit';
            $record = ProjectRevenueRecord::query()->create([
                'project_id' => $project->getKey(), 'recorded_by_user_id' => $actor->getKey(), 'revenue_type' => 'adjustment',
                'amount' => (string) $original->amount, 'currency' => $original->currency, 'recognized_on' => $recognizedOn,
                'reference' => null, 'description' => trim($reason), 'status' => 'pending', 'financial_bucket' => $bucket,
                'amount_direction' => $direction, 'reverses_revenue_record_id' => $recordId,
            ]);
            $this->createApproval($actor, 'project_revenue', (int) $record->getKey(), 'finance_revenue', (int) $project->getKey());
            $this->audit->record($actor, 'finance.revenue.reversal_submitted', 'project_revenue_record', (int) $record->getKey(),
                ['record_id' => $recordId, 'amount' => (string) $original->amount], ['reason' => trim($reason)]);

            return $record;
        }, 3);
    }

    public function storeExpenseDocument(User $actor, ProjectExpense $expense, UploadedFile $file): array
    {
        abort_unless($this->authorization->has($actor, 'finance.expenses.submit'), 403);

        $disk = 'local';
        $filename = Str::uuid()->toString().'.'.$file->extension();
        $storageKey = null;

        try {
            return DB::transaction(function () use ($actor, $expense, $file, $disk, $filename, &$storageKey): array {
                $locked = ProjectExpense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();
                if ($locked->project_id !== null) {
                    $this->authorization->assertProject($actor, (int) $locked->project_id, 'finance.expenses.submit');
                } else {
                    abort_unless($this->authorization->has($actor, 'finance.organization.manage'), 403);
                }
                abort_unless((int) $locked->requested_by_user_id === (int) $actor->getKey()
                    || $this->authorization->has($actor, 'finance.expenses.manage'), 403);
                if (! in_array($locked->approval_status, ['pending', 'approved'], true)) {
                    throw new ConflictHttpException('Documents cannot be added to a cancelled or rejected expense.');
                }

                $directory = 'project-finance/expenses/'.(int) $locked->getKey();
                $storageKey = $file->storeAs($directory, $filename, $disk);
                if (! is_string($storageKey)) {
                    throw new \RuntimeException('The private expense document could not be stored.');
                }
                $now = CarbonImmutable::now('UTC');
                $id = DB::table('project_expense_documents')->insertGetId([
                    'project_expense_id' => $locked->getKey(), 'uploaded_by_user_id' => $actor->getKey(),
                    'storage_disk' => $disk, 'storage_key' => $storageKey,
                    'original_filename' => mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename($file->getClientOriginalName())) ?: 'supporting-document', 0, 255),
                    'mime_type' => $file->getMimeType(), 'file_size_bytes' => $file->getSize(),
                    'file_sha256' => hash_file('sha256', $file->getRealPath()), 'status' => 'available',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit->record($actor, 'finance.expense.document_added', 'project_expense_document', $id,
                    null, ['project_expense_id' => (int) $locked->getKey(), 'sha256' => hash_file('sha256', $file->getRealPath())]);

                return ['id' => $id, 'original_filename' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                    'mime_type' => $file->getMimeType(), 'file_size_bytes' => $file->getSize(), 'status' => 'available'];
            }, 3);
        } catch (\Throwable $exception) {
            if (is_string($storageKey)) {
                Storage::disk($disk)->delete($storageKey);
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function submitInvoice(User $actor, Project $project, array $data): ProjectInvoice
    {
        abort_unless($this->authorization->has($actor, 'finance.invoices.manage'), 403);
        $this->authorization->assertProject($actor, (int) $project->getKey(), 'finance.invoices.manage');
        $this->assertPeriodUnlocked((string) ($data['issued_on'] ?? ''));
        $beforeTax = FinancialDecimal::amount($data['amount_before_tax'] ?? null);
        if (array_key_exists('tax_amount', $data) && $data['tax_amount'] !== null && $data['tax_amount'] !== '') {
            $tax = FinancialDecimal::amount($data['tax_amount'], true);
        } else {
            $rate = FinancialDecimal::amount((string) config('project_finance.default_tax_rate_percent', '18.00'), true);
            $tax = FinancialDecimal::round(FinancialDecimal::divide(FinancialDecimal::multiply($beforeTax, $rate, 6), '100', 6), 2);
        }
        abort_unless($project->currency === ($data['currency'] ?? $project->currency), 422);

        return DB::transaction(function () use ($actor, $project, $data, $beforeTax, $tax): ProjectInvoice {
            $lockedProject = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            try {
                $invoice = ProjectInvoice::query()->create([
                    'project_id' => $lockedProject->getKey(), 'created_by_user_id' => $actor->getKey(),
                    'invoice_number' => trim((string) $data['invoice_number']), 'issued_on' => $data['issued_on'],
                    'due_on' => $data['due_on'] ?? null, 'amount_before_tax' => $beforeTax, 'tax_amount' => $tax,
                    'currency' => $lockedProject->currency, 'status' => 'pending_approval', 'storage_key' => $data['storage_key'] ?? null,
                ]);
            } catch (QueryException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    throw new ConflictHttpException('That invoice number is already in use for this project.');
                }
                throw $exception;
            }
            $this->createApproval($actor, 'project_invoice', (int) $invoice->getKey(), 'finance_invoice', (int) $lockedProject->getKey());
            $this->audit->record($actor, 'finance.invoice.submitted', 'project_invoice', (int) $invoice->getKey(), null,
                ['project_id' => (int) $lockedProject->getKey(), 'invoice_number' => $invoice->invoice_number, 'amount_before_tax' => $beforeTax, 'tax_amount' => $tax]);

            return $invoice;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function recordPayment(User $actor, ProjectInvoice $invoice, array $data): ProjectInvoicePayment
    {
        abort_unless($this->authorization->has($actor, 'finance.revenue.manage'), 403);
        $this->authorization->assertProject($actor, (int) $invoice->project_id, 'finance.revenue.manage');
        $this->assertPeriodUnlocked((string) ($data['paid_on'] ?? ''));
        $amount = FinancialDecimal::amount($data['amount'] ?? null);
        $idempotencyKey = hash('sha256', (string) $data['idempotency_key']);

        return DB::transaction(function () use ($actor, $invoice, $data, $amount, $idempotencyKey): ProjectInvoicePayment {
            $project = Project::query()->whereKey($invoice->project_id)->lockForUpdate()->firstOrFail();
            $locked = ProjectInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            $existing = ProjectInvoicePayment::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ((int) $existing->project_invoice_id === (int) $locked->getKey()
                    && bccomp((string) $existing->amount, $amount, 2) === 0
                    && $existing->paid_on->toDateString() === $data['paid_on']) {
                    return $existing;
                }
                throw new ConflictHttpException('This payment idempotency key was already used for a different payment.');
            }
            if (! in_array($locked->status, ['issued', 'partially_paid', 'overdue'], true)) {
                throw new ConflictHttpException('Only issued invoices can receive payment records.');
            }

            $netReceived = $this->netInvoicePayments((int) $locked->getKey());
            $invoiceTotal = FinancialDecimal::add((string) $locked->amount_before_tax, (string) $locked->tax_amount);
            $outstanding = FinancialDecimal::subtract($invoiceTotal, $netReceived);
            if (bccomp($amount, $outstanding, 2) > 0) {
                throw ValidationException::withMessages(['amount' => 'Payment cannot exceed the invoice outstanding balance.']);
            }

            try {
                $payment = ProjectInvoicePayment::query()->create([
                    'project_invoice_id' => $locked->getKey(), 'recorded_by_user_id' => $actor->getKey(),
                    'paid_on' => $data['paid_on'], 'amount' => $amount, 'currency' => $locked->currency,
                    'payment_reference' => $data['payment_reference'] ?? null, 'notes' => $data['notes'] ?? null,
                    'idempotency_key' => $idempotencyKey, 'entry_type' => 'receipt',
                ]);
            } catch (QueryException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    throw new ConflictHttpException('A duplicate payment was submitted.');
                }
                throw $exception;
            }

            $receivedAfter = FinancialDecimal::add($netReceived, $amount);
            $locked->status = bccomp($receivedAfter, $invoiceTotal, 2) === 0 ? 'paid' : 'partially_paid';
            $locked->save();
            $this->audit->record($actor, 'finance.invoice.payment_recorded', 'project_invoice_payment', (int) $payment->getKey(), null,
                ['project_id' => (int) $project->getKey(), 'invoice_id' => (int) $locked->getKey(), 'amount' => $amount, 'currency' => $locked->currency]);

            return $payment;
        }, 3);
    }

    public function reversePayment(User $actor, ProjectInvoice $invoice, int $paymentId, string $reason): ProjectInvoicePayment
    {
        abort_unless($this->authorization->has($actor, 'finance.revenue.manage'), 403);
        $this->authorization->assertProject($actor, (int) $invoice->project_id, 'finance.revenue.manage');
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000, 422);

        return DB::transaction(function () use ($actor, $invoice, $paymentId, $reason): ProjectInvoicePayment {
            $project = Project::query()->whereKey($invoice->project_id)->lockForUpdate()->firstOrFail();
            $lockedInvoice = ProjectInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            $payment = ProjectInvoicePayment::query()->whereKey($paymentId)->where('project_invoice_id', $lockedInvoice->getKey())->lockForUpdate()->firstOrFail();
            if ($payment->entry_type !== 'receipt' || DB::table('project_invoice_payments')->where('reverses_payment_id', $paymentId)->exists()) {
                throw new ConflictHttpException('This receipt cannot be reversed more than once.');
            }
            $reversal = ProjectInvoicePayment::query()->create([
                'project_invoice_id' => $lockedInvoice->getKey(), 'recorded_by_user_id' => $actor->getKey(),
                'paid_on' => CarbonImmutable::now('UTC')->toDateString(), 'amount' => $payment->amount,
                'currency' => $payment->currency, 'payment_reference' => null, 'notes' => trim($reason),
                'idempotency_key' => hash('sha256', 'finance-payment-reversal:'.$paymentId),
                'entry_type' => 'reversal', 'reverses_payment_id' => $paymentId,
            ]);
            $netReceived = $this->netInvoicePayments((int) $lockedInvoice->getKey());
            $invoiceTotal = FinancialDecimal::add((string) $lockedInvoice->amount_before_tax, (string) $lockedInvoice->tax_amount);
            $lockedInvoice->status = bccomp($netReceived, '0', 2) === 0 ? 'issued'
                : (bccomp($netReceived, $invoiceTotal, 2) < 0 ? 'partially_paid' : 'paid');
            $lockedInvoice->save();
            $this->audit->record($actor, 'finance.invoice.payment_reversed', 'project_invoice_payment', (int) $reversal->getKey(),
                ['payment_id' => $paymentId, 'invoice_id' => (int) $lockedInvoice->getKey()], ['amount' => (string) $payment->amount, 'reason' => trim($reason)]);

            return $reversal;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function submitExpense(User $actor, ?int $projectId, array $data): ProjectExpense
    {
        abort_unless($this->authorization->has($actor, 'finance.expenses.submit'), 403);
        $this->assertPeriodUnlocked((string) ($data['expense_date'] ?? ''));
        if ($projectId !== null) {
            $project = $this->authorization->assertProject($actor, $projectId, 'finance.expenses.submit');
        } else {
            abort_unless($this->authorization->has($actor, 'finance.organization.manage'), 403);
            $project = null;
        }
        $amount = FinancialDecimal::amount($data['amount'] ?? null);
        $category = DB::table('expense_categories')->where('id', (int) $data['expense_category_id'])->where('status', 'active')->first();
        abort_if($category === null, 422);
        if ($category->cost_class === 'employee') {
            throw ValidationException::withMessages(['expense_category_id' => 'Employee costs are generated only from approved project TCR entries.']);
        }
        if (! $category->approval_required) {
            throw ValidationException::withMessages(['expense_category_id' => 'No approved workflow exists for expenses that bypass review.']);
        }
        $vendorId = isset($data['vendor_id']) ? (int) $data['vendor_id'] : null;
        abort_unless(($category->cost_class === 'vendor') === ($vendorId !== null), 422);
        if ($vendorId !== null) {
            abort_unless(DB::table('vendors')->where('id', $vendorId)->where('status', 'active')->exists(), 422);
            $vendorInv = isset($data['vendor_invoice_number']) ? trim((string) $data['vendor_invoice_number']) : '';
            if ($vendorInv !== '' && DB::table('project_expenses')->where('vendor_id', $vendorId)->where('vendor_invoice_number', $vendorInv)->exists()) {
                throw new ConflictHttpException('This vendor invoice number has already been recorded for this vendor.');
            }
        }

        return DB::transaction(function () use ($actor, $project, $projectId, $data, $amount, $category, $vendorId): ProjectExpense {
            if ($project !== null) {
                Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            }
            $expense = ProjectExpense::query()->create([
                'project_id' => $projectId, 'expense_category_id' => (int) $category->id, 'vendor_id' => $vendorId,
                'requested_by_user_id' => $actor->getKey(), 'description' => trim((string) $data['description']),
                'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null, 'expense_date' => $data['expense_date'],
                'paid_on' => null, 'amount' => $amount, 'currency' => $project?->currency ?? (string) (DB::table('company_profiles')->where('status', 'active')->orderBy('id')->value('default_currency') ?? 'INR'),
                'approval_status' => 'pending', 'payment_status' => 'unpaid',
            ]);
            $this->createApproval($actor, 'project_expense', (int) $expense->getKey(), 'finance_expense', $projectId);
            $this->audit->record($actor, 'finance.expense.submitted', 'project_expense', (int) $expense->getKey(), null,
                ['project_id' => $projectId, 'expense_category_id' => (int) $category->id, 'amount' => $amount, 'currency' => $expense->currency]);

            return $expense;
        }, 3);
    }

    /** @param list<array{project_id:int,allocated_amount?:string}> $allocations */
    public function allocateExpense(User $actor, ProjectExpense $expense, array $allocations): array
    {
        abort_unless($this->authorization->has($actor, 'finance.expense-allocations.manage'), 403);
        if ($expense->project_id !== null || $expense->approval_status !== 'approved') {
            throw new ConflictHttpException('Only approved shared expenses can be allocated.');
        }

        return DB::transaction(function () use ($actor, $expense, $allocations): array {
            $lockedExpense = ProjectExpense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();
            $category = DB::table('expense_categories')->where('id', $lockedExpense->expense_category_id)->first();
            abort_unless($category !== null, 409);
            $existing = DB::table('project_expense_allocations')->where('project_expense_id', $lockedExpense->getKey())->orderBy('project_id')->get();
            if ($existing->isNotEmpty()) {
                throw new ConflictHttpException('This expense already has an immutable allocation set.');
            }
            $ids = collect($allocations)->pluck('project_id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
            abort_if($ids->isEmpty() || $ids->count() !== count($allocations), 422);
            $projects = Project::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($projects->count() === $ids->count(), 422);
            foreach ($ids as $id) {
                $this->authorization->assertProject($actor, (int) $id, 'finance.expense-allocations.manage');
            }

            $amounts = $this->allocationAmounts($lockedExpense, $category, $allocations, $ids->all());
            $sum = '0.00';
            $rows = [];
            $now = CarbonImmutable::now('UTC');
            foreach ($ids as $id) {
                $amount = FinancialDecimal::amount($amounts[$id] ?? null);
                $sum = FinancialDecimal::add($sum, $amount);
                $rows[] = ['project_expense_id' => $lockedExpense->getKey(), 'project_id' => $id,
                    'allocated_amount' => $amount, 'currency' => $lockedExpense->currency,
                    'allocation_method' => $category->allocation_method, 'allocated_by_user_id' => $actor->getKey(),
                    'allocated_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now];
            }
            if (bccomp($sum, (string) $lockedExpense->amount, 2) !== 0) {
                throw ValidationException::withMessages(['allocations' => 'Allocated amounts must reconcile exactly to the approved expense amount.']);
            }
            DB::table('project_expense_allocations')->insert($rows);
            $this->audit->record($actor, 'finance.expense.allocated', 'project_expense', (int) $lockedExpense->getKey(), null,
                ['project_ids' => $ids->all(), 'allocated_amount' => $sum, 'allocation_method' => $category->allocation_method]);

            return $rows;
        }, 3);
    }

    public function decideApproval(User $actor, string $category, int $id, string $decision, string $reason): void
    {
        abort_unless($this->authorization->has($actor, 'finance.approvals.review'), 403);
        abort_unless(in_array($decision, ['approved', 'rejected'], true), 422);
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 2000, 422);
        $map = ['finance_expense' => ['project_expense', 'project_expenses'], 'finance_invoice' => ['project_invoice', 'project_invoices'], 'finance_revenue' => ['project_revenue', 'project_revenue_records']];
        abort_unless(isset($map[$category]), 404);
        [$requestType, $table] = $map[$category];

        DB::transaction(function () use ($actor, $id, $decision, $reason, $requestType, $table): void {
            $approval = DB::table('approval_records')->where('request_type', $requestType)->where('request_id', $id)->where('step_number', 1)->first();
            abort_if($approval === null, 404);
            $requestData = DB::table($table)->where('id', $id)->first();
            abort_if($requestData === null, 404);
            $projectId = $requestData->project_id === null ? null : (int) $requestData->project_id;
            if ($projectId !== null) {
                Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
                $this->authorization->assertProject($actor, $projectId, 'finance.approvals.review');
            } else {
                abort_unless($this->authorization->has($actor, 'finance.organization.manage'), 403);
            }

            $query = $table === 'project_expenses' ? ProjectExpense::query() : ($table === 'project_invoices' ? ProjectInvoice::query() : ProjectRevenueRecord::query());
            $lockedRequest = $query->whereKey($id)->lockForUpdate()->firstOrFail();
            $lockedApproval = DB::table('approval_records')->where('id', $approval->id)->lockForUpdate()->firstOrFail();
            if ($lockedApproval->decision !== 'pending' || (int) $lockedApproval->requested_by_user_id === (int) $actor->getKey()) {
                throw new ConflictHttpException('This request is already decided or cannot be approved by its submitter.');
            }

            $now = CarbonImmutable::now('UTC');
            if ($table === 'project_expenses') {
                if ($lockedRequest->approval_status !== 'pending') {
                    throw new ConflictHttpException('Expense is no longer pending review.');
                }
                $lockedRequest->approval_status = $decision;
                $lockedRequest->approved_by_user_id = $decision === 'approved' ? $actor->getKey() : null;
                $lockedRequest->save();
            } elseif ($table === 'project_invoices') {
                if ($lockedRequest->status !== 'pending_approval') {
                    throw new ConflictHttpException('Invoice is no longer pending review.');
                }
                $lockedRequest->status = $decision === 'approved' ? 'issued' : 'cancelled';
                $lockedRequest->save();
            } else {
                if ($lockedRequest->status !== 'pending') {
                    throw new ConflictHttpException('Revenue record is no longer pending review.');
                }
                if ($decision === 'approved' && ($lockedRequest->revenue_type === 'earned'
                    || ($lockedRequest->revenue_type === 'adjustment' && $lockedRequest->financial_bucket === 'earned'))) {
                    $currentEarned = $this->currentEarnedRevenue((int) $lockedRequest->project_id);
                    $updatedEarned = $lockedRequest->amount_direction === 'debit'
                        ? FinancialDecimal::subtract($currentEarned, (string) $lockedRequest->amount)
                        : FinancialDecimal::add($currentEarned, (string) $lockedRequest->amount);
                    if (bccomp($updatedEarned, '0', 2) < 0) {
                        throw new ConflictHttpException('The approved adjustment would make earned revenue negative.');
                    }
                    $contractCap = DB::table('projects')->where('id', $lockedRequest->project_id)->value('contract_value');
                    if (! config('project_finance.allow_earned_exceed_contract', false)
                        && $contractCap !== null && bccomp((string) $contractCap, '0', 2) > 0
                        && bccomp($updatedEarned, (string) $contractCap, 2) > 0) {
                        throw new ConflictHttpException('Earned revenue cannot exceed the approved contract value.');
                    }
                }
                $lockedRequest->status = $decision;
                $lockedRequest->save();
                if ($decision === 'approved' && ($lockedRequest->revenue_type === 'contract_value' || $lockedRequest->financial_bucket === 'contract')) {
                    $this->syncContractValue((int) $lockedRequest->project_id);
                }
            }

            DB::table('approval_records')->where('id', $lockedApproval->id)->update([
                'decision' => $decision, 'decided_by_user_id' => $actor->getKey(), 'reason' => trim($reason),
                'decided_at_utc' => $now, 'updated_at' => $now,
            ]);
            $nextEvent = (int) DB::table('approval_record_history')->where('approval_record_id', $lockedApproval->id)->max('event_number') + 1;
            DB::table('approval_record_history')->insert([
                'approval_record_id' => $lockedApproval->id, 'event_number' => $nextEvent, 'acted_by_user_id' => $actor->getKey(),
                'event_type' => $decision, 'from_decision' => 'pending', 'to_decision' => $decision, 'reason' => trim($reason),
                'metadata' => null, 'occurred_at_utc' => $now, 'created_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.approval.'.$decision, $table === 'project_expenses' ? 'project_expense' : ($table === 'project_invoices' ? 'project_invoice' : 'project_revenue_record'), $id,
                ['status' => 'pending'], ['status' => $decision, 'reason' => trim($reason)]);
        }, 3);
    }

    /** @param list<int> $projectIds */
    private function employeeCostAllocationQuery(array $projectIds, ?string $from, ?string $to): Builder
    {
        return DB::table('employee_project_cost_allocations as allocations')
            ->join('tcr_entries as entries', 'entries.id', '=', 'allocations.tcr_entry_id')
            ->join('daily_tcr_reports as reports', 'reports.id', '=', DB::raw('COALESCE(allocations.tcr_report_id, entries.daily_tcr_report_id)'))
            ->whereIn('allocations.project_id', $projectIds)->where('reports.status', 'approved')
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('employee_project_cost_allocations as successor')
                ->whereColumn('successor.supersedes_allocation_id', 'allocations.id'))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('daily_tcr_reports as newer')
                ->whereColumn('newer.supersedes_report_id', 'reports.id')->where('newer.status', 'approved'))
            ->when($from, fn (Builder $query) => $query->where('reports.work_date', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('reports.work_date', '<=', $to));
    }

    /** @return array{string,int} */
    private function employeeCosts(Project $project, ?string $from, ?string $to): array
    {
        $current = $this->employeeCostAllocationQuery([(int) $project->getKey()], $from, $to);
        $cost = FinancialDecimal::amount((string) (clone $current)->selectRaw('COALESCE(SUM(allocations.allocated_cost), 0) AS total')->value('total'), true);

        $unallocated = DB::table('tcr_entries as entries')
            ->join('daily_tcr_reports as reports', 'reports.id', '=', 'entries.daily_tcr_report_id')
            ->where('entries.project_id', $project->getKey())->where('reports.status', 'approved')
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('daily_tcr_reports as newer')->whereColumn('newer.supersedes_report_id', 'reports.id')->where('newer.status', 'approved'))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('employee_project_cost_allocations as allocations')
                ->whereColumn('allocations.tcr_entry_id', 'entries.id')->whereNotExists(fn (Builder $successor) => $successor->selectRaw('1')->from('employee_project_cost_allocations as child')->whereColumn('child.supersedes_allocation_id', 'allocations.id'))
                ->whereNotNull('allocations.salary_record_id')->whereNotNull('allocations.tcr_report_id'))
            ->when($from, fn (Builder $query) => $query->where('reports.work_date', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('reports.work_date', '<=', $to))
            ->count();

        return [$cost, (int) $unallocated];
    }

    private function incompleteSharedExpenseCount(Project $project, ?string $from, ?string $to): int
    {
        $expenses = DB::table('project_expenses as expenses')->join('expense_categories as categories', 'categories.id', '=', 'expenses.expense_category_id')
            ->whereNull('expenses.project_id')->where('expenses.approval_status', 'approved')->where('categories.cost_class', 'fixed')
            ->when($from, fn (Builder $query) => $query->where('expenses.expense_date', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('expenses.expense_date', '<=', $to))
            ->get(['expenses.id', 'expenses.amount']);
        $incomplete = 0;
        foreach ($expenses as $expense) {
            $sum = (string) DB::table('project_expense_allocations')->where('project_expense_id', $expense->id)->sum('allocated_amount');
            if (bccomp(FinancialDecimal::amount($sum, true), (string) $expense->amount, 2) !== 0) {
                $incomplete++;
            }
        }

        return $incomplete;
    }

    /** @param list<int> $projectIds @return array<int,string> */
    private function outstandingReceivablesByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        if ($projectIds === []) {
            return [];
        }
        $payments = DB::table('project_invoice_payments')->select('project_invoice_id')
            ->selectRaw("SUM(CASE WHEN entry_type = 'reversal' THEN -amount ELSE amount END) AS received")
            ->when($to, fn (Builder $query) => $query->where('paid_on', '<=', $to))->groupBy('project_invoice_id');
        return DB::table('project_invoices as invoices')->leftJoinSub($payments, 'payments', 'payments.project_invoice_id', '=', 'invoices.id')
            ->whereIn('invoices.project_id', $projectIds)->whereNotIn('invoices.status', ['draft', 'pending_approval', 'cancelled'])
            ->when($from, fn (Builder $query) => $query->where('invoices.issued_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('invoices.issued_on', '<=', $to))
            ->select('invoices.project_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN invoices.amount_before_tax + invoices.tax_amount - COALESCE(payments.received, 0) > 0 THEN invoices.amount_before_tax + invoices.tax_amount - COALESCE(payments.received, 0) ELSE 0 END), 0) AS total')
            ->groupBy('invoices.project_id')->get()->mapWithKeys(fn ($row) => [
                (int) $row->project_id => FinancialDecimal::amount((string) $row->total, true),
            ])->all();
    }

    /** @param list<int> $projectIds @return array<int,string> */
    private function vendorPaymentsByProjects(array $projectIds, ?string $from, ?string $to): array
    {
        $totals = array_fill_keys($projectIds, '0.00');
        if ($projectIds === []) {
            return $totals;
        }

        $direct = DB::table('project_expenses as expenses')
            ->join('expense_categories as categories', 'categories.id', '=', 'expenses.expense_category_id')
            ->whereIn('expenses.project_id', $projectIds)->where('expenses.approval_status', 'approved')
            ->where('categories.cost_class', 'vendor')->where('expenses.payment_status', 'paid')
            ->when($from, fn (Builder $query) => $query->where('expenses.paid_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('expenses.paid_on', '<=', $to))
            ->select('expenses.project_id')->selectRaw('COALESCE(SUM(expenses.amount), 0) AS total')
            ->groupBy('expenses.project_id')->get();
        foreach ($direct as $row) {
            $id = (int) $row->project_id;
            $totals[$id] = FinancialDecimal::add($totals[$id], (string) $row->total);
        }

        $allocated = DB::table('project_expense_allocations as allocations')
            ->join('project_expenses as expenses', 'expenses.id', '=', 'allocations.project_expense_id')
            ->join('expense_categories as categories', 'categories.id', '=', 'expenses.expense_category_id')
            ->whereIn('allocations.project_id', $projectIds)->whereNull('expenses.project_id')
            ->where('expenses.approval_status', 'approved')->where('categories.cost_class', 'vendor')->where('expenses.payment_status', 'paid')
            ->when($from, fn (Builder $query) => $query->where('expenses.paid_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('expenses.paid_on', '<=', $to))
            ->select('allocations.project_id')->selectRaw('COALESCE(SUM(allocations.allocated_amount), 0) AS total')
            ->groupBy('allocations.project_id')->get();
        foreach ($allocated as $row) {
            $id = (int) $row->project_id;
            $totals[$id] = FinancialDecimal::add($totals[$id], (string) $row->total);
        }

        return $totals;
    }

    private function netInvoicePayments(int $invoiceId): string
    {
        return FinancialDecimal::amount((string) DB::table('project_invoice_payments')->where('project_invoice_id', $invoiceId)
            ->selectRaw("COALESCE(SUM(CASE WHEN entry_type = 'reversal' THEN -amount ELSE amount END), 0) AS total")->value('total'), true);
    }

    private function syncContractValue(int $projectId): void
    {
        $baseValue = DB::table('project_revenue_records as records')->where('records.project_id', $projectId)
            ->where('records.revenue_type', 'contract_value')->where('records.status', 'approved')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('project_revenue_records as reversals')
                ->whereColumn('reversals.reverses_revenue_record_id', 'records.id')->where('reversals.status', 'approved'))
            ->orderByDesc('records.recognized_on')->orderByDesc('records.id')->value('records.amount');
        $contractValue = $baseValue === null ? '0.00' : FinancialDecimal::amount((string) $baseValue, true);
        $adjustments = DB::table('project_revenue_records')->where('project_id', $projectId)->where('revenue_type', 'adjustment')
            ->where('financial_bucket', 'contract')->where('status', 'approved')->get(['amount', 'amount_direction', 'reverses_revenue_record_id']);
        foreach ($adjustments as $adjustment) {
            if ($adjustment->reverses_revenue_record_id !== null
                && DB::table('project_revenue_records')->where('id', $adjustment->reverses_revenue_record_id)->value('revenue_type') === 'contract_value') {
                continue;
            }
            $contractValue = $adjustment->amount_direction === 'debit'
                ? FinancialDecimal::subtract($contractValue, (string) $adjustment->amount)
                : FinancialDecimal::add($contractValue, (string) $adjustment->amount);
        }
        if (bccomp($contractValue, '0', 2) < 0) {
            throw new ConflictHttpException('The approved contract adjustment would make contract value negative.');
        }
        DB::table('projects')->where('id', $projectId)->update(['contract_value' => $contractValue, 'updated_at' => CarbonImmutable::now('UTC')]);
    }

    private function currentEarnedRevenue(int $projectId): string
    {
        $rows = DB::table('project_revenue_records')->where('project_id', $projectId)->where('status', 'approved')
            ->where(fn ($query) => $query->where('revenue_type', 'earned')->orWhere(fn ($adjustments) => $adjustments
                ->where('revenue_type', 'adjustment')->where('financial_bucket', 'earned')->whereIn('amount_direction', ['credit', 'debit'])))
            ->get(['revenue_type', 'amount', 'amount_direction']);
        $earned = '0.00';
        foreach ($rows as $row) {
            $earned = $row->revenue_type === 'adjustment' && $row->amount_direction === 'debit'
                ? FinancialDecimal::subtract($earned, (string) $row->amount)
                : FinancialDecimal::add($earned, (string) $row->amount);
        }

        return $earned;
    }

    private function addExpenseClass(string $class, string $amount, string &$fixed, string &$vendor, string &$other): void
    {
        match ($class) {
            'fixed' => $fixed = FinancialDecimal::add($fixed, $amount),
            'vendor' => $vendor = FinancialDecimal::add($vendor, $amount),
            default => $other = FinancialDecimal::add($other, $amount),
        };
    }

    /** @param list<array{project_id:int,allocated_amount?:string}> $allocations @param list<int> $projectIds
     * @return array<int,string>
     */
    private function allocationAmounts(ProjectExpense $expense, object $category, array $allocations, array $projectIds): array
    {
        $method = $category->allocation_method;
        if (count($allocations) === 1 && isset($allocations[0]['allocated_amount']) && $method === 'manual') {
            return [(int) $allocations[0]['project_id'] => FinancialDecimal::amount($allocations[0]['allocated_amount'])];
        }
        $totalCents = FinancialDecimal::cents((string) $expense->amount);
        if ($method === 'direct') {
            abort_unless(count($projectIds) === 1, 422);

            return [$projectIds[0] => (string) $expense->amount];
        }
        if ($method === 'manual') {
            $result = [];
            foreach ($allocations as $allocation) {
                $result[(int) $allocation['project_id']] = FinancialDecimal::amount($allocation['allocated_amount'] ?? null);
            }

            return $result;
        }
        if ($method === 'equal') {
            $base = bcdiv($totalCents, (string) count($projectIds), 0);
            $remainder = (int) bcmod($totalCents, (string) count($projectIds));
            $result = [];
            foreach ($projectIds as $index => $projectId) {
                $result[$projectId] = FinancialDecimal::fromCents(bcadd($base, $index < $remainder ? '1' : '0', 0));
            }

            return $result;
        }
        if ($method === 'by_project_hours') {
            $month = CarbonImmutable::parse($expense->expense_date, 'UTC');
            $hours = DB::table('tcr_entries')->join('daily_tcr_reports', 'daily_tcr_reports.id', '=', 'tcr_entries.daily_tcr_report_id')
                ->whereIn('tcr_entries.project_id', $projectIds)->where('daily_tcr_reports.status', 'approved')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('daily_tcr_reports as newer')->whereColumn('newer.supersedes_report_id', 'daily_tcr_reports.id')->where('newer.status', 'approved'))
                ->whereBetween('daily_tcr_reports.work_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
                ->selectRaw('tcr_entries.project_id, SUM(tcr_entries.duration_minutes) AS minutes')->groupBy('tcr_entries.project_id')->pluck('minutes', 'project_id');
            $totalMinutes = (string) $hours->sum();
            if (bccomp($totalMinutes, '0', 0) <= 0) {
                throw ValidationException::withMessages(['allocations' => 'Approved project hours are required for the configured allocation method.']);
            }
            $result = [];
            $allocatedCents = '0';
            foreach (array_slice($projectIds, 0, -1) as $projectId) {
                $minutes = (string) ($hours[$projectId] ?? 0);
                $share = bcdiv(bcmul($totalCents, $minutes, 8), $totalMinutes, 0);
                $result[$projectId] = FinancialDecimal::fromCents($share);
                $allocatedCents = bcadd($allocatedCents, $share, 0);
            }
            $lastId = end($projectIds);
            $result[$lastId] = FinancialDecimal::fromCents(bcsub($totalCents, $allocatedCents, 0));

            return $result;
        }
        if ($method === 'by_headcount') {
            $now = CarbonImmutable::now('UTC');
            $counts = DB::table('project_members')
                ->whereIn('project_id', $projectIds)
                ->whereIn('status', ['active', 'scheduled'])
                ->where('effective_from_utc', '<=', $now)
                ->where(fn (Builder $q) => $q->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $now))
                ->selectRaw('project_id, COUNT(DISTINCT employee_id) AS cnt')
                ->groupBy('project_id')
                ->pluck('cnt', 'project_id');
            $totalHeadcount = (string) $counts->sum();
            if (bccomp($totalHeadcount, '0', 0) <= 0) {
                throw ValidationException::withMessages(['allocations' => 'Active project headcount is required for the configured allocation method.']);
            }
            $result = [];
            $allocatedCents = '0';
            foreach (array_slice($projectIds, 0, -1) as $projectId) {
                $cnt = (string) ($counts[$projectId] ?? 0);
                $share = bcdiv(bcmul($totalCents, $cnt, 8), $totalHeadcount, 0);
                $result[$projectId] = FinancialDecimal::fromCents($share);
                $allocatedCents = bcadd($allocatedCents, $share, 0);
            }
            $lastId = end($projectIds);
            $result[$lastId] = FinancialDecimal::fromCents(bcsub($totalCents, $allocatedCents, 0));

            return $result;
        }
        if ($method === 'by_revenue_share') {
            $contracts = DB::table('projects')->whereIn('id', $projectIds)->pluck('contract_value', 'id');
            $totalContract = '0.00';
            foreach ($projectIds as $projectId) {
                $val = $contracts[$projectId] ?? '0.00';
                $totalContract = FinancialDecimal::add($totalContract, $val === null ? '0.00' : (string) $val);
            }
            if (bccomp($totalContract, '0', 2) <= 0) {
                throw ValidationException::withMessages(['allocations' => 'Positive project contract value is required for revenue-share allocation.']);
            }
            $result = [];
            $allocatedCents = '0';
            foreach (array_slice($projectIds, 0, -1) as $projectId) {
                $val = (string) ($contracts[$projectId] ?? '0.00');
                $share = bcdiv(bcmul($totalCents, $val, 8), $totalContract, 0);
                $result[$projectId] = FinancialDecimal::fromCents($share);
                $allocatedCents = bcadd($allocatedCents, $share, 0);
            }
            $lastId = end($projectIds);
            $result[$lastId] = FinancialDecimal::fromCents(bcsub($totalCents, $allocatedCents, 0));

            return $result;
        }

        throw ValidationException::withMessages(['allocation_method' => 'The configured expense allocation method is not supported.']);
    }

    private function createApproval(User $actor, string $requestType, int $requestId, string $category, ?int $projectId): void
    {
        $now = CarbonImmutable::now('UTC');
        $approvalId = DB::table('approval_records')->insertGetId([
            'request_type' => $requestType, 'request_id' => $requestId, 'step_number' => 1,
            'requested_by_user_id' => $actor->getKey(), 'assigned_to_user_id' => null, 'decided_by_user_id' => null,
            'decision' => 'pending', 'reason' => null, 'decision_metadata' => null, 'requested_at_utc' => $now,
            'decided_at_utc' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('approval_record_history')->insert([
            'approval_record_id' => $approvalId, 'event_number' => 1, 'acted_by_user_id' => $actor->getKey(),
            'assigned_to_user_id' => null, 'event_type' => 'created', 'from_decision' => null, 'to_decision' => 'pending',
            'reason' => null, 'metadata' => json_encode(['project_id' => $projectId, 'category' => $category], JSON_THROW_ON_ERROR),
            'occurred_at_utc' => $now, 'created_at' => $now,
        ]);
        $reviewers = DB::table('model_has_roles as user_roles')
            ->join('role_has_permissions as role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->join('users', 'users.id', '=', 'user_roles.model_id')
            ->where('user_roles.model_type', (new User)->getMorphClass())
            ->where('permissions.name', 'finance.approvals.review')->where('permissions.guard_name', 'web')
            ->where('users.account_status', 'active')->whereNull('users.deleted_at')->where('users.id', '!=', $actor->getKey())
            ->distinct()->pluck('users.id');
        foreach ($reviewers as $reviewerId) {
            $this->notifications->publish((int) $reviewerId, 'finance.approval.submitted', $category, $requestType, $requestId,
                'Finance item awaiting review', 'A finance item is awaiting review.', 'finance:'.$requestType.':'.$requestId, 'finance.approvals.review');
        }
    }

    /** @return array{bucket_0_30:string,bucket_31_60:string,bucket_61_plus:string} */
    private function receivablesAging(Project $project, ?string $from, ?string $to): array
    {
        $payments = DB::table('project_invoice_payments')->select('project_invoice_id')
            ->selectRaw("SUM(CASE WHEN entry_type = 'reversal' THEN -amount ELSE amount END) AS received")
            ->when($to, fn (Builder $query) => $query->where('paid_on', '<=', $to))->groupBy('project_invoice_id');
        $invoices = DB::table('project_invoices as invoices')->leftJoinSub($payments, 'payments', 'payments.project_invoice_id', '=', 'invoices.id')
            ->where('invoices.project_id', $project->getKey())
            ->whereNotIn('invoices.status', ['draft', 'pending_approval', 'cancelled'])
            ->when($from, fn (Builder $query) => $query->where('invoices.issued_on', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('invoices.issued_on', '<=', $to))
            ->get(['invoices.issued_on', 'invoices.due_on', 'invoices.amount_before_tax', 'invoices.tax_amount', DB::raw('COALESCE(payments.received, 0) AS received')]);

        $asOf = $to ? CarbonImmutable::parse($to, 'UTC') : CarbonImmutable::now('UTC');
        $b0 = '0.00';
        $b31 = '0.00';
        $b61 = '0.00';
        foreach ($invoices as $inv) {
            $total = FinancialDecimal::add((string) $inv->amount_before_tax, (string) $inv->tax_amount);
            $rec = FinancialDecimal::amount((string) $inv->received, true);
            $out = FinancialDecimal::subtract($total, $rec);
            if (bccomp($out, '0', 2) <= 0) {
                continue;
            }
            $refDate = CarbonImmutable::parse((string) ($inv->due_on ?: $inv->issued_on), 'UTC');
            $days = max(0, (int) $refDate->diffInDays($asOf, false));
            if ($days <= 30) {
                $b0 = FinancialDecimal::add($b0, $out);
            } elseif ($days <= 60) {
                $b31 = FinancialDecimal::add($b31, $out);
            } else {
                $b61 = FinancialDecimal::add($b61, $out);
            }
        }

        return ['bucket_0_30' => $b0, 'bucket_31_60' => $b31, 'bucket_61_plus' => $b61];
    }

    private function assertPeriodUnlocked(string $date): void
    {
        if ($date === '' || ! RequestMemo::hasTable('finance_period_locks')) {
            return;
        }
        $month = substr($date, 0, 7);
        if (DB::table('finance_period_locks')->where('period_month', $month)->exists()) {
            throw new ConflictHttpException("Financial period {$month} is locked and closed.");
        }
    }

    /** @return array<string, mixed> */
    public function lockPeriod(User $actor, string $periodMonth, string $reason): array
    {
        abort_unless($this->authorization->has($actor, 'finance.policy.manage'), 403);
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000, 422);
        $now = CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($actor, $periodMonth, $reason, $now): array {
            if (DB::table('finance_period_locks')->where('period_month', $periodMonth)->exists()) {
                throw new ConflictHttpException("Period {$periodMonth} is already locked.");
            }
            $id = DB::table('finance_period_locks')->insertGetId([
                'period_month' => $periodMonth,
                'locked_by_user_id' => $actor->getKey(),
                'reason' => trim($reason),
                'locked_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'finance.period.locked', 'finance_period_lock', $id, null,
                ['period_month' => $periodMonth, 'reason' => trim($reason)]);

            return (array) DB::table('finance_period_locks')->where('id', $id)->first();
        }, 3);
    }

    /** @return list<array<string, mixed>> */
    public function listVendors(): array
    {
        return DB::table('vendors')->orderBy('name')->get(['id', 'vendor_code', 'name', 'contact_name', 'email', 'phone', 'status'])
            ->map(fn (object $v): array => (array) $v)->all();
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createVendor(User $actor, array $data): array
    {
        abort_unless($this->authorization->has($actor, 'finance.expenses.submit') || $this->authorization->has($actor, 'finance.policy.manage'), 403);
        $now = CarbonImmutable::now('UTC');
        $code = strtoupper(trim((string) $data['vendor_code']));
        if (DB::table('vendors')->where('vendor_code', $code)->exists()) {
            throw ValidationException::withMessages(['vendor_code' => 'This vendor code is already in use.']);
        }
        $id = DB::table('vendors')->insertGetId([
            'vendor_code' => $code,
            'name' => trim((string) $data['name']),
            'contact_name' => isset($data['contact_name']) ? trim((string) $data['contact_name']) : null,
            'email' => isset($data['email']) ? trim((string) $data['email']) : null,
            'phone' => isset($data['phone']) ? trim((string) $data['phone']) : null,
            'address' => isset($data['address']) ? trim((string) $data['address']) : null,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'finance.vendor.created', 'vendor', $id, null, ['vendor_code' => $code, 'name' => trim((string) $data['name'])]);

        return (array) DB::table('vendors')->where('id', $id)->first();
    }

    public function recordVendorPayment(User $actor, ProjectExpense $expense, string $status, string $paidOn, string $reason): ProjectExpense
    {
        abort_unless($this->authorization->has($actor, 'finance.expenses.manage') || $this->authorization->has($actor, 'finance.revenue.manage'), 403);
        if ($expense->project_id !== null) {
            $this->authorization->assertProject($actor, (int) $expense->project_id, 'finance.project.view');
        }
        $this->assertPeriodUnlocked($paidOn);
        abort_unless(in_array($status, ['partially_paid', 'paid'], true), 422);
        abort_if(mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000, 422);

        return DB::transaction(function () use ($actor, $expense, $status, $paidOn, $reason): ProjectExpense {
            $locked = ProjectExpense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->approval_status !== 'approved') {
                throw new ConflictHttpException('Only approved vendor expenses can be marked as paid.');
            }
            if ($paidOn < $locked->expense_date->toDateString()) {
                throw ValidationException::withMessages(['paid_on' => 'Payment date cannot be earlier than the expense date.']);
            }
            $before = ['payment_status' => $locked->payment_status, 'paid_on' => $locked->paid_on?->toDateString()];
            $locked->payment_status = $status;
            $locked->paid_on = $paidOn;
            $locked->save();
            $this->audit->record($actor, 'finance.expense.payment_updated', 'project_expense', (int) $locked->getKey(),
                $before + ['reason' => trim($reason)], ['payment_status' => $status, 'paid_on' => $paidOn]);

            return $locked->refresh();
        }, 3);
    }

    /** @return array<string, mixed> */
    public function projectDetails(User $actor, Project $project, ?string $from = null, ?string $to = null): array
    {
        $this->authorization->assertProject($actor, (int) $project->getKey());

        $revenueRecords = DB::table('project_revenue_records')->where('project_id', $project->getKey())
            ->when($from, fn (Builder $q) => $q->where('recognized_on', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('recognized_on', '<=', $to))
            ->orderByDesc('recognized_on')->orderByDesc('id')->limit(100)->get();

        $invoices = DB::table('project_invoices')->where('project_id', $project->getKey())
            ->when($from, fn (Builder $q) => $q->where('issued_on', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('issued_on', '<=', $to))
            ->orderByDesc('issued_on')->orderByDesc('id')->limit(100)->get();

        $payments = DB::table('project_invoice_payments as p')
            ->join('project_invoices as i', 'i.id', '=', 'p.project_invoice_id')
            ->where('i.project_id', $project->getKey())
            ->when($from, fn (Builder $q) => $q->where('p.paid_on', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('p.paid_on', '<=', $to))
            ->orderByDesc('p.paid_on')->orderByDesc('p.id')->limit(100)
            ->get(['p.id', 'p.project_invoice_id', 'i.invoice_number', 'p.paid_on', 'p.amount', 'p.entry_type', 'p.payment_reference', 'p.notes']);

        $expenses = DB::table('project_expenses as e')
            ->join('expense_categories as c', 'c.id', '=', 'e.expense_category_id')
            ->leftJoin('vendors as v', 'v.id', '=', 'e.vendor_id')
            ->where('e.project_id', $project->getKey())
            ->when($from, fn (Builder $q) => $q->where('e.expense_date', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('e.expense_date', '<=', $to))
            ->orderByDesc('e.expense_date')->orderByDesc('e.id')->limit(100)
            ->get(['e.id', 'e.description', 'c.name as category_name', 'c.cost_class', 'v.name as vendor_name', 'e.vendor_invoice_number', 'e.expense_date', 'e.paid_on', 'e.amount', 'e.approval_status', 'e.payment_status']);

        $employeeCosts = $this->authorization->canViewSalaryCosts($actor)
            ? DB::table('employee_project_cost_allocations as a')
                ->join('employees as emp', 'emp.id', '=', 'a.employee_id')
                ->join('daily_tcr_reports as r', 'r.id', '=', 'a.tcr_report_id')
                ->where('a.project_id', $project->getKey())
                ->whereNotExists(fn (Builder $s) => $s->selectRaw('1')->from('employee_project_cost_allocations as c')->whereColumn('c.supersedes_allocation_id', 'a.id'))
                ->when($from, fn (Builder $q) => $q->where('r.work_date', '>=', $from))
                ->when($to, fn (Builder $q) => $q->where('r.work_date', '<=', $to))
                ->orderByDesc('r.work_date')->orderByDesc('a.id')->limit(100)
                ->get(['a.id', 'emp.full_name as employee_name', 'r.work_date', 'a.approved_minutes', 'a.hourly_cost_rate', 'a.allocated_cost', 'a.allocation_version'])
            : collect();

        $unallocatedTcr = $this->authorization->canViewSalaryCosts($actor)
            ? DB::table('tcr_entries as entries')
                ->join('daily_tcr_reports as reports', 'reports.id', '=', 'entries.daily_tcr_report_id')
                ->join('employees as emp', 'emp.id', '=', 'entries.employee_id')
                ->where('entries.project_id', $project->getKey())->where('reports.status', 'approved')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('daily_tcr_reports as newer')->whereColumn('newer.supersedes_report_id', 'reports.id')->where('newer.status', 'approved'))
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('employee_project_cost_allocations as a')
                    ->whereColumn('a.tcr_entry_id', 'entries.id')
                    ->whereNotExists(fn (Builder $s) => $s->selectRaw('1')->from('employee_project_cost_allocations as c')->whereColumn('c.supersedes_allocation_id', 'a.id'))
                    ->whereNotNull('a.salary_record_id')->whereNotNull('a.tcr_report_id'))
                ->orderByDesc('reports.work_date')->limit(100)
                ->get(['entries.id', 'emp.full_name as employee_name', 'reports.work_date', 'entries.duration_minutes'])
            : collect();

        $unallocatedShared = $this->authorization->has($actor, 'finance.expense-allocations.manage')
            ? DB::table('project_expenses as e')
                ->join('expense_categories as c', 'c.id', '=', 'e.expense_category_id')
                ->whereNull('e.project_id')->where('e.approval_status', 'approved')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('project_expense_allocations as a')->whereColumn('a.project_expense_id', 'e.id'))
                ->orderByDesc('e.expense_date')->limit(50)
                ->get(['e.id', 'c.name as category_name', 'c.allocation_method', 'e.description', 'e.expense_date', 'e.amount'])
            : collect();

        return [
            'revenue_records' => $revenueRecords,
            'invoices' => $invoices,
            'payments' => $payments,
            'expenses' => $expenses,
            'employee_costs' => $employeeCosts,
            'unallocated_tcr_entries' => $unallocatedTcr,
            'unallocated_shared_expenses' => $unallocatedShared,
        ];
    }
}
