<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $now = now('UTC');
        $adminAndHrPerms = [
            'attendance.reports.view.all',
            'attendance.discrepancies.view.all',
            'tcr.view.all',
        ];
        $hrOnlyPerms = [
            'attendance.exceptions.resolve',
            'attendance.override',
        ];

        foreach (array_merge($adminAndHrPerms, $hrOnlyPerms) as $permName) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $permName,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permIds = DB::table('permissions')
            ->where('guard_name', 'web')
            ->whereIn('name', array_merge($adminAndHrPerms, $hrOnlyPerms))
            ->pluck('id', 'name');

        foreach (['HR', 'Admin'] as $roleName) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');
            if ($roleId === null) {
                continue;
            }
            $targetPerms = $roleName === 'HR' ? array_merge($adminAndHrPerms, $hrOnlyPerms) : $adminAndHrPerms;
            foreach ($targetPerms as $permName) {
                $permId = $permIds[$permName] ?? null;
                if ($permId !== null) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $permId,
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Additive permission sync; intentionally preserved on rollback to avoid breaking active roles.
    }
};
