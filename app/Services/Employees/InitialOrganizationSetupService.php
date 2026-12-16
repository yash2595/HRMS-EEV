<?php

namespace App\Services\Employees;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InitialOrganizationSetupService
{
    private const SESSION_KEY = 'auth.initial_organization_setup_user_id';

    public function mayStart(User $user): bool
    {
        if (! app()->environment('local') || ! config('app.review_initial_admin_setup')
            || ! $user->exists || ! $user->roles()->where('roles.name', 'Admin')->where('roles.guard_name', 'web')->exists() || $user->employee === null
            || $user->employee->status !== 'active' || $user->employee->archived_at !== null) {
            return false;
        }

        $roleCount = DB::table('model_has_roles')
            ->where('model_type', User::class)->where('model_id', $user->getKey())->count();
        if ($roleCount !== 1) {
            return false;
        }

        $adminCount = DB::table('model_has_roles as assignments')
            ->join('roles', 'roles.id', '=', 'assignments.role_id')
            ->join('users', 'users.id', '=', 'assignments.model_id')
            ->where('assignments.model_type', User::class)->where('roles.name', 'Admin')
            ->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->count();

        return $adminCount === 1
            && ! DB::table('employee_office_assignments')->where('employee_id', $user->employee->getKey())->exists();
    }

    public function isPending(Request $request, User $user): bool
    {
        return $request->hasSession()
            && (int) $request->session()->get(self::SESSION_KEY, 0) === (int) $user->getKey()
            && $this->mayStart($user);
    }

    public function markPending(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_KEY, (int) $user->getKey());
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    public function mayUseRoute(Request $request, User $user, string $route): bool
    {
        if (! $this->isPending($request, $user)) {
            return false;
        }

        if (in_array($route, [
            'api.v1.me',
            'api.v1.organization.offices.index',
            'api.v1.organization.offices.store',
            'api.v1.organization.offices.update',
            'api.v1.employees.office-assignments.index',
            'api.v1.employees.office-assignments.store',
        ], true)) {
            if (str_starts_with($route, 'api.v1.employees.office-assignments.')) {
                return (string) $request->route('employee') === (string) $user->employee?->getKey();
            }

            return true;
        }

        return false;
    }
}
