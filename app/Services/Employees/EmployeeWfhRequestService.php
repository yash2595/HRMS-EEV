<?php

namespace App\Services\Employees;

use App\Models\ApprovalRecord;
use App\Models\ApprovalRecordHistory;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\EmployeeWfhRequest;
use App\Models\User;
use App\Services\Attendance\WorkModeLifecycleService;
use App\Services\Employees\AuditHashChain;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use App\Services\Shifts\ShiftTiming;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmployeeWfhRequestService
{
    public function submit(User $actor, array $attributes): EmployeeWfhRequest
    {
        $data = Validator::make($attributes, [
            'period_type' => ['required', 'in:full_day,partial_day,multi_day'],
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
            'ends_at' => ['required', 'date_format:Y-m-d\\TH:i:sP', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:4000'],
        ])->validate();

        try {
            $period = WfhRequestPeriod::fromInput($data['period_type'], $data['starts_at'], $data['ends_at'], CarbonImmutable::now('UTC'));
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['period' => $exception->getMessage()]);
        }
        $startsAt = $period->startsAtUtc;
        $endsAt = $period->endsAtUtc;

        return DB::transaction(function () use ($actor, $data, $period, $startsAt, $endsAt): EmployeeWfhRequest {
            $currentActor = $this->lockActiveActor($actor);
            Gate::forUser($currentActor)->authorize('submit', EmployeeWfhRequest::class);
            $employee = $this->lockActiveEmployeeForUser($currentActor->id);
            $timezone = $this->validateScheduleWindow($employee, $period, $startsAt, $endsAt);

            $overlap = EmployeeWfhRequest::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['pending', 'approved'])
                ->where('starts_at_utc', '<', $endsAt->format('Y-m-d H:i:s.u'))
                ->where('ends_at_utc', '>', $startsAt->format('Y-m-d H:i:s.u'))
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($overlap) {
                throw ValidationException::withMessages(['period' => 'This request overlaps an existing pending or approved WFH period.']);
            }

            try {
                $request = EmployeeWfhRequest::query()->create([
                    'employee_id' => $employee->id,
                    'requested_by_user_id' => $currentActor->id,
                    'period_type' => $data['period_type'],
                    'reason' => trim($data['reason']),
                    'work_timezone' => $timezone,
                    'starts_at_utc' => $startsAt,
                    'ends_at_utc' => $endsAt,
                    'status' => 'pending',
                    'requested_at_utc' => CarbonImmutable::now('UTC'),
                ]);

                $approval = ApprovalRecord::query()->create([
                    'request_type' => 'employee_wfh',
                    'request_id' => $request->id,
                    'step_number' => 1,
                    'requested_by_user_id' => $currentActor->id,
                    'decision' => 'pending',
                    'requested_at_utc' => $request->requested_at_utc,
                ]);

                $this->recordApprovalHistory($approval, $currentActor->id, 'created', null, 'pending');
                $this->recordAudit($currentActor->id, $request, 'wfh.requested', null, $this->state($request));
                $publisher = app(NotificationPublisher::class);
                // Team Leader / Manager reporting managers hold
                // wfh.requests.decide; an Admin/HR reporting manager holds
                // wfh.requests.decide.all instead.
                $reviewerId = $publisher->assignedReviewer((int) $employee->id, 'wfh.requests.decide');
                $reviewerPermission = 'wfh.requests.decide';
                if ($reviewerId === null) {
                    $reviewerId = $publisher->assignedReviewer((int) $employee->id, 'wfh.requests.decide.all');
                    $reviewerPermission = 'wfh.requests.decide.all';
                }
                if ($reviewerId !== null && $reviewerId !== (int) $currentActor->id) {
                    $publisher->publish($reviewerId, 'wfh.requested', 'wfh', 'employee_wfh', (int) $request->id,
                        'WFH request pending', 'A request in your reporting scope needs review.', requiredPermission: $reviewerPermission);
                }

                return $request->refresh();
            } catch (QueryException $exception) {
                if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 3819, 1452], true)) {
                    throw ValidationException::withMessages(['request' => 'The WFH request conflicts with existing employee data or constraints.']);
                }

                throw $exception;
            }
        }, 3);
    }

    public function ownRequests(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $currentActor = $this->activeActor($actor);
        Gate::forUser($currentActor)->authorize('viewOwnCollection', EmployeeWfhRequest::class);
        $employeeIds = app(EmployeeScopedAuthorization::class)
            ->employees($currentActor, 'wfh.requests.manage-own', ['self'])
            ->select('employees.id');

        return EmployeeWfhRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->with(['decidedBy:id,name', 'cancelledBy:id,name', 'revokedBy:id,name'])
            ->orderByDesc('requested_at_utc')
            ->orderByDesc('id')
            ->paginate($this->pageSize($perPage));
    }

    public function reportingRequests(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $currentActor = $this->activeActor($actor);
        Gate::forUser($currentActor)->authorize('viewReportingCollection', EmployeeWfhRequest::class);
        // Direct reports first; Managers / Team Leaders also see requesters in
        // their team scope (shared teams / indirect reports) — see
        // EmployeeWfhRequestPolicy::isTeamScopeRequest. Admin/HR holders of
        // wfh.requests.decide.all see the whole organisation.
        $scope = app(EmployeeScopedAuthorization::class);
        $employeeIds = $scope->hasPermission($currentActor, 'wfh.requests.decide.all')
            ? $scope->employees($currentActor, 'wfh.requests.decide.all', ['organization'])->select('employees.id')
            : $scope->employees($currentActor, 'wfh.requests.decide', ['direct_reports', 'shared_teams', 'indirect_reports'])
                ->select('employees.id');

        return EmployeeWfhRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('requested_by_user_id', '!=', $currentActor->id)
            ->with(['employee:id,employee_number,user_id', 'requestedBy:id,name', 'decidedBy:id,name', 'cancelledBy:id,name', 'revokedBy:id,name'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('requested_at_utc')
            ->orderByDesc('id')
            ->paginate($this->pageSize($perPage));
    }

    public function approve(User $actor, int $requestId, ?string $reason = null): EmployeeWfhRequest
    {
        return $this->decide($actor, $requestId, 'approved', $reason);
    }

    public function reject(User $actor, int $requestId, string $reason): EmployeeWfhRequest
    {
        return $this->decide($actor, $requestId, 'rejected', $reason);
    }

    public function cancel(User $actor, int $requestId, ?string $reason = null): EmployeeWfhRequest
    {
        return DB::transaction(function () use ($actor, $requestId, $reason): EmployeeWfhRequest {
            $currentActor = $this->lockActiveActor($actor);
            Gate::forUser($currentActor)->authorize('viewOwnCollection', EmployeeWfhRequest::class);
            $requestIdentity = EmployeeWfhRequest::query()->whereKey($requestId)->firstOrFail();
            $owner = $this->lockActiveEmployeeForUser($currentActor->id);
            abort_unless((int) $requestIdentity->employee_id === (int) $owner->id, 404);
            $request = EmployeeWfhRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

            Gate::forUser($currentActor)->authorize('cancel', $request);
            if (! $request->allowsTransitionTo('cancelled')) {
                throw ValidationException::withMessages(['status' => 'Only a pending WFH request can be cancelled.']);
            }

            $before = $this->state($request);
            $now = CarbonImmutable::now('UTC');
            $request->forceFill([
                'status' => 'cancelled',
                'cancelled_by_user_id' => $currentActor->id,
                'cancelled_at_utc' => $now,
                'cancellation_reason' => $this->optionalReason($reason),
            ])->save();

            $approval = $this->lockApprovalRecord($request);
            $approval->forceFill([
                'decision' => 'cancelled',
                'decided_by_user_id' => $currentActor->id,
                'decided_at_utc' => $now,
            ])->save();
            $this->recordApprovalHistory($approval, $currentActor->id, 'cancelled', 'pending', 'cancelled');
            $this->recordAudit($currentActor->id, $request, 'wfh.cancelled', $before, $this->state($request));

            return $request->refresh();
        }, 3);
    }

    public function revoke(User $actor, int $requestId, string $reason): EmployeeWfhRequest
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A revocation reason is required.']);
        }

        return DB::transaction(function () use ($actor, $requestId, $reason): EmployeeWfhRequest {
            $currentActor = $this->lockActiveActor($actor);
            $requestIdentity = EmployeeWfhRequest::query()->whereKey($requestId)->firstOrFail();
            $targetIdentity = Employee::query()->whereKey($requestIdentity->employee_id)->firstOrFail();
            $managerIdentity = Employee::query()->where('user_id', $currentActor->id)->firstOrFail();
            $lockedEmployees = $this->lockEmployeeRows([$targetIdentity->id, $managerIdentity->id]);
            $employee = $lockedEmployees->firstWhere('id', $targetIdentity->id);
            $manager = $lockedEmployees->firstWhere('id', $managerIdentity->id);
            $request = EmployeeWfhRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            Gate::forUser($currentActor)->authorize('revoke', $request);
            if (! $request->allowsTransitionTo('revoked')) {
                throw ValidationException::withMessages(['status' => 'Only an approved WFH period can be revoked.']);
            }

            $before = $this->state($request);
            $revokedAt = CarbonImmutable::now('UTC');
            $request->forceFill([
                'status' => 'revoked',
                'revoked_by_user_id' => $currentActor->id,
                'revoked_at_utc' => $revokedAt,
                'revocation_reason' => trim($reason),
            ])->save();
            app(WorkModeLifecycleService::class)->closeRevokedWfhWithinTransaction($employee, $request, $currentActor, $revokedAt);
            $remoteSessionIds = DB::table('attendance_sessions')->where('employee_id', $employee->id)
                ->where('work_mode', 'remote')->where('status', 'active')->whereNull('check_out_at_utc')
                ->orderBy('id')->lockForUpdate()->pluck('id');
            foreach ($remoteSessionIds as $sessionId) {
                app(EmployeeTaskTimeTrackingService::class)
                    ->closeEmployeeWithinTransaction(
                        (int) $employee->id, $revokedAt, 'wfh_revoked', (int) $currentActor->id,
                        attendanceSessionId: (int) $sessionId,
                    );
            }
            $this->recordAudit($currentActor->id, $request, 'wfh.revoked', $before, $this->state($request));
            app(NotificationPublisher::class)->publish((int) $request->requested_by_user_id, 'wfh.revoked', 'wfh', 'employee_wfh', (int) $request->id,
                'WFH approval revoked', 'Your WFH request status changed.');

            return $request->refresh();
        }, 3);
    }

    private function decide(User $actor, int $requestId, string $decision, ?string $reason): EmployeeWfhRequest
    {
        return DB::transaction(function () use ($actor, $requestId, $decision, $reason): EmployeeWfhRequest {
            $currentActor = $this->lockActiveActor($actor);
            $requestIdentity = EmployeeWfhRequest::query()->whereKey($requestId)->firstOrFail();
            $targetIdentity = Employee::query()->whereKey($requestIdentity->employee_id)->firstOrFail();
            $managerIdentity = Employee::query()->where('user_id', $currentActor->id)->firstOrFail();
            $lockedEmployees = $this->lockEmployeeRows([$targetIdentity->id, $managerIdentity->id]);
            $employee = $lockedEmployees->firstWhere('id', $targetIdentity->id);
            $manager = $lockedEmployees->firstWhere('id', $managerIdentity->id);
            $request = EmployeeWfhRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            Gate::forUser($currentActor)->authorize($decision === 'approved' ? 'approve' : 'reject', $request);
            if (! $request->allowsTransitionTo($decision)) {
                throw ValidationException::withMessages(['status' => 'Only a pending WFH request can be decided.']);
            }
            if ($decision === 'rejected' && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
            }
            if ($decision === 'approved' && $reason !== null && trim($reason) === '') {
                $reason = null;
            }
            if ($decision === 'approved' && $this->hasOverlappingRequest($request)) {
                throw ValidationException::withMessages(['period' => 'Another pending or approved WFH period overlaps this request.']);
            }

            $before = $this->state($request);
            $now = CarbonImmutable::now('UTC');
            $request->forceFill([
                'status' => $decision,
                'decided_by_user_id' => $currentActor->id,
                'decided_at_utc' => $now,
                'decision_reason' => $this->optionalReason($reason),
            ])->save();

            $approval = $this->lockApprovalRecord($request);
            abort_unless($approval->assigned_to_user_id === null || (int) $approval->assigned_to_user_id === (int) $currentActor->id, 403);
            $approval->forceFill([
                'decision' => $decision,
                'decided_by_user_id' => $currentActor->id,
                'decided_at_utc' => $now,
                'reason' => $this->optionalReason($reason),
            ])->save();
            $this->recordApprovalHistory($approval, $currentActor->id, $decision, 'pending', $decision, $reason);
            $this->recordAudit($currentActor->id, $request, 'wfh.'.$decision, $before, $this->state($request));
            app(NotificationPublisher::class)->publish((int) $request->requested_by_user_id, 'wfh.'.$decision, 'wfh', 'employee_wfh', (int) $request->id,
                'WFH request updated', 'Your WFH request has a decision.');

            return $request->refresh();
        }, 3);
    }

    private function validateScheduleWindow(
        Employee $employee,
        WfhRequestPeriod $period,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): string {
        $periodType = $period->type;
        // Common-shift rule (2026-12-14): everyone is on the one common
        // shift (= office hours, synced onto the published is_default
        // schedule), so WFH requests validate against it. Legacy individual
        // assignments are only a fallback for installs where no common
        // schedule was ever configured.
        $commonSchedule = app(WorkScheduleResolver::class)->commonSchedule();
        if ($commonSchedule !== null) {
            $commonSchedule->loadMissing(['days.shift']);
            $candidates = [[
                'schedule' => $commonSchedule,
                'effective_from' => null,
                'effective_to' => null,
                'is_common' => true,
            ]];
        } else {
            $candidates = EmployeeShiftAssignment::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['active', 'scheduled'])
                ->with(['schedule.days.shift'])
                ->get()
                ->map(fn ($assignment): array => [
                    'schedule' => $assignment->schedule,
                    'effective_from' => $assignment->effective_from?->toDateString(),
                    'effective_to' => $assignment->effective_to?->toDateString(),
                    'is_common' => false,
                ])->all();
            // C10: no published common schedule (archived/unpublished
            // default, fresh install) must not make every WFH request
            // 422 while clock-in resolves the common shift from office
            // hours. Validate against a synthetic common schedule
            // (Mon-Sat working, Sunday off) as the last candidate.
            $candidates[] = [
                'schedule' => $this->syntheticCommonSchedule(),
                'effective_from' => null,
                'effective_to' => null,
                'is_common' => true,
            ];
        }
        $explicitCoversPeriod = false;
        foreach ($candidates as $candidate) {
            if ($candidate['is_common'] && $explicitCoversPeriod) {
                continue;
            }
            $schedule = $candidate['schedule'];
            if ($schedule === null || $schedule->status !== 'published') {
                continue;
            }

            try {
                $timezone = new \DateTimeZone($schedule->timezone);
            } catch (\Throwable) {
                continue;
            }

            $localStart = $startsAt->setTimezone($timezone);
            $localEnd = $endsAt->setTimezone($timezone);
            if (! $period->matchesTimezone($timezone)) {
                continue;
            }

            $firstDate = $localStart->toDateString();
            $lastDate = $localEnd->subMicrosecond()->toDateString();
            $businessEndDate = in_array($periodType, ['full_day', 'partial_day'], true) ? $firstDate : $lastDate;
            if (($candidate['effective_from'] !== null && $candidate['effective_from'] > $firstDate)
                || ($candidate['effective_to'] !== null && $candidate['effective_to'] < $businessEndDate)) {
                continue;
            }
            if (! $candidate['is_common']) {
                $explicitCoversPeriod = true;
            }

            $workdays = $schedule->days->keyBy('day_of_week');
            $firstWorkDate = $this->findWorkDate($firstDate, $businessEndDate, $workdays, true);
            $lastWorkDate = $this->findWorkDate($firstDate, $businessEndDate, $workdays, false);
            if ($firstWorkDate === null || $lastWorkDate === null) {
                continue;
            }
            if (! $candidate['is_common']
                && (($schedule->department_id !== null && (int) $employee->designation?->department_id !== (int) $schedule->department_id)
                || ! $this->isScheduleTeamValid($employee->id, $schedule->team_id, $firstWorkDate, $lastWorkDate))) {
                continue;
            }

            if ($periodType === 'partial_day') {
                if ($firstWorkDate !== $lastWorkDate || $firstWorkDate !== $firstDate) {
                    continue;
                }
                if ($this->fitsWithinShift($workdays->get((int) CarbonImmutable::parse($firstWorkDate)->dayOfWeek), $firstWorkDate, $timezone, $startsAt, $endsAt)) {
                    return $schedule->timezone;
                }

                continue;
            }

            if ($periodType === 'full_day' && $firstWorkDate !== $lastWorkDate) {
                continue;
            }
            if ($periodType === 'multi_day' && $firstWorkDate === $lastWorkDate) {
                continue;
            }

            $firstDay = $workdays->get((int) CarbonImmutable::parse($firstWorkDate)->dayOfWeek);
            $lastDay = $workdays->get((int) CarbonImmutable::parse($lastWorkDate)->dayOfWeek);
            $firstWindow = $this->shiftWindow($firstDay, $firstWorkDate, $timezone);
            $lastWindow = $this->shiftWindow($lastDay, $lastWorkDate, $timezone);
            if ($firstWindow !== null && $lastWindow !== null
                && $startsAt->lessThanOrEqualTo($firstWindow[0])
                && $endsAt->greaterThanOrEqualTo($lastWindow[1])) {
                if ($periodType === 'full_day') {
                    $nextDate = CarbonImmutable::parse($firstWorkDate, $timezone)->addDay();
                    $followingWorkDate = $this->findWorkDate(
                        $nextDate->toDateString(),
                        $nextDate->addDays(6)->toDateString(),
                        $workdays,
                        true,
                    );
                    $followingDay = $followingWorkDate === null
                        ? null
                        : $workdays->get((int) CarbonImmutable::parse($followingWorkDate)->dayOfWeek);
                    $followingWindow = $followingWorkDate === null
                        ? null
                        : $this->shiftWindow($followingDay, $followingWorkDate, $timezone);

                    if ($followingWindow !== null && $endsAt->greaterThan($followingWindow[0])) {
                        continue;
                    }
                }

                return $schedule->timezone;
            }
        }

        throw ValidationException::withMessages(['period' => 'The requested period must fit the common shift (office hours) and its timezone.']);
    }

    /** In-memory common schedule derived from Admin office hours. */
    private function syntheticCommonSchedule(): \App\Models\WeeklyWorkSchedule
    {
        $officeHours = app(OfficeHoursSetting::class)->effective();
        $shift = new \App\Models\Shift;
        $shift->forceFill([
            'code' => 'COMMON-WEEK',
            'version' => 1,
            'name' => 'Common shift (office hours)',
            'start_time' => $officeHours['start'].':00',
            'end_time' => $officeHours['end'].':00',
            'break_duration_minutes' => 45,
            'arrival_grace_minutes' => 10,
            'departure_grace_minutes' => 0,
            'status' => 'published',
        ]);
        $days = new Collection;
        for ($dayOfWeek = 0; $dayOfWeek <= 6; $dayOfWeek++) {
            $day = new \App\Models\WeeklyWorkScheduleDay;
            $day->forceFill([
                'day_of_week' => $dayOfWeek,
                'is_weekly_off' => $dayOfWeek === 0,
                'shift_id' => null,
            ]);
            $day->setRelation('shift', $dayOfWeek === 0 ? null : $shift);
            $days->push($day);
        }
        $schedule = new \App\Models\WeeklyWorkSchedule;
        $schedule->forceFill([
            'code' => 'COMMON-WEEK',
            'version' => 1,
            'name' => 'Common shift (office hours)',
            'timezone' => $officeHours['timezone'],
            'status' => 'published',
            'department_id' => null,
            'team_id' => null,
        ]);
        $schedule->setRelation('days', $days);

        return $schedule;
    }

    private function findWorkDate(string $from, string $to, Collection $days, bool $forward): ?string
    {
        $start = CarbonImmutable::parse($forward ? $from : $to, 'UTC');
        $end = CarbonImmutable::parse($forward ? $to : $from, 'UTC');
        $step = $forward ? 1 : -1;
        $cursor = $start;
        $limit = min(7, (int) abs($start->diffInDays($end)) + 1);

        for ($offset = 0; $offset < $limit; $offset++) {
            $day = $days->get($cursor->dayOfWeek);
            if ($day !== null && ! $day->is_weekly_off && $day->shift !== null) {
                return $cursor->toDateString();
            }
            $cursor = $cursor->addDays($step);
        }

        return null;
    }

    private function fitsWithinShift(mixed $day, string $workDate, \DateTimeZone $timezone, CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        $window = $this->shiftWindow($day, $workDate, $timezone);

        return $window !== null && $startsAt->greaterThanOrEqualTo($window[0]) && $endsAt->lessThanOrEqualTo($window[1]);
    }

    private function shiftWindow(mixed $day, string $workDate, \DateTimeZone $timezone): ?array
    {
        if ($day === null || $day->is_weekly_off || $day->shift === null) {
            return null;
        }

        $shift = $day->shift;
        if ($shift->status !== 'published') {
            return null;
        }
        try {
            ShiftTiming::paidMinutes($shift->start_time, $shift->end_time, (int) $shift->break_duration_minutes);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $start = CarbonImmutable::parse($workDate.' '.$shift->start_time, $timezone);
        $end = CarbonImmutable::parse($workDate.' '.$shift->end_time, $timezone);
        if (! $end->greaterThan($start)) {
            $end = $end->addDay();
        }

        return [$start->utc(), $end->utc()];
    }

    private function isScheduleTeamValid(int $employeeId, ?int $teamId, string $from, string $to): bool
    {
        if ($teamId === null) {
            return true;
        }

        return DB::table('team_members')
            ->join('teams', 'teams.id', '=', 'team_members.team_id')
            ->where('team_members.employee_id', $employeeId)
            ->where('team_members.team_id', $teamId)
            ->whereIn('team_members.status', ['active', 'scheduled'])
            ->where('team_members.effective_from', '<=', $from)
            ->where(fn ($query) => $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>=', $to))
            ->where('teams.status', 'active')
            ->whereNull('teams.deleted_at')
            ->exists();
    }

    private function hasOverlappingRequest(EmployeeWfhRequest $request): bool
    {
        return EmployeeWfhRequest::query()
            ->where('employee_id', $request->employee_id)
            ->where('id', '<>', $request->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where('starts_at_utc', '<', $request->ends_at_utc->format('Y-m-d H:i:s.u'))
            ->where('ends_at_utc', '>', $request->starts_at_utc->format('Y-m-d H:i:s.u'))
            ->lockForUpdate()
            ->first(['id']) !== null;
    }

    private function lockApprovalRecord(EmployeeWfhRequest $request): ApprovalRecord
    {
        $approval = ApprovalRecord::query()
            ->where('request_type', 'employee_wfh')
            ->where('request_id', $request->id)
            ->lockForUpdate()
            ->first();

        if ($approval === null) {
            throw new HttpException(409, 'The WFH approval record is unavailable.');
        }

        return $approval;
    }

    private function recordApprovalHistory(
        ApprovalRecord $approval,
        int $actorId,
        string $event,
        ?string $from,
        string $to,
        ?string $reason = null,
    ): void {
        $nextNumber = (int) $approval->history()->max('event_number') + 1;
        $history = new ApprovalRecordHistory([
            'event_number' => $nextNumber,
            'acted_by_user_id' => $actorId,
            'event_type' => $event,
            'from_decision' => $from,
            'to_decision' => $to,
            'reason' => $this->optionalReason($reason),
            'metadata' => ['request_type' => 'employee_wfh'],
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        $history->approvalRecord()->associate($approval);
        $history->created_at = CarbonImmutable::now('UTC');
        $history->save();
    }

    private function recordAudit(int $actorId, EmployeeWfhRequest $request, string $action, ?array $before, array $after): void
    {
        // M7: chained insert (tamper-evident audit trail).
        AuditHashChain::insertChained([
            'actor_user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'employee_wfh_request',
            'entity_id' => $request->id,
            'reason' => null,
            'before_state' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
            'occurred_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function state(EmployeeWfhRequest $request): array
    {
        return [
            'status' => $request->status,
            'starts_at_utc' => $request->starts_at_utc->format('Y-m-d H:i:s.u'),
            'ends_at_utc' => $request->ends_at_utc->format('Y-m-d H:i:s.u'),
        ];
    }

    private function lockActiveActor(User $actor): User
    {
        $current = User::query()->whereKey($actor->id)->sharedLock()->first();
        if ($current === null || $current->account_status !== 'active' || $current->email_verified_at === null || $current->trashed()
            || $current->must_change_password || $current->two_factor_confirmed_at !== null
            || ($current->temporary_password_expires_at !== null && $current->temporary_password_expires_at->isPast())) {
            throw new AuthorizationException('An eligible active account is required.');
        }

        return $current;
    }

    private function activeActor(User $actor): User
    {
        return $this->lockActiveActor($actor);
    }

    private function activeEmployeeForUser(int $userId): Employee
    {
        return Employee::query()
            ->where('user_id', $userId)
            ->active()
            ->whereNull('employment_ended_at')
            ->firstOrFail();
    }

    private function lockActiveEmployeeForUser(int $userId): Employee
    {
        $employee = Employee::query()
            ->where('user_id', $userId)
            ->active()
            ->whereNull('employment_ended_at')
            ->lockForUpdate()
            ->first();

        if ($employee === null) {
            throw new AuthorizationException('An active employee identity is required.');
        }

        return $employee;
    }

    private function lockEmployeeRows(array $ids): Collection
    {
        $employees = Employee::query()->whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get();
        if ($employees->count() !== count(array_unique($ids))) {
            throw new AuthorizationException('The employee scope is unavailable.');
        }

        return $employees;
    }

    private function pageSize(int $perPage): int
    {
        return max(1, min($perPage, 100));
    }

    private function optionalReason(?string $reason): ?string
    {
        $trimmed = $reason === null ? null : trim($reason);

        return $trimmed === '' ? null : $trimmed;
    }
}
