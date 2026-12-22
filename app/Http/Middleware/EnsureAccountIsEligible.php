<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\EmployeeOnboardingService;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\MfaSessionVerifier;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WfhEligibilityResolver;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsEligible
{
    public function handle(Request $request, Closure $next): Response
    {
        $authenticatedUser = $request->user();

        if (
            ! ($authenticatedUser instanceof User)
            || ! ($authenticatedUser->currentAccessToken() instanceof TransientToken)
        ) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $session = $request->hasSession() ? $request->session() : Auth::guard('web')->getSession();

        $user = $authenticatedUser;
        $user->loadMissing('employee');

        if ($user === null || ! $user->canCompleteAuthentication()) {
            if ($user !== null) {
                $this->closeWorkModes($user, 'account_inactive');
            }
            Auth::guard('web')->logout();

            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $mfaProof = $session->get('auth.mfa_verified');
        if ($user->two_factor_confirmed_at !== null) {
            $mfaValid = app(MfaSessionVerifier::class)->matches($user, $mfaProof);
        } else {
            $mfaValid = $mfaProof === null;
        }

        if (! $mfaValid) {
            $this->closeWorkModes($user, 'access_revoked');
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // H5 — hard MFA enforcement for privileged roles (defence in
        // depth alongside the login-time check). Only active when
        // AUTH_MFA_ENFORCE / policy auth.mfa_enforce is on; in grace mode
        // this never blocks. MFA enrolment routes stay reachable so a
        // non-enrolled user can still enrol.
        $currentRoute = (string) $request->route()?->getName();
        if (app(\App\Services\Auth\MfaRequirementService::class)->enforcementEnabled()
            && app(\App\Services\Auth\MfaRequirementService::class)->isMissingMfa($user)
            && ! str_starts_with($currentRoute, 'api.v1.me.mfa.')
            && $currentRoute !== 'api.v1.me') {
            return response()->json([
                'code' => 'mfa_required',
                'message' => 'Multi-factor authentication is required for your role. Enrol MFA from the Security page.',
                'mfa_enrol_url' => '/security',
            ], 403);
        }

        $employee = $user->employee;
        if ($employee !== null && $employee->status === 'active'
            && $employee->archived_at === null && $employee->employment_ended_at === null
            && DB::table('system_access_sessions')->where('employee_id', $employee->getKey())->exists()
            && app(SystemAccessSessionService::class)->activeSessionIdForEmployee((int) $employee->getKey(), $request) === null) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json([
                'code' => 'session_replaced',
                'message' => 'This account was signed in on another device. Sign in again to use the current session.',
            ], 401);
        }

        if ($session->has('auth.wfh_exempt')) {
            $valid = false;
            try {
                $valid = $session->get('auth.wfh_exempt') === $user->id
                    && $user->employee !== null
                    && app(WfhEligibilityResolver::class)->isEligible($user->employee, CarbonImmutable::now('UTC'));
            } catch (\Throwable) {
                // Eligibility failures deny access.
            }

            if (! $valid) {
                $this->closeWorkModes($user, 'access_revoked');
                try {
                    app(AuthenticationSecurityAudit::class)->record($user, 'auth.wfh_exemption_invalidated');
                } catch (\Throwable) {
                    // Session invalidation still takes priority.
                }

                Auth::guard('web')->logout();
                $session->invalidate();
                $session->regenerateToken();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        }

        if ($session->has('auth.field_duty_id') || $session->has('auth.field_duty_pending')) {
            $this->closeWorkModes($user, 'reauthentication_required');
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $stage = app(EmployeeOnboardingService::class)->stage($user);
        $request->attributes->set('onboarding.stage.'.$user->getKey(), $stage);
        $route = (string) $request->route()?->getName();
        $profileRoute = str_starts_with($route, 'api.v1.employees.')
            && preg_match('/^api\\.v1\\.employees\\.(profile|addresses|education-records|emergency-contacts|employment-history)\\./', $route) === 1;
        $onboardingAccess = in_array($route, [
            'api.v1.onboarding.education.validate', 'api.v1.onboarding.education.index', 'api.v1.onboarding.education.store', 'api.v1.onboarding.education.update',
            'api.v1.onboarding.addresses.show', 'api.v1.onboarding.addresses.update',
            'api.v1.onboarding.personal.show', 'api.v1.onboarding.personal.update',
            'api.v1.onboarding.employment-classification.show', 'api.v1.onboarding.employment-classification.update',
            'api.v1.onboarding.employment-history.index', 'api.v1.onboarding.employment-history.store',
            'api.v1.onboarding.employment-history.update', 'api.v1.onboarding.employment-history.destroy',
            'api.v1.onboarding.employment-history.order',
            'api.v1.onboarding.employment-history.confirm-latest',
            'api.v1.onboarding.employment-history.documents',
            'api.v1.onboarding.employment-history.documents.assign',
            'api.v1.onboarding.employment-history.document-requirements',
            'api.v1.onboarding.employment-history.document-requirements.exception',
            'api.v1.onboarding.documents.index',
            'api.v1.onboarding.policies.index', 'api.v1.onboarding.policies.content', 'api.v1.onboarding.policies.read', 'api.v1.onboarding.policies.accept',
            'api.v1.onboarding.orientation.show', 'api.v1.onboarding.orientation.content', 'api.v1.onboarding.orientation.progress',
            'api.v1.onboarding.orientation.sessions', 'api.v1.onboarding.orientation.heartbeat', 'api.v1.onboarding.orientation.captions',
            'api.v1.onboarding.orientation.greeting-audio', 'api.v1.onboarding.orientation.acknowledge',
            'api.v1.onboarding.payroll-bank-details.show', 'api.v1.onboarding.payroll-bank-details.save',
            'api.v1.me', 'api.v1.onboarding.show', 'api.v1.onboarding.snapshot', 'api.v1.onboarding.password.update', 'api.v1.onboarding.profile', 'api.v1.onboarding.submit',
            'api.v1.me.workspaces', 'api.v1.me.workspace.active', 'api.v1.me.workspace.switch',
        ], true) || str_starts_with($route, 'api.v1.me.mfa.') || $profileRoute || (
            $request->routeIs('api.v1.employee-documents.*')
            && (string) ($request->route('employee') instanceof Employee
                ? $request->route('employee')->getKey() : $request->route('employee')) === (string) $user->employee?->id
        );
        if (! in_array($stage, ['not_required', 'approved'], true) && ! $onboardingAccess) {
            return response()->json(['code' => 'onboarding_required', 'stage' => $stage], 403);
        }
        $joiningDate = $user->employee?->employment_started_at?->toDateString();
        if (! $onboardingAccess && $joiningDate !== null
            && $joiningDate > CarbonImmutable::now(config('app.business_timezone'))->toDateString()) {
            return response()->json(['code' => 'employment_not_started'], 403);
        }

        $request->setUserResolver(static fn (?string $guard = null): User => $user);

        $setup = app(InitialOrganizationSetupService::class);
        if ($session->has('auth.initial_organization_setup_user_id')
            && ! $setup->mayUseRoute($request, $user, $route)) {
            return response()->json([
                'code' => 'organization_setup_required',
                'message' => 'Complete the restricted first-time office setup before using the workspace.',
            ], 423);
        }

        return $next($request);
    }

    private function closeWorkModes(User $user, string $reason): void
    {
        try {
            app(WorkModeService::class)->closeForUser($user, $reason);
        } catch (\Throwable) {
            // Authentication denial still takes priority if interval storage is unavailable.
        }
    }
}
