<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $roleId = DB::table('roles')->where('name', 'Team Leader')->where('guard_name', 'web')->value('id');
        if ($roleId === null) {
            // Fresh install: roles are seeded by DatabaseSeeder after migrations,
            // and there are no employees to grant yet.
            return;
        }

        $userIds = DB::table('employees')
            ->join('designations', 'designations.id', '=', 'employees.designation_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('designations.name', ['Team Lead', 'Team Leader'])
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->where('users.account_status', 'active')
            ->whereNull('users.deleted_at')
            ->pluck('users.id');

        $morphType = (new User)->getMorphClass();
        foreach ($userIds as $userId) {
            DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => $roleId,
                'model_type' => $morphType,
                'model_id' => $userId,
            ]);
            Cache::forget('workspace.user_roles.v2.'.$userId);
        }
    }

    public function down(): void
    {
        // Existing and newly granted roles may be used for explicit access. Preserve them.
    }
};
