<?php

namespace App\Http\Middleware\Employees;

use App\Models\Employee;
use App\Policies\EmployeePolicy;
use App\Services\Employees\OrganizationAudit;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmployeeProfileOwner
{
    public function __construct(
        private readonly EmployeePolicy $policy,
        private readonly OrganizationAudit $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $this->perform($request, $next);
        }

        // Permission locks, the mutation and its audit event share one transaction.
        return DB::transaction(fn (): Response => $this->perform($request, $next), 3);
    }

    private function perform(Request $request, Closure $next): Response
    {
        $employee = $request->route('employee');
        $allowed = $employee instanceof Employee && ($request->isMethodSafe()
            ? $this->policy->viewProfile($request->user(), $employee)
            : $this->policy->updateProfile($request->user(), $employee));

        // Ownership is mandatory even if a shared Gate::before grants a role/permission.
        if (! $allowed) {
            throw new AuthorizationException;
        }

        $response = $next($request);

        if ($response->isSuccessful()) {
            // Record the operation and employee identity, never contact, salary or profile values.
            $this->audit->record($request->user(), (string) $request->route()->getName(), 'employee_profile', (int) $employee->getKey());
        }

        return $response;
    }
}
