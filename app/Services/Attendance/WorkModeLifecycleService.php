<?php

namespace App\Services\Attendance;

use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeWfhRequest;
use App\Models\User;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

class WorkModeLifecycleService
{
    public function __construct(
        private readonly WorkModeService $workModes,
        private readonly WfhEligibilityResolver $wfhEligibility,
    ) {}

    public function closeEmployeeWithinTransaction(
        int $employeeId,
        CarbonImmutable $effectiveAt,
        ?User $actor,
        string $reason,
        ?string $attendanceMode = null,
        ?CarbonImmutable $windowStartsAt = null,
        ?CarbonImmutable $windowEndsAt = null,
    ): int {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-mode lifecycle changes must share the owning transaction.');
        }

        $sessions = AttendanceSession::query()
            ->where('employee_id', $employeeId)
            ->where('status', 'active')
            ->whereNotNull('check_in_at_utc')
            ->whereNull('check_out_at_utc')
            ->when($attendanceMode !== null, fn ($query) => $query->where('work_mode', $attendanceMode))
            ->when($windowStartsAt !== null, fn ($query) => $query->where('check_in_at_utc', '>=', $windowStartsAt))
            ->when($windowEndsAt !== null, fn ($query) => $query->where('check_in_at_utc', '<', $windowEndsAt))
            ->whereHas('workModeIntervals', fn ($query) => $query->whereNull('ended_at_utc'))
            ->orderBy('attendance_day_id')->orderBy('id')
            ->get(['id', 'attendance_day_id']);

        $closed = 0;
        foreach ($sessions as $candidate) {
            AttendanceDay::query()->whereKey($candidate->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($candidate->getKey())
                ->where('employee_id', $employeeId)->lockForUpdate()->firstOrFail();
            $before = AttendanceSession::query()->whereKey($session->getKey())
                ->whereHas('workModeIntervals', fn ($query) => $query->whereNull('ended_at_utc'))
                ->exists();
            $this->workModes->closeActiveForSession($session, $actor, $reason, $effectiveAt);
            $closed += (int) $before;
        }

        return $closed;
    }

    public function closeRevokedWfhWithinTransaction(
        Employee $employee,
        EmployeeWfhRequest $request,
        User $actor,
        CarbonImmutable $revokedAt,
    ): int {
        if ($this->wfhEligibility->isEligible($employee, $revokedAt)) {
            return 0;
        }

        return $this->closeEmployeeWithinTransaction(
            (int) $employee->getKey(),
            $revokedAt,
            $actor,
            'access_revoked',
            'remote',
            CarbonImmutable::instance($request->starts_at_utc)->utc(),
            CarbonImmutable::instance($request->ends_at_utc)->utc(),
        );
    }

    public function reconcileExpiredWfh(int $batchSize = 200): int
    {
        $batchSize = min(max(1, $batchSize), 1000);
        $now = CarbonImmutable::now('UTC');
        $lastId = 0;
        $closed = 0;

        do {
            $candidates = DB::table('attendance_work_mode_intervals as interval')
                ->join('attendance_sessions as session', 'session.id', '=', 'interval.attendance_session_id')
                ->whereNull('interval.ended_at_utc')
                ->where('interval.id', '>', $lastId)
                ->where('session.work_mode', 'remote')
                ->where('session.status', 'active')
                ->whereNotNull('session.check_in_at_utc')
                ->whereNull('session.check_out_at_utc')
                ->orderBy('interval.id')
                ->limit($batchSize)
                ->get(['interval.id as interval_id', 'interval.employee_id', 'interval.attendance_day_id', 'interval.attendance_session_id']);

            foreach ($candidates as $candidate) {
                $lastId = (int) $candidate->interval_id;
                $closed += DB::transaction(function () use ($candidate, $now): int {
                    $employee = Employee::query()->whereKey($candidate->employee_id)->lockForUpdate()->first();
                    if ($employee === null || $this->wfhEligibility->isEligible($employee, $now)) {
                        return 0;
                    }

                    AttendanceDay::query()->whereKey($candidate->attendance_day_id)->lockForUpdate()->firstOrFail();
                    $session = AttendanceSession::query()->whereKey($candidate->attendance_session_id)
                        ->where('employee_id', $employee->getKey())->where('work_mode', 'remote')
                        ->where('status', 'active')->whereNull('check_out_at_utc')->lockForUpdate()->first();
                    if ($session === null) {
                        return 0;
                    }

                    $interval = $session->workModeIntervals()->whereKey($candidate->interval_id)
                        ->whereNull('ended_at_utc')->lockForUpdate()->first();
                    if ($interval === null) {
                        return 0;
                    }

                    $boundary = $this->lastContinuousWfhBoundary((int) $employee->getKey(), CarbonImmutable::instance($interval->started_at_utc)->utc(), $now);
                    if ($boundary === null || $boundary['at']->lessThanOrEqualTo($interval->started_at_utc)) {
                        return 0;
                    }

                    $this->workModes->closeActiveForSession(
                        $session,
                        $boundary['actor'],
                        $boundary['reason'],
                        $boundary['at'],
                    );

                    return 1;
                }, 3);
            }
        } while ($candidates->count() === $batchSize);

        return $closed;
    }

    /** @return array{at: CarbonImmutable, actor: User|null, reason: string}|null */
    private function lastContinuousWfhBoundary(int $employeeId, CarbonImmutable $intervalStartedAt, CarbonImmutable $now): ?array
    {
        $requests = EmployeeWfhRequest::query()->where('employee_id', $employeeId)
            ->whereIn('status', ['approved', 'revoked'])
            ->where('starts_at_utc', '<=', $now)
            ->where('ends_at_utc', '>', $intervalStartedAt)
            ->orderBy('starts_at_utc')->get([
                'starts_at_utc', 'ends_at_utc', 'status', 'revoked_at_utc', 'revoked_by_user_id',
            ]);

        $windows = $requests->map(function (EmployeeWfhRequest $request): array {
            $end = CarbonImmutable::instance($request->ends_at_utc)->utc();
            $revokedAt = $request->revoked_at_utc === null ? null : CarbonImmutable::instance($request->revoked_at_utc)->utc();
            $revoked = $request->status === 'revoked' && $revokedAt !== null && $revokedAt->lessThan($end);
            if ($revoked) {
                $end = $revokedAt;
            }

            return [
                'start' => CarbonImmutable::instance($request->starts_at_utc)->utc(),
                'end' => $end,
                'actor' => $revoked ? $request->revokedBy()->first() : null,
                'reason' => $revoked ? 'access_revoked' : 'wfh_expired',
            ];
        })->filter(fn (array $window): bool => $window['end']->greaterThan($window['start']))->values();

        $end = null;
        $lastBoundary = null;
        foreach ($windows as $window) {
            if ($end === null) {
                if ($window['start']->greaterThan($intervalStartedAt) || ! $window['end']->greaterThan($intervalStartedAt)) {
                    continue;
                }
                $end = $window['end'];
                $lastBoundary = $window;

                continue;
            }

            if ($window['start']->greaterThan($end)) {
                break;
            }
            if ($window['end']->greaterThan($end)) {
                $end = $window['end'];
                $lastBoundary = $window;
            }
        }

        if ($end === null || $end->greaterThan($now)) {
            return null;
        }

        return ['at' => $end, 'actor' => $lastBoundary['actor'], 'reason' => $lastBoundary['reason']];
    }
}
