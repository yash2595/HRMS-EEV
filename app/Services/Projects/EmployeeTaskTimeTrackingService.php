<?php

namespace App\Services\Projects;

use App\Models\Employee;
use App\Models\EmployeeTaskTimeInterval;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Attendance\TaskTimeCalculator;
use App\Services\Employees\OfficialDutyEligibilityResolver;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeTaskTimeTrackingService
{
    public function __construct(
        private readonly ProjectAccess $access,
        private readonly TaskTimeCalculator $calculator,
        private readonly WfhEligibilityResolver $wfh,
        private readonly OfficialDutyEligibilityResolver $officialDuty,
    ) {}

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    public function start(User $actor, int $projectId, int $taskId, string $eventId, array $client): EmployeeTaskTimeInterval
    {
        return $this->begin($actor, $projectId, $taskId, $eventId, $client, 'start');
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    public function resume(User $actor, int $projectId, int $taskId, string $eventId, array $client): EmployeeTaskTimeInterval
    {
        return $this->begin($actor, $projectId, $taskId, $eventId, $client, 'resume');
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    private function begin(User $actor, int $projectId, int $taskId, string $eventId, array $client, string $operation): EmployeeTaskTimeInterval
    {
        $eventId = strtolower($eventId);

        return DB::transaction(function () use ($actor, $projectId, $taskId, $eventId, $client, $operation): EmployeeTaskTimeInterval {
            $project = Project::query()->whereKey($projectId)->lockForUpdate()->firstOrFail();
            $employee = $this->lockEmployee($actor);
            $hash = $this->eventHash($operation, $actor, $projectId, $taskId, $client);
            $replay = $this->startReplay($employee->id, $eventId, $hash);
            if ($replay !== null) {
                return $replay;
            }
            $this->assertEventUnused((int) $employee->id, $eventId);

            $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
                ->with('project')->lockForUpdate()->firstOrFail();
            $this->authorizeTask($actor, $task, $employee);
            $now = CarbonImmutable::now('UTC');
            $assignment = $this->lockCurrentAssignment((int) $employee->id, $taskId, $now);
            $this->lockCurrentMembership($projectId, (int) $employee->id, $now);
            $context = $this->authorizedContext($employee, $now, $client);
            $workDate = $this->workDate($context, $now);
            $this->validateProjectAndTaskDates($project, $task, $workDate);

            if ($operation === 'resume') {
                $last = EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                    ->orderByDesc('id')->lockForUpdate()->first();
                if ($last === null || $last->end_reason !== 'paused'
                    || (int) $last->project_id !== $projectId || (int) $last->project_task_id !== $taskId) {
                    throw new ConflictHttpException('Only the most recently paused task can be resumed.');
                }
            }

            if (EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                ->whereNull('ended_at_utc')->lockForUpdate()->exists()) {
                throw new ConflictHttpException('Another task timer is already active for this employee.');
            }
            $this->assertNoOverlap((int) $employee->id, $now, $now, null, true);

            return $this->insertInterval(
                $employee, $actor, $projectId, $taskId, (int) $assignment->id,
                $context, $client, $eventId, $hash, $now,
            );
        }, 3);
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client
     * @return array{ended:EmployeeTaskTimeInterval,started:EmployeeTaskTimeInterval}
     */
    public function switch(User $actor, int $currentProjectId, int $currentTaskId, int $nextProjectId, int $nextTaskId, string $eventId, array $client): array
    {
        if ($currentProjectId === $nextProjectId && $currentTaskId === $nextTaskId) {
            throw ValidationException::withMessages(['next_task_id' => 'Choose a different task to switch.']);
        }
        $eventId = strtolower($eventId);

        return DB::transaction(function () use ($actor, $currentProjectId, $currentTaskId, $nextProjectId, $nextTaskId, $eventId, $client): array {
            $projectIds = array_values(array_unique([$currentProjectId, $nextProjectId]));
            sort($projectIds, SORT_NUMERIC);
            $projects = Project::query()->whereIn('id', $projectIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($projects->count() === count($projectIds), 404);
            $employee = $this->lockEmployee($actor);
            $hash = $this->eventHash('switch', $actor, $currentProjectId, $currentTaskId, $client, [
                'next_project_id' => $nextProjectId, 'next_task_id' => $nextTaskId,
            ]);
            $replay = $this->switchReplay((int) $employee->id, $eventId, $hash);
            if ($replay !== null) {
                return $replay;
            }
            $this->assertEventUnused((int) $employee->id, $eventId);

            $taskIds = array_values(array_unique([$currentTaskId, $nextTaskId]));
            sort($taskIds, SORT_NUMERIC);
            $tasks = ProjectTask::query()->whereIn('id', $taskIds)->orderBy('id')->with('project')->lockForUpdate()->get()->keyBy('id');
            $currentTask = $tasks->get($currentTaskId);
            $nextTask = $tasks->get($nextTaskId);
            abort_if($currentTask === null || $nextTask === null
                || (int) $currentTask->project_id !== $currentProjectId
                || (int) $nextTask->project_id !== $nextProjectId, 404);

            $open = EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                ->whereNull('ended_at_utc')->lockForUpdate()->first();
            if ($open === null || (int) $open->project_id !== $currentProjectId
                || (int) $open->project_task_id !== $currentTaskId) {
                throw new ConflictHttpException('The active task timer changed. Refresh before switching.');
            }
            $this->authorizeTask($actor, $nextTask, $employee);
            $now = CarbonImmutable::now('UTC');
            $assignment = $this->lockCurrentAssignment((int) $employee->id, $nextTaskId, $now);
            $this->lockCurrentMembership($nextProjectId, (int) $employee->id, $now);
            $context = $this->authorizedContext($employee, $now, $client);
            $workDate = $this->workDate($context, $now);
            $this->validateProjectAndTaskDates($projects->get($nextProjectId), $nextTask, $workDate);
            $closeAt = $now;
            $closeReason = 'switched';
            $expired = $this->expiredBoundary($open, $now);
            if ($expired !== null && $expired['at']->greaterThan($open->started_at_utc)) {
                $closeAt = $expired['at'];
                $closeReason = $expired['reason'];
            }
            $this->closeInterval($open, $actor, $closeReason, $eventId, $hash, $closeAt);
            $this->assertNoOverlap((int) $employee->id, $now, $now, (int) $open->id, true);
            $started = $this->insertInterval(
                $employee, $actor, $nextProjectId, $nextTaskId, (int) $assignment->id,
                $context, $client, $eventId, $hash, $now,
            );

            return ['ended' => $open->fresh(), 'started' => $started];
        }, 3);
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    public function pause(User $actor, int $projectId, int $taskId, string $eventId, array $client): EmployeeTaskTimeInterval
    {
        return $this->endByEmployee($actor, $projectId, $taskId, $eventId, $client, 'paused');
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    public function pauseCurrent(User $actor, string $eventId, array $client): ?EmployeeTaskTimeInterval
    {
        $eventId = strtolower($eventId);

        return DB::transaction(function () use ($actor, $eventId, $client): ?EmployeeTaskTimeInterval {
            $employee = $this->lockEmployee($actor);
            $now = CarbonImmutable::now('UTC');
            $this->assertCurrentAccessSession($employee, $client, $now);
            $interval = EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                ->whereNull('ended_at_utc')->lockForUpdate()->first();

            if ($interval === null) {
                $previous = EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                    ->where('ended_event_id', $eventId)->first();
                if ($previous === null) {
                    $this->assertEventUnused((int) $employee->id, $eventId);

                    return null;
                }

                $hash = $this->eventHash('paused', $actor, (int) $previous->project_id, (int) $previous->project_task_id, $client);

                return $this->endReplay((int) $employee->id, $eventId, $hash);
            }

            $hash = $this->eventHash('paused', $actor, (int) $interval->project_id, (int) $interval->project_task_id, $client);
            $this->assertEventUnused((int) $employee->id, $eventId);
            $closeAt = $now;
            $closeReason = 'paused';
            $expired = $this->expiredBoundary($interval, $now);
            if ($expired !== null && $expired['at']->greaterThan($interval->started_at_utc)) {
                $closeAt = $expired['at'];
                $closeReason = $expired['reason'];
            }
            $this->closeInterval($interval, $actor, $closeReason, $eventId, $hash, $closeAt);

            return $interval->fresh();
        }, 3);
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    public function stop(User $actor, int $projectId, int $taskId, string $eventId, array $client): EmployeeTaskTimeInterval
    {
        return $this->endByEmployee($actor, $projectId, $taskId, $eventId, $client, 'stopped');
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client */
    private function endByEmployee(User $actor, int $projectId, int $taskId, string $eventId, array $client, string $reason): EmployeeTaskTimeInterval
    {
        $eventId = strtolower($eventId);

        return DB::transaction(function () use ($actor, $projectId, $taskId, $eventId, $client, $reason): EmployeeTaskTimeInterval {
            $employee = $this->lockEmployee($actor);
            $hash = $this->eventHash($reason, $actor, $projectId, $taskId, $client);
            $replay = $this->endReplay((int) $employee->id, $eventId, $hash);
            if ($replay !== null) {
                return $replay;
            }
            $this->assertEventUnused((int) $employee->id, $eventId);
            $this->assertCurrentAccessSession($employee, $client, CarbonImmutable::now('UTC'));
            $interval = EmployeeTaskTimeInterval::query()->where('employee_id', $employee->id)
                ->whereNull('ended_at_utc')->lockForUpdate()->first();
            if ($interval === null || (int) $interval->project_id !== $projectId
                || (int) $interval->project_task_id !== $taskId) {
                throw new ConflictHttpException('There is no matching active task timer.');
            }
            $now = CarbonImmutable::now('UTC');
            $closeAt = $now;
            $closeReason = $reason;
            $expired = $this->expiredBoundary($interval, $now);
            if ($expired !== null && $expired['at']->greaterThan($interval->started_at_utc)) {
                $closeAt = $expired['at'];
                $closeReason = $expired['reason'];
            }
            $this->closeInterval($interval, $actor, $closeReason, $eventId, $hash, $closeAt);

            return $interval->fresh();
        }, 3);
    }

    public function current(User $actor): ?EmployeeTaskTimeInterval
    {
        $employeeId = $this->access->employeeId($actor);
        abort_if($employeeId === null, 403);

        return EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)
            ->whereNull('ended_at_utc')->with(['project', 'task'])->first();
    }

    /**
     * Whole-day task time, or — when $attendanceSessionId is given — only
     * that session's intervals and totals. The session scope is what the
     * clock-out pre-fill uses: the logout cap is per-session, so a second
     * same-day session must not be pre-filled with the morning session's
     * work (2026-12-14). A session belonging to another employee is a 404,
     * never a leak of their intervals.
     *
     * @return array<string, mixed>
     */
    public function daily(User $actor, string $workDate, ?int $attendanceSessionId = null): array
    {
        $employeeId = $this->access->employeeId($actor);
        abort_if($employeeId === null, 403);
        if ($attendanceSessionId !== null) {
            $ownsSession = DB::table('attendance_sessions')
                ->where('id', $attendanceSessionId)->where('employee_id', $employeeId)->exists();
            abort_unless($ownsSession, 404);
        }
        $day = DB::table('attendance_days')->where('employee_id', $employeeId)->where('work_date', $workDate)->first();
        $timezone = $day->work_timezone ?? DB::table('official_duty_requests')->where('employee_id', $employeeId)
            ->where('duty_date', $workDate)->whereIn('status', ['approved', 'revoked'])->value('work_timezone')
            ?? (string) config('app.business_timezone', 'Asia/Kolkata');
        try {
            $zone = new DateTimeZone($timezone);
        } catch (\Throwable) {
            throw new ConflictHttpException('The work timezone for this day is invalid.');
        }
        $localStart = new DateTimeImmutable($workDate.' 00:00:00', $zone);
        $localEnd = $localStart->modify('+1 day');
        $dayStart = $localStart->setTimezone(new DateTimeZone('UTC'));
        $dayEnd = $localEnd->setTimezone(new DateTimeZone('UTC'));
        $dayStartText = $dayStart->format('Y-m-d H:i:s.u');
        $dayEndText = $dayEnd->format('Y-m-d H:i:s.u');
        $now = CarbonImmutable::now('UTC')->toDateTimeImmutable();

        $authorized = [];
        $sessionsQuery = DB::table('attendance_sessions as sessions')
            ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
            ->where('sessions.employee_id', $employeeId)->where('sessions.status', 'active')
            ->where('days.status', '!=', 'void')
            ->whereNotNull('sessions.check_in_at_utc')->where('sessions.check_in_at_utc', '<', $dayEndText)
            ->where(fn ($query) => $query->whereNull('sessions.check_out_at_utc')->orWhere('sessions.check_out_at_utc', '>', $dayStartText));
        if ($attendanceSessionId !== null) {
            $sessionsQuery->where('sessions.id', $attendanceSessionId);
        }
        $sessions = $sessionsQuery->get(['sessions.id', 'sessions.check_in_at_utc', 'sessions.check_out_at_utc']);
        foreach ($sessions as $session) {
            $this->appendClipped($authorized, $session->check_in_at_utc, $session->check_out_at_utc ?? $now, $dayStart, $dayEnd);
        }

        // Official-duty intervals are not tied to an attendance session, so
        // they only count toward the whole-day view, never a session scope.
        $dutyIntervals = $attendanceSessionId !== null ? collect() : DB::table('official_duty_intervals as intervals')
            ->join('official_duty_requests as requests', 'requests.id', '=', 'intervals.official_duty_request_id')
            ->where('intervals.employee_id', $employeeId)->whereIn('requests.status', ['approved', 'revoked'])
            ->where('intervals.starts_at_utc', '<', $dayEndText)->where('intervals.ends_at_utc', '>', $dayStartText)
            ->get(['intervals.starts_at_utc', 'intervals.ends_at_utc', 'requests.status', 'requests.decided_at_utc']);
        foreach ($dutyIntervals as $interval) {
            $end = $interval->status === 'revoked' && $interval->decided_at_utc !== null
                && $interval->decided_at_utc < $interval->ends_at_utc ? $interval->decided_at_utc : $interval->ends_at_utc;
            $this->appendClipped($authorized, $interval->starts_at_utc, $end, $dayStart, $dayEnd);
        }

        $breaks = [];
        if ($sessions->isNotEmpty()) {
            $sessionIds = $sessions->pluck('id')->all();
            foreach (DB::table('attendance_break_sessions')->whereIn('attendance_session_id', $sessionIds)
                ->where('started_at_utc', '<', $dayEndText)
                ->where(fn ($query) => $query->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $dayStartText))
                ->get(['started_at_utc', 'ended_at_utc']) as $break) {
                $this->appendClipped($breaks, $break->started_at_utc, $break->ended_at_utc ?? $now, $dayStart, $dayEnd);
            }
        }

        $rowsQuery = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)
            ->where('started_at_utc', '<', $dayEndText)
            ->where(fn ($query) => $query->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $dayStartText));
        if ($attendanceSessionId !== null) {
            $rowsQuery->where('attendance_session_id', $attendanceSessionId);
        }
        $rows = $rowsQuery
            ->with(['project:id,project_code,name', 'task:id,project_id,task_code,title'])
            ->orderBy('started_at_utc')->get();
        $taskRanges = [];
        foreach ($rows as $row) {
            $this->appendClipped($taskRanges, $row->started_at_utc, $row->ended_at_utc ?? $now, $dayStart, $dayEnd);
        }
        try {
            $durations = $this->calculator->durations($authorized, $breaks, $taskRanges);
        } catch (\InvalidArgumentException $exception) {
            throw new ConflictHttpException('Task-time evidence cannot be reconciled with the recorded work sessions.', $exception);
        }

        return [
            'work_date' => $workDate,
            'work_timezone' => $timezone,
            'attendance_session_id' => $attendanceSessionId,
            'eligible_work_seconds' => $durations['eligible_seconds'],
            'recorded_task_seconds' => $durations['allocated_seconds'],
            'unallocated_work_seconds' => $durations['unallocated_seconds'],
            'intervals' => $rows->map(fn (EmployeeTaskTimeInterval $row): array => [
                'id' => (int) $row->id,
                'attendance_session_id' => $row->attendance_session_id === null ? null : (int) $row->attendance_session_id,
                'project_id' => (int) $row->project_id,
                'project_code' => $row->project?->project_code,
                'project_name' => $row->project?->name,
                'task_id' => (int) $row->project_task_id,
                'task_code' => $row->task?->task_code,
                'task_title' => $row->task?->title,
                'started_at_utc' => $row->started_at_utc?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'ended_at_utc' => $row->ended_at_utc?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'end_reason' => $row->end_reason,
                'source' => $row->source,
            ])->all(),
            'duration_notice' => 'Recorded task time is not proof of task completion, approved TCR time, billable time, or payroll time.',
        ];
    }

    /** Must be called inside the owning lifecycle transaction after its employee lock. */
    public function closeEmployeeWithinTransaction(
        int $employeeId,
        CarbonImmutable $at,
        string $reason,
        ?int $actorUserId = null,
        ?int $projectId = null,
        ?int $taskId = null,
        ?int $deviceId = null,
        ?int $attendanceSessionId = null,
        ?int $accessSessionId = null,
        ?int $officialDutyRequestId = null,
    ): ?EmployeeTaskTimeInterval {
        $query = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->whereNull('ended_at_utc');
        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        }
        if ($taskId !== null) {
            $query->where('project_task_id', $taskId);
        }
        if ($deviceId !== null) {
            $query->where('desktop_device_id', $deviceId);
        }
        if ($attendanceSessionId !== null) {
            $query->where('attendance_session_id', $attendanceSessionId);
        }
        if ($accessSessionId !== null) {
            $query->where('system_access_session_id', $accessSessionId);
        }
        if ($officialDutyRequestId !== null) {
            $query->where('official_duty_request_id', $officialDutyRequestId);
        }
        $interval = $query->lockForUpdate()->first();
        if ($interval === null) {
            return null;
        }
        $at = $at->utc();
        // C12: same-instant close normalizes to start + 1 microsecond
        // so clock-out/break boundaries never fail on a task timer
        // started in the same instant.
        if ($at->lessThanOrEqualTo($interval->started_at_utc)) {
            $at = CarbonImmutable::parse($interval->started_at_utc, 'UTC')->addMicrosecond();
        }
        $eventId = $this->systemEventId((int) $interval->id, $reason, $at);
        $hash = hash('sha256', json_encode([
            'operation' => 'system_close', 'interval_id' => (int) $interval->id,
            'reason' => $reason, 'ended_at_utc' => $at->format('Y-m-d H:i:s.u'),
        ], JSON_THROW_ON_ERROR));
        $interval->forceFill([
            'ended_at_utc' => $at->format('Y-m-d H:i:s.u'),
            'end_reason' => $reason,
            'ended_by_user_id' => $actorUserId,
            'ended_event_id' => $eventId,
            'ended_event_hash' => $hash,
            'updated_at' => $at->format('Y-m-d H:i:s.u'),
        ])->save();

        return $interval->fresh();
    }

    /** Called inside a project-locked transaction; employee locks are acquired in ascending order. */
    public function closeProjectWithinTransaction(int $projectId, CarbonImmutable $at, string $reason, ?int $actorUserId = null): int
    {
        $employeeIds = DB::table('employee_task_time_intervals')->where('project_id', $projectId)
            ->whereNull('ended_at_utc')->orderBy('employee_id')->pluck('employee_id')->unique()->map(fn ($id): int => (int) $id)->all();
        if ($employeeIds === []) {
            return 0;
        }
        Employee::query()->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
        $closed = 0;
        foreach ($employeeIds as $employeeId) {
            if ($this->closeEmployeeWithinTransaction($employeeId, $at, $reason, $actorUserId, $projectId) !== null) {
                $closed++;
            }
        }

        return $closed;
    }

    public function reconcileExpired(int $limit = 200): int
    {
        $ids = DB::table('employee_task_time_intervals')->whereNull('ended_at_utc')
            ->orderBy('employee_id')->orderBy('id')->limit(max(1, min($limit, 1000)))->pluck('id');
        $closed = 0;
        foreach ($ids as $id) {
            $didClose = DB::transaction(function () use ($id): bool {
                $identity = DB::table('employee_task_time_intervals')->where('id', $id)->first(['employee_id']);
                if ($identity === null) {
                    return false;
                }
                Employee::query()->whereKey((int) $identity->employee_id)->lockForUpdate()->first();
                $interval = EmployeeTaskTimeInterval::query()->whereKey($id)->whereNull('ended_at_utc')->lockForUpdate()->first();
                if ($interval === null) {
                    return false;
                }
                $now = CarbonImmutable::now('UTC');
                $boundary = $this->expiredBoundary($interval, $now);
                if ($boundary === null || $boundary['at']->greaterThan($now)
                    || $boundary['at']->lessThanOrEqualTo($interval->started_at_utc)) {
                    return false;
                }
                $this->closeEmployeeWithinTransaction(
                    (int) $interval->employee_id, $boundary['at'], $boundary['reason'],
                    projectId: (int) $interval->project_id,
                    taskId: (int) $interval->project_task_id,
                    deviceId: $interval->desktop_device_id === null ? null : (int) $interval->desktop_device_id,
                    attendanceSessionId: $interval->attendance_session_id === null ? null : (int) $interval->attendance_session_id,
                    accessSessionId: (int) $interval->system_access_session_id,
                    officialDutyRequestId: $interval->official_duty_request_id === null ? null : (int) $interval->official_duty_request_id,
                );

                return true;
            }, 3);
            $closed += $didClose ? 1 : 0;
        }

        return $closed;
    }

    /** @return array{at:CarbonImmutable,reason:string}|null */
    private function expiredBoundary(EmployeeTaskTimeInterval $interval, CarbonImmutable $now): ?array
    {
        $boundaries = [];
        $add = static function (?string $value, string $reason) use (&$boundaries, $now): void {
            if ($value === null) {
                return;
            }
            try {
                $at = CarbonImmutable::parse($value, 'UTC')->utc();
            } catch (\Throwable) {
                return;
            }
            if ($at->lessThanOrEqualTo($now)) {
                $boundaries[] = ['at' => $at, 'reason' => $reason];
            }
        };

        $access = DB::table('system_access_sessions')->where('id', $interval->system_access_session_id)
            ->where('employee_id', $interval->employee_id)->first(['logged_in_at_utc', 'logged_out_at_utc']);
        if ($access !== null) {
            $add($access->logged_out_at_utc, 'access_session_ended');
            $maxHours = max(1, min(24, (int) config('desktop.maximum_browser_session_hours', 12)));
            $add(CarbonImmutable::parse($access->logged_in_at_utc, 'UTC')->addHours($maxHours)->format('Y-m-d H:i:s.u'), 'authorization_revoked');
        }

        if ($interval->attendance_session_id !== null) {
            $session = DB::table('attendance_sessions')->where('id', $interval->attendance_session_id)
                ->where('employee_id', $interval->employee_id)->first(['check_out_at_utc', 'work_mode', 'attendance_day_id']);
            if ($session !== null) {
                $add($session->check_out_at_utc, 'attendance_session_ended');
                if ($session->work_mode === 'remote') {
                    $wfh = DB::table('employee_wfh_requests')->where('employee_id', $interval->employee_id)
                        ->whereIn('status', ['approved', 'revoked'])->where('starts_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
                        ->orderBy('ends_at_utc')->first(['ends_at_utc', 'revoked_at_utc']);
                    if ($wfh !== null) {
                        $add($wfh->ends_at_utc, 'wfh_revoked');
                        $add($wfh->revoked_at_utc, 'wfh_revoked');
                    }
                }
            }
            $day = DB::table('attendance_days')->where('id', $session?->attendance_day_id ?? 0)->first(['work_timezone']);
            $timezone = (string) ($day->work_timezone ?? config('app.business_timezone', 'Asia/Kolkata'));
        } else {
            $timezone = (string) ($interval->officialDutyRequest()->value('work_timezone')
                ?? config('app.business_timezone', 'Asia/Kolkata'));
        }

        $assignment = DB::table('project_task_assignments')->where('id', $interval->project_task_assignment_id)
            ->where('project_task_id', $interval->project_task_id)->where('employee_id', $interval->employee_id)
            ->first(['status', 'effective_to_utc']);
        if ($assignment !== null) {
            $add($assignment->effective_to_utc, 'assignment_ended');
        }
        $membership = DB::table('project_members')->where('project_id', $interval->project_id)
            ->where('employee_id', $interval->employee_id)->where('effective_from_utc', '<=', $interval->started_at_utc)
            ->orderByDesc('effective_from_utc')->first(['status', 'effective_to_utc']);
        if ($membership !== null) {
            $add($membership->effective_to_utc, 'membership_ended');
        }

        $task = DB::table('project_tasks')->where('id', $interval->project_task_id)->first(['status', 'due_on']);
        if ($task !== null && $task->due_on !== null) {
            try {
                $add(CarbonImmutable::parse($task->due_on, $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u'), 'task_closed');
            } catch (\Throwable) {
                // Invalid stored timezone is handled as a blocked boundary, not guessed.
            }
        }
        $project = DB::table('projects')->where('id', $interval->project_id)->first(['status', 'ends_on']);
        if ($project !== null && $project->ends_on !== null) {
            try {
                $add(CarbonImmutable::parse($project->ends_on, $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u'), 'project_closed');
            } catch (\Throwable) {
                // Invalid stored timezone is handled as a blocked boundary, not guessed.
            }
        }

        if ($interval->official_duty_request_id !== null) {
            $request = DB::table('official_duty_requests')->where('id', $interval->official_duty_request_id)
                ->where('employee_id', $interval->employee_id)->first(['status', 'decided_at_utc']);
            $duty = DB::table('official_duty_intervals')->where('official_duty_request_id', $interval->official_duty_request_id)
                ->where('employee_id', $interval->employee_id)->where('starts_at_utc', '<=', $interval->started_at_utc)
                ->orderBy('ends_at_utc')->first(['ends_at_utc']);
            if ($duty !== null) {
                $add($duty->ends_at_utc, 'official_duty_ended');
            }
            if ($request !== null && $request->status === 'revoked') {
                $add($request->decided_at_utc, 'official_duty_ended');
            }
        }

        if ($interval->desktop_device_id !== null) {
            $device = DB::table('desktop_devices')->where('id', $interval->desktop_device_id)
                ->where('employee_id', $interval->employee_id)->first(['revoked_at_utc', 'credential_expires_at_utc']);
            if ($device !== null) {
                $add($device->revoked_at_utc, 'device_revoked');
                $add($device->credential_expires_at_utc, 'authorization_revoked');
            }
        }

        usort($boundaries, static fn (array $left, array $right): int => $left['at'] <=> $right['at']);

        return $boundaries[0] ?? null;
    }

    private function lockEmployee(User $actor): Employee
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->where('status', 'active')
            ->whereNull('archived_at')->whereNull('employment_ended_at')->lockForUpdate()->first();
        abort_if($employee === null || ! $actor->canCompleteAuthentication(), 403);

        return $employee;
    }

    private function authorizeTask(User $actor, ProjectTask $task, Employee $employee): void
    {
        Gate::forUser($actor)->authorize('progress', $task);
        if ((int) $task->assigned_employee_id !== (int) $employee->id
            || ! in_array($task->status, ['not_started', 'in_progress', 'pending_review'], true)) {
            abort(403);
        }
    }

    private function lockCurrentAssignment(int $employeeId, int $taskId, CarbonImmutable $now): object
    {
        $assignment = DB::table('project_task_assignments')->where('project_task_id', $taskId)
            ->where('employee_id', $employeeId)->where('status', 'active')
            ->where('effective_from_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->where(fn ($query) => $query->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $now->format('Y-m-d H:i:s.u')))
            ->lockForUpdate()->first();
        if ($assignment === null) {
            abort(403, 'An active employee-specific task assignment is required.');
        }

        return $assignment;
    }

    private function lockCurrentMembership(int $projectId, int $employeeId, CarbonImmutable $now): void
    {
        $membership = DB::table('project_members')->where('project_id', $projectId)->where('employee_id', $employeeId)
            ->whereIn('status', ['active', 'scheduled'])
            ->where('effective_from_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->where(fn ($query) => $query->whereNull('effective_to_utc')->orWhere('effective_to_utc', '>', $now->format('Y-m-d H:i:s.u')))
            ->lockForUpdate()->first();
        abort_if($membership === null, 403, 'An effective project membership is required.');
    }

    /** @param array{source:string,system_access_session_id:int,desktop_device_id:?int} $client
     * @return array{attendance_day_id:?int,attendance_session_id:?int,official_duty_request_id:?int,timezone:string}
     */
    private function authorizedContext(Employee $employee, CarbonImmutable $now, array $client): array
    {
        abort_unless(in_array($client['source'] ?? null, ['browser', 'desktop'], true), 403);
        $access = DB::table('system_access_sessions')->where('id', (int) ($client['system_access_session_id'] ?? 0))
            ->where('employee_id', $employee->id)->where('status', 'active')->whereNull('logged_out_at_utc')
            ->where('logged_in_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))->lockForUpdate()->first();
        abort_if($access === null, 401, 'The authenticated access session is no longer active.');

        $deviceId = $client['desktop_device_id'] ?? null;
        if (($client['source'] === 'browser' && $deviceId !== null)
            || ($client['source'] === 'desktop' && (! is_int($deviceId) || $deviceId < 1))) {
            abort(403);
        }
        if ($deviceId !== null) {
            $device = DB::table('desktop_devices')->where('id', $deviceId)->where('employee_id', $employee->id)
                ->where('status', 'active')->whereNull('revoked_at_utc')
                ->where('credential_expires_at_utc', '>', $now->format('Y-m-d H:i:s.u'))->lockForUpdate()->first();
            abort_if($device === null, 401, 'The desktop device is no longer authorized.');
        }

        $sessions = DB::table('attendance_sessions as sessions')
            ->join('attendance_days as days', 'days.id', '=', 'sessions.attendance_day_id')
            ->where('sessions.employee_id', $employee->id)->where('sessions.status', 'active')
            ->whereIn('days.status', ['open', 'review_required'])
            ->whereNotNull('sessions.check_in_at_utc')->where('sessions.check_in_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))
            ->where(fn ($query) => $query->whereNull('sessions.check_out_at_utc')->orWhere('sessions.check_out_at_utc', '>', $now->format('Y-m-d H:i:s.u')))
            ->orderBy('sessions.id')->lockForUpdate()->get([
                'sessions.id', 'sessions.attendance_day_id', 'sessions.work_mode', 'days.work_timezone',
            ]);
        if ($sessions->count() > 1) {
            throw new ConflictHttpException('More than one attendance session is currently active.');
        }
        $attendanceDayId = null;
        $attendanceSessionId = null;
        $dutyId = null;
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if ($sessions->isNotEmpty()) {
            $session = $sessions->first();
            $activeBreak = DB::table('attendance_break_sessions')->where('attendance_session_id', $session->id)
                ->where('status', 'active')->lockForUpdate()->exists();
            if ($activeBreak) {
                throw new ConflictHttpException('Task timers cannot run during an attendance break.');
            }
            $attendanceDayId = (int) $session->attendance_day_id;
            $attendanceSessionId = (int) $session->id;
            $timezone = (string) $session->work_timezone;
            if ($session->work_mode === 'remote' && ! $this->wfh->isEligible($employee, $now)) {
                abort(403, 'An effective WFH approval is required for remote work.');
            }
            if ($session->work_mode === 'field') {
                $dutyId = $this->officialDuty->approvedFieldAccessId($employee, $now);
                abort_if($dutyId === null, 403, 'An effective approved field-duty context is required.');
            }
        } else {
            $dutyId = $this->officialDuty->approvedFieldAccessId($employee, $now);
            abort_if($dutyId === null, 403, 'An active attendance session or approved field-duty interval is required.');
            $timezone = (string) DB::table('official_duty_requests')->where('id', $dutyId)
                ->where('employee_id', $employee->id)->value('work_timezone');
        }

        return [
            'attendance_day_id' => $attendanceDayId,
            'attendance_session_id' => $attendanceSessionId,
            'official_duty_request_id' => $dutyId,
            'timezone' => $timezone,
        ];
    }

    private function assertCurrentAccessSession(Employee $employee, array $client, CarbonImmutable $now): void
    {
        $access = DB::table('system_access_sessions')->where('id', (int) ($client['system_access_session_id'] ?? 0))
            ->where('employee_id', $employee->id)->where('status', 'active')->whereNull('logged_out_at_utc')
            ->where('logged_in_at_utc', '<=', $now->format('Y-m-d H:i:s.u'))->exists();
        abort_if(! $access, 401, 'The authenticated access session is no longer active.');
    }

    private function workDate(array $context, CarbonImmutable $now): string
    {
        if ($context['attendance_day_id'] !== null) {
            return (string) DB::table('attendance_days')->where('id', $context['attendance_day_id'])->value('work_date');
        }

        return $now->setTimezone($context['timezone'])->toDateString();
    }

    private function validateProjectAndTaskDates(Project $project, ProjectTask $task, string $workDate): void
    {
        if ($project->status !== 'active'
            || ($project->starts_on !== null && $workDate < $project->starts_on)
            || ($project->ends_on !== null && $workDate > $project->ends_on)
            || ($task->starts_on !== null && $workDate < $task->starts_on)
            || ($task->due_on !== null && $workDate > $task->due_on)) {
            throw new ConflictHttpException('The project or task is outside its active business-date window.');
        }
    }

    private function insertInterval(
        Employee $employee,
        User $actor,
        int $projectId,
        int $taskId,
        int $assignmentId,
        array $context,
        array $client,
        string $eventId,
        string $hash,
        CarbonImmutable $now,
    ): EmployeeTaskTimeInterval {
        $interval = new EmployeeTaskTimeInterval;
        $interval->forceFill([
            'employee_id' => (int) $employee->id,
            'project_id' => $projectId,
            'project_task_id' => $taskId,
            'project_task_assignment_id' => $assignmentId,
            'attendance_day_id' => $context['attendance_day_id'],
            'attendance_session_id' => $context['attendance_session_id'],
            'official_duty_request_id' => $context['official_duty_request_id'],
            'system_access_session_id' => (int) $client['system_access_session_id'],
            'desktop_device_id' => $client['desktop_device_id'],
            'started_by_user_id' => (int) $actor->getKey(),
            'source' => $client['source'],
            'started_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'started_event_id' => $eventId,
            'started_event_hash' => $hash,
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
        $interval->save();

        return $interval;
    }

    private function closeInterval(EmployeeTaskTimeInterval $interval, User $actor, string $reason, string $eventId, string $hash, CarbonImmutable $now): void
    {
        if ($now->lessThanOrEqualTo($interval->started_at_utc)) {
            throw new ConflictHttpException('A task interval must have positive duration.');
        }
        $affected = DB::table('employee_task_time_intervals')->where('id', $interval->id)
            ->where('employee_id', $interval->employee_id)->whereNull('ended_at_utc')->update([
                'ended_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'end_reason' => $reason,
                'ended_by_user_id' => (int) $actor->getKey(),
                'ended_event_id' => $eventId,
                'ended_event_hash' => $hash,
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        if ($affected !== 1) {
            throw new ConflictHttpException('The active task interval changed. Retry the action.');
        }
    }

    private function eventHash(string $operation, User $actor, int $projectId, int $taskId, array $client, array $extra = []): string
    {
        ksort($extra);

        return hash('sha256', json_encode([
            'operation' => $operation,
            'actor_user_id' => (int) $actor->getKey(),
            'project_id' => $projectId,
            'project_task_id' => $taskId,
            'source' => $client['source'] ?? null,
            'desktop_device_id' => $client['desktop_device_id'] ?? null,
            'system_access_session_id' => (int) ($client['system_access_session_id'] ?? 0),
            'extra' => $extra,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function startReplay(int $employeeId, string $eventId, string $hash): ?EmployeeTaskTimeInterval
    {
        $row = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('started_event_id', $eventId)->first();
        if ($row === null) {
            return null;
        }
        if (! hash_equals((string) $row->started_event_hash, $hash)
            || EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('ended_event_id', $eventId)->exists()) {
            throw new ConflictHttpException('This task-time event ID was already used with a different payload.');
        }

        return $row;
    }

    private function endReplay(int $employeeId, string $eventId, string $hash): ?EmployeeTaskTimeInterval
    {
        $row = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('ended_event_id', $eventId)->first();
        if ($row === null) {
            return null;
        }
        if (! hash_equals((string) $row->ended_event_hash, $hash)
            || EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('started_event_id', $eventId)->exists()) {
            throw new ConflictHttpException('This task-time event ID was already used with a different payload.');
        }

        return $row;
    }

    /** @return array{ended:EmployeeTaskTimeInterval,started:EmployeeTaskTimeInterval}|null */
    private function switchReplay(int $employeeId, string $eventId, string $hash): ?array
    {
        $ended = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('ended_event_id', $eventId)->first();
        $started = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)->where('started_event_id', $eventId)->first();
        if ($ended === null && $started === null) {
            return null;
        }
        if ($ended === null || $started === null || (int) $ended->id === (int) $started->id
            || ! hash_equals((string) $ended->ended_event_hash, $hash)
            || ! hash_equals((string) $started->started_event_hash, $hash)) {
            throw new ConflictHttpException('This task switch event conflicts with previously recorded history.');
        }

        return ['ended' => $ended, 'started' => $started];
    }

    private function assertEventUnused(int $employeeId, string $eventId): void
    {
        $used = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)
            ->where(fn ($query) => $query->where('started_event_id', $eventId)->orWhere('ended_event_id', $eventId))
            ->exists();
        if ($used) {
            throw new ConflictHttpException('This task-time event ID was already used.');
        }
    }

    private function assertNoOverlap(int $employeeId, CarbonImmutable $start, CarbonImmutable $end, ?int $excludeId, bool $point): void
    {
        $query = EmployeeTaskTimeInterval::query()->where('employee_id', $employeeId)
            ->where('started_at_utc', '<', $point ? $start->addMicrosecond()->format('Y-m-d H:i:s.u') : $end->format('Y-m-d H:i:s.u'))
            ->where(fn ($inner) => $inner->whereNull('ended_at_utc')->orWhere('ended_at_utc', '>', $start->format('Y-m-d H:i:s.u')));
        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }
        if ($query->lockForUpdate()->exists()) {
            throw new ConflictHttpException('Task-time intervals cannot overlap for an employee.');
        }
    }

    private function systemEventId(int $intervalId, string $reason, CarbonImmutable $at): string
    {
        $hex = substr(hash('sha256', "task-time-system-close\n{$intervalId}\n{$reason}\n".$at->format('Y-m-d H:i:s.u')), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /** @param list<array{DateTimeImmutable,DateTimeImmutable}> $ranges */
    private function appendClipped(array &$ranges, string|DateTimeImmutable $start, string|DateTimeImmutable $end, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd): void
    {
        $from = $start instanceof DateTimeImmutable ? $start : new DateTimeImmutable($start, new DateTimeZone('UTC'));
        $to = $end instanceof DateTimeImmutable ? $end : new DateTimeImmutable($end, new DateTimeZone('UTC'));
        $intersection = $this->calculator->intersection($from, $to, $dayStart, $dayEnd);
        if ($intersection !== null) {
            $ranges[] = $intersection;
        }
    }
}
