<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('project_members')) {
            Schema::table('project_members', function (Blueprint $table): void {
                if (! Schema::hasColumn('project_members', 'responsibilities')) {
                    $table->text('responsibilities')->nullable()->after('project_role');
                }
            });
        }

        if (Schema::hasTable('project_tasks')) {
            Schema::table('project_tasks', function (Blueprint $table): void {
                $table->index(['project_id', 'assigned_employee_id', 'status', 'due_on'], 'project_tasks_emp_dash_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('project_tasks')) {
            Schema::table('project_tasks', function (Blueprint $table): void {
                $table->dropIndex('project_tasks_emp_dash_idx');
            });
        }

        if (Schema::hasTable('project_members')) {
            Schema::table('project_members', function (Blueprint $table): void {
                if (Schema::hasColumn('project_members', 'responsibilities')) {
                    $table->dropColumn('responsibilities');
                }
            });
        }
    }
};
