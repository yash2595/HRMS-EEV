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
            'employee_wfh' => ['table' => 'employee_wfh_requests', 'status' => 'pending', 'permission' => 'wfh.requests.decide', 'all_permission' => 'wfh.requests.decide.all', 'category' => 'wfh'],
            // Overtime leaf reviewer is the Team Leader (review.team);
            // review.direct alone resolved to nobody for leaf employees.
            'overtime_request' => ['table' => 'overtime_requests', 'status' => 'submitted', 'team_permission' => 'overtime.requests.review.team', 'permission' => 'overtime.requests.review.direct', 'all_permission' => 'overtime.requests.review.all', 'category' => 'overtime'],
            'leave_application' => ['table' => 'leave_applications', 'status' => 'pending', 'permission' => 'leave.applications.review.direct', 'category' => 'leave'],
            'leave_cancellation' => ['table' => 'leave_applications', 'status' => 'approved', 'permission' => 'leave.applications.review.direct', 'category' => 'leave'],
            'official_duty' => ['table' => 'official_duty_requests', 'status' => 'pending', 'permission' => 'official-duty.requests.decide', 'all_permission' => 'official-duty.requests.decide.all', 'category' => 'official_duty'],
        ];
        foreach ($types as $type => $domain) {
            $records = DB::table('approval_records as approvals')
                ->join($domain['table'].' as requests', 'requests.id', '=', 'approvals.request_id')
                ->where('approvals.request_type', $type)->where('approvals.decision', 'pending')
                ->where('requests.status', $domain['status'])->where('approvals.requested_at_utc', '<=', $cutoff)
                ->orderBy('approvals.requested_at_utc')->limit(100)
                ->get(['approvals.request_id', 'approvals.requested_at_utc', 'approvals.assigned_to_user_id', 'requests.employee_id']);
            foreach ($records as $record) {
                $resolved = isset($domain['team_permission'])
                    ? $this->notifications->assignedTeamOrDirectReviewer((int) $record->employee_id, $domain['team_permission'], $domain['permission'], $domain['all_permission'] ?? null)
                    : $this->assignedDirectOrAllReviewer((int) $record->employee_id, $domain['permission'], $domain['all_permission'] ?? null);
                $reviewer = $resolved['user_id'] ?? null;
                if ($reviewer === null || ($record->assigned_to_user_id !== null && (int) $record->assigned_to_user_id !== $reviewer)) {
                    continue;
                }
                $minutes = CarbonImmutable::parse($record->requested_at_utc, 'UTC')->diffInMinutes($now);
                $occurrence = (int) floor(($minutes - $after) / $repeat);
                $created = $this->notifications->publish($reviewer, 'approval.reminder', $domain['category'], $type,
                    (int) $record->request_id, 'Approval reminder', 'A pending request in your reporting scope needs review.',
                    'approval.reminder.'.$occurrence, $resolved['permission']);
                $sent += (int) $created;
            }
        }

        $tcrReports = DB::table('daily_tcr_reports')->whereIn('status', ['submitted', 'pending_review'])
            ->whereNotNull('submitted_at_utc')->where('submitted_at_utc', '<=', $cutoff)
            ->orderBy('submitted_at_utc')->orderBy('id')->limit(100)
            ->get(['id', 'employee_id', 'submitted_at_utc']);
        foreach ($tcrReports as $report) {
            // Same team-first resolution as TCR submission notification.
            $resolved = $this->notifications->assignedTeamOrDirectReviewer((int) $report->employee_id,
                'tcr.review.team', 'tcr.review.direct', 'tcr.review.all');
            if ($resolved === null) {
                continue;
            }
            $permission = $resolved['permission'];
            $reviewer = $resolved['user_id'];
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
            $resolved = $this->notifications->assignedCorrectionReviewer((int) $correction->employee_id);
            if ($resolved === null) {
                continue;
            }
            $minutes = CarbonImmutable::parse($correction->created_at, 'UTC')->diffInMinutes($now);
            $occurrence = (int) floor(($minutes - $after) / $repeat);
            $created = $this->notifications->publish($resolved['user_id'], 'approval.reminder', 'attendance_correction',
                'attendance_correction_request', (int) $correction->id, 'Approval reminder',
                'A pending request in your reporting scope needs review.', 'approval.reminder.'.$occurrence,
                $resolved['permission']);
            $sent += (int) $created;
        }

        return $sent;
    }

    /** @return array{user_id: int, permission: string}|null */
    private function assignedDirectOrAllReviewer(int $employeeId, string $permission, ?string $allPermission): ?array
    {
        $reviewerId = $this->notifications->assignedReviewer($employeeId, $permission);
        if ($reviewerId !== null) {
            return ['user_id' => $reviewerId, 'permission' => $permission];
        }
        if ($allPermission !== null) {
            $orgReviewerId = $this->notifications->assignedReviewer($employeeId, $allPermission);
            if ($orgReviewerId !== null) {
                return ['user_id' => $orgReviewerId, 'permission' => $allPermission];
            }
        }

        return null;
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
