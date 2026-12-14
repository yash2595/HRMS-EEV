<?php

namespace App\Services\Attendance;

use App\Models\ApprovalRecord;
use App\Models\ApprovalRecordHistory;
use App\Models\Employee;
use App\Models\OfficialDutyRequest;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OfficialDutyService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly NotificationPublisher $notifications,
        private readonly OrganizationAudit $audit,
    ) {}

    public function submit(User $actor, array $data, ?int $assignedEmployeeId = null): OfficialDutyRequest
    {
        $managerAssigned = $assignedEmployeeId !== null;
        $permission = $managerAssigned ? 'official-duty.requests.assign' : 'official-duty.requests.manage-own';
        abort_unless($this->scope->hasPermission($actor, $permission), 403);

        return DB::transaction(function () use ($actor, $data, $assignedEmployeeId, $managerAssigned, $permission): OfficialDutyRequest {
            $employeeId = $assignedEmployeeId ?? $this->scope->activeEmployeeId($actor);
            abort_unless($employeeId !== null && ($managerAssigned
                ? $this->assignableEmployees($actor)->whereKey($employeeId)->exists()
                : $this->scope->containsEmployee($actor, $permission, $employeeId, ['self'])), 404);
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            abort_unless($employee->status === 'active' && $employee->archived_at === null && $employee->employment_ended_at === null, 422);
            abort_if($managerAssigned && (int) $employee->user_id === (int) $actor->id, 403);
            $now = CarbonImmutable::now('UTC');
            $timezone = $data['work_timezone'];
            $dutyDate = $data['duty_date'];
            $localToday = $now->setTimezone($timezone)->toDateString();
            $retrospectiveDays = (int) config('official_duty.retrospective_days', 0);
            if ($dutyDate < CarbonImmutable::parse($localToday, $timezone)->subDays($retrospectiveDays)->toDateString()) {
                throw ValidationException::withMessages(['duty_date' => 'The duty date is outside the allowed request window.']);
            }
            $intervals = $this->intervals($data['intervals'], $dutyDate, $timezone);
            if (isset($data['supporting_document_id']) && ! $this->hasSupportingDocument((int) $data['supporting_document_id'], $employeeId)) {
                throw ValidationException::withMessages(['supporting_document_id' => 'The selected evidence is unavailable for this employee.']);
            }
            if ($this->conflicts($employeeId, $intervals, $dutyDate)) {
                throw ValidationException::withMessages(['intervals' => 'Official duty overlaps an existing request or approved absence.']);
            }

            $record = OfficialDutyRequest::query()->create([
                'employee_id' => $employeeId,
                'employee_user_id' => $employee->user_id,
                'requested_by_user_id' => $actor->id,
                'origin' => $managerAssigned ? 'manager' : 'employee',
                'period_type' => $data['period_type'],
                'duty_date' => $dutyDate,
                'work_timezone' => $timezone,
                'purpose' => trim($data['purpose']),
                'work_description' => isset($data['work_description']) ? trim($data['work_description']) : null,
                'supporting_document_id' => $data['supporting_document_id'] ?? null,
                'status' => 'pending',
                'field_access_approved' => false,
                'requested_at_utc' => $now,
            ]);
            foreach ($intervals as $interval) {
                $record->intervals()->create([
                    'employee_id' => $employeeId,
                    'starts_at_utc' => $interval['start'],
                    'ends_at_utc' => $interval['end'],
                    'visit_location' => $interval['visit_location'],
                    'work_description' => $interval['work_description'],
                ]);
            }

            $approval = ApprovalRecord::query()->create([
                'request_type' => 'official_duty', 'request_id' => $record->id,
                'step_number' => 1, 'requested_by_user_id' => $actor->id,
                'decision' => 'pending', 'requested_at_utc' => $now,
            ]);
            $this->history($approval, $actor, 'created', null, 'pending', null);
            $this->audit->record($actor, 'official_duty.requested', 'official_duty_request', $record->id, null, [
                'employee_id' => $employeeId, 'duty_date' => $dutyDate, 'origin' => $record->origin,
            ]);
            $this->notifyReviewers($actor, $employeeId, (int) $record->id);

            return $record->load('intervals');
        }, 3);
    }

    public function decide(User $actor, int $id, string $decision, ?string $reason, bool $fieldAccess): OfficialDutyRequest
    {
        abort_unless($this->scope->hasPermission($actor, 'official-duty.requests.decide')
            || $this->scope->hasPermission($actor, 'official-duty.requests.decide.all'), 403);
        abort_unless(in_array($decision, ['approved', 'rejected'], true), 422);
        if ($decision === 'rejected' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        return DB::transaction(function () use ($actor, $id, $decision, $reason, $fieldAccess): OfficialDutyRequest {
            $identity = OfficialDutyRequest::query()->whereKey($id)->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->reviewableEmployees($actor)->whereKey($employee->id)->exists(), 404);
            abort_if((int) $employee->user_id === (int) $actor->id || (int) $identity->requested_by_user_id === (int) $actor->id, 403);
            $record = OfficialDutyRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request is no longer pending.']);
            }
            $approval = ApprovalRecord::query()->where('request_type', 'official_duty')->where('request_id', $id)
                ->where('step_number', 1)->lockForUpdate()->firstOrFail();
            abort_unless($approval->decision === 'pending' && ($approval->assigned_to_user_id === null || (int) $approval->assigned_to_user_id === (int) $actor->id), 403);
            if ($decision === 'approved' && $this->conflicts((int) $employee->id, $record->intervals->map(fn ($interval) => [
                'start' => $interval->starts_at_utc, 'end' => $interval->ends_at_utc,
            ])->all(), $record->duty_date->toDateString(), $id)) {
                throw ValidationException::withMessages(['intervals' => 'The duty period conflicts with another approved request or absence.']);
            }
            $now = CarbonImmutable::now('UTC');
            $record->forceFill([
                'status' => $decision, 'field_access_approved' => $decision === 'approved' && $fieldAccess,
                'decided_by_user_id' => $actor->id, 'decided_at_utc' => $now,
                'decision_reason' => $reason === null ? null : trim($reason),
            ])->save();
            $approval->forceFill([
                'decision' => $decision, 'decided_by_user_id' => $actor->id,
                'decided_at_utc' => $now, 'reason' => $record->decision_reason,
            ])->save();
            $this->history($approval, $actor, $decision, 'pending', $decision, $reason);
            $this->audit->record($actor, 'official_duty.'.$decision, 'official_duty_request', $id,
                ['status' => 'pending'], ['status' => $decision, 'field_access_approved' => $record->field_access_approved]);
            $this->notifications->publish((int) $record->employee_user_id, 'official_duty.'.$decision, 'official_duty', 'official_duty', $id,
                'Official duty '.$decision, 'Your official duty request status changed.');

            return $record->load('intervals');
        }, 3);
    }

    public function cancel(User $actor, int $id, ?string $reason): OfficialDutyRequest
    {
        return DB::transaction(function () use ($actor, $id, $reason): OfficialDutyRequest {
            $identity = OfficialDutyRequest::query()->whereKey($id)->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $employee->user_id === (int) $actor->id
                && $this->scope->containsEmployee($actor, 'official-duty.requests.manage-own', $employee->id, ['self']), 404);
            $record = OfficialDutyRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Only pending requests may be cancelled.']);
            }
            $now = CarbonImmutable::now('UTC');
            $record->forceFill(['status' => 'cancelled', 'cancelled_by_user_id' => $actor->id,
                'cancelled_at_utc' => $now, 'cancellation_reason' => $reason])->save();
            $approval = ApprovalRecord::query()->where('request_type', 'official_duty')->where('request_id', $id)
                ->where('step_number', 1)->lockForUpdate()->firstOrFail();
            $approval->forceFill(['decision' => 'cancelled', 'decided_by_user_id' => $actor->id, 'decided_at_utc' => $now])->save();
            $this->history($approval, $actor, 'cancelled', 'pending', 'cancelled', $reason);
            $this->audit->record($actor, 'official_duty.cancelled', 'official_duty_request', $id,
                ['status' => 'pending'], ['status' => 'cancelled']);

            return $record->load('intervals');
        }, 3);
    }

    public function revoke(User $actor, int $id, string $reason): OfficialDutyRequest
    {
        abort_unless($this->scope->hasPermission($actor, 'official-duty.requests.decide')
            || $this->scope->hasPermission($actor, 'official-duty.requests.decide.all'), 403);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A revocation reason is required.']);
        }

        return DB::transaction(function () use ($actor, $id, $reason): OfficialDutyRequest {
            $identity = OfficialDutyRequest::query()->whereKey($id)->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->reviewableEmployees($actor)->whereKey($employee->id)->exists(), 404);
            abort_if((int) $employee->user_id === (int) $actor->id || (int) $identity->requested_by_user_id === (int) $actor->id, 403);
            $record = OfficialDutyRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved official duty may be revoked.']);
            }
            $now = CarbonImmutable::now('UTC');
            $record->forceFill([
                'status' => 'revoked', 'field_access_approved' => false,
                'decided_by_user_id' => $actor->id, 'decided_at_utc' => $now,
                'decision_reason' => trim($reason),
            ])->save();
            app(EmployeeTaskTimeTrackingService::class)
                ->closeEmployeeWithinTransaction(
                    (int) $employee->id, $now, 'official_duty_ended', (int) $actor->id,
                    officialDutyRequestId: $id,
                );
            $this->audit->record($actor, 'official_duty.revoked', 'official_duty_request', $id,
                ['status' => 'approved', 'field_access_approved' => true],
                ['status' => 'revoked', 'field_access_approved' => false, 'reason' => trim($reason)]);
            $this->notifications->publish((int) $record->employee_user_id, 'official_duty.revoked', 'official_duty', 'official_duty', $id,
                'Official duty revoked', 'Your official duty authorization changed.');

            return $record->load('intervals');
        }, 3);
    }

    public function correct(User $actor, int $id, array $data, string $reason): OfficialDutyRequest
    {
        abort_unless($this->scope->hasPermission($actor, 'official-duty.requests.decide')
            || $this->scope->hasPermission($actor, 'official-duty.requests.decide.all'), 403);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A correction reason is required.']);
        }

        return DB::transaction(function () use ($actor, $id, $data, $reason): OfficialDutyRequest {
            $identity = OfficialDutyRequest::query()->whereKey($id)->firstOrFail();
            $employee = Employee::query()->whereKey($identity->employee_id)->lockForUpdate()->firstOrFail();
            abort_unless($this->reviewableEmployees($actor)->whereKey($employee->id)->exists(), 404);
            abort_if((int) $employee->user_id === (int) $actor->id || (int) $identity->requested_by_user_id === (int) $actor->id, 403);
            $record = OfficialDutyRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($record->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Only pending requests can be corrected. Revoke an approved request and submit a replacement.']);
            }
            $timezone = $data['work_timezone'];
            $dutyDate = $data['duty_date'];
            $intervals = $this->intervals($data['intervals'], $dutyDate, $timezone);
            if (isset($data['supporting_document_id']) && ! $this->hasSupportingDocument((int) $data['supporting_document_id'], (int) $employee->id)) {
                throw ValidationException::withMessages(['supporting_document_id' => 'The selected evidence is unavailable for this employee.']);
            }
            if ($this->conflicts((int) $employee->id, $intervals, $dutyDate, $id)) {
                throw ValidationException::withMessages(['intervals' => 'The corrected period conflicts with another request or approved absence.']);
            }
            $before = [
                'period_type' => $record->period_type, 'duty_date' => $record->duty_date->toDateString(),
                'work_timezone' => $record->work_timezone, 'purpose' => $record->purpose,
                'work_description' => $record->work_description, 'supporting_document_id' => $record->supporting_document_id,
                'intervals' => $record->intervals->map(fn ($interval): array => [
                    'starts_at_utc' => $interval->starts_at_utc->toISOString(),
                    'ends_at_utc' => $interval->ends_at_utc->toISOString(), 'visit_location' => $interval->visit_location,
                ])->all(),
            ];
            $record->forceFill([
                'period_type' => $data['period_type'], 'duty_date' => $dutyDate, 'work_timezone' => $timezone,
                'purpose' => trim($data['purpose']),
                'work_description' => isset($data['work_description']) ? trim($data['work_description']) : null,
                'supporting_document_id' => $data['supporting_document_id'] ?? null,
            ])->save();
            $record->intervals()->delete();
            foreach ($intervals as $interval) {
                $record->intervals()->create([
                    'employee_id' => $employee->id, 'starts_at_utc' => $interval['start'],
                    'ends_at_utc' => $interval['end'], 'visit_location' => $interval['visit_location'],
                    'work_description' => $interval['work_description'],
                ]);
            }
            $approval = ApprovalRecord::query()->where('request_type', 'official_duty')->where('request_id', $id)
                ->where('step_number', 1)->lockForUpdate()->firstOrFail();
            $this->history($approval, $actor, 'commented', 'pending', 'pending', trim($reason));
            $after = [
                'period_type' => $record->period_type, 'duty_date' => $record->duty_date->toDateString(),
                'work_timezone' => $record->work_timezone, 'purpose' => $record->purpose,
                'work_description' => $record->work_description, 'supporting_document_id' => $record->supporting_document_id,
                'intervals' => $record->intervals()->get()->map(fn ($interval): array => [
                    'starts_at_utc' => $interval->starts_at_utc->toISOString(),
                    'ends_at_utc' => $interval->ends_at_utc->toISOString(), 'visit_location' => $interval->visit_location,
                ])->all(),
                'correction_reason' => trim($reason),
            ];
            $this->audit->record($actor, 'official_duty.corrected', 'official_duty_request', $id, $before, $after);

            return $record->load('intervals');
        }, 3);
    }

    public function own(User $actor, int $perPage): LengthAwarePaginator
    {
        abort_unless($this->scope->hasPermission($actor, 'official-duty.requests.manage-own'), 403);

        return OfficialDutyRequest::query()->where('employee_user_id', $actor->id)
            ->with('intervals')->orderByDesc('duty_date')->orderByDesc('id')->paginate(min(max($perPage, 1), 100));
    }

    public function review(User $actor, int $perPage): LengthAwarePaginator
    {
        abort_unless($this->scope->hasPermission($actor, 'official-duty.requests.decide')
            || $this->scope->hasPermission($actor, 'official-duty.requests.decide.all'), 403);

        return OfficialDutyRequest::query()->whereIn('employee_id', $this->reviewableEmployees($actor)->select('employees.id'))
            ->where('requested_by_user_id', '!=', $actor->id)
            ->where('employee_user_id', '!=', $actor->id)->with('intervals')
            ->orderByDesc('duty_date')->orderByDesc('id')->paginate(min(max($perPage, 1), 100));
    }

    public function assignableEmployees(User $actor): Builder
    {
        return $this->employeesInAuthorizedManagementScope($actor, 'official-duty.requests.assign');
    }

    public function reviewableEmployees(User $actor): Builder
    {
        // Admin/HR organisation-wide reviewers see every employee; Team
        // Leaders / Managers keep direct-report + led-team scope.
        if ($this->scope->hasPermission($actor, 'official-duty.requests.decide.all')) {
            return $this->scope->employees($actor, 'official-duty.requests.decide.all', ['organization']);
        }

        return $this->employeesInAuthorizedManagementScope($actor, 'official-duty.requests.decide');
    }

    private function employeesInAuthorizedManagementScope(User $actor, string $permission): Builder
    {
        $directReports = $this->scope->employees($actor, $permission, ['direct_reports'])->select('employees.id');
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);
        if (! $this->scope->hasPermission($actor, $permission) || $actorEmployeeId === null) {
            return Employee::query()->whereRaw('1 = 0');
        }

        $instant = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $ledTeams = DB::table('team_lead_assignments as leaders')
            ->join('teams', 'teams.id', '=', 'leaders.team_id')
            ->where('leaders.employee_id', $actorEmployeeId)
            ->whereIn('leaders.status', ['active', 'scheduled'])
            ->where('leaders.effective_from', '<=', $instant)
            ->where(fn ($query) => $query->whereNull('leaders.effective_to')->orWhere('leaders.effective_to', '>', $instant))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->select('leaders.team_id');
        $teamMembers = DB::table('team_members as memberships')
            ->join('teams', 'teams.id', '=', 'memberships.team_id')
            ->join('employees as members', 'members.id', '=', 'memberships.employee_id')
            ->whereIn('memberships.team_id', $ledTeams)
            ->whereIn('memberships.status', ['active', 'scheduled'])
            ->where('memberships.effective_from', '<=', $instant)
            ->where(fn ($query) => $query->whereNull('memberships.effective_to')->orWhere('memberships.effective_to', '>', $instant))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->where('members.status', 'active')->whereNull('members.archived_at')->whereNull('members.employment_ended_at')
            ->select('memberships.employee_id');

        return Employee::query()->active()->whereNull('employment_ended_at')
            ->where(fn (Builder $query) => $query->whereIn('employees.id', $directReports)->orWhereIn('employees.id', $teamMembers));
    }

    private function hasSupportingDocument(int $documentId, int $employeeId): bool
    {
        return DB::table('employee_documents')->where('id', $documentId)->where('employee_id', $employeeId)
            ->where('document_type', 'official_duty_evidence')->where('storage_disk', 'private')
            ->whereIn('verification_status', ['pending', 'verified'])->exists();
    }

    private function notifyReviewers(User $actor, int $employeeId, int $requestId): void
    {
        $reviewerIds = collect([$this->notifications->assignedReviewer($employeeId, 'official-duty.requests.decide')])
            ->filter()->map(static fn (int $id): int => $id);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $teamLeaderIds = DB::table('team_members as memberships')
            ->join('teams', 'teams.id', '=', 'memberships.team_id')
            ->join('team_lead_assignments as leaders', 'leaders.team_id', '=', 'teams.id')
            ->join('employees as leader_employees', 'leader_employees.id', '=', 'leaders.employee_id')
            ->where('memberships.employee_id', $employeeId)
            ->whereIn('memberships.status', ['active', 'scheduled'])
            ->where('memberships.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('memberships.effective_to')->orWhere('memberships.effective_to', '>', $now))
            ->whereIn('leaders.status', ['active', 'scheduled'])
            ->where('leaders.effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('leaders.effective_to')->orWhere('leaders.effective_to', '>', $now))
            ->where('teams.status', 'active')->whereNull('teams.deleted_at')
            ->where('leader_employees.status', 'active')->whereNull('leader_employees.archived_at')
            ->whereNull('leader_employees.employment_ended_at')
            ->distinct()->pluck('leader_employees.user_id');

        foreach ($teamLeaderIds as $leaderId) {
            $leader = User::query()->find((int) $leaderId);
            if ($leader?->canCompleteAuthentication() && $leader->roles()->whereHas('permissions', fn ($query) => $query
                ->where('permissions.name', 'official-duty.requests.decide')->where('permissions.guard_name', 'web'))->exists()) {
                $reviewerIds->push((int) $leaderId);
            }
        }

        $reviewerIds = $reviewerIds->unique()->reject(fn (int $id): bool => $id === (int) $actor->id);
        foreach ($reviewerIds as $reviewerId) {
            $this->notifications->publish($reviewerId, 'official_duty.requested', 'official_duty', 'official_duty', $requestId,
                'Official duty pending', 'An official duty request needs review.', requiredPermission: 'official-duty.requests.decide');
        }

        // No Team Leader / Manager reviewer resolved (e.g. a Manager whose
        // reporting manager is Admin): notify the organisation-wide holder.
        if ($reviewerIds->isEmpty()) {
            $orgReviewerId = $this->notifications->assignedReviewer($employeeId, 'official-duty.requests.decide.all');
            if ($orgReviewerId !== null && $orgReviewerId !== (int) $actor->id) {
                $this->notifications->publish($orgReviewerId, 'official_duty.requested', 'official_duty', 'official_duty', $requestId,
                    'Official duty pending', 'An official duty request needs review.', requiredPermission: 'official-duty.requests.decide.all');
            }
        }
    }

    private function intervals(array $input, string $dutyDate, string $timezone): array
    {
        $intervals = [];
        foreach ($input as $row) {
            $start = CarbonImmutable::parse($row['starts_at'])->utc();
            $end = CarbonImmutable::parse($row['ends_at'])->utc();
            $providedStartOffset = substr($row['starts_at'], -6);
            $providedEndOffset = substr($row['ends_at'], -6);
            if ($end <= $start || $start->setTimezone($timezone)->toDateString() !== $dutyDate
                || $end->diffInHours($start, true) > 24
                || $start->setTimezone($timezone)->format('P') !== $providedStartOffset
                || $end->setTimezone($timezone)->format('P') !== $providedEndOffset) {
                throw ValidationException::withMessages(['intervals' => 'Duty intervals must be ordered, bounded, and start on the duty date.']);
            }
            $intervals[] = ['start' => $start, 'end' => $end,
                'visit_location' => trim($row['visit_location']),
                'work_description' => isset($row['work_description']) ? trim($row['work_description']) : null];
        }
        usort($intervals, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        for ($index = 1; $index < count($intervals); $index++) {
            if ($intervals[$index]['start'] < $intervals[$index - 1]['end']) {
                throw ValidationException::withMessages(['intervals' => 'Duty intervals cannot overlap.']);
            }
        }

        return $intervals;
    }

    private function conflicts(int $employeeId, array $intervals, string $dutyDate, ?int $exceptId = null): bool
    {
        if (DB::table('leave_applications')->where('employee_id', $employeeId)->where('status', 'approved')
            ->where('starts_on', '<=', $dutyDate)->where('ends_on', '>=', $dutyDate)
            ->lockForUpdate()->first(['id']) !== null) {
            return true;
        }
        foreach ($intervals as $interval) {
            $start = $interval['start']->format('Y-m-d H:i:s.u');
            $end = $interval['end']->format('Y-m-d H:i:s.u');
            if (DB::table('official_duty_intervals as periods')
                ->join('official_duty_requests as requests', 'requests.id', '=', 'periods.official_duty_request_id')
                ->where('periods.employee_id', $employeeId)->whereIn('requests.status', ['pending', 'approved'])
                ->when($exceptId !== null, fn ($query) => $query->where('requests.id', '!=', $exceptId))
                ->where('periods.starts_at_utc', '<', $end)->where('periods.ends_at_utc', '>', $start)
                ->lockForUpdate()->first(['periods.id']) !== null) {
                return true;
            }
            if (DB::table('employee_wfh_requests')->where('employee_id', $employeeId)->where('status', 'approved')
                ->where('starts_at_utc', '<', $end)->where('ends_at_utc', '>', $start)
                ->lockForUpdate()->first(['id']) !== null) {
                return true;
            }
        }

        return false;
    }

    private function history(ApprovalRecord $approval, User $actor, string $event, ?string $from, string $to, ?string $reason): void
    {
        ApprovalRecordHistory::query()->create([
            'approval_record_id' => $approval->id,
            'event_number' => (int) $approval->history()->max('event_number') + 1,
            'acted_by_user_id' => $actor->id,
            'event_type' => $event,
            'from_decision' => $from,
            'to_decision' => $to,
            'reason' => $reason,
            'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
    }
}
