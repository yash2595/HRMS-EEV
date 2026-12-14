<?php

namespace App\Services\Desktop;

use App\Models\DesktopActivityInterval;
use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class DesktopPresenceService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly DesktopPresenceMetricsCalculator $metrics,
    ) {}

    public function forActor(User $actor, int $perPage = 50): LengthAwarePaginator
    {
        if ($this->authorization->hasPermission($actor, 'desktop.presence.view.all')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.all', ['organization']);
        } elseif ($this->authorization->hasPermission($actor, 'desktop.presence.view.department')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.department', ['self', 'direct_reports', 'indirect_reports']);
        } elseif ($this->authorization->hasPermission($actor, 'desktop.presence.view.team')) {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view.team', ['self', 'shared_teams']);
        } else {
            $employees = $this->authorization->employees($actor, 'desktop.presence.view-own', ['self']);
        }

        $now = CarbonImmutable::now('UTC');
        $todayDate = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();

        // Presence truth: only credential-valid devices (token issued and
        // not expired) may appear as present; a revoked/expired-credential
        // row heartbeating in the past is not a connected companion.
        $page = DesktopDevice::query()
            ->with('employee.user')
            ->whereIn('employee_id', $employees->select('employees.id'))
            ->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->orderByRaw('last_heartbeat_at_utc IS NULL')
            ->orderByDesc('last_heartbeat_at_utc')
            ->orderBy('id')
            ->paginate(min(max($perPage, 1), 100));

        $employeeIds = collect($page->items())->pluck('employee_id')->unique()->values()->all();
        $todayStats = [];
        if ($employeeIds !== []) {
            $rows = DesktopActivityInterval::query()
                ->join('attendance_days as days', 'days.id', '=', 'desktop_activity_intervals.attendance_day_id')
                ->whereIn('desktop_activity_intervals.employee_id', $employeeIds)
                ->where('days.work_date', $todayDate)
                ->whereRaw('(SELECT policy_decisions.countable FROM attendance_policy_decisions AS policy_decisions WHERE policy_decisions.desktop_activity_interval_id = desktop_activity_intervals.id ORDER BY policy_decisions.evaluated_at_utc DESC, policy_decisions.id DESC LIMIT 1) = ?', [1])
                ->get([
                    'desktop_activity_intervals.employee_id',
                    'desktop_activity_intervals.activity_state',
                    'desktop_activity_intervals.connectivity_state',
                    'desktop_activity_intervals.started_at_utc',
                    'desktop_activity_intervals.ended_at_utc',
                ]);

            foreach ($rows->groupBy('employee_id') as $employeeId => $employeeRows) {
                $todayStats[(int) $employeeId] = $this->metrics->aggregate($employeeRows);
            }
        }

        // Read once, not once per device row (each read is a settings
        // round trip against the remote DB).
        $onlineCutoff = $now->subSeconds(app(PolicySettings::class)->desktopPresenceOnlineSeconds());
        $futureBound = $now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30)));

        // Current idle episode per device (2026-12-14): the dashboard
        // idle banner needs the exact live idle duration, which the
        // day totals cannot give. Only for devices whose last heartbeat
        // says system_idle and is still fresh: aggregate the contiguous
        // idle slices (the companion checkpoints every ~15s) ending
        // near now into one episode. Slices are per-device so another
        // machine's idle never inflates this row.
        $currentIdleByDevice = [];
        $idleDeviceIds = collect($page->items())
            ->filter(fn (DesktopDevice $device): bool => $device->last_work_state === 'system_work'
                && $device->last_activity_state === 'system_idle'
                && $device->last_heartbeat_at_utc !== null
                && $device->last_heartbeat_at_utc->greaterThanOrEqualTo($onlineCutoff))
            ->map(fn (DesktopDevice $device): int => (int) $device->getKey())
            ->values()->all();
        if ($idleDeviceIds !== []) {
            $idleRows = DesktopActivityInterval::query()
                ->whereIn('desktop_device_id', $idleDeviceIds)
                ->where('activity_state', 'system_idle')
                ->where('ended_at_utc', '>=', $now->subHours(12)->format('Y-m-d H:i:s.u'))
                ->where('ended_at_utc', '<=', $futureBound->format('Y-m-d H:i:s.u'))
                ->orderBy('desktop_device_id')->orderBy('started_at_utc')->orderBy('id')
                ->get(['desktop_device_id', 'started_at_utc', 'ended_at_utc']);
            foreach ($idleRows->groupBy('desktop_device_id') as $deviceId => $rows) {
                $episodeStart = null;
                $episodeEnd = null;
                $episodeSeconds = 0;
                foreach ($rows as $row) {
                    $started = CarbonImmutable::parse($row->started_at_utc, 'UTC');
                    $ended = CarbonImmutable::parse($row->ended_at_utc, 'UTC');
                    if ($ended->lessThanOrEqualTo($started)) {
                        continue;
                    }
                    if ($episodeEnd !== null && $started->lessThanOrEqualTo($episodeEnd->addSeconds(30))) {
                        $countedFrom = $started->greaterThan($episodeEnd) ? $started : $episodeEnd;
                        if ($ended->greaterThan($countedFrom)) {
                            $episodeSeconds += (int) $countedFrom->diffInSeconds($ended);
                        }
                        if ($ended->greaterThan($episodeEnd)) {
                            $episodeEnd = $ended;
                        }
                    } else {
                        $episodeStart = $started;
                        $episodeEnd = $ended;
                        $episodeSeconds = (int) $started->diffInSeconds($ended);
                    }
                }
                // Only a chain that reaches (nearly) now is the CURRENT
                // episode; an old finished episode is not live idle.
                if ($episodeStart !== null && $episodeEnd !== null
                    && $episodeEnd->greaterThanOrEqualTo($now->subSeconds(120))) {
                    $currentIdleByDevice[(int) $deviceId] = [
                        'current_idle_since_utc' => $episodeStart->format('Y-m-d\TH:i:s.u\Z'),
                        // Slices end at the last checkpoint; the employee
                        // is still idle at this heartbeat, so extend to now.
                        'current_idle_seconds' => $episodeSeconds + max(0, (int) $episodeEnd->diffInSeconds($now)),
                    ];
                }
            }
        }

        return $page->through(static function (DesktopDevice $device) use ($onlineCutoff, $futureBound, $now, $todayStats, $currentIdleByDevice): array {
            $connectionState = $device->last_heartbeat_at_utc === null
                ? 'unknown'
                : ($device->last_heartbeat_at_utc->greaterThanOrEqualTo($onlineCutoff)
                    && $device->last_heartbeat_at_utc->lessThanOrEqualTo($futureBound) ? 'online' : 'offline');

            $workState = 'unknown';
            if ($connectionState === 'online') {
                $workState = $device->last_work_state === 'system_work'
                    ? ($device->last_activity_state === 'system_active' ? 'system_active' : ($device->last_activity_state === 'system_idle' ? 'system_idle' : 'unknown'))
                    : (string) $device->last_work_state;
            }

            $eid = (int) $device->employee_id;
            $stat = $todayStats[$eid] ?? [
                'active_seconds' => 0,
                'idle_seconds' => 0,
                'unverified_seconds' => 0,
                'interval_count' => 0,
            ];
            $totalTracked = $stat['active_seconds'] + $stat['idle_seconds'];
            $productivity = $totalTracked > 0 ? (int) round(($stat['active_seconds'] / $totalTracked) * 100) : null;
            $emp = $device->employee;
            $empName = $emp ? (trim(($emp->first_name ?? '') . ' ' . ($emp->last_name ?? '')) ?: $emp->user?->name) : 'Employee';

            return [
                'employee_id' => $eid,
                'employee_name' => $empName,
                'device_id' => (int) $device->getKey(),
                'device_name' => $device->device_name,
                'platform' => $device->platform,
                'connection_state' => $connectionState,
                'work_state' => $workState,
                'last_heartbeat_at_utc' => $device->last_heartbeat_at_utc?->format('Y-m-d\TH:i:s.u\Z'),
                'app_version' => $device->app_version,
                'heartbeat_age_seconds' => $device->last_heartbeat_at_utc === null
                    ? null
                    : $now->getTimestamp() - $device->last_heartbeat_at_utc->getTimestamp(),
                'credential_valid' => true,
                'today_active_seconds' => $stat['active_seconds'],
                'today_idle_seconds' => $stat['idle_seconds'],
                'today_unverified_seconds' => $stat['unverified_seconds'],
                'today_interval_count' => $stat['interval_count'],
                'today_productivity_percent' => $productivity,
                'current_idle_since_utc' => $workState === 'system_idle'
                    ? ($currentIdleByDevice[(int) $device->getKey()]['current_idle_since_utc'] ?? null)
                    : null,
                'current_idle_seconds' => $workState === 'system_idle'
                    ? ($currentIdleByDevice[(int) $device->getKey()]['current_idle_seconds'] ?? null)
                    : null,
            ];
        });
    }
}
