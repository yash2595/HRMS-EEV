<?php

namespace App\Services\Attendance;

use App\Support\RequestMemo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only integration seam for Developer 2's TCR module.
 *
 * The module contract is: latest employee/work-date report with status
 * submitted|pending|missing, its report id and submission time. This adapter never changes TCR.
 */
class TcrAttendanceEvidenceReader
{
    /** @return array{status: 'submitted'|'pending'|'missing', report_id: int|null, approved_minutes: int|null, submitted_at_utc: string|null} */
    public function forEmployeeOnWorkDate(int $employeeId, string $workDate): array
    {
        // Legacy/minimal schemas may not have submitted_at_utc yet: only
        // select it when the column exists, and read it null-safely.
        $columns = ['id', 'status'];
        if (RequestMemo::hasColumn('daily_tcr_reports', 'submitted_at_utc')) {
            $columns[] = 'submitted_at_utc';
        }
        $report = DB::table('daily_tcr_reports')
            ->where('employee_id', $employeeId)
            ->where('work_date', $workDate)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first($columns);

        if ($report === null) {
            return ['status' => 'missing', 'report_id' => null, 'approved_minutes' => null, 'submitted_at_utc' => null];
        }

        $approvedMinutes = in_array($report->status, ['approved', 'locked'], true)
            ? (int) DB::table('tcr_entries')->where('daily_tcr_report_id', $report->id)->sum('duration_minutes')
            : null;

        return [
            'status' => in_array($report->status, ['submitted', 'approved', 'locked'], true) ? 'submitted' : 'pending',
            'report_id' => (int) $report->id,
            'approved_minutes' => $approvedMinutes,
            'submitted_at_utc' => $report->submitted_at_utc ?? null,
        ];
    }
}
