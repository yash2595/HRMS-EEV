<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\User;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class WorkspaceContext
{
    private const WORKSPACE_ROLE_PRECEDENCE = ['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'];

    /** @var array<string, list<string>> */
    private const WORKSPACE_ACCESS = [
        'Admin' => ['Admin'],
        'HR' => ['HR'],
        'Manager' => ['Manager', 'Team Leader', 'Employee'],
        'Team Leader' => ['Team Leader', 'Employee'],
        'Employee' => ['Employee'],
    ];

    private const ACTIVE_ROLE_KEY = 'auth.active_workspace_role_id';

    private const INVALIDATED_KEY = 'auth.active_workspace_invalidated';

    public function initialize(Request $request, User $user): ?Role
    {
        $session = $this->sessionFor($request);
        $roles = $this->authorizedWorkspaceRoles($user);
        $request->attributes->set('workspace.authorized_roles.'.$user->getKey(), $roles);

        if ($session === null) {
            return null;
        }

        $invalidated = $session->get(self::INVALIDATED_KEY);
        if (is_array($invalidated) && (int) ($invalidated['user_id'] ?? 0) !== (int) $user->getKey()) {
            $session->forget(self::INVALIDATED_KEY);
            $invalidated = null;
        }

        $storedActiveState = $session->get(self::ACTIVE_ROLE_KEY);
        if (is_array($storedActiveState) && (int) ($storedActiveState['user_id'] ?? 0) !== (int) $user->getKey()) {
            $session->forget(self::ACTIVE_ROLE_KEY);
        }

        if ($session->has(self::ACTIVE_ROLE_KEY)) {
            $activeState = $session->get(self::ACTIVE_ROLE_KEY);
            $activeRoleId = is_array($activeState)
                && (int) ($activeState['user_id'] ?? 0) === (int) $user->getKey()
                ? filter_var($activeState['role_id'] ?? null, FILTER_VALIDATE_INT)
                : false;
            $activeRole = $activeRoleId === false ? null : $roles->firstWhere('id', (int) $activeRoleId);

            if ($activeRole !== null) {
                $this->setRequestContext($request, $user, $activeRole);

                return $activeRole;
            }

            $session->forget(self::ACTIVE_ROLE_KEY);
            $session->put(self::INVALIDATED_KEY, [
                'user_id' => (int) $user->getKey(),
                'invalidated_at' => now('UTC')->toIso8601String(),
            ]);
            $invalidated = $session->get(self::INVALIDATED_KEY);
        }

        if (is_array($invalidated)) {
            $request->attributes->set('workspace.invalidated', true);

            return null;
        }

        $initialRole = $this->initialRole($roles);
        if ($initialRole === null) {
            return null;
        }

        $session->put(self::ACTIVE_ROLE_KEY, [
            'user_id' => (int) $user->getKey(),
            'role_id' => (int) $initialRole->getKey(),
        ]);
        $this->setRequestContext($request, $user, $initialRole);

        return $initialRole;
    }

    /** @return list<array{id: int, name: string, permissions: list<string>}> */
    public function workspacesFor(User $user): array
    {
        $cached = app('request')->attributes->get('workspace.authorized_roles.'.$user->getKey());
        $roles = $cached instanceof Collection ? $cached : $this->authorizedWorkspaceRoles($user);
        $permissionNames = $this->permissionsByRole($roles->modelKeys());

        return $roles->map(static fn (Role $role): array => [
            'id' => (int) $role->getKey(),
            'name' => (string) $role->name,
            'permissions' => $permissionNames[(int) $role->getKey()] ?? [],
        ])->values()->all();
    }

    public function forgetAssignedRolesCache(int $userId): void
    {
        Cache::forget('workspace.user_roles.v2.'.$userId);
    }

    /** @param list<array{id: int, name: string, permissions: list<string>}>|null $workspaces */
    public function activeWorkspace(Request $request, User $user, ?array $workspaces = null): ?array
    {
        $roleId = $request->attributes->get('workspace.role_id');

        $session = $this->sessionFor($request);
        if ($roleId === null && $session !== null) {
            $activeState = $session->get(self::ACTIVE_ROLE_KEY);
            $roleId = is_array($activeState)
                && (int) ($activeState['user_id'] ?? 0) === (int) $user->getKey()
                ? $activeState['role_id'] ?? null
                : null;
        }

        if (! is_numeric($roleId)) {
            return null;
        }

        $workspaces ??= $this->workspacesFor($user);

        return collect($workspaces)->firstWhere('id', (int) $roleId);
    }

    public function hasInvalidatedWorkspace(Request $request, User $user): bool
    {
        $state = $this->sessionFor($request)?->get(self::INVALIDATED_KEY);

        return is_array($state) && (int) ($state['user_id'] ?? 0) === (int) $user->getKey();
    }

    public function activeRoleName(User $user): ?string
    {
        $request = app('request');
        $contextUserId = $request->attributes->get('workspace.user_id');
        $roleId = $request->attributes->get('workspace.role_id');

        if ((int) $contextUserId !== (int) $user->getKey() || ! is_numeric($roleId)) {
            return null;
        }

        if (DB::transactionLevel() === 0) {
            $cachedName = $request->attributes->get('workspace.role_name');
            if (is_string($cachedName) && $cachedName !== '') {
                return $cachedName;
            }
        }

        $query = $user->roles()
            ->whereKey((int) $roleId)
            ->where('roles.guard_name', 'web');

        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->value('roles.name');
    }

    public function allowsPermission(User $user, mixed $permission, ?string $guardName = null, bool $lock = false): bool
    {
        $request = app('request');
        $contextUserId = $request->attributes->get('workspace.user_id');
        $roleId = $request->attributes->get('workspace.role_id');

        if (
            (int) $contextUserId !== (int) $user->getKey()
            || ! is_numeric($roleId)
            || ($guardName !== null && $guardName !== 'web')
        ) {
            return false;
        }

        $roleIdInt = (int) $roleId;
        if (! $lock) {
            $assignKey = 'workspace.assigned.'.$user->getKey().'.'.$roleIdInt;
            $assigned = $request->attributes->get($assignKey);
            if ($assigned === null) {
                $assigned = $this->isAssignedRole($user, $roleIdInt, false);
                $request->attributes->set($assignKey, $assigned);
            }
            if (! $assigned) {
                return false;
            }
        } else {
            $lockedAssignKey = 'workspace.locked_assigned.'.$user->getKey().'.'.$roleIdInt;
            $inTx = DB::transactionLevel() > 0;
            $lockedAssigned = $inTx ? $request->attributes->get($lockedAssignKey) : null;
            if ($lockedAssigned === null) {
                $lockedAssigned = $this->isAssignedRole($user, $roleIdInt, true);
                if ($inTx) {
                    $request->attributes->set($lockedAssignKey, $lockedAssigned);
                }
            }
            if (! $lockedAssigned) {
                return false;
            }
        }

        $guardName = 'web';
        if ($permission instanceof PermissionContract) {
            if ($permission->guard_name !== $guardName) {
                return false;
            }
            $permission = $permission->name;
        } elseif ($permission instanceof BackedEnum) {
            $permission = $permission->value;
        }

        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $rolePivot = $columns['role_pivot_key'] ?? 'role_id';
        $permissionPivot = $columns['permission_pivot_key'] ?? 'permission_id';

        if (is_int($permission)) {
            $permission = DB::table($tables['permissions'])
                ->where('id', $permission)
                ->where('guard_name', $guardName)
                ->value('name');
        }

        if (! is_string($permission) || $permission === '') {
            return false;
        }

        if (! $lock) {
            $permKey = 'workspace.perms.'.$roleIdInt;
            $permMap = $request->attributes->get($permKey);
            if (! is_array($permMap)) {
                $names = $this->permissionsByRole([$roleIdInt])[$roleIdInt] ?? [];
                $permMap = array_fill_keys($names, true);
                $request->attributes->set($permKey, $permMap);
            }

            return isset($permMap[$permission]);
        }

        $inTx = DB::transactionLevel() > 0;
        $lockedPermKey = 'workspace.locked_perm.'.$roleIdInt.'.'.$permission;
        if ($inTx && $request->attributes->has($lockedPermKey)) {
            return (bool) $request->attributes->get($lockedPermKey);
        }

        $query = DB::table($tables['role_has_permissions'].' as role_permissions')
            ->join($tables['permissions'].' as permissions', 'permissions.id', '=', 'role_permissions.'.$permissionPivot)
            ->where('role_permissions.'.$rolePivot, $roleIdInt)
            ->where('permissions.guard_name', $guardName)
            ->where('permissions.name', $permission)
            ->select('role_permissions.'.$rolePivot);

        $query->lockForUpdate();

        $allowed = $query->first() !== null;
        if ($inTx) {
            $request->attributes->set($lockedPermKey, $allowed);
        }

        return $allowed;
    }

    /** @return array{id: int, name: string, permissions: list<string>} */
    public function switch(Request $request, User $user, int $roleId): array
    {
        $session = $this->sessionFor($request);
        abort_unless($session !== null, 409, 'Workspace switching requires an authenticated session.');
        $this->assertWorkspaceSwitchEligible($user);

        $workspace = DB::transaction(function () use ($session, $user, $roleId): array {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $assignedRoles = $lockedUser->roles()->where('roles.guard_name', 'web')->get();
            if ($assignedRoles->contains('name', 'Team Leader') && ! $this->teamLeaderWorkspaceAllowed($lockedUser, true)) {
                $assignedRoles = $assignedRoles->reject(static fn (Role $role): bool => $role->name === 'Team Leader');
            }
            $eligibleNames = $this->eligibleWorkspaceNames($assignedRoles);
            $role = $lockedUser->roles()
                ->whereKey($roleId)
                ->whereIn('roles.name', $eligibleNames)
                ->where('roles.guard_name', 'web')
                ->lockForUpdate()
                ->first();

            if ($role === null) {
                throw new NotFoundHttpException;
            }

            $previousState = $session->get(self::ACTIVE_ROLE_KEY);
            $previousRoleId = is_array($previousState)
                && (int) ($previousState['user_id'] ?? 0) === (int) $lockedUser->getKey()
                ? $previousState['role_id'] ?? null
                : null;
            $previousRoleName = is_numeric($previousRoleId)
                ? $lockedUser->roles()->whereKey((int) $previousRoleId)->value('roles.name')
                : null;

            app(AuthenticationSecurityAudit::class)->record(
                $lockedUser,
                'auth.workspace_switched',
                'from='.($previousRoleName ?? 'none').';to='.$role->name,
            );

            return [
                'id' => (int) $role->getKey(),
                'name' => (string) $role->name,
                'permissions' => $this->permissionsByRole([(int) $role->getKey()])[(int) $role->getKey()] ?? [],
            ];
        }, 3);

        $session->put(self::ACTIVE_ROLE_KEY, [
            'user_id' => (int) $user->getKey(),
            'role_id' => $workspace['id'],
        ]);
        $session->forget(self::INVALIDATED_KEY);
        $request->attributes->set('workspace.user_id', (int) $user->getKey());
        $request->attributes->set('workspace.role_id', $workspace['id']);
        $request->attributes->set('workspace.role_name', $workspace['name']);
        $request->attributes->set('workspace.invalidated', false);

        // Deliberately do NOT clear the desktop binding on a workspace
        // switch: the binding is tied to the person + browser session, and
        // the workspace role is only a view preference (dual-role
        // Employee <-> Team Leader must stay connected). Clearing here
        // flipped browser_session_active to false on every switch until
        // the self-heal re-linked — under a slow DB that window was long
        // enough to block clock-in (2026-12-14).

        return $workspace;
    }

    private function assertWorkspaceSwitchEligible(User $user): void
    {
        $employee = $user->employee;
        if ($employee === null || ! in_array(app(EmployeeOnboardingService::class)->stage($user), ['not_required', 'approved'], true)) {
            abort(403, 'Workspace switching is unavailable until onboarding is approved.');
        }

        $joiningDate = $employee->employment_started_at?->toDateString();
        if ($joiningDate !== null && $joiningDate > now(config('app.business_timezone'))->toDateString()) {
            abort(403, 'Workspace switching is unavailable before the joining date.');
        }
    }

    /** @param Collection<int, Role> $roles */
    public function initialRole(Collection $roles): ?Role
    {
        $eligibleNames = $this->eligibleWorkspaceNames($roles);
        $primaryPriority = array_flip(config('auth.workspace.initial_role_priority', []));

        return $roles->filter(fn (Role $role): bool => in_array($role->name, $eligibleNames, true))
            ->sort(fn (Role $left, Role $right): int => [
                $primaryPriority[$left->name] ?? PHP_INT_MAX,
                (int) $left->getKey(),
            ] <=> [
                $primaryPriority[$right->name] ?? PHP_INT_MAX,
                (int) $right->getKey(),
            ])->first();
    }

    /** @param Collection<int, Role> $roles
     * @return list<string>
     */
    private function eligibleWorkspaceNames(Collection $roles): array
    {
        $assignedNames = $roles->pluck('name')->all();
        $primaryRole = collect(self::WORKSPACE_ROLE_PRECEDENCE)
            ->first(fn (string $name): bool => in_array($name, $assignedNames, true));

        if (! is_string($primaryRole) || ! isset(self::WORKSPACE_ACCESS[$primaryRole])) {
            return [];
        }

        return array_values(array_intersect(self::WORKSPACE_ACCESS[$primaryRole], $assignedNames));
    }

    /** @return Collection<int, Role> */
    private function authorizedWorkspaceRoles(User $user): Collection
    {
        $roles = $this->assignedRoles($user);
        $eligibleNames = $this->eligibleWorkspaceNames($roles);
        $teamLeaderAllowed = ! $roles->contains('name', 'Team Leader')
            || $this->teamLeaderWorkspaceAllowed($user);

        return $roles->filter(fn (Role $role): bool => in_array($role->name, $eligibleNames, true)
                && ($role->name !== 'Team Leader' || $teamLeaderAllowed))
            ->sortBy(fn (Role $role): int => array_search($role->name, $eligibleNames, true))
            ->values();
    }

    private function teamLeaderWorkspaceAllowed(User $user, bool $lock = false): bool
    {
        if ($user->roles()->where('roles.name', 'Manager')->where('roles.guard_name', 'web')->exists()) {
            return true;
        }

        if (! RequestMemo::hasTable('team_lead_assignments')) {
            return true;
        }

        if ($user->trashed() || $user->account_status !== 'active') {
            return false;
        }

        $employeeId = $user->employee()->value('id');
        if ($employeeId === null) {
            return false;
        }

        if (DB::table('employees')->join('designations', 'designations.id', '=', 'employees.designation_id')
            ->where('employees.id', $employeeId)
            ->whereIn('designations.name', ['Team Lead', 'Team Leader'])
            ->exists()) {
            return true;
        }

        $history = DB::table('team_lead_assignments')->where('employee_id', $employeeId)->exists();
        if (! $history) {
            return true;
        }

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $query = DB::table('team_lead_assignments as assignments')
            ->join('employees', 'employees.id', '=', 'assignments.employee_id')
            ->join('teams', 'teams.id', '=', 'assignments.team_id')
            ->where('employees.user_id', $user->getKey())
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->where('teams.status', 'active')
            ->whereNull('teams.deleted_at')
            ->whereIn('assignments.status', ['active', 'scheduled'])
            ->where('assignments.effective_from', '<=', $now)
            ->where(fn ($builder) => $builder->whereNull('assignments.effective_to')->orWhere('assignments.effective_to', '>', $now));

        if ($lock) {
            return $query->select('assignments.id')->orderBy('assignments.id')->lockForUpdate()->first() !== null;
        }

        return $query->exists();
    }

    /** @return Collection<int, Role> */
    private function assignedRoles(User $user): Collection
    {
        $request = app('request');
        $cacheKey = 'workspace.assigned_roles.'.$user->getKey();
        $cached = $request->attributes->get($cacheKey);
        if ($cached instanceof Collection) {
            return $cached;
        }

        $roles = $user->roles()
            ->where('roles.guard_name', 'web')
            ->get(['roles.id', 'roles.name', 'roles.guard_name']);

        $request->attributes->set($cacheKey, $roles);

        return $roles;
    }

    private function isAssignedRole(User $user, int $roleId, bool $lock = false): bool
    {
        if (! $lock) {
            $cachedRoles = app('request')->attributes->get('workspace.authorized_roles.'.$user->getKey());
            if ($cachedRoles instanceof Collection) {
                return $cachedRoles->contains('id', $roleId);
            }
        }

        $query = $user->roles()
            ->whereKey($roleId)
            ->where('roles.guard_name', 'web');

        if ($lock) {
            $query->lockForUpdate();

            $role = $query->first();

            return $role !== null && ($role->name !== 'Team Leader' || $this->teamLeaderWorkspaceAllowed($user, true));
        }

        $role = $query->first();

        return $role !== null && ($role->name !== 'Team Leader' || $this->teamLeaderWorkspaceAllowed($user));
    }

    /** @param list<int> $roleIds
     * @return array<int, list<string>>
     */
    private function permissionsByRole(array $roleIds): array
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        if ($roleIds === []) {
            return [];
        }

        $request = app('request');
        $permissionNamesByRole = $request->attributes->get('workspace.permission_names_by_role', []);
        if (! is_array($permissionNamesByRole)) {
            $permissionNamesByRole = [];
        }

        $result = [];
        $missing = [];
        foreach ($roleIds as $roleId) {
            if (array_key_exists($roleId, $permissionNamesByRole)) {
                $result[$roleId] = $permissionNamesByRole[$roleId];
            } else {
                $missing[] = $roleId;
            }
        }

        if ($missing === []) {
            return $result;
        }

        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $rolePivot = $columns['role_pivot_key'] ?? 'role_id';
        $permissionPivot = $columns['permission_pivot_key'] ?? 'permission_id';

        $fetched = DB::table($tables['role_has_permissions'].' as role_permissions')
            ->join($tables['permissions'].' as permissions', 'permissions.id', '=', 'role_permissions.'.$permissionPivot)
            ->whereIn('role_permissions.'.$rolePivot, $missing)
            ->where('permissions.guard_name', 'web')
            ->get([
                'role_permissions.'.$rolePivot.' as role_id',
                'permissions.name',
            ])
            ->groupBy('role_id')
            ->map(static fn ($rows): array => $rows->pluck('name')->sort(SORT_STRING)->values()->all())
            ->all();

        foreach ($missing as $id) {
            $result[$id] = $fetched[$id] ?? [];
            $permissionNamesByRole[$id] = $result[$id];
        }

        $request->attributes->set('workspace.permission_names_by_role', $permissionNamesByRole);

        return $result;
    }

    private function setRequestContext(Request $request, User $user, Role $role): void
    {
        $request->attributes->set('workspace.user_id', (int) $user->getKey());
        $request->attributes->set('workspace.role_id', (int) $role->getKey());
        $request->attributes->set('workspace.role_name', (string) $role->name);
        $request->attributes->set('workspace.assigned.'.$user->getKey().'.'.(int) $role->getKey(), true);
        $request->attributes->set('workspace.invalidated', false);
    }

    private function sessionFor(Request $request): ?Store
    {
        if ($request->hasSession()) {
            return $request->session();
        }

        $session = Auth::guard('web')->getSession();

        return $session instanceof Store ? $session : null;
    }
}
