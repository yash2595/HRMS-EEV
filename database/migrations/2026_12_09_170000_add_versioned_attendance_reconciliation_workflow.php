<?php

use App\Services\Attendance\AttendanceReconciliationRuleEngine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_reconciliation_rule_sets', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedSmallInteger('version')->unique();
            $table->json('rules');
            $table->unsignedSmallInteger('tcr_late_grace_minutes')->default(30);
            $table->enum('status', ['draft', 'active', 'archived'])->default('draft');
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('published_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['status', 'version'], 'reconciliation_rule_set_active_index');
        });

        Schema::table('attendance_reconciliations', function (Blueprint $table): void {
            $table->string('system_status', 32)->nullable()->after('result_status');
            $table->json('context_flags')->nullable()->after('system_status');
            $table->string('final_status', 32)->nullable()->after('system_status');
            $table->text('final_reason')->nullable()->after('final_status');
            $table->foreignId('finalized_by_user_id')->nullable()->after('final_reason')->constrained('users')->restrictOnDelete();
            $table->dateTime('finalized_at_utc', 6)->nullable()->after('finalized_by_user_id');
            $table->foreignId('locked_by_user_id')->nullable()->after('finalized_at_utc')->constrained('users')->restrictOnDelete();
            $table->dateTime('locked_at_utc', 6)->nullable()->after('locked_by_user_id');
            $table->unsignedSmallInteger('decision_version')->default(0)->after('locked_at_utc');
            $table->index(['system_status', 'final_status', 'reconciled_at_utc'], 'reconciliation_review_status_index');
        });

        Schema::table('attendance_exceptions', function (Blueprint $table): void {
            $table->foreignId('assigned_to_user_id')->nullable()->after('resolved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->index(['assigned_to_user_id', 'status', 'raised_at_utc'], 'attendance_exception_assignee_index');
        });

        $engine = new AttendanceReconciliationRuleEngine;
        DB::table('attendance_reconciliation_rule_sets')->insert([
            'version' => 1,
            'rules' => json_encode($engine->defaults(), JSON_THROW_ON_ERROR),
            'tcr_late_grace_minutes' => 30,
            'status' => 'active',
            'published_at_utc' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $permissionNames = [
            'attendance.reconciliation.review',
            'attendance.reconciliation.rules.manage',
            'attendance.reconciliation.unlock',
        ];
        $permissionRows = array_map(static fn (string $name): array => [
            'name' => $name,
            'guard_name' => 'web',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ], $permissionNames);
        DB::table('permissions')->insertOrIgnore($permissionRows);

        $roleIds = DB::table('roles')->whereIn('name', ['HR', 'Admin'])->pluck('id', 'name');
        $permissionIds = DB::table('permissions')->whereIn('name', $permissionNames)->where('guard_name', 'web')->pluck('id', 'name');
        $roleGrants = [];
        foreach ($roleIds as $roleName => $roleId) {
            foreach (['attendance.reconciliation.review', 'attendance.reconciliation.rules.manage'] as $name) {
                if (isset($permissionIds[$name])) {
                    $roleGrants[] = ['permission_id' => $permissionIds[$name], 'role_id' => $roleId];
                }
            }
            if ($roleName === 'Admin' && isset($permissionIds['attendance.reconciliation.unlock'])) {
                $roleGrants[] = ['permission_id' => $permissionIds['attendance.reconciliation.unlock'], 'role_id' => $roleId];
            }
        }
        if ($roleGrants !== []) {
            DB::table('role_has_permissions')->insertOrIgnore($roleGrants);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('attendance_exceptions', function (Blueprint $table): void {
            $table->dropIndex('attendance_exception_assignee_index');
            $table->dropConstrainedForeignId('assigned_to_user_id');
        });

        Schema::table('attendance_reconciliations', function (Blueprint $table): void {
            $table->dropIndex('reconciliation_review_status_index');
            $table->dropConstrainedForeignId('finalized_by_user_id');
            $table->dropConstrainedForeignId('locked_by_user_id');
            $table->dropColumn([
                'system_status', 'context_flags', 'final_status', 'final_reason', 'finalized_at_utc',
                'locked_at_utc', 'decision_version',
            ]);
        });

        Schema::dropIfExists('attendance_reconciliation_rule_sets');
        // Permission rows/grants are intentionally retained: removing grants could revoke
        // separately assigned access, and orphaned feature permissions are inert without routes.
    }
};
