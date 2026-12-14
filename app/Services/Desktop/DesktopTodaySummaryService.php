<?php

namespace App\Services\Desktop;

use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;

/**
 * Companion today-summary (Dec 2026): the exact Activity Breakdown buckets
 * the employee dashboard shows, derived from the same
 * WorkModeService::dailySummary() payload the portal reads
 * (GET /api/v1/attendance/me/days/{date}/work-mode-summary), so the desktop
 * companion and the dashboard can never disagree about today's totals.
 * The derivation mirrors EmployeeWorkspace.tsx: buckets come from
 * live_activity (always present, includes an open session), and the
 * productivity header prefers the completed activity.productivity_percent,
 * falling back to the live observed ratio.
 */
class DesktopTodaySummaryService
{
    public function __construct(
        private readonly WorkModeService $workModes,
        private readonly WorkspaceContext $workspace,
    ) {}

    /** @return array<string, mixed> */
    public function forDevice(DesktopDevice $device): array
    {
        $employee = $device->employee;
        $actor = $employee?->user;
        abort_unless($employee !== null && $actor instanceof User, 401);

        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $nowUtc = CarbonImmutable::now('UTC');
        $workDate = $nowUtc->setTimezone($timezone)->toDateString();

        $summary = $this->dailySummaryAsSelf($actor, (int) $employee->getKey(), $workDate);

        return $this->derive($summary, $workDate, $timezone, $nowUtc);
    }

    /**
     * dailySummary() authorizes through the workspace context on the
     * request (EmployeeScopedAuthorization::hasPermission), which the
     * portal's workspace.context middleware normally installs. A device
     * request only carries that context when a portal session binding is
     * confirmed (AuthenticateDesktopDevice) — but the companion must show
     * the employee their own totals even with the portal closed. So, like
     * WebSocketLiveHub, install the actor's own workspace that grants
     * viewing their own attendance history, evaluate, and restore the
     * previous attributes. The employee is always the device owner, so
     * this can only ever expose their own day.
     *
     * @return array<string, mixed>
     */
    private function dailySummaryAsSelf(User $actor, int $employeeId, string $workDate): array
    {
        $workspace = $this->ownHistoryWorkspace($actor);
        if ($workspace === null) {
            // No workspace grants viewing own history: let dailySummary
            // deny exactly as the dashboard would in this context.
            return $this->workModes->dailySummary($actor, $employeeId, $workDate);
        }

        $attributes = app('request')->attributes;
        $keys = ['workspace.user_id', 'workspace.role_id', 'workspace.role_name', 'workspace.invalidated'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = $attributes->get($key);
        }
        try {
            $attributes->set('workspace.user_id', (int) $actor->getKey());
            $attributes->set('workspace.role_id', $workspace['id']);
            $attributes->set('workspace.role_name', $workspace['name']);
            $attributes->set('workspace.invalidated', false);

            return $this->workModes->dailySummary($actor, $employeeId, $workDate);
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    $attributes->remove($key);
                } else {
                    $attributes->set($key, $value);
                }
            }
        }
    }

    /** @return array{id: int, name: string, permissions: list<string>}|null */
    private function ownHistoryWorkspace(User $actor): ?array
    {
        $workspaces = $this->workspace->workspacesFor($actor);
        foreach (['attendance.history.view-own', 'attendance.history.view.all', 'attendance.history.view.team', 'attendance.history.view.department'] as $permission) {
            $candidates = array_values(array_filter(
                $workspaces,
                static fn (array $workspace): bool => in_array($permission, $workspace['permissions'], true),
            ));
            if ($candidates !== []) {
                // Prefer the plain Employee workspace: it is the view the
                // dashboard Activity Breakdown is read from.
                foreach ($candidates as $candidate) {
                    if ($candidate['name'] === 'Employee') {
                        return $candidate;
                    }
                }

                return $candidates[0];
            }
        }

        return null;
    }

    /**
     * Pure derivation from a dailySummary() payload — kept separate from
     * forDevice() so the bucket mapping is unit-testable without a device.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function derive(array $summary, string $workDate, string $businessTimezone, CarbonImmutable $generatedAtUtc): array
    {
        $live = is_array($summary['live_activity'] ?? null) ? $summary['live_activity'] : [];
        $completedProductivity = $summary['activity']['productivity_percent'] ?? null;
        $liveProductivity = $live['productivity_percent'] ?? null;

        return [
            'work_date' => $workDate,
            'business_timezone' => $businessTimezone,
            'generated_at_utc' => $generatedAtUtc->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'gross_seconds' => (int) ($live['gross_recorded_seconds'] ?? 0),
            'system_active_seconds' => (int) ($live['observed_system_active_seconds'] ?? 0),
            'idle_seconds' => (int) ($live['observed_system_idle_seconds'] ?? 0),
            'non_system_seconds' => (int) ($live['declared_non_system_seconds'] ?? 0),
            'break_seconds' => (int) ($live['break_seconds'] ?? 0),
            'offline_unverified_seconds' => (int) ($live['observed_offline_seconds'] ?? 0)
                + (int) ($live['observed_unclassified_seconds'] ?? 0),
            'unknown_seconds' => (int) ($live['unknown_or_unverified_seconds'] ?? 0),
            'productive_seconds' => (int) ($live['productive_hours_seconds'] ?? 0),
            'verified_productive_seconds' => (int) ($live['verified_productive_seconds'] ?? 0),
            'counted_active_seconds' => (int) ($live['system_active_seconds'] ?? 0),
            'counted_idle_seconds' => (int) ($live['system_idle_seconds'] ?? 0),
            'excluded_idle_seconds' => (int) ($live['approved_excluded_idle_seconds'] ?? 0),
            'productivity_percent' => $completedProductivity !== null
                ? (int) $completedProductivity
                : ($liveProductivity !== null ? (int) $liveProductivity : null),
            'synced_interval_count' => (int) ($live['synced_interval_count'] ?? 0),
            'active_session_open' => (bool) ($live['active_session_open'] ?? false),
        ];
    }
}
