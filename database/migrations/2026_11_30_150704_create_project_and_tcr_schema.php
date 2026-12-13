<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->string('project_code', 48)->unique();
            $table->string('name', 190);
            $table->string('client_or_partner', 190)->nullable();
            $table->longText('description')->nullable();
            $table->foreignId('project_manager_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->decimal('contract_value', 16, 2)->nullable();
            $table->decimal('approved_budget', 16, 2)->nullable();
            $table->decimal('expected_revenue', 16, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->enum('status', ['planning', 'active', 'on_hold', 'completed', 'cancelled', 'archived'])->default('planning');
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->timestamps(6);
            $table->unique(['id', 'project_code'], 'project_identity_code_unique');
            $table->index(['status', 'starts_on', 'ends_on'], 'project_status_period_index');
            $table->index(['project_manager_employee_id', 'status'], 'project_manager_status_index');
        });
        DB::statement('ALTER TABLE projects ADD CONSTRAINT project_period_check CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)');
        DB::statement('ALTER TABLE projects ADD CONSTRAINT project_money_nonnegative_check CHECK ((contract_value IS NULL OR contract_value >= 0) AND (approved_budget IS NULL OR approved_budget >= 0) AND (expected_revenue IS NULL OR expected_revenue >= 0))');
        DB::statement('ALTER TABLE projects ADD CONSTRAINT project_completion_percent_check CHECK (completion_percent <= 100)');

        Schema::create('project_members', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->string('project_role', 80)->nullable();
            $table->enum('status', ['scheduled', 'active', 'ended', 'cancelled'])->default('active');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->unsignedBigInteger('active_project_id')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `project_id` ELSE NULL END");
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END");
            $table->timestamps(6);
            $table->unique(['project_id', 'employee_id', 'effective_from_utc'], 'project_member_period_unique');
            $table->unique(['active_project_id', 'active_employee_id'], 'project_active_member_unique');
            $table->index(['employee_id', 'status', 'effective_from_utc'], 'project_member_employee_status_index');
            $table->index(['project_id', 'status'], 'project_member_project_status_index');
        });
        DB::statement('ALTER TABLE project_members ADD CONSTRAINT project_member_period_check CHECK (effective_to_utc IS NULL OR effective_to_utc > effective_from_utc)');

        Schema::create('project_milestones', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->unsignedInteger('sequence_number');
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->date('due_on')->nullable();
            $table->enum('status', ['planned', 'in_progress', 'completed', 'on_hold', 'cancelled'])->default('planned');
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['project_id', 'sequence_number'], 'project_milestone_sequence_unique');
            $table->unique(['id', 'project_id'], 'project_milestone_identity_unique');
            $table->index(['project_id', 'status', 'due_on'], 'project_milestone_status_due_index');
        });

        Schema::create('project_tasks', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('milestone_id')->nullable();
            $table->foreignId('parent_task_id')->nullable();
            $table->foreignId('assigned_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('assigned_team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('task_code', 48)->nullable();
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->default('normal');
            $table->enum('status', ['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold', 'delayed', 'cancelled'])->default('not_started');
            $table->date('starts_on')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedTinyInteger('completion_percent')->default(0);
            $table->timestamps(6);
            $table->unique(['id', 'project_id'], 'project_task_identity_unique');
            $table->unique(['project_id', 'task_code'], 'project_task_code_unique');
            $table->foreign(['milestone_id', 'project_id'], 'task_milestone_project_fk')->references(['id', 'project_id'])->on('project_milestones')->restrictOnDelete();
            $table->foreign(['parent_task_id', 'project_id'], 'task_parent_project_fk')->references(['id', 'project_id'])->on('project_tasks')->restrictOnDelete();
            $table->index(['assigned_employee_id', 'status', 'due_on'], 'project_task_employee_status_index');
            $table->index(['assigned_team_id', 'status', 'due_on'], 'project_task_team_status_index');
            $table->index(['project_id', 'status', 'due_on'], 'project_task_project_status_index');
        });
        DB::statement('ALTER TABLE project_tasks ADD CONSTRAINT project_task_period_check CHECK (due_on IS NULL OR starts_on IS NULL OR due_on >= starts_on)');
        DB::statement('ALTER TABLE project_tasks ADD CONSTRAINT project_task_completion_check CHECK (completion_percent <= 100)');

        Schema::create('daily_tcr_reports', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('work_date');
            $table->string('work_timezone', 64);
            $table->unsignedSmallInteger('version')->default(1);
            $table->enum('status', ['draft', 'submitted', 'pending_review', 'clarification_requested', 'approved', 'rejected', 'locked'])->default('draft');
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'work_date'], 'tcr_employee_work_date_unique');
            $table->unique(['id', 'employee_id'], 'tcr_report_employee_identity_unique');
            $table->index(['status', 'work_date'], 'tcr_status_work_date_index');
            $table->index(['employee_id', 'status', 'work_date'], 'tcr_employee_status_date_index');
        });
        DB::statement('ALTER TABLE daily_tcr_reports ADD CONSTRAINT tcr_timezone_nonempty_check CHECK (CHAR_LENGTH(work_timezone) BETWEEN 1 AND 64)');

        Schema::create('tcr_entries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('daily_tcr_report_id');
            $table->foreignId('employee_id');
            $table->foreignId('project_id')->nullable()->constrained('projects')->restrictOnDelete();
            $table->foreignId('project_task_id')->nullable();
            $table->foreignId('allocated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('entry_number');
            $table->string('work_description', 1000);
            $table->text('work_completed')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('additional_allocation', 190)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps(6);
            $table->unique(['daily_tcr_report_id', 'entry_number'], 'tcr_entry_report_number_unique');
            $table->unique(['id', 'employee_id', 'project_id'], 'tcr_entry_employee_project_identity');
            $table->foreign(['daily_tcr_report_id', 'employee_id'], 'tcr_entry_report_employee_fk')->references(['id', 'employee_id'])->on('daily_tcr_reports')->restrictOnDelete();
            $table->foreign(['project_task_id', 'project_id'], 'tcr_entry_task_project_fk')->references(['id', 'project_id'])->on('project_tasks')->restrictOnDelete();
            $table->index(['employee_id', 'started_at_utc'], 'tcr_entry_employee_start_index');
            $table->index(['project_id', 'daily_tcr_report_id'], 'tcr_entry_project_report_index');
        });
        DB::statement('ALTER TABLE tcr_entries ADD CONSTRAINT tcr_entry_duration_check CHECK (duration_minutes > 0 AND duration_minutes <= 1440)');
        DB::statement('ALTER TABLE tcr_entries ADD CONSTRAINT tcr_entry_task_project_check CHECK (project_task_id IS NULL OR project_id IS NOT NULL)');

        Schema::create('tcr_approvals', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('daily_tcr_report_id')->constrained('daily_tcr_reports')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('decision_number');
            $table->enum('decision', ['approved', 'rejected', 'clarification_requested', 'modified']);
            $table->text('reason')->nullable();
            $table->unsignedInteger('reported_minutes_before')->nullable();
            $table->unsignedInteger('reported_minutes_after')->nullable();
            $table->dateTime('decided_at_utc', 6);
            $table->timestamps(6);
            $table->unique(['daily_tcr_report_id', 'decision_number'], 'tcr_approval_sequence_unique');
            $table->index(['reviewed_by_user_id', 'decided_at_utc'], 'tcr_approval_reviewer_date_index');
        });
        DB::statement("ALTER TABLE tcr_approvals ADD CONSTRAINT tcr_approval_modified_reason_check CHECK (decision <> 'modified' OR (reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0))");
        DB::statement('ALTER TABLE tcr_approvals ADD CONSTRAINT tcr_approval_minutes_check CHECK (reported_minutes_after IS NULL OR reported_minutes_before IS NULL OR reported_minutes_after <= reported_minutes_before)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tcr_approvals');
        Schema::dropIfExists('tcr_entries');
        Schema::dropIfExists('daily_tcr_reports');
        Schema::dropIfExists('project_tasks');
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('project_members');
        Schema::dropIfExists('projects');
    }
};
