<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Organisation-wide review permissions for Admin/HR, following the existing
 * leave.applications.review.all pattern. Without these, Admin/HR were blind
 * to TCR / overtime / WFH / official-duty approvals and a Manager's own
 * requests (assigned to Admin) appeared in nobody's queue.
 *
 * Idempotent: safe on fresh installs (roles not seeded yet — DatabaseSeeder
 * grants the same permissions) and on re-runs.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $permissions = [
        'tcr.review.all',
        'overtime.requests.review.all',
        'wfh.requests.decide.all',
        'official-duty.requests.decide.all',
    ];

    /** @var list<string> */
    private array $roles = ['Admin', 'HR'];

    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $now = now('UTC');
        foreach ($this->permissions as $permission) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permission,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'web')
            ->whereIn('name', $this->permissions)
            ->pluck('id', 'name');

        foreach ($this->roles as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');
            if ($roleId === null) {
                continue;
            }
            foreach ($this->permissions as $permission) {
                $permissionId = $permissionIds[$permission] ?? null;
                if ($permissionId !== null) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $permissionId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->where('guard_name', 'web')
            ->whereIn('name', $this->permissions)
            ->pluck('id');
        $roleIds = DB::table('roles')
            ->where('guard_name', 'web')
            ->whereIn('name', $this->roles)
            ->pluck('id');

        if ($permissionIds->isNotEmpty() && $roleIds->isNotEmpty()) {
            DB::table('role_has_permissions')
                ->whereIn('permission_id', $permissionIds)
                ->whereIn('role_id', $roleIds)
                ->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
