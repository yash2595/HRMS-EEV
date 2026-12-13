<?php

namespace App\Services\Attendance;

use App\Models\ApprovalRecord;
use App\Models\ApprovalRecordHistory;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\OvertimeWorkReport;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OvertimeRequestService
{
    public function __construct(
        private readonly AttendanceAuthorization $attendance,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly AttendanceScheduleContextResolver $schedules,
        private readonly OvertimeEvidenceCalculator $calculator,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @param array{attendance_day_id: int, attendance_session_ids: list<int>, requested_minutes: int|null, reason: string, regular_work_summary: string, overtime_work_summary: string} $data */
    public function submit(User $actor, array $data): OvertimeRequest
    {
        $regularSummary = trim((string) ($data['regular_work_summary'] ?? ''));
        $overtimeSummary = trim((string) ($data['overtime_work_summary'] ?? ''));
        foreach (['regular_work_summary' => $regularSummary, 'overtime_work_summary' => $overtimeSummary] as $field => $summary) {
            if (mb_strlen($summary) < 3 || mb_strlen($summary) > 4000) {
                throw ValidationException::withMessages([$field => 'A work description between 3 and 4000 characters is required.']);
            }
        }
        $employee = $this->attendance->ownEmployee($actor, 'overtime.requests.manage-own');

        return DB::transaction(function () use ($actor, $employee, $data, $regularSummary, $overtimeSummary): OvertimeRequest {
            $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($lockedEmployee->status === 'active' && $lockedEmployee->archived_at === null
                && $lockedEmployee->employment_ended_at === null
                && $this->authorization->hasPermission($actor, 'overtime.requests.manage-own'), 403);
            $day = AttendanceDay::query()->whereKey($data['attendance_day_id'])
                ->where('employee_id', $employee->getKey())->lockForUpdate()->firstOrFail();
            if ($day->status === 'void') {
                throw new ConflictHttpException('A void attendance day cannot support overtime.');
            }
            $schedule = $this->schedules->forDay($day);
            if (! in_array('after_shift', config('overtime.eligible_categories', []), true)) {
                throw ValidationException::withMessages(['attendance_day_id' => 'After-shift overtime is not enabled by the approved policy.']);
            }
            if ($schedule === null || $schedule['is_weekly_off'] || $schedule['end_at_utc'] === null) {
                throw ValidationException::withMessages(['attendance_day_id' => 'Overtime eligibility for this work date requires an approved policy.']);
            }
            if (DB::table('holidays')->where('holiday_date', $day->work_date->toDateString())
                ->where('status', 'active')->where(fn ($q) => $q->whereNull('office_id')->orWhere('office_id', $day->office_id))->exists()) {
                throw ValidationException::withMessages(['attendance_day_id' => 'Holiday overtime eligibility requires an approved policy.']);
            }

            $ids = array_values(array_unique(array_map('intval', $data['attendance_session_ids'])));
            if (count($ids) !== count($data['attendance_session_ids'])) {
                throw ValidationException::withMessages(['attendance_session_ids' => 'Duplicate attendance sessions are not allowed.']);
            }
            $sessions = AttendanceSession::query()->whereIn('id', $ids)
                ->where('attendance_day_id', $day->getKey())->where('employee_id', $employee->getKey())
                ->orderBy('id')->lockForUpdate()->get();
            if ($sessions->count() !== count($ids) || $sessions->contains(fn ($s) => $s->status !== 'active' || $s->check_in_at_utc === null || $s->check_out_at_utc === null)) {
                throw ValidationException::withMessages(['attendance_session_ids' => 'Closed, active sessions owned by the employee are required.']);
            }
            if (DB::table('overtime_request_sessions')->whereIn('attendance_session_id', $ids)->exists()) {
                throw new ConflictHttpException('An attendance session has already been allocated to overtime.');
            }

            $rows = [];
            $eligible = 0;
            $first = null;
            $last = null;
            $scheduledEnd = CarbonImmutable::parse($schedule['end_at_utc'])->utc();
            foreach ($sessions as $session) {
                $breaks = $session->breakSessions()->orderBy('id')->lockForUpdate()->get();
                if ($breaks->contains(fn ($break) => $break->status === 'active')) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'An open break must be resolved first.']);
                }
                if ($breaks->where('status', 'ended')->contains(fn ($break) => $break->started_at_utc < $session->check_in_at_utc
                    || $break->ended_at_utc > $session->check_out_at_utc)) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'A recorded break falls outside its work session.']);
                }
                $recordedBreaks = $breaks->where('status', 'ended')->map(fn ($break) => [
                    'started_at_utc' => $break->started_at_utc,
                    'ended_at_utc' => $break->ended_at_utc,
                ])->all();
                try {
                    $evidence = $this->calculator->calculate($schedule['start_at_utc'], $schedule['end_at_utc'], [[
                        'check_in_at_utc' => $session->check_in_at_utc,
                        'check_out_at_utc' => $session->check_out_at_utc,
                    ]], $recordedBreaks);
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'Attendance evidence contains invalid or overlapping intervals.']);
                }
                if ($evidence['after_shift_minutes'] === 0) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'Every submitted session must contain verified after-shift work.']);
                }
                if ($evidence['total_recorded_minutes'] > 65535) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'A session exceeds the supported evidence duration.']);
                }
                $eligible += $evidence['after_shift_minutes'];
                $in = CarbonImmutable::parse($session->check_in_at_utc)->utc();
                $out = CarbonImmutable::parse($session->check_out_at_utc)->utc();
                $overtimeStart = $in < $scheduledEnd ? $scheduledEnd : $in;
                $first = $first === null || $overtimeStart < $first ? $overtimeStart : $first;
                $last = $last === null || $out > $last ? $out : $last;
                $rows[] = [$session, $evidence];
            }
            try {
                $this->calculator->calculate($schedule['start_at_utc'], $schedule['end_at_utc'],
                    $sessions->map(fn ($s) => ['check_in_at_utc' => $s->check_in_at_utc, 'check_out_at_utc' => $s->check_out_at_utc])->all(), []);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['attendance_session_ids' => 'Attendance sessions overlap or have invalid boundaries.']);
            }
            if ($eligible > 65535) {
                throw ValidationException::withMessages(['requested_minutes' => 'Requested minutes must fit verified after-shift evidence.']);
            }
            // Null requested minutes (logout report) means "all verified after-shift minutes".
            $requestedMinutes = $data['requested_minutes'] ?? $eligible;
            if ($eligible < $requestedMinutes) {
                throw ValidationException::withMessages(['requested_minutes' => 'Requested minutes must fit verified after-shift evidence.']);
            }

            $now = CarbonImmutable::now('UTC');
            $request = new OvertimeRequest;
            $request->forceFill([
                'employee_id' => $employee->getKey(),
                'attendance_day_id' => $day->getKey(),
                'requested_by_user_id' => $actor->getKey(),
                'work_date' => $day->work_date->toDateString(),
                'planned_start_at_utc' => $first->format('Y-m-d H:i:s.u'),
                'planned_end_at_utc' => $last->format('Y-m-d H:i:s.u'),
                'requested_minutes' => $requestedMinutes,
                'eligible_minutes' => $eligible,
                'evidence_calculated_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'reason' => trim($data['reason']),
                'status' => 'submitted',
            ])->save();
            foreach ($rows as [$session, $evidence]) {
                DB::table('overtime_request_sessions')->insert([
                    'overtime_request_id' => $request->getKey(),
                    'attendance_session_id' => $session->getKey(),
                    'attendance_day_id' => $day->getKey(),
                    'employee_id' => $employee->getKey(),
                    'observed_check_in_at_utc' => $session->check_in_at_utc,
                    'observed_check_out_at_utc' => $session->check_out_at_utc,
                    'recorded_minutes' => $evidence['total_recorded_minutes'],
                    'eligible_minutes' => $evidence['after_shift_minutes'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            (new OvertimeWorkReport)->forceFill([
                'overtime_request_id' => $request->getKey(),
                'employee_id' => $employee->getKey(),
                'submitted_by_user_id' => $actor->getKey(),
                'version' => 1,
                'actual_start_at_utc' => $first->format('Y-m-d H:i:s.u'),
                'actual_end_at_utc' => $last->format('Y-m-d H:i:s.u'),
                'reported_minutes' => $eligible,
                'work_summary' => $overtimeSummary,
                'regular_work_summary' => $regularSummary,
                'status' => 'submitted',
                'submitted_at_utc' => $now->format('Y-m-d H:i:s.u'),
            ])->save();
            $approval = ApprovalRecord::query()->create([
                'request_type' => 'overtime_request', 'request_id' => $request->getKey(), 'step_number' => 1,
                'requested_by_user_id' => $actor->getKey(), 'decision' => 'pending', 'requested_at_utc' => $now,
            ]);
            $this->history($approval, $actor, 'created', 'pending', null);
            $this->audit->record($actor, 'overtime.request.submitted', 'overtime_request', (int) $request->getKey(), null,
                ['requested_minutes' => $request->requested_minutes, 'eligible_minutes' => $eligible]);
            $publisher = app(NotificationPublisher::class);
            $reviewerId = $publisher->assignedReviewer((int) $employee->getKey(), 'overtime.requests.review.direct');
            if ($reviewerId !== null && $reviewerId !== (int) $actor->getKey()) {
                $publisher->publish($reviewerId, 'overtime.submitted', 'overtime', 'overtime_request', (int) $request->getKey(),
                    'Overtime request pending', 'A request in your reporting scope needs review.', requiredPermission: 'overtime.requests.review.direct');
            }

            return $request;
        }, 3);
    }

    /**
     * After-hours overtime at logout. The employee has just clocked out after
     * office hours and describes all work done; the request claims every
     * verified after-shift minute and is routed to the direct Team Lead
     * first (fallback: the direct reporting manager, already notified by
     * submit()). TL approve -> status approved and counted as overtime;
     * TL reject -> status rejected, not counted. Normal in-hours
     * attendance/TCR is untouched. Requires an assigned shift for the day:
     * the existing evidence rule cannot verify after-shift minutes without
     * one, so a no-shift/weekend logout report is rejected with the same
     * policy message as a manual request.
     *
     * @param array{attendance_day_id: int, attendance_session_ids: list<int>, work_summary: string} $data
     */
    public function submitLogoutReport(User $actor, array $data): OvertimeRequest
    {
        $workSummary = trim((string) ($data['work_summary'] ?? ''));
        if (mb_strlen($workSummary) < 3 || mb_strlen($workSummary) > 4000) {
            throw ValidationException::withMessages(['work_summary' => 'Describe the work done during overtime (3 to 4000 characters).']);
        }
        $request = $this->submit($actor, [
            'attendance_day_id' => $data['attendance_day_id'],
            'attendance_session_ids' => $data['attendance_session_ids'],
            'requested_minutes' => null,
            'reason' => 'After-hours overtime reported at logout.',
            'regular_work_summary' => $workSummary,
            'overtime_work_summary' => $workSummary,
        ]);
        $publisher = app(NotificationPublisher::class);
        $teamLeadId = $publisher->assignedTeamReviewer((int) $request->employee_id, 'overtime.requests.review.team');
        if ($teamLeadId !== null && $teamLeadId !== (int) $actor->getKey()) {
            $publisher->publish($teamLeadId, 'overtime.submitted', 'overtime', 'overtime_request', (int) $request->getKey(),
                'Overtime request pending', 'An after-hours overtime report from your team needs review.',
                requiredPermission: 'overtime.requests.review.team');
        }

        return $request;
    }

    public function decide(User $actor, int $id, string $decision, ?int $approvedMinutes, ?string $remarks): OvertimeRequest
    {
        $identity = OvertimeRequest::query()->findOrFail($id);

        return DB::transaction(function () use ($actor, $id, $decision, $approvedMinutes, $remarks, $identity): OvertimeRequest {
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_if((int) $employee->user_id === (int) $actor->getKey(), 403);
            $this->assertReviewer($actor, $employee);
            $request = OvertimeRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'submitted') {
                throw new ConflictHttpException('This overtime request has already been resolved.');
            }
            if ($decision === 'approved') {
                if ($approvedMinutes === null || $approvedMinutes <= 0 || $approvedMinutes > $request->requested_minutes || $approvedMinutes > $request->eligible_minutes) {
                    throw ValidationException::withMessages(['approved_minutes' => 'Approved minutes must fit requested and eligible minutes.']);
                }
            } elseif ($decision !== 'rejected' || trim((string) $remarks) === '') {
                throw ValidationException::withMessages(['decision' => 'A valid decision and rejection reason are required.']);
            }
            $approval = ApprovalRecord::query()->where('request_type', 'overtime_request')->where('request_id', $id)
                ->where('step_number', 1)->lockForUpdate()->firstOrFail();
            abort_unless($approval->assigned_to_user_id === null || (int) $approval->assigned_to_user_id === (int) $actor->getKey(), 403);
            if ($approval->decision !== 'pending') {
                throw new ConflictHttpException('This approval has already been resolved.');
            }
            $now = CarbonImmutable::now('UTC');
            $request->forceFill(['status' => $decision, 'approved_minutes' => $decision === 'approved' ? $approvedMinutes : null])->save();
            $approval->forceFill([
                'decision' => $decision, 'decided_by_user_id' => $actor->getKey(),
                'decided_at_utc' => $now, 'reason' => $remarks,
                'decision_metadata' => ['approved_minutes' => $decision === 'approved' ? $approvedMinutes : null],
            ])->save();
            $this->history($approval, $actor, $decision, $decision, $remarks);
            $this->audit->record($actor, 'overtime.request.'.$decision, 'overtime_request', $id,
                ['status' => 'submitted'], ['status' => $decision, 'approved_minutes' => $request->approved_minutes]);
            app(NotificationPublisher::class)->publish((int) $request->requested_by_user_id, 'overtime.'.$decision,
                'overtime', 'overtime_request', $id, 'Overtime request updated', 'Your overtime request has a decision.');

            return $request;
        }, 3);
    }

    public function cancel(User $actor, int $id): OvertimeRequest
    {
        $identity = OvertimeRequest::query()->findOrFail($id);
        abort_unless($this->authorization->hasPermission($actor, 'overtime.requests.manage-own')
            && (int) $identity->requested_by_user_id === (int) $actor->getKey(), 404);

        return DB::transaction(function () use ($actor, $id, $identity): OvertimeRequest {
            Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->authorization->hasPermission($actor, 'overtime.requests.manage-own'), 403);
            $request = OvertimeRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $request->requested_by_user_id === (int) $actor->getKey(), 404);
            if ($request->status !== 'submitted') {
                throw new ConflictHttpException('Only submitted overtime can be cancelled.');
            }
            $approval = ApprovalRecord::query()->where('request_type', 'overtime_request')->where('request_id', $id)
                ->where('step_number', 1)->lockForUpdate()->firstOrFail();
            if ($approval->decision !== 'pending') {
                throw new ConflictHttpException('This approval has already been resolved.');
            }
            $now = CarbonImmutable::now('UTC');
            $request->forceFill(['status' => 'cancelled'])->save();
            $approval->forceFill(['decision' => 'cancelled', 'decided_by_user_id' => $actor->getKey(), 'decided_at_utc' => $now])->save();
            $this->history($approval, $actor, 'cancelled', 'cancelled', null);
            $this->audit->record($actor, 'overtime.request.cancelled', 'overtime_request', $id, ['status' => 'submitted'], ['status' => 'cancelled']);

            return $request;
        }, 3);
    }

    public function own(User $actor, int $perPage): LengthAwarePaginator
    {
        $employee = $this->attendance->ownEmployee($actor, 'overtime.requests.manage-own');

        return OvertimeRequest::query()->with('latestWorkReport')->where('employee_id', $employee->getKey())->latest('id')->paginate($perPage);
    }

    public function reviewQueue(User $actor, int $perPage): LengthAwarePaginator
    {
        $direct = $this->authorization->employees($actor, 'overtime.requests.review.direct', ['direct_reports'])->select('employees.id');
        $team = $this->authorization->employees($actor, 'overtime.requests.review.team', ['shared_teams'])->select('employees.id');

        return OvertimeRequest::query()->with('latestWorkReport')->where('status', 'submitted')
            ->where('requested_by_user_id', '!=', $actor->getKey())
            ->where(fn ($q) => $q->whereIn('employee_id', $direct)->orWhereIn('employee_id', $team))
            ->latest('id')->paginate($perPage);
    }

    private function assertReviewer(User $actor, Employee $employee): void
    {
        $id = (int) $employee->getKey();
        abort_unless($this->authorization->containsEmployee($actor, 'overtime.requests.review.direct', $id, ['direct_reports'])
            || $this->authorization->containsEmployee($actor, 'overtime.requests.review.team', $id, ['shared_teams']), 404);
    }

    private function history(ApprovalRecord $approval, User $actor, string $event, string $to, ?string $reason): void
    {
        ApprovalRecordHistory::query()->create([
            'approval_record_id' => $approval->getKey(),
            'event_number' => (int) $approval->history()->max('event_number') + 1,
            'acted_by_user_id' => $actor->getKey(),
            'event_type' => $event,
            'from_decision' => $event === 'created' ? null : 'pending',
            'to_decision' => $to,
            'reason' => $reason,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
