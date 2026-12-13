<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProjectExpense;
use App\Models\ProjectInvoice;
use App\Models\User;
use App\Services\Attendance\ReportExportService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Projects\EmployeeProjectCostingService;
use App\Services\Projects\FinanceSettingsService;
use App\Services\Projects\ProjectFinanceAuthorization;
use App\Services\Projects\ProjectFinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProjectFinanceController extends Controller
{
    public function report(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $filters = $this->dateFilters($request);
        $model = $authorization->assertProject($this->actor($request), (int) $project);

        return response()->json(['data' => $finance->report($this->actor($request), $model, $filters['from'] ?? null, $filters['to'] ?? null)]);
    }

    public function organizationReport(Request $request, ProjectFinanceService $finance): JsonResponse
    {
        $filters = $this->dateFilters($request) + $request->validate([
            'status' => ['sometimes', Rule::in(['planning', 'active', 'on_hold', 'completed', 'cancelled', 'archived'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($finance->organizationReport($this->actor($request), $filters));
    }

    public function updateBudget(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate([
            'approved_budget' => ['present', 'nullable', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'expected_revenue' => ['sometimes', 'nullable', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.revenue.manage');

        return response()->json([
            'data' => $finance->updateBudget(
                $actor,
                $model,
                $data['approved_budget'],
                $data['reason'],
                array_key_exists('expected_revenue', $data) ? $data['expected_revenue'] : false,
            ),
        ]);
    }

    public function submitRevenue(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate([
            'revenue_type' => ['required', Rule::in(['contract_value', 'earned', 'adjustment'])],
            'amount' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'recognized_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:120'],
            'description' => ['required', 'string', 'min:3', 'max:2000'],
            'financial_bucket' => ['required_if:revenue_type,adjustment', 'nullable', Rule::in(['contract', 'earned'])],
            'amount_direction' => ['required_if:revenue_type,adjustment', 'nullable', Rule::in(['credit', 'debit'])],
            'reverses_revenue_record_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['prohibited'], 'status' => ['prohibited'], 'recorded_by_user_id' => ['prohibited'],
            'currency' => ['prohibited'],
        ]);
        if (($data['revenue_type'] ?? null) !== 'adjustment') {
            abort_if(isset($data['financial_bucket']) || isset($data['amount_direction']) || isset($data['reverses_revenue_record_id']), 422);
        }
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.revenue.manage');

        return response()->json(['data' => $finance->submitRevenue($actor, $model, $data)], 201);
    }

    public function reverseRevenue(Request $request, string $project, string $record, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate(['recognized_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'min:3', 'max:2000']]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.revenue.manage');

        return response()->json(['data' => $finance->reverseRevenueRecord($actor, $model, (int) $record, $data['recognized_on'], $data['reason'])], 201);
    }

    public function submitInvoice(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate([
            'invoice_number' => ['required', 'string', 'max:80'], 'issued_on' => ['required', 'date_format:Y-m-d'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'amount_before_tax' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'tax_amount' => ['sometimes', 'nullable', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'currency' => ['sometimes', 'string', 'size:3'], 'storage_key' => ['prohibited'],
            'project_id' => ['prohibited'], 'status' => ['prohibited'], 'created_by_user_id' => ['prohibited'],
        ]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.invoices.manage');

        return response()->json(['data' => $finance->submitInvoice($actor, $model, $data)], 201);
    }

    public function recordPayment(Request $request, string $project, string $invoice, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'paid_on' => ['required', 'date_format:Y-m-d'], 'idempotency_key' => ['required', 'string', 'min:16', 'max:128'],
            'payment_reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:1000'],
            'project_invoice_id' => ['prohibited'], 'recorded_by_user_id' => ['prohibited'],
        ]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.revenue.manage');
        $invoiceModel = ProjectInvoice::query()->whereKey((int) $invoice)->where('project_id', $model->getKey())->firstOrFail();

        return response()->json(['data' => $finance->recordPayment($actor, $invoiceModel, $data)], 201);
    }

    public function reversePayment(Request $request, string $project, string $invoice, string $payment, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.revenue.manage');
        $invoiceModel = ProjectInvoice::query()->whereKey((int) $invoice)->where('project_id', $model->getKey())->firstOrFail();

        return response()->json(['data' => $finance->reversePayment($actor, $invoiceModel, (int) $payment, $data['reason'])], 201);
    }

    public function submitExpense(Request $request, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate([
            'project_id' => ['nullable', 'integer', 'min:1'], 'expense_category_id' => ['required', 'integer', 'min:1'],
            'vendor_id' => ['nullable', 'integer', 'min:1'], 'description' => ['required', 'string', 'min:3', 'max:500'],
            'vendor_invoice_number' => ['nullable', 'string', 'max:100'], 'expense_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'currency' => ['prohibited'], 'approval_status' => ['prohibited'], 'requested_by_user_id' => ['prohibited'],
        ]);
        if (($data['vendor_id'] ?? null) === null && isset($data['vendor_invoice_number'])) {
            abort(422);
        }
        $actor = $this->actor($request);
        $projectId = isset($data['project_id']) ? (int) $data['project_id'] : null;

        return response()->json(['data' => $finance->submitExpense($actor, $projectId, $data)], 201);
    }

    public function uploadExpenseDocument(Request $request, string $expense, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate(['document' => ['required', 'file', 'max:10240', 'mimetypes:application/pdf,image/jpeg,image/png']]);

        return response()->json(['data' => $finance->storeExpenseDocument($this->actor($request), ProjectExpense::query()->findOrFail((int) $expense), $data['document'])], 201);
    }

    public function downloadExpenseDocument(Request $request, string $expense, string $document, ProjectFinanceAuthorization $authorization)
    {
        $actor = $this->actor($request);
        $model = ProjectExpense::query()->findOrFail((int) $expense);
        if ($model->project_id !== null) {
            $authorization->assertProject($actor, (int) $model->project_id);
        } else {
            $authorization->assertCanViewOrganization($actor);
        }
        abort_unless((int) $model->requested_by_user_id === (int) $actor->getKey()
            || $authorization->has($actor, 'finance.expenses.manage')
            || $authorization->has($actor, 'finance.approvals.review'), 403);
        $row = DB::table('project_expense_documents')->where('id', (int) $document)
            ->where('project_expense_id', $model->getKey())->where('status', 'available')->first();
        abort_if($row === null, 404);
        $disk = Storage::disk($row->storage_disk);
        abort_unless($disk->exists($row->storage_key), 404);

        return $disk->download($row->storage_key, $row->original_filename, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function allocateExpense(Request $request, string $expense, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*.project_id' => ['required', 'integer', 'min:1', 'distinct'],
            'allocations.*.allocated_amount' => ['sometimes', 'string', 'regex:/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/D'],
            'project_ids' => ['prohibited'],
        ]);

        return response()->json(['data' => $finance->allocateExpense($this->actor($request), ProjectExpense::query()->findOrFail((int) $expense), $data['allocations'])], 201);
    }

    public function allocateEmployeeCosts(Request $request, string $project, ProjectFinanceAuthorization $authorization, EmployeeProjectCostingService $costing): JsonResponse
    {
        $data = $request->validate([
            'tcr_entry_ids' => ['required', 'array', 'min:1', 'max:100'], 'tcr_entry_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['nullable', 'string', 'min:3', 'max:1000'], 'approved_minutes' => ['prohibited'], 'hourly_cost_rate' => ['prohibited'],
        ]);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project, 'finance.employee-costs.manage');

        return response()->json(['data' => $costing->allocateApprovedEntries($actor, $model, array_map('intval', $data['tcr_entry_ids']), $data['reason'] ?? null)], 201);
    }

    public function configureCostBasis(Request $request, FinanceSettingsService $settings, ProjectFinanceAuthorization $authorization, OrganizationAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'monthly_cost_basis_hours' => ['required', 'integer', 'min:1', 'max:744'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        abort_unless($authorization->has($actor, 'finance.policy.manage'), 403);

        return response()->json(['data' => $settings->configureMonthlyCostBasis($actor, (int) $data['monthly_cost_basis_hours'], $data['reason'], $audit)]);
    }

    public function expenseCategories(Request $request, FinanceSettingsService $settings, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($authorization->has($actor, 'finance.project.view') || $authorization->has($actor, 'finance.organization.view'), 403);

        return response()->json(['data' => $settings->expenseCategories()]);
    }

    public function updateExpenseAllocationMethod(Request $request, string $category, FinanceSettingsService $settings, ProjectFinanceAuthorization $authorization, OrganizationAudit $audit): JsonResponse
    {
        $allowed = config('project_finance.allocation_methods', ['direct', 'equal', 'by_project_hours', 'by_headcount', 'by_revenue_share', 'manual']);
        $data = $request->validate([
            'allocation_method' => ['required', Rule::in($allowed)],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $actor = $this->actor($request);
        abort_unless($authorization->has($actor, 'finance.policy.manage'), 403);

        return response()->json(['data' => $settings->updateAllocationMethod($actor, (int) $category, $data['allocation_method'], $data['reason'], $audit)]);
    }

    public function details(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $filters = $this->dateFilters($request);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project);

        return response()->json(['data' => $finance->projectDetails($actor, $model, $filters['from'] ?? null, $filters['to'] ?? null)]);
    }

    public function export(Request $request, string $project, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization, ?ReportExportService $exports = null)
    {
        $filters = $this->dateFilters($request);
        $format = $request->validate(['format' => ['sometimes', 'string', 'in:csv,xlsx,pdf']])['format'] ?? 'csv';
        $exports ??= app(ReportExportService::class);
        $actor = $this->actor($request);
        $model = $authorization->assertProject($actor, (int) $project);
        $report = $finance->report($actor, $model, $filters['from'] ?? null, $filters['to'] ?? null);

        $rows = [
            ['Project Code', $report['project']['code']],
            ['Project Name', $report['project']['name']],
            ['Currency', $report['currency']],
            ['Contract Value', $report['contract_value']],
            ['Approved Budget', $report['approved_budget'] ?? ''],
            ['Work Completed (%)', (string) $report['work_completed_percent']],
            ['Revenue Earned', $report['earned_revenue']],
            ['Invoiced Revenue', $report['invoiced_revenue']],
            ['Cash Received', $report['cash_received']],
            ['Outstanding Receivables', $report['outstanding_receivables']],
            ['Employee Cost', $report['employee_cost']],
            ['Fixed Expenses', $report['fixed_expenses']],
            ['Vendor Expenses', $report['vendor_expenses']],
            ['Other Expenses', $report['other_expenses']],
            ['Total Project Cost', $report['total_project_cost']],
            ['Profit / Loss', $report['profit']],
            ['Profit Margin (%)', $report['profit_margin_percent'] ?? 'N/A'],
        ];

        $csv = "Metric,Value\n";
        foreach ($rows as [$k, $v]) {
            $csv .= '"'.str_replace('"', '""', (string) $k).'","'.str_replace('"', '""', (string) $v)."\"\n";
        }

        // Same format choice as the admin/attendance exports (PDF §9):
        // CSV stays the default; XLSX and PDF reuse ReportExportService.
        if ($format === 'xlsx') {
            return response($exports->xlsx(['Metric', 'Value'], $rows, 'Project finance', 'Project finance — '.$model->project_code), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="project-finance-'.$model->project_code.'.xlsx"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($format === 'pdf') {
            return response($exports->pdf('Project finance — '.$model->project_code, ['Metric', 'Value'], $rows,
                'Generated '.now('UTC')->toIso8601String().'.'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="project-finance-'.$model->project_code.'.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="project-finance-'.$model->project_code.'.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function vendors(Request $request, ProjectFinanceService $finance, ProjectFinanceAuthorization $authorization): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($authorization->has($actor, 'finance.project.view') || $authorization->has($actor, 'finance.expenses.submit'), 403);

        return response()->json(['data' => $finance->listVendors()]);
    }

    public function createVendor(Request $request, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate([
            'vendor_code' => ['required', 'string', 'alpha_dash:ascii', 'max:48'],
            'name' => ['required', 'string', 'max:190'],
            'contact_name' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $finance->createVendor($this->actor($request), $data)], 201);
    }

    public function recordVendorPayment(Request $request, string $expense, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate([
            'payment_status' => ['required', Rule::in(['partially_paid', 'paid'])],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json([
            'data' => $finance->recordVendorPayment(
                $this->actor($request),
                ProjectExpense::query()->findOrFail((int) $expense),
                $data['payment_status'],
                $data['paid_on'],
                $data['reason'],
            ),
        ]);
    }

    public function lockPeriod(Request $request, ProjectFinanceService $finance): JsonResponse
    {
        $data = $request->validate([
            'period_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $finance->lockPeriod($this->actor($request), $data['period_month'], $data['reason'])], 201);
    }

    private function dateFilters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if (isset($data['from'], $data['to'])) {
            abort_if((new \DateTimeImmutable($data['from']))->diff(new \DateTimeImmutable($data['to']))->days > 366, 422);
        }

        return $data;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
