<?php

namespace App\Services\Employees;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ApprovalReminderService
{
    public function __construct(private readonly NotificationPublisher $notifications) {}

    public function run(?string $automationType = null): int
    {
        $sent = 0;
        if ($automationType === null || $automationType === 'approval_reminders') {
            $sent += $this->approvalReminders();
        }
        if ($automationType === null || $automationType === 'work_summary_reminders') {
            $sent += $this->ownerReminders('work_summary.reminder', 'attendance_work_summaries', 'pending', 'created_at', 'work_summary', 'attendance_work_summary');
        }
        if ($automationType === null || $automationType === 'attendance_exception_reminders') {
            $sent += $this->ownerReminders('attendance_exception.reminder', 'attendance_exceptions', 'open', 'raised_at_utc', 'attendance_exception', 'attendance_exception');
        }

        return $sent;
    }

    private function approvalReminders(): int
    {
        $rule = DB::table('notification_rules')->where('event_key', 'approval.reminder')
            ->where('status', 'active')->where('enabled', true)->orderByDesc('version')->first();
        if ($rule === null) {
            return 0;
        }
        $conditions = json_decode($rule->conditions ?: '{}', true);
        $after = $conditions['after_minutes'] ?? null;
        $repeat = $conditions['repeat_minutes'] ?? null;
        if (! is_int($after) || ! is_int($repeat) || $after < 5 || $after > 10080 || $repeat < 5 || $repeat > 10080) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC');
        $cutoff = $now->subMinutes($after);
        $sent = 0;
        $types = [
            'employee_wfh' => ['table' => 'employee_wfh_requests', 'status' => 'pending', 'permission' => 'wfh.requests.decide', 'category' => 'wfh'],
            'overtime_request' => ['table' => 'overtime_requests', 'status' => 'submitted', 'permission' => 'overtime.requests.review.direct', 'category' => 'overtime'],
            'leave_application' => ['table' => 'leave_applications', 'status' => 'pending', 'permission' => 'leave.applications.review.direct', 'category' => 'leave'],
            'leave_cancellation' => ['table' => 'leave_applications', 'status' => 'approved', 'permission' => 'leave.applications.review.direct', 'category' => 'leave'],
        ];
        foreach ($types as $type => $domain) {
            $records = DB::table('approval_records as approvals')
                ->join($domain['table'].' as requests', 'requests.id', '=', 'approvals.request_id')
                ->where('approvals.request_type', $type)->where('approvals.decision', 'pending')
                ->where('requests.status', $domain['status'])->where('approvals.requested_at_utc', '<=', $cutoff)
                ->orderBy('approvals.requested_at_utc')->limit(100)
                ->get(['approvals.request_id', 'approvals.requested_at_utc', 'approvals.assigned_to_user_id', 'requests.employee_id']);
            foreach ($records as $record) {
                $reviewer = $this->notifications->assignedReviewer((int) $record->employee_id, $domain['permission']);
                if ($reviewer === null || ($record->assigned_to_user_id !== null && (int) $record->assigned_to_user_id !== $reviewer)) {
                    continue;
                }
                $minutes = CarbonImmutable::parse($record->requested_at_utc, 'UTC')->diffInMinutes($now);
                $occurrence = (int) floor(($minutes - $after) / $repeat);
                $created = $this->notifications->publish($reviewer, 'approval.reminder', $domain['category'], $type,
                    (int) $record->request_id, 'Approval reminder', 'A pending request in your reporting scope needs review.',
                    'approval.reminder.'.$occurrence, $domain['permission']);
                $sent += (int) $created;
            }
        }

        $tcrReports = DB::table('daily_tcr_reports')->whereIn('status', ['submitted', 'pending_review'])
            ->whereNotNull('submitted_at_utc')->where('submitted_at_utc', '<=', $cutoff)
            ->orderBy('submitted_at_utc')->orderBy('id')->limit(100)
            ->get(['id', 'employee_id', 'submitted_at_utc']);
        foreach ($tcrReports as $report) {
            $permission = 'tcr.review.direct';
            $reviewer = $this->notifications->assignedReviewer((int) $report->employee_id, $permission);
            if ($reviewer === null) {
                $permission = 'tcr.review.team';
                $reviewer = $this->notifications->assignedTeamReviewer((int) $report->employee_id, $permission);
            }
            if ($reviewer === null) {
                continue;
            }
            $minutes = CarbonImmutable::parse($report->submitted_at_utc, 'UTC')->diffInMinutes($now);
            $occurrence = (int) floor(($minutes - $after) / $repeat);
            $created = $this->notifications->publish($reviewer, 'approval.reminder', 'tcr', 'daily_tcr_report',
                (int) $report->id, 'TCR review reminder', 'A submitted daily time report needs review.',
                'approval.reminder.'.$occurrence, $permission);
            $sent += (int) $created;
        }

        $corrections = DB::table('attendance_correction_requests')->where('status', 'pending')
            ->where('created_at', '<=', $cutoff)->orderBy('created_at')->limit(100)
            ->get(['id', 'employee_id', 'created_at']);
        foreach ($corrections as $correction) {
            $reviewer = $this->notifications->assignedReviewer((int) $correction->employee_id, 'attendance.corrections.review.team');
            if ($reviewer === null) {
                continue;
            }
            $minutes = CarbonImmutable::parse($correction->created_at, 'UTC')->diffInMinutes($now);
            $occurrence = (int) floor(($minutes - $after) / $repeat);
            $created = $this->notifications->publish($reviewer, 'approval.reminder', 'attendance_correction',
                'attendance_correction_request', (int) $correction->id, 'Approval reminder',
                'A pending request in your reporting scope needs review.', 'approval.reminder.'.$occurrence,
                'attendance.corrections.review.team');
            $sent += (int) $created;
        }

        return $sent;
    }

    private function ownerReminders(string $eventKey, string $table, string $status, string $timestamp, string $category, string $referenceType): int
    {
        $rule = DB::table('notification_rules')->where('event_key', $eventKey)
            ->where('status', 'active')->where('enabled', true)->orderByDesc('version')->first();
        if ($rule === null) {
            return 0;
        }
        $conditions = json_decode($rule->conditions ?: '{}', true);
        $after = $conditions['after_minutes'] ?? null;
        $repeat = $conditions['repeat_minutes'] ?? null;
        if (! is_int($after) || ! is_int($repeat) || $after < 5 || $after > 10080 || $repeat < 5 || $repeat > 10080) {
            return 0;
        }
        $now = CarbonImmutable::now('UTC');
        $rows = DB::table($table.' as records')->join('employees as employees', 'employees.id', '=', 'records.employee_id')
            ->where('records.status', $status)->where('records.'.$timestamp, '<=', $now->subMinutes($after))
            ->orderBy('records.'.$timestamp)->limit(100)
            ->get(['records.id', 'records.'.$timestamp.' as started_at_utc', 'employees.user_id']);
        $sent = 0;
        foreach ($rows as $row) {
            if ($row->user_id === null) {
                continue;
            }
            $minutes = CarbonImmutable::parse($row->started_at_utc, 'UTC')->diffInMinutes($now);
            $occurrence = (int) floor(($minutes - $after) / $repeat);
            $sent += (int) $this->notifications->publish((int) $row->user_id, $eventKey, $category, $referenceType,
                (int) $row->id, 'Work record reminder', 'A pending work record needs your review.',
                $eventKey.'.'.$occurrence);
        }

        return $sent;
    }
}
