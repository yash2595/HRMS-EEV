<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\ReportExportService;
use App\Services\Attendance\WorkflowEfficiencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Workflow efficiency report: task completion vs tracked time,
 * hierarchy-scoped like monthly analytics, with CSV/XLSX/PDF export
 * through ReportExportService (same rows, only the format changes).
 */
class WorkflowEfficiencyController extends Controller
{
    public function show(Request $request, WorkflowEfficiencyService $efficiency): JsonResponse
    {
        $filters = $this->filters($request);
        $report = $efficiency->report($this->actor($request), $filters['from'], $filters['to'],
            $filters['employee_id'], $filters['team_id']);

        return response()->json(['data' => $efficiency->present($report)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, WorkflowEfficiencyService $efficiency, ReportExportService $exports): StreamedResponse|Response
    {
        $filters = $this->filters($request);
        $format = $request->validate(['format' => ['sometimes', 'string', 'in:csv,xlsx,pdf']])['format'] ?? 'csv';
        $report = $efficiency->report($this->actor($request), $filters['from'], $filters['to'],
            $filters['employee_id'], $filters['team_id']);
        [$headers, $rows] = $efficiency->exportTable($report);
        $from = $report['period']['from'];
        $to = $report['period']['to'];
        $title = "Workflow efficiency {$from} to {$to}";

        if ($format === 'xlsx') {
            return response($exports->xlsx($headers, $rows, 'Workflow efficiency', $title), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="workflow-efficiency-'.$from.'-'.$to.'.xlsx"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        if ($format === 'pdf') {
            return response($exports->pdf($title, $headers, $rows,
                'Generated '.now()->toIso8601String().' · Task completion vs tracked time; not a KPI score.'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="workflow-efficiency-'.$from.'-'.$to.'.pdf"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'w');
            // Neutralise spreadsheet formula injection, same guard as XLSX.
            $safe = static fn ($value) => is_string($value) && preg_match('/\A[=+\-@\t\r]/', $value) === 1
                ? "'".$value : $value;
            fputcsv($output, $headers);
            foreach ($rows as $row) {
                fputcsv($output, array_map($safe, $row));
            }
            fclose($output);
        }, 'workflow-efficiency-'.$from.'-'.$to.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array{from: string|null, to: string|null, employee_id: int|null, team_id: int|null} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return [
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'employee_id' => isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            'team_id' => isset($data['team_id']) ? (int) $data['team_id'] : null,
        ];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
