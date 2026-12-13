<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('projects') && ! Schema::hasColumn('projects', 'priority')) {
            Schema::table('projects', function (Blueprint $table): void {
                $table->string('priority', 24)->default('normal')->after('status');
            });
        }

        if (Schema::hasTable('project_members') && ! Schema::hasColumn('project_members', 'allocation_percent')) {
            Schema::table('project_members', function (Blueprint $table): void {
                $table->unsignedTinyInteger('allocation_percent')->default(100)->after('responsibilities');
            });
        }

        if (! Schema::hasTable('project_deliverables')) {
            Schema::create('project_deliverables', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('project_id')->index();
                $table->unsignedBigInteger('milestone_id')->nullable()->index();
                $table->unsignedBigInteger('owner_employee_id')->nullable()->index();
                $table->string('title', 190);
                $table->text('description')->nullable();
                $table->date('due_on');
                $table->string('status', 32)->default('pending');
                $table->string('attachment_url', 512)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('project_kpis')) {
            Schema::create('project_kpis', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('project_id')->index();
                $table->unsignedBigInteger('owner_employee_id')->nullable()->index();
                $table->string('name', 190);
                $table->text('description')->nullable();
                $table->string('metric_unit', 48)->default('%');
                $table->decimal('target_value', 14, 2);
                $table->decimal('actual_value', 14, 2)->default(0);
                $table->unsignedTinyInteger('weight_percent')->default(100);
                $table->string('measurement_period', 64)->default('monthly');
                $table->decimal('achievement_percent', 6, 2)->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_kpis');
        Schema::dropIfExists('project_deliverables');

        if (Schema::hasTable('project_members') && Schema::hasColumn('project_members', 'allocation_percent')) {
            Schema::table('project_members', function (Blueprint $table): void {
                $table->dropColumn('allocation_percent');
            });
        }

        if (Schema::hasTable('projects') && Schema::hasColumn('projects', 'priority')) {
            Schema::table('projects', function (Blueprint $table): void {
                $table->dropColumn('priority');
            });
        }
    }
};
