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
use App\Support\HolidayCalendar;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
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
        private readonly PolicySettings $policy,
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
            $categories = (array) config('overtime.eligible_categories', []);
            $afterShiftEnabled = in_array('after_shift', $categories, true);
            $beforeShiftEnabled = in_array('before_shift', $categories, true);
            if (! $afterShiftEnabled && ! $beforeShiftEnabled) {
                throw ValidationException::withMessages(['attendance_day_id' => 'Overtime is not enabled by the approved policy.']);
            }
            if ($schedule === null) {
                throw ValidationException::withMessages(['attendance_day_id' => 'Overtime eligibility for this work date requires an approved policy.']);
            }
            // A weekly-off / Admin-holiday work date has no shift window at
            // all: every verified minute that day is outside office hours,
            // so the whole session (minus breaks) is overtime-eligible via
            // the same TL approve/reject path (e.g. Sunday-night work
            // crossing midnight). A normal working day uses the shift
            // window below and only its outside-shift minutes count.
            // C3: optional holiday = working day, not whole-day overtime.
            $isHoliday = HolidayCalendar::isHolidayForOffice(
                $day->work_date->toDateString(),
                $day->office_id === null ? null : (int) $day->office_id,
            );
            $wholeDayOutsideShift = ($schedule['is_weekly_off'] ?? false) === true || $isHoliday;
            if (! $wholeDayOutsideShift && ($schedule['start_at_utc'] === null || $schedule['end_at_utc'] === null)) {
                throw ValidationException::withMessages(['attendance_day_id' => 'Overtime eligibility for this work date requires an approved policy.']);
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
            // Allocation lock: a session allocated to a live (submitted)
            // or approved request cannot be claimed again. Allocations
            // left behind by cancelled/rejected requests are released
            // (legacy rows from before cancel/reject released them), so
            // the employee can resubmit the same session.
            $allocations = DB::table('overtime_request_sessions as allocations')
                ->join('overtime_requests as requests', 'requests.id', '=', 'allocations.overtime_request_id')
                ->whereIn('allocations.attendance_session_id', $ids)
                ->lockForUpdate()
                ->get(['allocations.id', 'requests.status']);
            if ($allocations->contains(fn ($allocation): bool => ! in_array($allocation->status, ['cancelled', 'rejected'], true))) {
                throw new ConflictHttpException('An attendance session has already been allocated to overtime.');
            }
            if ($allocations->isNotEmpty()) {
                DB::table('overtime_request_sessions')
                    ->whereIn('id', $allocations->pluck('id')->all())->delete();
            }

            $rows = [];
            // C5: aggregate eligible/recorded SECONDS across sessions and
            // floor once, so 90s + 90s is 3 eligible minutes (not 1+1)
            // and a 30s-before + 30s-after session is 1 minute (not 0).
            $eligibleSeconds = 0;
            $recordedSeconds = 0;
            $first = null;
            $last = null;
            $scheduledStart = $wholeDayOutsideShift ? null : CarbonImmutable::parse($schedule['start_at_utc'])->utc();
            $scheduledEnd = $wholeDayOutsideShift ? null : CarbonImmutable::parse($schedule['end_at_utc'])->utc();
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
                $in = CarbonImmutable::parse($session->check_in_at_utc)->utc();
                $out = CarbonImmutable::parse($session->check_out_at_utc)->utc();
                if ($wholeDayOutsideShift) {
                    $breakSeconds = 0;
                    foreach ($recordedBreaks as $break) {
                        $breakSeconds += CarbonImmutable::parse($break['ended_at_utc'])->utc()->getTimestamp()
                            - CarbonImmutable::parse($break['started_at_utc'])->utc()->getTimestamp();
                    }
                    $sessionEligibleSeconds = max(0, $out->getTimestamp() - $in->getTimestamp() - $breakSeconds);
                    $sessionEligible = intdiv($sessionEligibleSeconds, 60);
                    $evidence = [
                        'before_shift_minutes' => 0,
                        'after_shift_minutes' => $sessionEligible,
                        'total_recorded_minutes' => $sessionEligible,
                        'eligible_minutes' => $sessionEligible,
                        'total_recorded_seconds' => $sessionEligibleSeconds,
                        'eligible_seconds' => $sessionEligibleSeconds,
                    ];
                    $segmentStart = $in;
                    $segmentEnd = $out;
                } else {
                    try {
                        $evidence = $this->calculator->calculate($schedule['start_at_utc'], $schedule['end_at_utc'], [[
                            'check_in_at_utc' => $session->check_in_at_utc,
                            'check_out_at_utc' => $session->check_out_at_utc,
                        ]], $recordedBreaks);
                    } catch (InvalidArgumentException) {
                        throw ValidationException::withMessages(['attendance_session_ids' => 'Attendance evidence contains invalid or overlapping intervals.']);
                    }
                    // Eligible = verified minutes OUTSIDE the shift window on
                    // either side. An early arrival that continues into the
                    // shift (08:30 in, works through 18:00) therefore claims
                    // only its 30 pre-shift minutes, never the whole day;
                    // in-shift minutes stay regular attendance (no
                    // double-count). A session entirely before shift start
                    // (01:00-03:00) or crossing midnight (21:00-01:00 on
                    // the start day) claims all its outside-shift minutes.
                    $sessionEligibleSeconds = ($beforeShiftEnabled ? $evidence['before_shift_seconds'] : 0)
                        + ($afterShiftEnabled ? $evidence['after_shift_seconds'] : 0);
                    $sessionEligible = intdiv($sessionEligibleSeconds, 60);
                    $evidence['eligible_minutes'] = $sessionEligible;
                    $evidence['eligible_seconds'] = $sessionEligibleSeconds;
                    $segmentStart = $beforeShiftEnabled && $evidence['before_shift_seconds'] > 0
                        ? $in
                        : ($in < $scheduledEnd ? $scheduledEnd : $in);
                    $segmentEnd = $afterShiftEnabled && $evidence['after_shift_seconds'] > 0
                        ? $out
                        : ($out > $scheduledStart ? $scheduledStart : $out);
                }
                if ($sessionEligibleSeconds === 0) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'Every submitted session must contain verified work outside office hours.']);
                }
                if ($evidence['total_recorded_minutes'] > 65535) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'A session exceeds the supported evidence duration.']);
                }
                $eligibleSeconds += $sessionEligibleSeconds;
                $recordedSeconds += (int) $evidence['total_recorded_seconds'];
                $first = $first === null || $segmentStart < $first ? $segmentStart : $first;
                $last = $last === null || $segmentEnd > $last ? $segmentEnd : $last;
                $rows[] = [$session, $evidence];
            }
            if (! $wholeDayOutsideShift) {
                try {
                    $this->calculator->calculate($schedule['start_at_utc'], $schedule['end_at_utc'],
                        $sessions->map(fn ($s) => ['check_in_at_utc' => $s->check_in_at_utc, 'check_out_at_utc' => $s->check_out_at_utc])->all(), []);
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages(['attendance_session_ids' => 'Attendance sessions overlap or have invalid boundaries.']);
                }
            } else {
                // Whole-day path: sessions must still not overlap each other.
                $previousOut = null;
                foreach ($sessions->sortBy('check_in_at_utc') as $session) {
                    $sessionIn = CarbonImmutable::parse($session->check_in_at_utc)->utc();
                    if ($previousOut !== null && $sessionIn < $previousOut) {
                        throw ValidationException::withMessages(['attendance_session_ids' => 'Attendance sessions overlap or have invalid boundaries.']);
                    }
                    $previousOut = CarbonImmutable::parse($session->check_out_at_utc)->utc();
                }
            }
            $eligible = intdiv($eligibleSeconds, 60);
            if ($eligible === 0) {
                throw ValidationException::withMessages(['attendance_session_ids' => 'Verified work outside office hours totals less than one minute.']);
            }
            // Per-session evidence rows must sum to the aggregate-floored
            // totals: the rounding remainder lands on the last session.
            $lastRow = array_key_last($rows);
            $rows[$lastRow][1]['eligible_minutes'] += $eligible
                - array_sum(array_map(static fn (array $row): int => (int) $row[1]['eligible_minutes'], $rows));
            $rows[$lastRow][1]['total_recorded_minutes'] += intdiv($recordedSeconds, 60)
                - array_sum(array_map(static fn (array $row): int => (int) $row[1]['total_recorded_minutes'], $rows));
            if ($eligible > 65535) {
                throw ValidationException::withMessages(['requested_minutes' => 'Requested minutes must fit verified outside-shift evidence.']);
            }
            // Null requested minutes (logout report) means "all verified outside-shift minutes".
            $requestedMinutes = $data['requested_minutes'] ?? $eligible;
            if ($eligible < $requestedMinutes) {
                throw ValidationException::withMessages(['requested_minutes' => 'Requested minutes must fit verified outside-shift evidence.']);
            }
            // Policy caps (Admin-configurable, defaults 180/day, 900/week)
            // are enforced here, not just in the standing auto-approval
            // engine. An explicit manual request over the remaining cap is
            // rejected so the employee can re-submit a fitting amount. The
            // logout report has no amount input — rejecting it would lose
            // the after-hours work report entirely — so it claims only the
            // remaining cap allowance while eligible_minutes keeps the full
            // verified evidence for the Team Lead; it is rejected only when
            // no allowance remains at all.
            $capLimited = false;
            if (($data['requested_minutes'] ?? null) === null) {
                $usage = $this->overtimeCapUsage((int) $employee->getKey(), $day->work_date->toDateString(), countPending: true);
                $remaining = min($usage['daily_cap'] - $usage['daily_used'], $usage['weekly_cap'] - $usage['weekly_used']);
                if ($remaining <= 0) {
                    $this->assertWithinOvertimeCaps((int) $employee->getKey(), $day->work_date->toDateString(),
                        $requestedMinutes, 'requested_minutes', 'requests', countPending: true);
                }
                if ($requestedMinutes > $remaining) {
                    $requestedMinutes = $remaining;
                    $capLimited = true;
                }
            } else {
                $this->assertWithinOvertimeCaps((int) $employee->getKey(), $day->work_date->toDateString(),
                    $requestedMinutes, 'requested_minutes', 'requests', countPending: true);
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
                    'eligible_minutes' => $evidence['eligible_minutes'],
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
                ['requested_minutes' => $request->requested_minutes, 'eligible_minutes' => $eligible, 'cap_limited' => $capLimited]);
            $publisher = app(NotificationPublisher::class);
            // Leaf reviewer is the Team Leader (review.team); Managers hold
            // review.direct for direct reports and an Admin/HR reporting
            // manager holds review.all. Direct-only resolution notified
            // nobody for leaf employees.
            $reviewer = $publisher->assignedTeamOrDirectReviewer((int) $employee->getKey(),
                'overtime.requests.review.team', 'overtime.requests.review.direct', 'overtime.requests.review.all');
            if ($reviewer !== null && $reviewer['user_id'] !== (int) $actor->getKey()) {
                $publisher->publish($reviewer['user_id'], 'overtime.submitted', 'overtime', 'overtime_request', (int) $request->getKey(),
                    'Overtime request pending', 'A request in your reporting scope needs review.', requiredPermission: $reviewer['permission']);
            } else {
                // C11: no assigned reviewer (or the only reviewer is the
                // requester) — notify organisation-wide HR/Admin holders
                // of review.all so the request never sits submitted with
                // nobody told. They can decide via organisation scope.
                foreach ($publisher->organizationReviewers('overtime.requests.review.all') as $fallbackId) {
                    if ($fallbackId === (int) $actor->getKey()) {
                        continue;
                    }
                    $publisher->publish($fallbackId, 'overtime.submitted', 'overtime', 'overtime_request', (int) $request->getKey(),
                        'Overtime request pending', 'An overtime request has no assigned reviewer and needs organisation review.',
                        requiredPermission: 'overtime.requests.review.all');
                }
            }

            return $request;
        }, 3);
    }

    /**
     * After-hours overtime at logout. The employee has just clocked out after
     * office hours and describes all work done; the request claims every
     * verified outside-shift minute (before or after office hours) and is routed to the direct Team Lead
     * first (fallback: the direct reporting manager, already notified by
     * submit()). TL approve -> status approved and counted as overtime;
     * TL reject -> status rejected, not counted. Normal in-hours
     * attendance/TCR is untouched. The day resolves to the common shift
     * (= office hours) for every employee, so after-shift minutes are
     * verified against it; a weekly-off/weekend logout report follows the
     * same policy message as a manual request. The claim is limited to the
     * remaining daily/weekly cap allowance (eligible_minutes keeps the
     * full verified evidence); with no allowance left it is rejected with
     * the cap message instead of being silently dropped.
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
            abort_if((int) $employee->user_id === (int) $actor->getKey()
                || (int) $identity->requested_by_user_id === (int) $actor->getKey(), 403);
            $this->assertReviewer($actor, $employee);
            $request = OvertimeRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'submitted') {
                throw new ConflictHttpException('This overtime request has already been resolved.');
            }
            if ($decision === 'approved') {
                if ($approvedMinutes === null || $approvedMinutes <= 0 || $approvedMinutes > $request->requested_minutes || $approvedMinutes > $request->eligible_minutes) {
                    throw ValidationException::withMessages(['approved_minutes' => 'Approved minutes must fit requested and eligible minutes.']);
                }
                // Re-check the policy caps at decision time (caps may have
                // been lowered since submission, and pre-cap requests may
                // still be pending): credited overtime must never exceed
                // the daily/weekly cap. The request stays pending on
                // failure so the reviewer can approve a fitting amount or
                // reject it. Rejection is never cap-blocked.
                $this->assertWithinOvertimeCaps((int) $request->employee_id, $request->work_date->toDateString(),
                    $approvedMinutes, 'approved_minutes', 'would approve', countPending: false,
                    excludeRequestId: (int) $request->getKey());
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
            // Rejection releases the session allocation so the employee
            // can resubmit (unique allocation row would otherwise block
            // the session forever). The request + work report rows keep
            // the rejected history.
            $releasedAllocations = $decision === 'rejected'
                ? DB::table('overtime_request_sessions')->where('overtime_request_id', $id)->delete()
                : 0;
            $approval->forceFill([
                'decision' => $decision, 'decided_by_user_id' => $actor->getKey(),
                'decided_at_utc' => $now, 'reason' => $remarks,
                'decision_metadata' => ['approved_minutes' => $decision === 'approved' ? $approvedMinutes : null],
            ])->save();
            $this->history($approval, $actor, $decision, $decision, $remarks);
            $this->audit->record($actor, 'overtime.request.'.$decision, 'overtime_request', $id,
                ['status' => 'submitted'], ['status' => $decision, 'approved_minutes' => $request->approved_minutes,
                    'released_session_allocations' => $releasedAllocations]);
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
            // Cancel releases the session allocation for resubmission
            // (same as rejection); request + work report keep history.
            $releasedAllocations = DB::table('overtime_request_sessions')
                ->where('overtime_request_id', $id)->delete();
            $approval->forceFill(['decision' => 'cancelled', 'decided_by_user_id' => $actor->getKey(), 'decided_at_utc' => $now])->save();
            $this->history($approval, $actor, 'cancelled', 'cancelled', null);
            $this->audit->record($actor, 'overtime.request.cancelled', 'overtime_request', $id, ['status' => 'submitted'],
                ['status' => 'cancelled', 'released_session_allocations' => $releasedAllocations]);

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
        $direct = $this->authorization->employees($actor, 'overtime.requests.review.direct', ['direct_reports', 'indirect_reports'])->select('employees.id');
        $team = $this->authorization->employees($actor, 'overtime.requests.review.team', ['shared_teams'])->select('employees.id');
        $all = $this->authorization->employees($actor, 'overtime.requests.review.all', ['organization'])->select('employees.id');

        return OvertimeRequest::query()->with('latestWorkReport')->where('status', 'submitted')
            ->where('requested_by_user_id', '!=', $actor->getKey())
            ->where(fn ($q) => $q->whereIn('employee_id', $direct)->orWhereIn('employee_id', $team)->orWhereIn('employee_id', $all))
            ->latest('id')->paginate($perPage);
    }

    /**
     * Overtime cap usage for one employee and work date.
     *
     * Caps are read live from Admin policy settings
     * (`attendance.max_ot_per_day_minutes` / `..._per_week_minutes`,
     * defaults 180 / 900 from config/attendance_policy.php). The daily cap
     * covers overtime whose work_date is that date; the weekly cap covers
     * the Monday–Sunday week containing it (the week definition already
     * used by MonthlyAnalyticsService / WeeklyProductivityScore).
     *
     * Counting: approved requests count their approved_minutes; when
     * $countPending is set (submission), still-pending requests also count
     * their requested_minutes so pending requests cannot stack past the
     * cap. At decision time only approved minutes count, so an approval is
     * never blocked by a different pending request — but the credited
     * total still cannot exceed the cap. Rejected/cancelled requests never
     * count. Callers hold the employee row lock, so concurrent submit /
     * decide calls for one employee serialize around this check.
     *
     * @return array{daily_cap: int, daily_used: int, weekly_cap: int, weekly_used: int, week_start: string, week_end: string}
     */
    private function overtimeCapUsage(int $employeeId, string $workDate, bool $countPending, ?int $excludeRequestId = null): array
    {
        $date = CarbonImmutable::parse($workDate);
        $weekStart = $date->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
        $weekEnd = $date->endOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        $used = fn (string $from, string $to): int => (int) DB::table('overtime_requests')
            ->where('employee_id', $employeeId)
            // whereDate, not a raw string range: work_date may carry a
            // time component depending on the driver/model date format.
            ->whereDate('work_date', '>=', $from)
            ->whereDate('work_date', '<=', $to)
            ->when($excludeRequestId !== null, fn ($q) => $q->where('id', '!=', $excludeRequestId))
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN status = 'approved' THEN COALESCE(approved_minutes, 0)"
                ." WHEN status = 'submitted' AND ? THEN requested_minutes ELSE 0 END), 0) AS used_minutes",
                [$countPending ? 1 : 0],
            )
            ->value('used_minutes');

        return [
            'daily_cap' => max(0, $this->policy->attendanceMaxOtPerDayMinutes()),
            'daily_used' => $used($workDate, $workDate),
            'weekly_cap' => max(0, $this->policy->attendanceMaxOtPerWeekMinutes()),
            'weekly_used' => $used($weekStart, $weekEnd),
            'week_start' => $weekStart,
            'week_end' => $weekEnd,
        ];
    }

    private function assertWithinOvertimeCaps(int $employeeId, string $workDate, int $minutes, string $field, string $verb, bool $countPending, ?int $excludeRequestId = null): void
    {
        $usage = $this->overtimeCapUsage($employeeId, $workDate, $countPending, $excludeRequestId);
        $counted = $countPending ? 'already approved or pending' : 'already approved';
        if ($usage['daily_used'] + $minutes > $usage['daily_cap']) {
            throw ValidationException::withMessages([$field => sprintf(
                'Overtime exceeds the daily cap of %d minutes for %s: %d minutes %s, and this request %s %d minutes (maximum remaining %d minutes).',
                $usage['daily_cap'], $workDate, $usage['daily_used'], $counted, $verb, $minutes,
                max(0, $usage['daily_cap'] - $usage['daily_used']),
            )]);
        }
        if ($usage['weekly_used'] + $minutes > $usage['weekly_cap']) {
            throw ValidationException::withMessages([$field => sprintf(
                'Overtime exceeds the weekly cap of %d minutes for the week %s to %s: %d minutes %s, and this request %s %d minutes (maximum remaining %d minutes).',
                $usage['weekly_cap'], $usage['week_start'], $usage['week_end'], $usage['weekly_used'], $counted, $verb, $minutes,
                max(0, $usage['weekly_cap'] - $usage['weekly_used']),
            )]);
        }
    }

    private function assertReviewer(User $actor, Employee $employee): void
    {
        $id = (int) $employee->getKey();
        abort_unless($this->authorization->containsEmployee($actor, 'overtime.requests.review.direct', $id, ['direct_reports', 'indirect_reports'])
            || $this->authorization->containsEmployee($actor, 'overtime.requests.review.team', $id, ['shared_teams'])
            || $this->authorization->containsEmployee($actor, 'overtime.requests.review.all', $id, ['organization']), 404);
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
