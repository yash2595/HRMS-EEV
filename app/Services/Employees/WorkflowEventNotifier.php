<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hierarchy-correct notification fan-out for spec-compliance events
 * (worker 2, 2026-12-14): policy acceptance, orientation completion,
 * DAP/CAP/TAP/PIP + letter issue/update, incentive decision, salary-slip
 * upload, employee exit, KPI submit/review.
 *
 * Every send goes through NotificationPublisher, so the seeded
 * notification_rules govern channels (in_app + email attempt) and the
 * occurrence key dedupes repeat calls. All methods fail soft: a
 * notification problem must never roll back the business transaction
 * that triggered it (same contract as NotificationPublisher::publish).
 */
class WorkflowEventNotifier
{
    /** Event key => recipient-rule labels stored on the seeded rule. */
    public const EVENTS = [
        'onboarding.policy_accepted' => ['hr'],
        'onboarding.orientation_completed' => ['employee', 'hr'],
        'performance.plan_issued' => ['employee'],
        'performance.plan_updated' => ['employee'],
        'performance.plan_acknowledged' => ['issuer'],
        'incentive.decided' => ['employee', 'requester'],
        'salary.slip_uploaded' => ['employee'],
        'employee.exit_initiated' => ['employee', 'hr', 'reporting_manager'],
        'employee.exit_completed' => ['hr', 'reporting_manager'],
        'performance.kpi_submitted' => ['reporting_manager'],
        'performance.kpi_reviewed' => ['employee'],
        'work_task.due_reminder' => ['assignee'],
        'work_task.overdue' => ['assignee', 'assigner', 'team_lead'],
    ];

    public function __construct(private readonly NotificationPublisher $publisher) {}

    public function notifyUser(?int $userId, string $event, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrence = null, ?string $permission = null): bool
    {
        if ($userId === null || $userId < 1 || ! $this->tablesReady()) {
            return false;
        }

        return $this->publisher->publish($userId, $event, $category, $referenceType, $referenceId, $title, $body, $occurrence, $permission);
    }

    public function notifyEmployee(?int $employeeId, string $event, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrence = null): bool
    {
        return $this->notifyUser($this->employeeUserId($employeeId), $event, $category, $referenceType, $referenceId, $title, $body, $occurrence);
    }

    /** Active HR holders of $permission (NotificationPublisher::hrRecipients). */
    public function notifyHr(string $permission, string $event, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrence = null, ?int $excludeUserId = null): int
    {
        if (! $this->tablesReady()) {
            return 0;
        }
        $sent = 0;
        try {
            foreach ($this->publisher->hrRecipients($permission) as $userId) {
                if ($excludeUserId !== null && $userId === $excludeUserId) {
                    continue;
                }
                $sent += (int) $this->publisher->publish($userId, $event, $category, $referenceType, $referenceId, $title, $body, $occurrence, $permission);
            }
        } catch (\Throwable $exception) {
            Log::warning('workflow_event.hr_notify_failed', ['event_key' => $event, 'exception_class' => $exception::class]);
        }

        return $sent;
    }

    /**
     * The employee's hierarchy reviewer: team lead (team permission)
     * first, then direct reporting manager, then organisation-wide
     * holder in the reporting chain — same resolution as TCR/overtime.
     */
    public function notifyReviewer(int $employeeId, string $teamPermission, string $directPermission, ?string $allPermission, string $event, string $category, string $referenceType, int $referenceId, string $title, string $body, ?string $occurrence = null, ?int $excludeUserId = null): bool
    {
        if (! $this->tablesReady()) {
            return false;
        }
        try {
            $resolved = $this->publisher->assignedTeamOrDirectReviewer($employeeId, $teamPermission, $directPermission, $allPermission);
        } catch (\Throwable $exception) {
            Log::warning('workflow_event.reviewer_resolve_failed', ['event_key' => $event, 'exception_class' => $exception::class]);

            return false;
        }
        if ($resolved === null || ($excludeUserId !== null && $resolved['user_id'] === $excludeUserId)) {
            return false;
        }

        return $this->publisher->publish($resolved['user_id'], $event, $category, $referenceType, $referenceId, $title, $body, $occurrence, $resolved['permission']);
    }

    public function employeeUserId(?int $employeeId): ?int
    {
        if ($employeeId === null || $employeeId < 1 || ! RequestMemo::hasTable('employees')) {
            return null;
        }
        try {
            $userId = DB::table('employees')->where('id', $employeeId)->value('user_id');
        } catch (\Throwable) {
            return null;
        }

        return $userId === null ? null : (int) $userId;
    }

    public function employeeName(?int $employeeId): string
    {
        if ($employeeId === null || ! RequestMemo::hasTable('employees') || ! RequestMemo::hasTable('users')) {
            return 'An employee';
        }
        try {
            $name = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.id', $employeeId)->value('users.name');
        } catch (\Throwable) {
            return 'An employee';
        }

        return is_string($name) && trim($name) !== '' ? trim($name) : 'An employee';
    }

    private function tablesReady(): bool
    {
        return RequestMemo::hasTable('notifications') && RequestMemo::hasTable('notification_rules');
    }
}
