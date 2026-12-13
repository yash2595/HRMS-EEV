<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\ReportExportService;
use App\Services\Employees\AdminDashboardService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class AdminDashboardController extends Controller
{
    public function __invoke(Request $request, WorkspaceContext $workspaces, AdminDashboardService $dashboard): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $workspace = $workspaces->activeWorkspace($request, $actor);
        abort_unless(is_array($workspace) && in_array('organization.dashboard.view', $workspace['permissions'] ?? [], true), 403);

        $filters = $this->filters($request);

        return response()->json(['data' => $dashboard->dashboard($actor, $filters)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, WorkspaceContext $workspaces, AdminDashboardService $dashboard, OrganizationAudit $audit, ?ReportExportService $exports = null): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $workspace = $workspaces->activeWorkspace($request, $actor);
        abort_unless(is_array($workspace) && in_array('organization.dashboard.view', $workspace['permissions'] ?? [], true), 403);
        abort_unless(in_array('finance.organization.view', $workspace['permissions'] ?? [], true), 403);
        $exports ??= app(ReportExportService::class);
        $format = $request->validate(['format' => ['sometimes', 'string', 'in:csv,xlsx,pdf']])['format'] ?? 'csv';

        $data = $dashboard->dashboard($actor, $this->filters($request), true);
        $finance = $data['finance'];
        abort_unless(($finance['availability'] ?? null) === 'available', 503, 'The finance export is temporarily unavailable.');
        $financeData = $finance['data'] ?? null;
        abort_unless(
            is_array($financeData) && is_array($financeData['table']['data'] ?? null),
            503,
            'The finance export is temporarily unavailable.',
        );

        $rows = [['Project', 'Revenue (Earned)', 'Employee Cost', 'Fixed Cost', 'Vendor Cost', 'Other Expenses', 'Total Cost', 'Profit/Loss']];
        foreach ($financeData['table']['data'] as $row) {
            $rows[] = [
                $this->safeCsvText(trim(($row['project']['code'] ?? '').' · '.($row['project']['name'] ?? ''))),
                $row['currency'].' '.(string) $row['earned_revenue'], $row['currency'].' '.(string) $row['employee_cost'],
                $row['currency'].' '.(string) $row['fixed_expenses'], $row['currency'].' '.(string) $row['vendor_expenses'],
                $row['currency'].' '.(string) $row['other_expenses'], $row['currency'].' '.(string) $row['total_project_cost'],
                $row['currency'].' '.(string) $row['profit'],
            ];
        }
        if (is_array($financeData['totals'] ?? null)) {
            $totals = $financeData['totals'];
            $currency = (string) ($financeData['reporting_currency'] ?? 'INR');
            $rows[] = ['Company totals', $currency.' '.$totals['earned_revenue'], $currency.' '.$totals['employee_cost'],
                $currency.' '.$totals['fixed_expenses'], $currency.' '.$totals['vendor_expenses'],
                $currency.' '.$totals['other_expenses'], $currency.' '.$totals['total_project_cost'], $currency.' '.$totals['profit']];
        }

        $stream = fopen('php://temp', 'r+');
        abort_unless(is_resource($stream), 500);
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '\\');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        abort_if($csv === false, 500);

        $audit->record($actor, 'organization.dashboard.finance.exported', 'organization_dashboard_export', null, null, [
            'filters' => $data['filters'], 'row_count' => count($financeData['table']['data']),
            'reporting_currency' => $financeData['reporting_currency'] ?? null, 'generated_at_utc' => $data['generated_at_utc'],
            'format' => $format,
        ]);

        if ($format === 'xlsx') {
            return response($exports->xlsx($rows[0], array_slice($rows, 1), 'Finance', 'Organization finance dashboard'), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="organization-finance-dashboard.xlsx"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($format === 'pdf') {
            return response($exports->pdf('Organization finance dashboard', $rows[0], array_slice($rows, 1),
                'Generated '.$data['generated_at_utc'].' · '.$data['filters']['from'].' to '.$data['filters']['to'].'.'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="organization-finance-dashboard.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="organization-finance-dashboard.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $maxPerPage = max(1, (int) config('admin_dashboard.max_per_page', 100));
        $defaultPerPage = min($maxPerPage, max(1, (int) config('admin_dashboard.default_per_page', 20)));
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'department_id' => ['sometimes', 'integer', 'exists:departments,id'],
            'project_id' => ['sometimes', 'integer', 'exists:projects,id'],
            'project_status' => ['sometimes', Rule::in(config('projects.project_statuses', ['planning', 'active', 'on_hold', 'completed', 'cancelled', 'archived']))],
            'client' => ['sometimes', 'string', 'max:120'],
            'sort_by' => ['sometimes', Rule::in(config('admin_dashboard.project_sort_fields'))],
            'sort_direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$maxPerPage],
            'appraisal_per_page' => ['sometimes', 'integer', 'min:1', 'max:'.$maxPerPage],
        ]);
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::now($timezone)->toDateString();
        $to = $validated['to'] ?? $today;
        $from = $validated['from'] ?? CarbonImmutable::parse($to, $timezone)
            ->subDays(max(0, (int) config('admin_dashboard.default_range_days', 7) - 1))->toDateString();
        $rangeDays = CarbonImmutable::parse($from, $timezone)->diffInDays(CarbonImmutable::parse($to, $timezone));
        abort_if($from > $to || $rangeDays > (int) config('admin_dashboard.max_filter_days', 366), 422);

        return $validated + [
            'from' => $from, 'to' => $to,
            'sort_by' => 'project_code', 'sort_direction' => 'asc', 'page' => 1,
            'per_page' => $defaultPerPage,
            'appraisal_per_page' => $defaultPerPage,
        ];
    }

    private function safeCsvText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1 ? "'".$value : $value;
    }
}
