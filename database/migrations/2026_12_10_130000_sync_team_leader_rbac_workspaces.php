<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const GRANTS_TABLE = 'team_leader_workspace_role_grants';

    public function up(): void
    {
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $rolesTable = $tableNames['roles'] ?? 'roles';
        $modelRolesTable = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolePivot = $columnNames['role_pivot_key'] ?? 'role_id';
        $modelMorphKey = $columnNames['model_morph_key'] ?? 'model_id';

        if (! Schema::hasTable($rolesTable) || ! Schema::hasTable($modelRolesTable)) {
            throw new \RuntimeException('Permission tables must exist before Team Leader workspace roles can be granted.');
        }

        $roleId = DB::table($rolesTable)
            ->where('name', 'Team Leader')
            ->where('guard_name', 'web')
            ->value('id');

        if (! Schema::hasTable(self::GRANTS_TABLE)) {
            Schema::create(self::GRANTS_TABLE, static function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('role_id');
                $table->primary(['user_id', 'role_id']);
            });
        }

        if ($roleId === null) {
            // Fresh install: roles are seeded by DatabaseSeeder after migrations,
            // and there are no team leaders to sync yet. The grants table above
            // is still created so the schema is complete.
            return;
        }

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $morphType = (new User)->getMorphClass();
        $leaderUserIds = DB::table('team_lead_assignments as assignments')
            ->join('employees', 'employees.id', '=', 'assignments.employee_id')
            ->join('teams', 'teams.id', '=', 'assignments.team_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('assignments.status', ['active', 'scheduled'])
            ->where(fn ($query) => $query->whereNull('assignments.effective_to')->orWhere('assignments.effective_to', '>', $now))
            ->where('employees.status', 'active')
            ->whereNull('employees.archived_at')
            ->whereNull('employees.employment_ended_at')
            ->where('teams.status', 'active')
            ->whereNull('teams.deleted_at')
            ->where('users.account_status', 'active')
            ->whereNull('users.deleted_at')
            ->distinct()
            ->pluck('employees.user_id');

        foreach ($leaderUserIds as $userId) {
            DB::transaction(function () use ($modelRolesTable, $rolePivot, $modelMorphKey, $roleId, $userId, $morphType): void {
                $alreadyAssigned = DB::table($modelRolesTable)
                    ->where($rolePivot, $roleId)
                    ->where($modelMorphKey, $userId)
                    ->where('model_type', $morphType)
                    ->exists();

                if ($alreadyAssigned) {
                    return;
                }

                DB::table($modelRolesTable)->insert([
                    $rolePivot => $roleId,
                    $modelMorphKey => $userId,
                    'model_type' => $morphType,
                ]);
                DB::table(self::GRANTS_TABLE)->insertOrIgnore([
                    'user_id' => $userId,
                    'role_id' => $roleId,
                ]);
            });

            Cache::forget('workspace.user_roles.v2.'.$userId);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::GRANTS_TABLE)) {
            return;
        }

        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $modelRolesTable = $tableNames['model_has_roles'] ?? 'model_has_roles';
        $rolePivot = $columnNames['role_pivot_key'] ?? 'role_id';
        $modelMorphKey = $columnNames['model_morph_key'] ?? 'model_id';
        $morphType = (new User)->getMorphClass();

        foreach (DB::table(self::GRANTS_TABLE)->get() as $grant) {
            DB::table($modelRolesTable)
                ->where($rolePivot, $grant->role_id)
                ->where($modelMorphKey, $grant->user_id)
                ->where('model_type', $morphType)
                ->delete();
            Cache::forget('workspace.user_roles.v2.'.$grant->user_id);
        }

        Schema::drop(self::GRANTS_TABLE);
    }
};
