<?php

namespace App\Services\Desktop;

use App\Models\AttendanceSession;
use App\Models\DesktopActivityInterval;
use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Live presence picture for the SSE feed (audit #11/#20).
 *
 * Lightweight by design: one small query per tick per caller (today's
 * activity for the caller, open session, device heartbeat) and, for
 * Admin/HR, one org snapshot query. No new infra, no Reverb/WebSocket.
 * The existing 15s presence polling endpoints stay as the fallback.
 */
class LiveUpdatesService
{
    public function __construct(private readonly EmployeeScopedAuthorization $authorization) {}

    /** @return array<string, mixed> */
    public function presenceFor(User $actor): array
    {
        $now = CarbonImmutable::now('UTC');
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $employeeId = $this->authorization->activeEmployeeId($actor);

        $todayStats = ['active_seconds' => 0, 'idle_seconds' => 0, 'unknown_seconds' => 0];
        $presence = 'offline';
        $lastActivityState = null;
        if ($employeeId !== null) {
            $rows = DesktopActivityInterval::query()
                ->join('attendance_days as days', 'days.id', '=', 'desktop_activity_intervals.attendance_day_id')
                ->where('desktop_activity_intervals.employee_id', $employeeId)
                ->where('days.work_date', $today)
                ->whereRaw('(SELECT policy_decisions.countable FROM attendance_policy_decisions AS policy_decisions WHERE policy_decisions.desktop_activity_interval_id = desktop_activity_intervals.id ORDER BY policy_decisions.evaluated_at_utc DESC, policy_decisions.id DESC LIMIT 1) = ?', [1])
                ->get(['desktop_activity_intervals.activity_state', 'desktop_activity_intervals.started_at_utc', 'desktop_activity_intervals.ended_at_utc']);
            foreach ($rows as $row) {
                $seconds = CarbonImmutable::parse($row->ended_at_utc)->getTimestamp()
                    - CarbonImmutable::parse($row->started_at_utc)->getTimestamp();
                if ($row->activity_state === 'system_active') {
                    $todayStats['active_seconds'] += $seconds;
                } elseif ($row->activity_state === 'system_idle') {
                    $todayStats['idle_seconds'] += $seconds;
                }
            }
            // Presence truth: credential-valid device only, heartbeat
            // inside [now-onlineWindow, now+skew], AND bound to a live
            // portal session of this user. An unbound ghost heartbeating
            // from an old profile must not make the own-portal presence
            // claim system_active.
            $device = DesktopDevice::query()->where('employee_id', $employeeId)->where('status', 'active')
                ->whereNotNull('access_token_id')
                ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
                ->orderByDesc('last_heartbeat_at_utc')
                ->first(['id', 'employee_id', 'app_version', 'last_heartbeat_at_utc', 'last_activity_state']);
            $onlineSeconds = app(PolicySettings::class)->desktopPresenceOnlineSeconds();
            $heartbeatAt = $device?->last_heartbeat_at_utc === null
                ? null
                : CarbonImmutable::parse($device->last_heartbeat_at_utc)->utc();
            $bound = false;
            if ($device !== null) {
                try {
                    $bound = app(DesktopSessionHandoffService::class)
                        ->activeSystemAccessSessionId($device, $actor, $now) !== null;
                } catch (\Throwable) {
                    $bound = false;
                }
            }
            if ($device !== null && $heartbeatAt !== null && $bound
                && $heartbeatAt->addSeconds($onlineSeconds)->greaterThanOrEqualTo($now)
                && $heartbeatAt->lessThanOrEqualTo($now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30))))) {
                $lastActivityState = $device->last_activity_state;
                $presence = $lastActivityState === 'system_idle' ? 'idle' : 'active';
            }
        }

        $openSession = $employeeId === null ? null : AttendanceSession::query()
            ->where('employee_id', $employeeId)->where('status', 'active')
            ->whereNotNull('check_in_at_utc')->whereNull('check_out_at_utc')
            ->orderByDesc('check_in_at_utc')->first(['id', 'check_in_at_utc']);
        if ($openSession === null && $presence !== 'offline') {
            // Heartbeat without an open session (e.g. between clock-out and
            // next clock-in) is not "working" presence.
            $presence = 'offline';
        }

        $active = $todayStats['active_seconds'];
        $idle = $todayStats['idle_seconds'];
        $productive = max(0, ($openSession === null ? 0 : $now->getTimestamp() - CarbonImmutable::parse($openSession->check_in_at_utc)->getTimestamp()) - $idle);

        return [
            'type' => 'presence',
            'employee_id' => $employeeId,
            'presence' => $presence,
            'last_activity_state' => $lastActivityState,
            'device_id' => isset($device) && $device !== null ? (int) $device->getKey() : null,
            'app_version' => $device->app_version ?? null,
            'last_heartbeat_at_utc' => isset($heartbeatAt) && $heartbeatAt !== null ? $heartbeatAt->toIso8601String() : null,
            'heartbeat_age_seconds' => isset($heartbeatAt) && $heartbeatAt !== null
                ? $now->getTimestamp() - $heartbeatAt->getTimestamp() : null,
            'bound_to_current_session' => $bound ?? false,
            'clocked_in' => $openSession !== null,
            'session_id' => $openSession === null ? null : (int) $openSession->getKey(),
            'clock_in_at_utc' => $openSession === null ? null : CarbonImmutable::parse($openSession->check_in_at_utc)->utc()->toIso8601String(),
            'today' => [
                'date' => $today,
                'active_seconds' => $active,
                'idle_seconds' => $idle,
                'productive_seconds' => $productive,
                'productivity_percent' => ($active + $idle) > 0 ? (int) round($active / ($active + $idle) * 100) : null,
            ],
            'server_time_utc' => $now->toIso8601String(),
        ];
    }

    public function canSeeOrgSnapshot(User $actor): bool
    {
        return $this->authorization->hasPermission($actor, 'desktop.presence.view.all')
            || $this->authorization->hasPermission($actor, 'attendance.history.view.all');
    }

    /** @return array<string, mixed> */
    public function orgSnapshot(User $actor): array
    {
        $now = CarbonImmutable::now('UTC');
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $onlineSeconds = app(PolicySettings::class)->desktopPresenceOnlineSeconds();

        $devices = DesktopDevice::query()->where('status', 'active')
            ->whereNotNull('access_token_id')
            ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
            ->whereNotNull('last_heartbeat_at_utc')
            ->get(['employee_id', 'last_heartbeat_at_utc', 'last_activity_state']);
        $active = $idle = $offline = 0;
        $idleEmployees = [];
        $onlineIds = [];
        foreach ($devices as $device) {
            $heartbeatAt = CarbonImmutable::parse($device->last_heartbeat_at_utc)->utc();
            $online = $heartbeatAt->addSeconds($onlineSeconds)->greaterThanOrEqualTo($now)
                && $heartbeatAt->lessThanOrEqualTo($now->addSeconds(max(0, (int) config('desktop.maximum_future_skew_seconds', 30))));
            if (! $online) {
                $offline++;
                continue;
            }
            $onlineIds[] = (int) $device->employee_id;
            if ($device->last_activity_state === 'system_idle') {
                $idle++;
                $idleEmployees[] = (int) $device->employee_id;
            } else {
                $active++;
            }
        }
        // Employees with no active device at all are offline too; count them
        // only when the caller can see the org (this is the admin snapshot).
        $employeesWithoutDevice = DB::table('employees')
            ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')
            ->whereNotIn('id', DesktopDevice::query()->where('status', 'active')
                ->whereNotNull('access_token_id')
                ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))
                ->select('employee_id'))
            ->count();
        $offline += (int) $employeesWithoutDevice;

        $latestIdle = [];
        if ($idleEmployees !== []) {
            $latestIdle = DB::table('desktop_activity_intervals as dai')
                ->join('attendance_days as days', 'days.id', '=', 'dai.attendance_day_id')
                ->join('employees as e', 'e.id', '=', 'dai.employee_id')
                ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
                ->whereIn('dai.employee_id', array_slice(array_unique($idleEmployees), 0, 10))
                ->where('days.work_date', $today)
                ->where('dai.activity_state', 'system_idle')
                ->orderByDesc('dai.ended_at_utc')
                ->limit(10)
                ->get(['dai.employee_id', 'e.employee_number', 'u.name as full_name', 'dai.started_at_utc', 'dai.ended_at_utc'])
                ->map(fn ($row): array => [
                    'employee_id' => (int) $row->employee_id,
                    'employee_number' => $row->employee_number,
                    'full_name' => $row->full_name,
                    'idle_since_utc' => CarbonImmutable::parse($row->started_at_utc)->utc()->toIso8601String(),
                ])->all();
        }

        return [
            'type' => 'org_snapshot',
            'counts' => ['active' => $active, 'idle' => $idle, 'offline' => $offline],
            'latest_idle_employees' => $latestIdle,
            'server_time_utc' => $now->toIso8601String(),
        ];
    }
}
