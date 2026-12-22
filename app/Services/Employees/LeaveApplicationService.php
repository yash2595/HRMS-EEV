<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Support\HolidayCalendar;
use App\Models\User;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class LeaveApplicationService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly EmployeeOfficeAssignmentResolver $offices,
        private readonly WorkScheduleResolver $schedules,
        private readonly NotificationPublisher $notifications,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function apply(User $actor, array $input): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.apply'), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $employeeId, $input): array {
            $employee = Employee::query()->active()->whereNull('employment_ended_at')->whereKey($employeeId)
                ->lockForUpdate()->firstOrFail();
            $context = $this->prepare($employee, $input);
            $context = $this->allocatePaidAndUnpaidDays($employeeId, $context);
            $context['request_version'] = 1;
            $overlap = DB::table('leave_applications')->where('employee_id', $employeeId)
                ->whereIn('status', ['pending', 'approved', 'clarification_required'])
                ->where('starts_on', '<=', $context['ends_on'])->where('ends_on', '>=', $context['starts_on'])->exists();
            if ($overlap) {
                throw new ConflictHttpException('This leave period overlaps another active leave application.');
            }

            $reviewerId = $this->reviewer($employeeId, $context['starts_on'], $context['ends_on']);
            $now = CarbonImmutable::now('UTC');
            $applicationId = DB::table('leave_applications')->insertGetId([
                'employee_id' => $employeeId, 'leave_type_id' => $context['leave_type_id'],
                'leave_policy_id' => $context['leave_policy_id'], 'supporting_document_id' => $context['supporting_document_id'],
                'reviewed_by_user_id' => null, 'starts_on' => $context['starts_on'], 'ends_on' => $context['ends_on'],
                'requested_days' => $context['requested_days'], 'half_day' => $context['half_day'],
                'half_day_period' => $context['half_day_period'], 'request_version' => 1,
                'paid_days' => $context['paid_days'], 'unpaid_days' => $context['unpaid_days'],
                'pay_classification' => $context['pay_classification'], 'reason' => $context['reason'],
                'status' => 'pending', 'submitted_at_utc' => $now, 'decided_at_utc' => null,
                'decision_reason' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->reserve($employeeId, $context);
            $approvalId = $this->createApproval($actor, $applicationId, 'leave_application', $reviewerId,
                $context['requested_days'], $context['review_flags'], $context['reason'], $context);
            $this->audit->record($actor, 'leave.application.submitted', 'leave_application', $applicationId, null, [
                'leave_type_id' => $context['leave_type_id'], 'leave_policy_id' => $context['leave_policy_id'],
                'starts_on' => $context['starts_on'], 'ends_on' => $context['ends_on'],
                'requested_days' => $context['requested_days'], 'pay_classification' => $context['pay_classification'],
                'approval_record_id' => $approvalId, 'review_flags' => $context['review_flags'],
            ]);
            $this->notify($reviewerId, 'leave.application.submitted', 'leave_application', $applicationId,
                'Leave request submitted', 'A leave request in your reporting scope needs review.', 'leave-submit-'.$applicationId.'-1',
                $this->reviewerPermission($reviewerId));

            return $this->application($applicationId);
        }, 3);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function ownHistory(User $actor, int $perPage): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.view.own'), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);
        $page = DB::table('leave_applications as applications')
            ->join('leave_types as types', 'types.id', '=', 'applications.leave_type_id')
            ->where('applications.employee_id', $employeeId)->orderByDesc('applications.starts_on')->orderByDesc('applications.id')
            ->paginate(min(max($perPage, 1), 100), [
                'applications.id', 'types.code as leave_type_code', 'types.name as leave_type_name',
                'applications.leave_type_id', 'applications.reason', 'applications.supporting_document_id',
                'applications.starts_on', 'applications.ends_on', 'applications.requested_days',
                'applications.half_day', 'applications.half_day_period', 'applications.paid_days',
                'applications.unpaid_days', 'applications.request_version', 'applications.pay_classification', 'applications.status',
                'applications.submitted_at_utc', 'applications.decided_at_utc',
            ]);
        $applicationIds = collect($page->items())->pluck('id')->all();
        $timelines = $applicationIds === [] ? collect() : DB::table('approval_records as approvals')
            ->join('approval_record_history as history', 'history.approval_record_id', '=', 'approvals.id')
            ->whereIn('approvals.request_type', ['leave_application', 'leave_cancellation'])
            ->whereIn('approvals.request_id', $applicationIds)
            ->orderBy('approvals.step_number')->orderBy('history.event_number')
            ->get(['approvals.request_id', 'approvals.step_number', 'history.event_type', 'history.from_decision',
                'history.to_decision', 'history.reason', 'history.occurred_at_utc'])
            ->groupBy('request_id');
        $items = collect($page->items())->map(function (object $application) use ($timelines): array {
            $row = (array) $application;
            $row['status_timeline'] = $timelines->get($application->id, collect())->map(static function (object $event): array {
                unset($event->request_id);

                return (array) $event;
            })->values();

            return $row;
        })->all();

        return ['data' => $items, 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }

    /** @return array<string, mixed> */
    public function showOwn(User $actor, int $applicationId): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.view.own'), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);
        abort_unless($this->scope->containsEmployee($actor, 'leave.applications.view.own', $employeeId, ['self'])
            && DB::table('leave_applications')->where('id', $applicationId)->where('employee_id', $employeeId)->exists(), 404);

        return $this->application($applicationId);
    }

    /** @return array<string, mixed> */
    public function cancel(User $actor, int $applicationId, string $reason): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.cancel.own'), 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Enter a cancellation reason with at least three non-space characters.']);
        }
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $employeeId, $applicationId, $reason): array {
            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $application = DB::table('leave_applications')->where('id', $applicationId)
                ->where('employee_id', $employeeId)->lockForUpdate()->first();
            abort_if($application === null, 404);
            if (in_array($application->status, ['pending', 'clarification_required'], true)) {
                $context = $this->contextFromApplication($employee, $application);
                if ($application->status === 'pending') {
                    $this->release($employeeId, $context);
                }
                DB::table('leave_applications')->where('id', $applicationId)->update([
                    'status' => 'withdrawn', 'decision_reason' => $reason, 'updated_at' => now('UTC'),
                ]);
                $approval = DB::table('approval_records')->where('request_type', 'leave_application')
                    ->where('request_id', $applicationId)->where('decision', 'pending')->orderByDesc('step_number')->lockForUpdate()->first();
                if ($approval !== null) {
                    $this->closeApproval($approval, $actor, 'cancelled', $reason, ['withdrawal' => true]);
                }
                $this->audit->record($actor, 'leave.application.withdrawn', 'leave_application', $applicationId,
                    ['status' => $application->status], ['status' => 'withdrawn', 'reason' => $reason]);

                return $this->application($applicationId);
            }
            if ($application->status !== 'approved') {
                throw new ConflictHttpException('Only pending or approved leave can be cancelled.');
            }
            $startSchedule = $this->schedules->resolve($employee, (string) $application->starts_on);
            if ($startSchedule === null) {
                throw new ConflictHttpException('The employee work schedule cannot be resolved for this leave.');
            }
            $today = CarbonImmutable::now($startSchedule['schedule']['timezone'])->toDateString();
            if ($application->starts_on <= $today) {
                throw new ConflictHttpException('Approved leave can be cancelled only before its first day.');
            }
            if (DB::table('approval_records')->where('request_type', 'leave_cancellation')->where('request_id', $applicationId)
                ->where('decision', 'pending')->exists()) {
                throw new ConflictHttpException('A cancellation request is already awaiting review.');
            }
            // $context was undefined here: cancelling APPROVED leave always
            // errored before the cancellation approval could be created.
            $context = $this->contextFromApplication($employee, $application);
            $reviewerId = $this->reviewer($employeeId, $context['starts_on'], $context['ends_on']);
            $approvalId = $this->createApproval($actor, $applicationId, 'leave_cancellation', $reviewerId,
                (string) $application->requested_days, [], trim($reason), $context);
            $this->audit->record($actor, 'leave.cancellation.requested', 'leave_application', $applicationId, null, [
                'approval_record_id' => $approvalId, 'reason' => $reason,
            ]);
            $this->notify($reviewerId, 'leave.cancellation.submitted', 'leave_cancellation', $applicationId,
                'Leave cancellation requested', 'A future leave cancellation in your reporting scope needs review.', 'leave-cancel-'.$applicationId,
                $this->reviewerPermission($reviewerId));

            return $this->application($applicationId);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function updatePending(User $actor, int $applicationId, array $input, int $expectedVersion): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.apply'), 403);
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $employeeId, $applicationId, $input, $expectedVersion): array {
            $employee = Employee::query()->active()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $application = DB::table('leave_applications')->where('id', $applicationId)
                ->where('employee_id', $employeeId)->lockForUpdate()->first();
            abort_if($application === null, 404);
            if ($application->status !== 'pending') {
                throw new ConflictHttpException('Only a pending leave request can be edited.');
            }
            if ((int) $application->request_version !== $expectedVersion) {
                throw new ConflictHttpException('This leave request changed. Reload it before editing.');
            }

            $context = $this->prepare($employee, $this->mergeApplicationInput($application, $input));
            $overlap = DB::table('leave_applications')->where('employee_id', $employeeId)->where('id', '<>', $applicationId)
                ->whereIn('status', ['pending', 'approved', 'clarification_required'])
                ->where('starts_on', '<=', $context['ends_on'])->where('ends_on', '>=', $context['starts_on'])->exists();
            if ($overlap) {
                throw new ConflictHttpException('This leave period overlaps another active leave application.');
            }

            $oldContext = $this->contextFromApplication($employee, $application);
            $this->release($employeeId, $oldContext);
            $context = $this->allocatePaidAndUnpaidDays($employeeId, $context);
            $context['request_version'] = $expectedVersion + 1;
            $this->reserve($employeeId, $context);
            $now = CarbonImmutable::now('UTC');
            DB::table('leave_applications')->where('id', $applicationId)->update([
                'leave_type_id' => $context['leave_type_id'], 'leave_policy_id' => $context['leave_policy_id'],
                'supporting_document_id' => $context['supporting_document_id'], 'starts_on' => $context['starts_on'],
                'ends_on' => $context['ends_on'], 'requested_days' => $context['requested_days'],
                'half_day' => $context['half_day'], 'half_day_period' => $context['half_day_period'],
                'paid_days' => $context['paid_days'], 'unpaid_days' => $context['unpaid_days'],
                'pay_classification' => $context['pay_classification'], 'reason' => $context['reason'],
                'request_version' => $expectedVersion + 1, 'submitted_at_utc' => $now,
                'updated_at' => $now,
            ]);

            $approval = DB::table('approval_records')->where('request_type', 'leave_application')
                ->where('request_id', $applicationId)->where('decision', 'pending')->orderByDesc('step_number')->lockForUpdate()->first();
            if ($approval === null) {
                throw new ConflictHttpException('The pending leave request has no active reviewer assignment.');
            }
            $this->closeApproval($approval, $actor, 'cancelled', 'Employee edited the pending leave request.', [
                'request_version' => $expectedVersion, 'superseded_by_employee_edit' => true,
            ]);
            $reviewerId = $this->reviewer($employeeId, $context['starts_on'], $context['ends_on']);
            $newApprovalId = $this->createApproval($actor, $applicationId, 'leave_application', $reviewerId,
                $context['requested_days'], $context['review_flags'], $context['reason'], $context);
            $this->audit->record($actor, 'leave.application.edited', 'leave_application', $applicationId,
                ['request_version' => $expectedVersion, 'starts_on' => $application->starts_on, 'ends_on' => $application->ends_on],
                ['request_version' => $expectedVersion + 1, 'starts_on' => $context['starts_on'], 'ends_on' => $context['ends_on'],
                    'approval_record_id' => $newApprovalId]);
            $this->notify($reviewerId, 'leave.application.submitted', 'leave_application', $applicationId,
                'Leave request updated', 'An edited leave request needs review.', 'leave-edit-'.$applicationId.'-'.($expectedVersion + 1),
                $this->reviewerPermission($reviewerId));

            return $this->application($applicationId);
        }, 3);
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function respondToClarification(User $actor, int $applicationId, string $response, array $input, int $expectedVersion): array
    {
        abort_unless($this->scope->hasPermission($actor, 'leave.applications.apply'), 403);
        $response = trim($response);
        if (mb_strlen($response) < 5) {
            throw ValidationException::withMessages(['response' => 'Enter a response with at least five non-space characters.']);
        }
        $employeeId = $this->scope->activeEmployeeId($actor);
        abort_if($employeeId === null, 403);

        return DB::transaction(function () use ($actor, $employeeId, $applicationId, $response, $input, $expectedVersion): array {
            $employee = Employee::query()->active()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $application = DB::table('leave_applications')->where('id', $applicationId)
                ->where('employee_id', $employeeId)->lockForUpdate()->first();
            abort_if($application === null, 404);
            if ($application->status !== 'clarification_required') {
                throw new ConflictHttpException('This leave application is not awaiting clarification.');
            }
            if ((int) $application->request_version !== $expectedVersion) {
                throw new ConflictHttpException('This leave request changed. Reload it before resubmitting.');
            }
            $context = $this->prepare($employee, $this->mergeApplicationInput($application, $input));
            $context = $this->allocatePaidAndUnpaidDays($employeeId, $context);
            $context['request_version'] = $expectedVersion + 1;
            $overlap = DB::table('leave_applications')->where('employee_id', $employeeId)->where('id', '<>', $applicationId)
                ->whereIn('status', ['pending', 'approved', 'clarification_required'])
                ->where('starts_on', '<=', $context['ends_on'])->where('ends_on', '>=', $context['starts_on'])->exists();
            if ($overlap) {
                throw new ConflictHttpException('This leave period overlaps another active leave application.');
            }
            $reviewerId = $this->reviewer($employeeId, (string) $application->starts_on, (string) $application->ends_on);
            $this->reserve($employeeId, $context);
            DB::table('leave_applications')->where('id', $applicationId)->update([
                'leave_type_id' => $context['leave_type_id'], 'leave_policy_id' => $context['leave_policy_id'],
                'supporting_document_id' => $context['supporting_document_id'], 'starts_on' => $context['starts_on'],
                'ends_on' => $context['ends_on'], 'requested_days' => $context['requested_days'],
                'half_day' => $context['half_day'], 'half_day_period' => $context['half_day_period'],
                'paid_days' => $context['paid_days'], 'unpaid_days' => $context['unpaid_days'],
                'pay_classification' => $context['pay_classification'], 'reason' => $context['reason'],
                'request_version' => $expectedVersion + 1, 'status' => 'pending', 'decision_reason' => trim($response),
                'reviewed_by_user_id' => null, 'decided_at_utc' => null, 'submitted_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $approvalId = $this->createApproval($actor, $applicationId, 'leave_application', $reviewerId,
                $context['requested_days'], $context['review_flags'], trim($response), $context);
            $this->audit->record($actor, 'leave.application.clarification_responded', 'leave_application', $applicationId, null, [
                'approval_record_id' => $approvalId, 'response' => trim($response), 'request_version' => $expectedVersion + 1,
            ]);
            $this->notify($reviewerId, 'leave.application.submitted', 'leave_application', $applicationId,
                'Leave clarification received', 'An employee responded to a leave clarification request.', 'leave-submit-'.$applicationId.'-'.$approvalId,
                $this->reviewerPermission($reviewerId));

            return $this->application($applicationId);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function reviewDetail(User $actor, int $applicationId): array
    {
        $application = DB::table('leave_applications')->where('id', $applicationId)->first();
        abort_if($application === null, 404);
        $this->assertReviewerScope($actor, (int) $application->employee_id);
        $approvals = DB::table('approval_records')->whereIn('request_type', ['leave_application', 'leave_cancellation'])
            ->where('request_id', $applicationId)->orderBy('request_type')->orderBy('step_number')->get();
        $history = DB::table('approval_records as approvals')->join('approval_record_history as history', 'history.approval_record_id', '=', 'approvals.id')
            ->whereIn('approvals.request_type', ['leave_application', 'leave_cancellation'])->where('approvals.request_id', $applicationId)
            ->orderBy('approvals.request_type')->orderBy('approvals.step_number')->orderBy('history.event_number')
            ->get(['approvals.request_type', 'approvals.step_number', 'history.event_type', 'history.to_decision', 'history.reason', 'history.metadata', 'history.occurred_at_utc']);

        return [
            'application' => $this->application($applicationId),
            'active_approval' => $approvals->firstWhere('decision', 'pending'),
            'history' => $history->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function decide(User $actor, int $applicationId, string $decision, string $reason): array
    {
        if (! in_array($decision, ['approved', 'rejected', 'clarification_requested'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose an allowed leave decision.']);
        }
        $reason = trim($reason);
        if (in_array($decision, ['rejected', 'clarification_requested'], true) && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'A non-empty reason is required for this decision.']);
        }

        return DB::transaction(function () use ($actor, $applicationId, $decision, $reason): array {
            $application = DB::table('leave_applications')->where('id', $applicationId)->lockForUpdate()->first();
            abort_if($application === null, 404);
            $this->assertReviewerScope($actor, (int) $application->employee_id);
            $approval = DB::table('approval_records')->whereIn('request_type', ['leave_application', 'leave_cancellation'])
                ->where('request_id', $applicationId)->where('decision', 'pending')->orderByDesc('step_number')->lockForUpdate()->first();
            abort_if($approval === null, 404);
            abort_if((int) $approval->requested_by_user_id === (int) $actor->getKey(), 403);
            if ($approval->assigned_to_user_id !== null && (int) $approval->assigned_to_user_id !== (int) $actor->getKey()
                && ! $this->scope->hasPermission($actor, 'leave.applications.review.all')) {
                abort(403);
            }

            if ($approval->request_type === 'leave_cancellation') {
                if ($decision === 'clarification_requested') {
                    throw ValidationException::withMessages(['decision' => 'Cancellation requests can only be approved or rejected.']);
                }
                if ($decision === 'approved') {
                    $employee = Employee::query()->whereKey($application->employee_id)->lockForUpdate()->firstOrFail();
                    $schedule = $this->schedules->resolve($employee, (string) $application->starts_on);
                    if ($schedule === null || $application->starts_on <= CarbonImmutable::now($schedule['schedule']['timezone'])->toDateString()) {
                        throw new ConflictHttpException('A leave cancellation can be approved only before its first day.');
                    }
                    $this->reverseUsage((int) $application->employee_id, $application);
                    $this->clearAttendanceLeave((int) $applicationId);
                    DB::table('leave_applications')->where('id', $applicationId)->update([
                        'status' => 'withdrawn', 'reviewed_by_user_id' => $actor->getKey(),
                        'decided_at_utc' => now('UTC'), 'decision_reason' => $reason, 'updated_at' => now('UTC'),
                    ]);
                    $event = 'leave.application.cancelled';
                } else {
                    $event = 'leave.cancellation.rejected';
                }
            } else {
                if ($application->status !== 'pending') {
                    throw new ConflictHttpException('This leave request is no longer awaiting a decision.');
                }
                $employee = Employee::query()->whereKey($application->employee_id)->lockForUpdate()->firstOrFail();
                $context = $this->contextFromApplication($employee, $application);
                if ($decision === 'approved') {
                    $this->assertLeaveHasNotStarted($employee, $context);
                    DB::table('leave_applications')->where('id', $applicationId)->where('status', 'pending')->update([
                        'status' => 'approved', 'reviewed_by_user_id' => $actor->getKey(),
                        'decided_at_utc' => now('UTC'), 'decision_reason' => $reason, 'updated_at' => now('UTC'),
                    ]);
                    $this->settleApproved((int) $application->employee_id, $context, $applicationId);
                    $this->markAttendanceLeave($employee, $applicationId, $context);
                    $event = 'leave.application.approved';
                } else {
                    $this->release((int) $application->employee_id, $context);
                    $event = $decision === 'rejected' ? 'leave.application.rejected' : 'leave.application.clarification_requested';
                    DB::table('leave_applications')->where('id', $applicationId)->where('status', 'pending')->update([
                        'status' => $decision === 'rejected' ? 'rejected' : 'clarification_required',
                        'reviewed_by_user_id' => $actor->getKey(), 'decided_at_utc' => now('UTC'),
                        'decision_reason' => $reason, 'updated_at' => now('UTC'),
                    ]);
                }
            }

            $this->closeApproval($approval, $actor, $decision, $reason, ['leave_application_id' => $applicationId]);
            $this->audit->record($actor, $event, 'leave_application', $applicationId,
                ['status' => $application->status], ['decision' => $decision, 'reason' => $reason]);
            $employeeUserId = (int) Employee::query()->whereKey($application->employee_id)->value('user_id');
            $this->notify($employeeUserId, $event, 'leave_application', $applicationId,
                'Leave request update', 'Your leave request has a review update. Sign in to view the decision.',
                'leave-decision-'.$approval->id.'-'.$decision);

            return $this->reviewDetail($actor, $applicationId);
        }, 3);
    }

    /** @return array<string, mixed> */
    private function prepare(Employee $employee, array $input, ?int $expectedPolicyId = null): array
    {
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Enter a reason with at least five non-space characters.']);
        }
        $start = $this->date((string) $input['starts_on']);
        $end = $this->date((string) $input['ends_on']);
        if ($end->lessThan($start) || $start->diffInDays($end) > 365) {
            throw ValidationException::withMessages(['ends_on' => 'Leave must be a valid period no longer than 366 calendar days.']);
        }
        $rangeStart = $start->toDateString();
        $rangeEnd = $end->toDateString();
        $policyQuery = DB::table('leave_policy_leave_types as policy_types')
            ->join('leave_policies as policies', 'policies.id', '=', 'policy_types.leave_policy_id')
            ->join('leave_types as types', 'types.id', '=', 'policy_types.leave_type_id')
            ->where('policy_types.leave_type_id', (int) $input['leave_type_id'])
            ->whereIn('policies.status', $expectedPolicyId === null ? ['active'] : ['active', 'retired'])
            ->where('policies.effective_from', '<=', $rangeStart)
            ->where(fn ($query) => $query->whereNull('policies.effective_to')->orWhere('policies.effective_to', '>=', $rangeEnd))
            ->where('types.status', 'active');
        if ($expectedPolicyId !== null) {
            $policyQuery->where('policies.id', $expectedPolicyId);
        }
        $rule = $policyQuery->orderByDesc('policies.effective_from')->first([
            'policy_types.leave_policy_id', 'policy_types.leave_type_id', 'policy_types.minimum_service_months',
            'policy_types.allow_half_day', 'policies.code as policy_code', 'policies.version as policy_version',
            'types.code as type_code', 'types.name as type_name', 'types.is_paid', 'types.requires_supporting_document',
        ]);
        if ($rule === null || ($expectedPolicyId !== null && (int) $rule->leave_policy_id !== $expectedPolicyId)) {
            throw ValidationException::withMessages(['leave_type_id' => 'No single approved leave policy covers this leave period.']);
        }
        $rawRules = DB::table('system_settings')->where('setting_key', 'leave.policy.'.$rule->leave_policy_id.'.application_rules')->value('setting_value');
        $rules = is_string($rawRules) ? json_decode($rawRules, true) : null;
        if (! is_array($rules) || ! isset($rules['advance_notice_days'], $rules['exclude_weekly_offs'], $rules['exclude_holidays'], $rules['allow_unpaid'], $rules['sandwich_review'])) {
            throw new ConflictHttpException('The active leave policy has no complete application settings. HR must configure a new approved version.');
        }
        $schedule = $this->schedules->resolve($employee, $rangeStart);
        if ($schedule === null) {
            throw ValidationException::withMessages(['starts_on' => 'A valid employee work schedule is required to calculate leave days.']);
        }
        $timezone = $schedule['schedule']['timezone'];
        $today = CarbonImmutable::now($timezone)->toDateString();
        $exempt = array_map('strtoupper', (array) ($rules['advance_exempt_type_codes'] ?? []));
        $noticeDays = in_array(strtoupper((string) $rule->type_code), $exempt, true) ? 0 : (int) $rules['advance_notice_days'];
        if ($expectedPolicyId === null
            && $rangeStart < CarbonImmutable::parse($today, $timezone)->addDays($noticeDays)->toDateString()) {
            throw ValidationException::withMessages(['starts_on' => 'This leave type must be requested with the configured advance notice.']);
        }
        // C7: calendar-month tenure (Jan 31 + 1 month = Feb 28 eligible),
        // not float diffInMonths which deferred month-end joiners.
        if ($employee->employment_started_at === null || $rangeStart < $employee->employment_started_at->toDateString()
            || CarbonImmutable::parse($employee->employment_started_at->toDateString(), $timezone)
                ->addMonthsNoOverflow((int) $rule->minimum_service_months)
                ->greaterThan(CarbonImmutable::parse($rangeStart, $timezone))) {
            throw ValidationException::withMessages(['starts_on' => 'The employee does not meet the approved service-tenure rule.']);
        }

        $requiredDocumentTypes = (array) ($rules['required_document_types'][strtoupper((string) $rule->type_code)] ?? []);
        if ((bool) $rule->requires_supporting_document || $requiredDocumentTypes !== []) {
            if (empty($input['supporting_document_id'])) {
                throw ValidationException::withMessages(['supporting_document_id' => 'This leave type requires a verified supporting document.']);
            }
        }
        $supportingDocumentId = isset($input['supporting_document_id']) ? (int) $input['supporting_document_id'] : null;
        $documentQuery = $supportingDocumentId === null ? null : DB::table('employee_documents')->where('id', $supportingDocumentId)
            ->where('employee_id', $employee->id)->where('verification_status', 'verified');
        if ($documentQuery !== null && ($requiredDocumentTypes !== [] ? ! $documentQuery->whereIn('document_type', $requiredDocumentTypes)->exists() : ! $documentQuery->exists())) {
            throw ValidationException::withMessages(['supporting_document_id' => 'Choose a verified document owned by this employee.']);
        }

        $payClass = (string) ($input['pay_classification'] ?? ((bool) $rule->is_paid ? 'paid' : 'unpaid'));
        if ($payClass === 'unpaid' && ! (bool) $rules['allow_unpaid']) {
            throw ValidationException::withMessages(['pay_classification' => 'Unpaid leave is not enabled by the active policy.']);
        }
        if ($payClass === 'paid' && ! (bool) $rule->is_paid) {
            throw ValidationException::withMessages(['pay_classification' => 'This leave type is configured as unpaid.']);
        }

        $daysByYear = [];
        $dayStates = [];
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $resolved = $this->schedules->resolve($employee, $date);
            if ($resolved === null) {
                throw ValidationException::withMessages(['starts_on' => 'The employee work schedule is missing for one or more leave dates.']);
            }
            $holiday = $this->isHoliday($employee, $date, $timezone);
            $weeklyOff = (bool) $resolved['is_weekly_off'];
            $excluded = (((bool) $rules['exclude_weekly_offs']) && $weeklyOff)
                || (((bool) $rules['exclude_holidays']) && $holiday);
            $dayStates[$date] = ['weekly_off' => $weeklyOff, 'holiday' => $holiday, 'counted' => ! $excluded];
            if (! $excluded) {
                $year = (int) $day->format('Y');
                $daysByYear[$year] = ($daysByYear[$year] ?? 0) + 1;
            }
        }
        $halfDay = (bool) ($input['half_day'] ?? false);
        $halfDayPeriod = $input['half_day_period'] ?? null;
        if ($halfDay && (! (bool) $rule->allow_half_day || $rangeStart !== $rangeEnd || ($daysByYear[(int) $start->format('Y')] ?? 0) !== 1
            || ($dayStates[$rangeStart]['weekly_off'] ?? true) || ($dayStates[$rangeStart]['holiday'] ?? true)
            || ($expectedPolicyId === null && ! in_array($halfDayPeriod, ['first_half', 'second_half'], true))
            || ($halfDayPeriod !== null && ! in_array($halfDayPeriod, ['first_half', 'second_half'], true)))) {
            throw ValidationException::withMessages(['half_day' => 'Half-day leave is allowed only for one configured working day.']);
        }
        if (! $halfDay && $halfDayPeriod !== null) {
            throw ValidationException::withMessages(['half_day_period' => 'Choose a first or second half only for half-day leave.']);
        }
        $totalDays = array_sum($daysByYear);
        if ($totalDays < 1) {
            throw ValidationException::withMessages(['starts_on' => 'The selected period contains no countable work days under the active policy.']);
        }
        if ($halfDay) {
            $daysByYear[(int) $start->format('Y')] = 0.5;
            $totalDays = 0.5;
        }
        $reviewFlags = [];
        if ((bool) $rules['sandwich_review']) {
            $countedDates = array_keys(array_filter($dayStates, static fn (array $state): bool => $state['counted']));
            if (count($countedDates) >= 2) {
                $firstDate = reset($countedDates);
                $lastDate = end($countedDates);
                foreach ($dayStates as $date => $state) {
                    if ($date > $firstDate && $date < $lastDate && ! $state['counted']) {
                        $reviewFlags[] = 'sandwich_non_working_day_review';
                        break;
                    }
                }
            }
        }

        $workDates = array_keys(array_filter($dayStates, static fn (array $state): bool => ! $state['weekly_off'] && ! $state['holiday']));

        return [
            'employee_id' => (int) $employee->id, 'leave_type_id' => (int) $rule->leave_type_id,
            'leave_policy_id' => (int) $rule->leave_policy_id, 'policy_code' => (string) $rule->policy_code,
            'policy_version' => (int) $rule->policy_version, 'type_code' => (string) $rule->type_code,
            'type_name' => (string) $rule->type_name, 'starts_on' => $rangeStart, 'ends_on' => $rangeEnd,
            'requested_days' => number_format($totalDays, 3, '.', ''), 'days_by_year' => $daysByYear,
            'half_day' => $halfDay, 'half_day_period' => $halfDay ? $halfDayPeriod : null,
            'pay_classification' => $payClass, 'supporting_document_id' => $supportingDocumentId,
            'paid_days' => $payClass === 'unpaid' ? '0.000' : number_format($totalDays, 3, '.', ''),
            'unpaid_days' => $payClass === 'unpaid' ? number_format($totalDays, 3, '.', '') : '0.000',
            'paid_days_by_year' => $payClass === 'unpaid' ? [] : $daysByYear,
            'unpaid_days_by_year' => $payClass === 'unpaid' ? $daysByYear : [],
            'work_dates' => $workDates, 'reason' => $reason, 'application_rules' => $rules, 'review_flags' => $reviewFlags,
        ];
    }

    /** @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function allocatePaidAndUnpaidDays(int $employeeId, array $context): array
    {
        if ($context['pay_classification'] === 'unpaid') {
            $context['paid_days'] = '0.000';
            $context['unpaid_days'] = $context['requested_days'];
            $context['paid_days_by_year'] = [];
            $context['unpaid_days_by_year'] = $context['days_by_year'];

            return $context;
        }

        $behavior = $context['application_rules']['balance_shortfall_behavior'] ?? 'block';
        if (! in_array($behavior, ['block', 'split_paid_unpaid'], true)) {
            throw new ConflictHttpException('The active leave policy has an invalid balance-shortfall setting.');
        }
        $paidByYear = [];
        $unpaidByYear = [];
        foreach ($context['days_by_year'] as $year => $days) {
            DB::table('leave_balances')->insertOrIgnore([
                'employee_id' => $employeeId, 'leave_type_id' => $context['leave_type_id'],
                'leave_policy_id' => $context['leave_policy_id'], 'period_year' => (int) $year,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $context['leave_type_id'])->where('period_year', (int) $year)->lockForUpdate()->first();
            if ($balance === null || (int) $balance->leave_policy_id !== (int) $context['leave_policy_id']) {
                throw new ConflictHttpException('The leave balance does not match the active policy version.');
            }
            $available = max(0, (float) $balance->opening_days + (float) $balance->accrued_days
                + (float) $balance->adjusted_days - (float) $balance->used_days - (float) $balance->pending_days);
            $paid = min((float) $days, $available);
            $unpaid = (float) $days - $paid;
            if ($unpaid > 0.0001 && ($behavior !== 'split_paid_unpaid' || ! (bool) $context['application_rules']['allow_unpaid'])) {
                throw ValidationException::withMessages(['leave_type_id' => 'The employee has insufficient available leave balance.']);
            }
            if ($paid > 0) {
                $paidByYear[(int) $year] = number_format($paid, 3, '.', '');
            }
            if ($unpaid > 0) {
                $unpaidByYear[(int) $year] = number_format($unpaid, 3, '.', '');
            }
        }
        $context['paid_days_by_year'] = $paidByYear;
        $context['unpaid_days_by_year'] = $unpaidByYear;
        $context['paid_days'] = number_format(array_sum(array_map('floatval', $paidByYear)), 3, '.', '');
        $context['unpaid_days'] = number_format(array_sum(array_map('floatval', $unpaidByYear)), 3, '.', '');

        return $context;
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function mergeApplicationInput(object $application, array $input): array
    {
        return [
            'leave_type_id' => $input['leave_type_id'] ?? (int) $application->leave_type_id,
            'starts_on' => $input['starts_on'] ?? (string) $application->starts_on,
            'ends_on' => $input['ends_on'] ?? (string) $application->ends_on,
            'half_day' => $input['half_day'] ?? (bool) $application->half_day,
            'half_day_period' => $input['half_day_period'] ?? $application->half_day_period,
            'pay_classification' => $input['pay_classification'] ?? (string) $application->pay_classification,
            'reason' => $input['reason'] ?? (string) $application->reason,
            'supporting_document_id' => $input['supporting_document_id'] ?? $application->supporting_document_id,
        ];
    }

    /** @param array<string, mixed> $daysByYear
     * @return array<int, string>
     */
    private function allocateStoredPaidDays(array $daysByYear, float $paidDays): array
    {
        $allocated = [];
        foreach ($daysByYear as $year => $days) {
            $paid = min((float) $days, max(0, $paidDays));
            if ($paid > 0) {
                $allocated[(int) $year] = number_format($paid, 3, '.', '');
                $paidDays -= $paid;
            }
        }

        return $allocated;
    }

    /** @param array<string, mixed> $daysByYear
     * @param array<int, string> $paidByYear
     * @return array<int, string>
     */
    private function subtractDaysByYear(array $daysByYear, array $paidByYear): array
    {
        $unpaid = [];
        foreach ($daysByYear as $year => $days) {
            $remaining = (float) $days - (float) ($paidByYear[(int) $year] ?? 0);
            if ($remaining > 0.0001) {
                $unpaid[(int) $year] = number_format($remaining, 3, '.', '');
            }
        }

        return $unpaid;
    }

    /** @param array<string, mixed> $context */
    private function markAttendanceLeave(Employee $employee, int $applicationId, array $context): void
    {
        foreach ($context['work_dates'] as $workDate) {
            $schedule = $this->schedules->resolve($employee, (string) $workDate);
            if ($schedule === null || $schedule['is_weekly_off']) {
                continue;
            }
            $startAt = is_string($schedule['start_at_utc'] ?? null)
                ? CarbonImmutable::parse($schedule['start_at_utc'])->utc()
                : CarbonImmutable::parse($workDate.' 12:00:00', $schedule['schedule']['timezone'])->utc();
            $officeId = $this->offices->officeIdAt($employee, $startAt);
            DB::table('attendance_days')->insertOrIgnore([
                'employee_id' => $employee->getKey(), 'shift_id' => $schedule['shift']['id'] ?? null,
                'office_id' => $officeId, 'work_date' => $workDate,
                'work_timezone' => $schedule['schedule']['timezone'], 'status' => 'open',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $day = DB::table('attendance_days')->where('employee_id', $employee->getKey())
                ->where('work_date', $workDate)->lockForUpdate()->first();
            if ($day === null || ($day->leave_application_id !== null && (int) $day->leave_application_id !== $applicationId)) {
                throw new ConflictHttpException('Attendance already has a different leave assignment for this date.');
            }
            if (in_array($day->status, ['finalized', 'void'], true)) {
                throw new ConflictHttpException('Finalized or void attendance cannot be changed by this leave approval.');
            }
            DB::table('attendance_days')->where('id', $day->id)->update([
                'leave_application_id' => $applicationId,
                'leave_status' => $context['half_day'] ? 'half_day_leave' : 'on_leave',
                'updated_at' => now('UTC'),
            ]);
        }
    }

    private function clearAttendanceLeave(int $applicationId): void
    {
        DB::table('attendance_days')->where('leave_application_id', $applicationId)->update([
            'leave_application_id' => null, 'leave_status' => null, 'updated_at' => now('UTC'),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function assertLeaveHasNotStarted(Employee $employee, array $context): void
    {
        $firstWorkDate = $context['work_dates'][0] ?? null;
        if (! is_string($firstWorkDate)) {
            throw new ConflictHttpException('The leave period has no resolvable working date.');
        }
        $schedule = $this->schedules->resolve($employee, $firstWorkDate);
        if ($schedule === null) {
            throw new ConflictHttpException('The employee work schedule cannot be resolved for this leave.');
        }
        $timezone = (string) $schedule['schedule']['timezone'];
        $today = CarbonImmutable::now($timezone)->toDateString();
        if ($firstWorkDate < $today) {
            throw new ConflictHttpException('Leave cannot be approved after its first working day has passed.');
        }
        $shiftStart = $schedule['start_at_utc'] ?? null;
        if ($firstWorkDate === $today && is_string($shiftStart)
            && CarbonImmutable::now('UTC')->greaterThanOrEqualTo(CarbonImmutable::parse($shiftStart)->utc())
            && ! $this->isSickOrEmergencyLeave($context)) {
            throw new ConflictHttpException('Leave cannot be approved after its first working shift has started.');
        }
    }

    /**
     * Sick/emergency leave is exactly the leave that starts before
     * anyone can approve it, so it may still be approved after today's
     * shift has started (a past first working day stays blocked for
     * every type). Emergency types are the policy's advance-notice
     * exempt codes (seeded SL/BL); sick/emergency code or name also
     * counts when a policy renamed its exempt list.
     *
     * @param  array<string, mixed>  $context
     */
    private function isSickOrEmergencyLeave(array $context): bool
    {
        $typeCode = strtoupper((string) ($context['type_code'] ?? ''));
        $exempt = array_map('strtoupper',
            (array) ($context['application_rules']['advance_exempt_type_codes'] ?? []));
        if (in_array($typeCode, $exempt, true)
            || in_array($typeCode, ['SL', 'SICK', 'EM', 'EMERGENCY'], true)) {
            return true;
        }
        $typeName = strtolower((string) ($context['type_name'] ?? ''));

        return str_contains($typeName, 'sick') || str_contains($typeName, 'emergency');
    }

    private function isHoliday(Employee $employee, string $date, string $timezone): bool
    {
        $instant = CarbonImmutable::parse($date.' 12:00:00', $timezone)->utc();
        $officeId = $this->offices->officeIdAt($employee, $instant);

        // C3: optional holidays are working days for leave counting too.
        return HolidayCalendar::isHolidayForOffice($date, $officeId);
    }

    private function reserve(int $employeeId, array $context): void
    {
        foreach ($context['paid_days_by_year'] as $year => $days) {
            DB::table('leave_balances')->insertOrIgnore([
                'employee_id' => $employeeId, 'leave_type_id' => $context['leave_type_id'],
                'leave_policy_id' => $context['leave_policy_id'], 'period_year' => (int) $year,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $context['leave_type_id'])->where('period_year', (int) $year)->lockForUpdate()->first();
            if ($balance === null || (int) $balance->leave_policy_id !== (int) $context['leave_policy_id']) {
                throw new ConflictHttpException('The leave balance does not match the active policy version.');
            }
            $available = (float) $balance->opening_days + (float) $balance->accrued_days + (float) $balance->adjusted_days
                - (float) $balance->used_days - (float) $balance->pending_days;
            if ($available < (float) $days) {
                throw ValidationException::withMessages(['leave_type_id' => 'The employee has insufficient available leave balance.']);
            }
            DB::table('leave_balances')->where('id', $balance->id)->update([
                'pending_days' => number_format((float) $balance->pending_days + (float) $days, 3, '.', ''), 'updated_at' => now('UTC'),
            ]);
        }
    }

    private function release(int $employeeId, array $context): void
    {
        foreach ($context['paid_days_by_year'] as $year => $days) {
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $context['leave_type_id'])->where('period_year', (int) $year)->lockForUpdate()->first();
            if ($balance === null || (float) $balance->pending_days + 0.0001 < (float) $days) {
                throw new ConflictHttpException('The leave reservation is inconsistent; HR must review the balance ledger.');
            }
            DB::table('leave_balances')->where('id', $balance->id)->update([
                'pending_days' => number_format((float) $balance->pending_days - (float) $days, 3, '.', ''), 'updated_at' => now('UTC'),
            ]);
        }
    }

    private function settleApproved(int $employeeId, array $context, int $applicationId): void
    {
        foreach ($context['paid_days_by_year'] as $year => $days) {
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $context['leave_type_id'])->where('period_year', (int) $year)->lockForUpdate()->first();
            if ($balance === null || (float) $balance->pending_days + 0.0001 < (float) $days) {
                throw new ConflictHttpException('The leave reservation is inconsistent; HR must review the balance ledger.');
            }
            $pending = (float) $balance->pending_days - (float) $days;
            $used = (float) $balance->used_days + (float) $days;
            $after = (float) $balance->opening_days + (float) $balance->accrued_days + (float) $balance->adjusted_days - $used - $pending;
            $key = hash('sha256', implode('|', ['leave-usage', $applicationId, $year]));
            if (DB::table('leave_balance_transactions')->where('idempotency_key', $key)->exists()) {
                throw new ConflictHttpException('This leave approval has already been applied to the balance.');
            }
            DB::table('leave_balances')->where('id', $balance->id)->update([
                'pending_days' => number_format($pending, 3, '.', ''), 'used_days' => number_format($used, 3, '.', ''),
                'updated_at' => now('UTC'),
            ]);
            DB::table('leave_balance_transactions')->insert([
                'leave_balance_id' => $balance->id, 'employee_id' => $employeeId,
                'leave_application_id' => $applicationId, 'transaction_type' => 'usage',
                'days_delta' => number_format(-1 * (float) $days, 3, '.', ''), 'balance_after_days' => number_format(max(0, $after), 3, '.', ''),
                'idempotency_key' => $key, 'reason' => 'Approved leave application '.$applicationId,
                'effective_date' => $context['starts_on'], 'created_at_utc' => now('UTC'),
            ]);
        }
    }

    private function reverseUsage(int $employeeId, object $application): void
    {
        $employee = Employee::query()->whereKey($employeeId)->firstOrFail();
        $context = $this->contextFromApplication($employee, $application);
        foreach ($context['paid_days_by_year'] as $year => $days) {
            $key = hash('sha256', implode('|', ['leave-reversal', $application->id, $year]));
            if (DB::table('leave_balance_transactions')->where('idempotency_key', $key)->exists()) {
                continue;
            }
            $balance = DB::table('leave_balances')->where('employee_id', $employeeId)
                ->where('leave_type_id', $context['leave_type_id'])->where('period_year', (int) $year)->lockForUpdate()->first();
            if ($balance === null || (float) $balance->used_days + 0.0001 < (float) $days) {
                throw new ConflictHttpException('The approved leave usage cannot be reversed safely.');
            }
            $used = (float) $balance->used_days - (float) $days;
            $after = (float) $balance->opening_days + (float) $balance->accrued_days + (float) $balance->adjusted_days
                - $used - (float) $balance->pending_days;
            DB::table('leave_balances')->where('id', $balance->id)->update([
                'used_days' => number_format($used, 3, '.', ''), 'updated_at' => now('UTC'),
            ]);
            DB::table('leave_balance_transactions')->insert([
                'leave_balance_id' => $balance->id, 'employee_id' => $employeeId,
                'leave_application_id' => $application->id, 'transaction_type' => 'reversal',
                'days_delta' => number_format((float) $days, 3, '.', ''), 'balance_after_days' => number_format(max(0, $after), 3, '.', ''),
                'idempotency_key' => $key, 'reason' => 'Approved cancellation of leave application '.$application->id,
                'effective_date' => $context['starts_on'], 'created_at_utc' => now('UTC'),
            ]);
        }
    }

    private function contextFromApplication(Employee $employee, object $application): array
    {
        $context = $this->prepare($employee, [
            'leave_type_id' => (int) $application->leave_type_id,
            'starts_on' => (string) $application->starts_on, 'ends_on' => (string) $application->ends_on,
            'half_day' => (bool) $application->half_day, 'half_day_period' => $application->half_day_period,
            'pay_classification' => (string) $application->pay_classification,
            'reason' => (string) $application->reason, 'supporting_document_id' => $application->supporting_document_id,
        ], (int) $application->leave_policy_id);
        $approvalMetadata = DB::table('approval_records')->where('request_type', 'leave_application')
            ->where('request_id', $application->id)->orderByDesc('step_number')->value('decision_metadata');
        $metadata = is_string($approvalMetadata) ? json_decode($approvalMetadata, true) : null;
        if (is_array($metadata) && is_array($metadata['paid_days_by_year'] ?? null)
            && is_array($metadata['unpaid_days_by_year'] ?? null)) {
            $context['paid_days_by_year'] = $metadata['paid_days_by_year'];
            $context['unpaid_days_by_year'] = $metadata['unpaid_days_by_year'];
        } elseif ($application->paid_days !== null && $application->unpaid_days !== null) {
            $context['paid_days_by_year'] = $this->allocateStoredPaidDays($context['days_by_year'], (float) $application->paid_days);
            $context['unpaid_days_by_year'] = $this->subtractDaysByYear($context['days_by_year'], $context['paid_days_by_year']);
        }
        $context['paid_days'] = (string) ($application->paid_days ?? ($context['pay_classification'] === 'unpaid' ? '0.000' : $context['requested_days']));
        $context['unpaid_days'] = (string) ($application->unpaid_days ?? ($context['pay_classification'] === 'unpaid' ? $context['requested_days'] : '0.000'));
        $context['half_day_period'] = $application->half_day_period;

        return $context;
    }

    private function createApproval(User $actor, int $applicationId, string $type, int $reviewerId,
        string $days, array $reviewFlags, string $reason, array $context = []): int
    {
        $step = ((int) DB::table('approval_records')->where('request_type', $type)->where('request_id', $applicationId)->max('step_number')) + 1;
        $now = CarbonImmutable::now('UTC');
        $id = DB::table('approval_records')->insertGetId([
            'request_type' => $type, 'request_id' => $applicationId, 'step_number' => $step,
            'requested_by_user_id' => $actor->getKey(), 'assigned_to_user_id' => $reviewerId,
            'decided_by_user_id' => null, 'decision' => 'pending', 'reason' => $reason,
            'decision_metadata' => json_encode([
                'requested_days' => $days, 'review_flags' => $reviewFlags,
                'request_version' => (int) ($context['request_version'] ?? 1),
                'half_day_period' => $context['half_day_period'] ?? null,
                'paid_days' => $context['paid_days'] ?? $days, 'unpaid_days' => $context['unpaid_days'] ?? '0.000',
                'paid_days_by_year' => $context['paid_days_by_year'] ?? [],
                'unpaid_days_by_year' => $context['unpaid_days_by_year'] ?? [],
            ], JSON_THROW_ON_ERROR),
            'requested_at_utc' => $now, 'decided_at_utc' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->history($id, $actor, 'created', null, 'pending', $reason, ['requested_days' => $days, 'review_flags' => $reviewFlags]);

        return $id;
    }

    private function closeApproval(object $approval, User $actor, string $decision, string $reason, array $metadata = []): void
    {
        DB::table('approval_records')->where('id', $approval->id)->where('decision', 'pending')->update([
            'decision' => $decision, 'decided_by_user_id' => $actor->getKey(), 'reason' => $reason,
            'decided_at_utc' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $event = match ($decision) {
            'approved' => 'approved', 'rejected' => 'rejected', 'clarification_requested' => 'clarification_requested',
            'cancelled' => 'cancelled', default => throw new \LogicException('Unsupported leave approval decision.'),
        };
        $this->history((int) $approval->id, $actor, $event, 'pending', $decision, $reason, $metadata);
    }

    private function history(int $approvalId, User $actor, string $event, ?string $from, string $to,
        ?string $reason, array $metadata = []): void
    {
        $number = ((int) DB::table('approval_record_history')->where('approval_record_id', $approvalId)->max('event_number')) + 1;
        DB::table('approval_record_history')->insert([
            'approval_record_id' => $approvalId, 'event_number' => $number,
            'acted_by_user_id' => $actor->getKey(), 'assigned_to_user_id' => null,
            'event_type' => $event, 'from_decision' => $from, 'to_decision' => $to,
            'reason' => $reason, 'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'occurred_at_utc' => now('UTC'), 'created_at' => now('UTC'),
        ]);
    }

    private function reviewer(int $employeeId, ?string $startsOn = null, ?string $endsOn = null): int
    {
        $reviewerId = $this->notifications->assignedReviewer($employeeId, 'leave.applications.review.direct');
        $businessDate = CarbonImmutable::now(config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $reviewStart = $startsOn ?? $businessDate;
        $reviewEnd = $endsOn ?? $reviewStart;
        if ($reviewerId !== null) {
            $managerEmployeeId = DB::table('employees')->where('user_id', $reviewerId)->where('status', 'active')
                ->whereNull('archived_at')->whereNull('employment_ended_at')->value('id');
            $managerOnLeave = $managerEmployeeId !== null && DB::table('leave_applications')
                ->where('employee_id', $managerEmployeeId)->where('status', 'approved')
                ->where('starts_on', '<=', $reviewEnd)->where('ends_on', '>=', $reviewStart)->exists();
            if ($managerEmployeeId !== null && ! $managerOnLeave) {
                return (int) $reviewerId;
            }
        }

        $employeeUserId = DB::table('employees')->where('id', $employeeId)->value('user_id');
        $hrUsers = User::query()->where('account_status', 'active')->whereNotNull('email_verified_at')
            ->where('must_change_password', false)
            ->where('id', '<>', $employeeUserId ?? 0)
            ->whereHas('employee', fn ($query) => $query->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at'))
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'HR')->whereHas('permissions',
                fn ($permissions) => $permissions->where('name', 'leave.applications.review.all')))
            ->orderBy('id')->get();
        foreach ($hrUsers as $hrUser) {
            if (! $hrUser->canCompleteAuthentication()) {
                continue;
            }
            $hrEmployeeId = DB::table('employees')->where('user_id', $hrUser->getKey())->value('id');
            if ($hrEmployeeId !== null && ! DB::table('leave_applications')->where('employee_id', $hrEmployeeId)
                ->where('status', 'approved')->where('starts_on', '<=', $reviewEnd)->where('ends_on', '>=', $reviewStart)->exists()) {
                return (int) $hrUser->getKey();
            }
        }

        throw ValidationException::withMessages(['reviewer' => 'No eligible Team Lead or HR fallback approver is available.']);
    }

    private function reviewerPermission(int $reviewerId): string
    {
        $user = User::query()->find($reviewerId);

        return $user?->roles()->whereHas('permissions', fn ($query) => $query->where('name', 'leave.applications.review.all'))->exists()
            ? 'leave.applications.review.all'
            : 'leave.applications.review.direct';
    }

    private function assertReviewerScope(User $actor, int $employeeId): void
    {
        if ($this->scope->hasPermission($actor, 'leave.applications.review.all')) {
            abort_unless($this->scope->containsEmployee($actor, 'leave.applications.review.all', $employeeId, ['organization']), 403);

            return;
        }
        abort_unless($this->scope->containsEmployee($actor, 'leave.applications.review.direct', $employeeId, ['direct_reports']), 403);
    }

    private function notify(int $recipient, string $event, string $type, int $referenceId, string $title,
        string $body, string $occurrence, ?string $permission = null): void
    {
        DB::afterCommit(function () use ($recipient, $event, $type, $referenceId, $title, $body, $occurrence, $permission): void {
            try {
                \App\Jobs\PublishWorkflowNotification::dispatch(
                    $recipient, $event, 'leave', $type, $referenceId, $title, $body, $occurrence, $permission,
                );
            } catch (\Throwable) {
                Log::warning('Leave workflow notification could not be queued after commit.', [
                    'event_key' => $event,
                    'reference_type' => $type,
                ]);
            }
        });
    }

    private function application(int $id): array
    {
        $application = DB::table('leave_applications as applications')
            ->join('leave_types as types', 'types.id', '=', 'applications.leave_type_id')
            ->join('leave_policies as policies', 'policies.id', '=', 'applications.leave_policy_id')
            ->where('applications.id', $id)->first([
                'applications.id', 'applications.employee_id', 'types.code as leave_type_code', 'types.name as leave_type_name',
                'policies.code as policy_code', 'policies.version as policy_version', 'applications.starts_on', 'applications.ends_on',
                'applications.leave_type_id', 'applications.requested_days', 'applications.half_day', 'applications.half_day_period',
                'applications.paid_days', 'applications.unpaid_days', 'applications.request_version',
                'applications.pay_classification', 'applications.reason',
                'applications.supporting_document_id', 'applications.status', 'applications.submitted_at_utc',
                'applications.reviewed_by_user_id', 'applications.decided_at_utc', 'applications.decision_reason',
            ]);
        abort_if($application === null, 404);
        $metadataJson = DB::table('approval_records')->whereIn('request_type', ['leave_application', 'leave_cancellation'])
            ->where('request_id', $id)->orderByDesc('step_number')->value('decision_metadata');
        $metadata = is_string($metadataJson) ? json_decode($metadataJson, true) : null;
        $application->review_flags = is_array($metadata) ? ($metadata['review_flags'] ?? []) : [];
        $application->status_timeline = DB::table('approval_records as approvals')
            ->join('approval_record_history as history', 'history.approval_record_id', '=', 'approvals.id')
            ->whereIn('approvals.request_type', ['leave_application', 'leave_cancellation'])
            ->where('approvals.request_id', $id)->orderBy('approvals.step_number')->orderBy('history.event_number')
            ->get(['history.acted_by_user_id', 'approvals.step_number', 'history.event_type', 'history.from_decision',
                'history.to_decision', 'history.reason', 'history.occurred_at_utc']);

        return (array) $application;
    }

    private function date(string $value): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages(['starts_on' => 'Use valid calendar dates in YYYY-MM-DD format.']);
        }

        return $date;
    }
}
