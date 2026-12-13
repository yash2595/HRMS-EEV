<?php

namespace App\Services\Attendance;

use App\Models\AttendanceBreakSession;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\DesktopActivityInterval;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AttendanceWorkSummaryService
{
    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $scheduleContext,
        private readonly WorkModeSummaryCalculator $calculator,
        private readonly OrganizationAudit $audit,
    ) {}

    public function markPending(User $actor, AttendanceDay $day): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Work-summary state must share the attendance transaction.');
        }
        if (DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->exists()) {
            return;
        }

        $id = DB::table('attendance_work_summaries')->insertGetId([
            'attendance_day_id' => $day->getKey(),
            'employee_id' => $day->employee_id,
            'status' => 'pending',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        $this->audit->record($actor, 'attendance.work_summary.pending', 'attendance_work_summary', $id, null, [
            'attendance_day_id' => (int) $day->getKey(),
            'status' => 'pending',
        ]);
        app(NotificationPublisher::class)->publish((int) $actor->getKey(),
            'work_summary.pending', 'work_summary', 'attendance_work_summary', $id,
            'Work summary pending', 'A work summary is ready for your review.');
    }

    /** @return array<string, mixed> */
    public function own(User $actor, string $workDate): array
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.history.view-own');

        return $this->forEmployee($actor, (int) $employee->getKey(), $workDate);
    }

    /** @return array<string, mixed> */
    public function forEmployee(User $actor, int $employeeId, string $workDate): array
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $this->attendance->assertCanViewActivityEmployee($actor, $employee);
        $day = AttendanceDay::query()->where('employee_id', $employeeId)->where('work_date', $workDate)->firstOrFail();
        $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->first();

        return $this->payload($day, $summary);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function submitOwn(User $actor, string $workDate, array $data): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.work-summary.submit-own'), 403);
        $regularMinutes = (int) ($data['regular_minutes'] ?? 0);
        $afterHoursMinutes = (int) ($data['after_hours_minutes'] ?? 0);
        $regularText = $this->text($data['regular_work_summary'] ?? null);
        $afterHoursText = $this->text($data['after_hours_work_summary'] ?? null);
        $remarks = $this->text($data['remarks'] ?? null);
        if ($regularMinutes < 0 || $afterHoursMinutes < 0 || $regularMinutes + $afterHoursMinutes < 1
            || $regularMinutes + $afterHoursMinutes > 1440
            || ! $this->validDescription($regularMinutes, $regularText)
            || ! $this->validDescription($afterHoursMinutes, $afterHoursText)
            || ($remarks !== null && mb_strlen($remarks) > 1000)) {
            throw ValidationException::withMessages(['work_summary' => 'Valid durations and matching work descriptions are required.']);
        }

        return DB::transaction(function () use ($actor, $workDate, $regularMinutes, $afterHoursMinutes, $regularText, $afterHoursText, $remarks): array {
            $employee = Employee::query()
                ->where('user_id', $actor->getKey())->where('status', 'active')
                ->whereNull('archived_at')->whereNull('employment_ended_at')
                ->lockForUpdate()->firstOrFail();
            $day = AttendanceDay::query()->where('employee_id', $employee->getKey())
                ->where('work_date', $workDate)->lockForUpdate()->firstOrFail();
            if ($day->status === 'void') {
                throw new ConflictHttpException('A void attendance day cannot receive a work summary.');
            }

            $sessions = AttendanceSession::query()->where('attendance_day_id', $day->getKey())
                ->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
            if ($sessions->isEmpty() || $sessions->contains(fn (AttendanceSession $session): bool => $session->check_in_at_utc === null || $session->check_out_at_utc === null)) {
                throw new ConflictHttpException('All recorded work sessions must be closed before submitting the summary.');
            }
            $breaks = AttendanceBreakSession::query()->whereIn('attendance_session_id', $sessions->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get();
            if ($breaks->contains(fn (AttendanceBreakSession $break): bool => $break->ended_at_utc === null)) {
                throw new ConflictHttpException('All breaks must be closed before submitting the summary.');
            }

            $schedule = $this->scheduleContext->forDay($day);
            $durations = $this->calculator->calculateActivity(
                $sessions->map(fn (AttendanceSession $session): array => [
                    'started_at_utc' => $session->check_in_at_utc,
                    'ended_at_utc' => $session->check_out_at_utc,
                ])->all(),
                $breaks->map(fn (AttendanceBreakSession $break): array => [
                    'started_at_utc' => $break->started_at_utc,
                    'ended_at_utc' => $break->ended_at_utc,
                ])->all(),
                [], [],
                is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
                is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
                0,
                (int) config('desktop.idle_threshold_seconds', 300),
            );
            $netLimit = intdiv((int) $durations['net_recorded_seconds'], 60);
            // Without a historical schedule, allocations remain employee-declared, never inferred as overtime.
            $regularLimit = intdiv((int) ($durations['regular_work_seconds'] ?? $durations['net_recorded_seconds']), 60);
            $afterHoursLimit = intdiv((int) ($durations['recorded_outside_schedule_seconds'] ?? $durations['net_recorded_seconds']), 60);
            if ($regularMinutes > $regularLimit || $afterHoursMinutes > $afterHoursLimit
                || $regularMinutes + $afterHoursMinutes > $netLimit) {
                throw ValidationException::withMessages(['work_summary' => 'Allocated minutes exceed recorded work in the applicable time window.']);
            }

            $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->lockForUpdate()->first();
            if ($summary === null) {
                $this->markPending($actor, $day);
                $summary = DB::table('attendance_work_summaries')->where('attendance_day_id', $day->getKey())->lockForUpdate()->first();
            }
            if ($summary->status === 'submitted') {
                if ((int) $summary->regular_minutes === $regularMinutes && (int) $summary->after_hours_minutes === $afterHoursMinutes
                    && $summary->regular_work_summary === $regularText && $summary->after_hours_work_summary === $afterHoursText
                    && $summary->remarks === $remarks) {
                    return $this->payload($day, $summary);
                }
                throw new ConflictHttpException('This work summary was already submitted.');
            }

            $now = CarbonImmutable::now('UTC');
            DB::table('attendance_work_summaries')->where('id', $summary->id)->where('status', 'pending')->update([
                'status' => 'submitted',
                'submitted_by_user_id' => $actor->getKey(),
                'regular_work_summary' => $regularText,
                'regular_minutes' => $regularMinutes,
                'after_hours_work_summary' => $afterHoursText,
                'after_hours_minutes' => $afterHoursMinutes,
                'remarks' => $remarks,
                'submitted_at_utc' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'attendance.work_summary.submitted', 'attendance_work_summary', (int) $summary->id,
                ['status' => 'pending'], ['status' => 'submitted', 'attendance_day_id' => (int) $day->getKey()]);

            return $this->payload($day, DB::table('attendance_work_summaries')->where('id', $summary->id)->first());
        }, 3);
    }

    /** @return array<string, mixed> */
    public function ownSession(User $actor, int $sessionId): array
    {
        $employee = $this->attendance->ownEmployee($actor, 'attendance.history.view-own');
        $session = AttendanceSession::query()->whereKey($sessionId)
            ->where('employee_id', $employee->getKey())->with('attendanceDay')->firstOrFail();

        return $this->sessionPayload($session);
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveOwnSession(User $actor, int $sessionId, array $data, bool $submit): array
    {
        abort_unless($this->authorization->hasPermission($actor, 'attendance.work-summary.submit-own'), 403);

        return DB::transaction(function () use ($actor, $sessionId, $data, $submit): array {
            $employee = Employee::query()->where('user_id', $actor->getKey())->where('status', 'active')
                ->whereNull('archived_at')->whereNull('employment_ended_at')->lockForUpdate()->firstOrFail();
            $identity = AttendanceSession::query()->whereKey($sessionId)
                ->where('employee_id', $employee->getKey())->firstOrFail();
            $day = AttendanceDay::query()->whereKey($identity->attendance_day_id)->lockForUpdate()->firstOrFail();
            $session = AttendanceSession::query()->whereKey($sessionId)->where('employee_id', $employee->getKey())
                ->lockForUpdate()->firstOrFail();
            if ($day->status === 'void' || $session->status !== 'active' || $session->check_in_at_utc === null) {
                throw new ConflictHttpException('This work session cannot receive a summary.');
            }
            if ($submit && $session->check_out_at_utc === null) {
                throw new ConflictHttpException('End the work session before submitting its summary.');
            }

            $summary = DB::table('attendance_session_work_summaries')
                ->where('attendance_session_id', $sessionId)->lockForUpdate()->first();
            $version = (int) ($data['version'] ?? 0);
            $fields = [];
            foreach (['completed_work', 'pending_work', 'progress_outcome', 'challenges', 'remarks'] as $field) {
                $fields[$field] = $this->text($data[$field] ?? null);
            }
            $fields['regular_minutes'] = (int) ($data['regular_minutes'] ?? 0);
            $fields['after_hours_minutes'] = (int) ($data['after_hours_minutes'] ?? 0);
            foreach ($fields as $field => $value) {
                $limit = $field === 'remarks' ? 1000 : 2000;
                if (is_string($value) && mb_strlen($value) > $limit) {
                    throw ValidationException::withMessages([$field => 'This summary field is too long.']);
                }
            }
            if ($fields['regular_minutes'] < 0 || $fields['regular_minutes'] > 1440
                || $fields['after_hours_minutes'] < 0 || $fields['after_hours_minutes'] > 1440
                || $fields['regular_minutes'] + $fields['after_hours_minutes'] > 1440) {
                throw ValidationException::withMessages(['regular_minutes' => 'Summary duration allocation is invalid.']);
            }

            if ($summary?->status === 'submitted') {
                if ($submit && $version + 1 === (int) $summary->version
                    && (int) $summary->submitted_by_user_id === (int) $actor->getKey()
                    && $this->sameSummaryContent($summary, $fields)) {
                    return $this->sessionPayload($session);
                }
                throw new ConflictHttpException('A submitted summary cannot be changed.');
            }
            if ($summary !== null && (int) $summary->version !== $version) {
                if (! $submit && $version + 1 === (int) $summary->version && $this->sameSummaryContent($summary, $fields)) {
                    return $this->sessionPayload($session);
                }
                throw new ConflictHttpException('This summary changed. Reload the latest draft.');
            }
            if ($summary === null && $version !== 0) {
                throw new ConflictHttpException('A new summary must start at version zero.');
            }
            if ($submit && ($fields['completed_work'] === null || mb_strlen($fields['completed_work']) < 3)) {
                throw ValidationException::withMessages(['completed_work' => 'Completed work is required for submission.']);
            }
            if ($submit) {
                $evidence = $this->sessionEvidence($session);
                $net = intdiv($evidence['net_recorded_seconds'], 60);
                if ($net < $fields['regular_minutes'] + $fields['after_hours_minutes']) {
                    throw ValidationException::withMessages(['regular_minutes' => 'Allocated time exceeds recorded session time.']);
                }
                if ($evidence['regular_work_seconds'] !== null && $fields['regular_minutes'] > intdiv($evidence['regular_work_seconds'], 60)) {
                    throw ValidationException::withMessages(['regular_minutes' => 'Regular time exceeds recorded scheduled time.']);
                }
                if ($evidence['recorded_outside_schedule_seconds'] !== null && $fields['after_hours_minutes'] > intdiv($evidence['recorded_outside_schedule_seconds'], 60)) {
                    throw ValidationException::withMessages(['after_hours_minutes' => 'After-hours time exceeds recorded out-of-schedule time.']);
                }
            }

            $now = CarbonImmutable::now('UTC');
            $fields += [
                'status' => $submit ? 'submitted' : 'draft',
                'version' => $version + 1,
                'submitted_by_user_id' => $submit ? $actor->getKey() : null,
                'submitted_at_utc' => $submit ? $now : null,
                'updated_at' => $now,
            ];
            if ($summary === null) {
                $id = DB::table('attendance_session_work_summaries')->insertGetId($fields + [
                    'attendance_session_id' => $sessionId,
                    'attendance_day_id' => $day->getKey(),
                    'employee_id' => $employee->getKey(),
                    'created_at' => $now,
                ]);
            } else {
                $id = (int) $summary->id;
                DB::table('attendance_session_work_summaries')->where('id', $id)->update($fields);
            }
            $this->audit->record($actor, $submit ? 'attendance.session_work_summary.submitted' : 'attendance.session_work_summary.draft',
                'attendance_session_work_summary', $id, null, ['attendance_session_id' => $sessionId, 'version' => $version + 1]);

            return $this->sessionPayload($session);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function sessionPayload(AttendanceSession $session): array
    {
        $summary = DB::table('attendance_session_work_summaries')->where('attendance_session_id', $session->getKey())->first();
        $evidence = $session->check_out_at_utc === null ? null : $this->sessionEvidence($session);
        if ($evidence !== null) {
            // An approved overtime request may cover several sessions; no per-session share is authoritative.
            $evidence['approved_overtime_seconds'] = null;
        }
        $overtime = DB::table('overtime_requests')
            ->join('overtime_request_sessions', 'overtime_request_sessions.overtime_request_id', '=', 'overtime_requests.id')
            ->where('overtime_request_sessions.attendance_session_id', $session->getKey())
            ->orderBy('overtime_requests.id')
            ->get([
                'overtime_requests.status',
                'overtime_requests.requested_minutes',
                'overtime_requests.approved_minutes',
                'overtime_request_sessions.eligible_minutes',
            ])
            ->map(fn (object $request): array => [
                'status' => $request->status,
                'requested_minutes' => (int) $request->requested_minutes,
                'eligible_session_minutes' => (int) $request->eligible_minutes,
                'approved_request_minutes' => $request->approved_minutes === null ? null : (int) $request->approved_minutes,
            ])->all();

        return [
            'attendance_session_id' => (int) $session->getKey(),
            'attendance_day_id' => (int) $session->attendance_day_id,
            'work_date' => $session->attendanceDay->work_date->toDateString(),
            'work_timezone' => $session->attendanceDay->work_timezone,
            'session_started_at_utc' => $session->check_in_at_utc?->toIso8601String(),
            'session_ended_at_utc' => $session->check_out_at_utc?->toIso8601String(),
            'status' => $summary?->status ?? 'not_started',
            'version' => (int) ($summary?->version ?? 0),
            'completed_work' => $summary?->completed_work,
            'pending_work' => $summary?->pending_work,
            'progress_outcome' => $summary?->progress_outcome,
            'challenges' => $summary?->challenges,
            'remarks' => $summary?->remarks,
            'regular_minutes' => (int) ($summary?->regular_minutes ?? 0),
            'after_hours_minutes' => (int) ($summary?->after_hours_minutes ?? 0),
            'submitted_at_utc' => $summary?->submitted_at_utc,
            'recorded_activity' => $evidence,
            'overtime_context' => $overtime,
            'offline_seconds' => $evidence['offline_seconds'] ?? null,
        ];
    }

    /** @return array<string, int|null> */
    private function sessionEvidence(AttendanceSession $session): array
    {
        $breaks = AttendanceBreakSession::query()->where('attendance_session_id', $session->getKey())
            ->whereNotNull('ended_at_utc')->get();
        $modes = AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->getKey())
            ->whereNotNull('ended_at_utc')->get();
        $activity = DesktopActivityInterval::query()->where('attendance_session_id', $session->getKey())
            ->addSelect(['policy_countable' => DB::table('attendance_policy_decisions as decisions')
                ->select('countable')->whereColumn('decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id')
                ->orderByDesc('evaluated_at_utc')->orderByDesc('id')->limit(1)])
            ->get();
        $schedule = $this->scheduleContext->forDay($session->attendanceDay);

        return $this->calculator->calculateActivity(
            [['started_at_utc' => $session->check_in_at_utc, 'ended_at_utc' => $session->check_out_at_utc]],
            $breaks->map(fn ($row): array => ['started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all(),
            $modes->map(fn ($row): array => ['mode' => $row->mode, 'started_at_utc' => $row->started_at_utc, 'ended_at_utc' => $row->ended_at_utc])->all(),
            $activity->map(fn ($row): array => [
                'activity_state' => $row->activity_state,
                'connection_state' => $row->connectivity_state,
                'policy_countable' => $row->policy_countable !== null && (bool) $row->policy_countable,
                'started_at_utc' => $row->started_at_utc,
                'ended_at_utc' => $row->ended_at_utc,
                'client_end_reason' => $row->client_end_reason,
                'reclassified_from_active' => (bool) ($row->reclassified_from_active ?? false),
            ])->all(),
            is_string($schedule['start_at_utc'] ?? null) ? $schedule['start_at_utc'] : null,
            is_string($schedule['end_at_utc'] ?? null) ? $schedule['end_at_utc'] : null,
            0,
            (int) config('desktop.idle_threshold_seconds', 300),
        );
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw ValidationException::withMessages(['work_summary' => 'Work-summary text must be valid.']);
        }

        return trim($value) === '' ? null : trim($value);
    }

    /** @param array<string, string|int|null> $fields */
    private function sameSummaryContent(object $summary, array $fields): bool
    {
        foreach (['completed_work', 'pending_work', 'progress_outcome', 'challenges', 'remarks'] as $field) {
            if ($summary->{$field} !== $fields[$field]) {
                return false;
            }
        }

        return (int) $summary->regular_minutes === $fields['regular_minutes']
            && (int) $summary->after_hours_minutes === $fields['after_hours_minutes'];
    }

    private function validDescription(int $minutes, ?string $description): bool
    {
        return $minutes === 0 ? $description === null : $description !== null && mb_strlen($description) >= 3 && mb_strlen($description) <= 2000;
    }

    /** @return array<string, mixed> */
    private function payload(AttendanceDay $day, ?object $summary): array
    {
        return [
            'attendance_day_id' => (int) $day->getKey(),
            'employee_id' => (int) $day->employee_id,
            'work_date' => $day->work_date->toDateString(),
            'work_timezone' => $day->work_timezone,
            'status' => $summary?->status ?? 'not_ready',
            'pending_summary_exception' => $summary?->status === 'pending',
            'regular_work_summary' => $summary?->regular_work_summary,
            'regular_minutes' => (int) ($summary?->regular_minutes ?? 0),
            'after_hours_work_summary' => $summary?->after_hours_work_summary,
            'after_hours_minutes' => (int) ($summary?->after_hours_minutes ?? 0),
            'remarks' => $summary?->remarks,
            'submitted_at_utc' => $summary?->submitted_at_utc === null ? null : CarbonImmutable::parse($summary->submitted_at_utc, 'UTC')->toIso8601String(),
        ];
    }
}
