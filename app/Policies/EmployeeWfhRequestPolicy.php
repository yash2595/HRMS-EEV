<?php

namespace App\Policies;

use App\Models\EmployeeWfhRequest;
use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

class EmployeeWfhRequestPolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $scope) {}

    public function viewOwnCollection(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'wfh.requests.manage-own')
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function viewReportingCollection(User $actor): bool
    {
        return ($this->scope->hasPermission($actor, 'wfh.requests.decide')
                || $this->scope->hasPermission($actor, 'wfh.requests.decide.all'))
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function view(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->owns($actor, $request)
            || $this->isDirectReportRequest($actor, $request)
            || $this->isTeamScopeRequest($actor, $request)
            || $this->isOrgReviewerRequest($actor, $request);
    }

    public function submit(User $actor): bool
    {
        return $this->scope->hasPermission($actor, 'wfh.requests.manage-own')
            && $this->scope->activeEmployeeId($actor) !== null;
    }

    public function cancel(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->owns($actor, $request);
    }

    /**
     * Direct reporting manager keeps priority (checked first). A Manager or
     * Team Lead who is not the direct manager may also decide, provided they
     * hold wfh.requests.decide and the requester is in their team scope
     * (shared team / indirect reports). The audit trail (decided_by,
     * decided_at, decision_reason) is recorded by the service either way.
     */
    public function approve(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request)
            || $this->isTeamScopeRequest($actor, $request)
            || $this->isOrgReviewerRequest($actor, $request);
    }

    public function reject(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request)
            || $this->isTeamScopeRequest($actor, $request)
            || $this->isOrgReviewerRequest($actor, $request);
    }

    public function revoke(User $actor, EmployeeWfhRequest $request): bool
    {
        return $this->isDirectReportRequest($actor, $request)
            || $this->isTeamScopeRequest($actor, $request)
            || $this->isOrgReviewerRequest($actor, $request);
    }

    /**
     * Admin/HR organisation-wide reviewer (wfh.requests.decide.all). Self
     * requests are still denied: the requester and the employee must both
     * differ from the actor.
     */
    private function isOrgReviewerRequest(User $actor, EmployeeWfhRequest $request): bool
    {
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);

        return (int) $request->requested_by_user_id !== (int) $actor->getKey()
            && $actorEmployeeId !== null
            && $actorEmployeeId !== (int) $request->employee_id
            && $this->scope->containsEmployee($actor, 'wfh.requests.decide.all', (int) $request->employee_id, ['organization']);
    }

    private function owns(User $actor, EmployeeWfhRequest $request): bool
    {
        return (int) $request->requested_by_user_id === (int) $actor->getKey()
            && $this->scope->containsEmployee($actor, 'wfh.requests.manage-own', (int) $request->employee_id, ['self']);
    }

    private function isDirectReportRequest(User $actor, EmployeeWfhRequest $request): bool
    {
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);

        return (int) $request->requested_by_user_id !== (int) $actor->getKey()
            && $actorEmployeeId !== null
            && $actorEmployeeId !== (int) $request->employee_id
            && $this->scope->containsEmployee($actor, 'wfh.requests.decide', (int) $request->employee_id, ['direct_reports']);
    }

    /**
     * Manager / Team Lead by role (not the direct reporting manager): same
     * permission, but only for requesters in their team scope — shared team
     * members or indirect reports. Pending WFH still does not exempt the
     * geofence; only an approved request does (WfhEligibilityResolver).
     */
    private function isTeamScopeRequest(User $actor, EmployeeWfhRequest $request): bool
    {
        $actorEmployeeId = $this->scope->activeEmployeeId($actor);
        if ((int) $request->requested_by_user_id === (int) $actor->getKey()
            || $actorEmployeeId === null
            || $actorEmployeeId === (int) $request->employee_id
            || ! $actor->hasRole(['Manager', 'Team Leader'])) {
            return false;
        }

        return $this->scope->containsEmployee($actor, 'wfh.requests.decide', (int) $request->employee_id,
            ['shared_teams', 'indirect_reports']);
    }
}
