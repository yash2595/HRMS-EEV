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
        Schema::create('kpi_templates', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->enum('measurement_type', ['numeric', 'boolean', 'percentage']);
            $table->string('unit', 48)->nullable();
            $table->decimal('default_target', 14, 4)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->index(['status', 'name'], 'kpi_template_status_name_index');
        });

        DB::statement('ALTER TABLE kpi_templates ADD CONSTRAINT kpi_template_target_check CHECK (default_target IS NULL OR default_target >= 0)');

        Schema::create('performance_cycles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 160);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('appraisal_window_starts_on')->nullable();
            $table->date('appraisal_window_ends_on')->nullable();
            $table->json('score_component_weights')->nullable();
            $table->enum('status', ['draft', 'open', 'review', 'closed', 'cancelled'])->default('draft');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->index(['status', 'starts_on', 'ends_on'], 'performance_cycle_status_period_index');
        });
        DB::statement('ALTER TABLE performance_cycles ADD CONSTRAINT performance_cycle_dates_check CHECK (ends_on >= starts_on AND (appraisal_window_ends_on IS NULL OR appraisal_window_starts_on IS NULL OR appraisal_window_ends_on >= appraisal_window_starts_on))');

        Schema::create('employee_kpi_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('performance_cycle_id')->constrained('performance_cycles')->restrictOnDelete();
            $table->foreignId('kpi_template_id')->constrained('kpi_templates')->restrictOnDelete();
            $table->foreignId('reviewer_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->decimal('target_value', 14, 4)->nullable();
            $table->decimal('actual_value', 14, 4)->nullable();
            $table->decimal('achievement_score', 7, 3)->nullable();
            $table->decimal('weight_percent', 6, 3);
            $table->decimal('weighted_score', 8, 4)->nullable();
            $table->text('reviewer_comments')->nullable();
            $table->enum('status', ['draft', 'submitted', 'reviewed', 'approved'])->default('draft');
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'performance_cycle_id', 'kpi_template_id'], 'employee_kpi_cycle_template_unique');
            $table->index(['performance_cycle_id', 'employee_id', 'status'], 'employee_kpi_cycle_status_index');
        });
        DB::statement('ALTER TABLE employee_kpi_records ADD CONSTRAINT employee_kpi_score_range_check CHECK (weight_percent >= 0 AND weight_percent <= 100 AND (achievement_score IS NULL OR (achievement_score >= 0 AND achievement_score <= 100)) AND (weighted_score IS NULL OR weighted_score >= 0))');

        Schema::create('performance_reviews', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('performance_cycle_id')->constrained('performance_cycles')->restrictOnDelete();
            $table->foreignId('reviewer_employee_id')->constrained('employees')->restrictOnDelete();
            $table->decimal('weighted_kpi_score', 7, 3)->nullable();
            $table->decimal('manager_evaluation_score', 7, 3)->nullable();
            $table->decimal('project_performance_score', 7, 3)->nullable();
            $table->decimal('attendance_score', 7, 3)->nullable();
            $table->decimal('tcr_compliance_score', 7, 3)->nullable();
            $table->decimal('quality_score', 7, 3)->nullable();
            $table->decimal('behavioural_score', 7, 3)->nullable();
            $table->decimal('final_score', 7, 3)->nullable();
            $table->json('score_component_weights')->nullable();
            $table->text('reviewer_comments')->nullable();
            $table->enum('status', ['draft', 'submitted', 'pending_approval', 'approved', 'rejected', 'finalized'])->default('draft');
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'performance_cycle_id'], 'employee_performance_cycle_unique');
            $table->unique(['id', 'employee_id'], 'performance_review_employee_identity');
            $table->index(['reviewer_employee_id', 'status', 'reviewed_at_utc'], 'performance_reviewer_queue_index');
        });
        DB::statement('ALTER TABLE performance_reviews ADD CONSTRAINT performance_review_not_self_check CHECK (employee_id <> reviewer_employee_id)');
        DB::statement('ALTER TABLE performance_reviews ADD CONSTRAINT performance_review_score_range_check CHECK ((weighted_kpi_score IS NULL OR (weighted_kpi_score >= 0 AND weighted_kpi_score <= 100)) AND (manager_evaluation_score IS NULL OR (manager_evaluation_score >= 0 AND manager_evaluation_score <= 100)) AND (project_performance_score IS NULL OR (project_performance_score >= 0 AND project_performance_score <= 100)) AND (attendance_score IS NULL OR (attendance_score >= 0 AND attendance_score <= 100)) AND (tcr_compliance_score IS NULL OR (tcr_compliance_score >= 0 AND tcr_compliance_score <= 100)) AND (quality_score IS NULL OR (quality_score >= 0 AND quality_score <= 100)) AND (behavioural_score IS NULL OR (behavioural_score >= 0 AND behavioural_score <= 100)) AND (final_score IS NULL OR (final_score >= 0 AND final_score <= 100)) )');

        Schema::create('employee_action_plans', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('supporting_document_id')->nullable()->constrained('employee_documents')->restrictOnDelete();
            $table->enum('plan_type', ['pip', 'dap', 'cap', 'tap']);
            $table->date('issued_on');
            $table->text('description');
            $table->dateTime('acknowledged_at_utc', 6)->nullable();
            $table->date('review_on')->nullable();
            $table->enum('status', ['issued', 'acknowledged', 'in_progress', 'under_review', 'closed', 'cancelled'])->default('issued');
            $table->text('closure_remarks')->nullable();
            $table->dateTime('closed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['employee_id', 'plan_type', 'status'], 'employee_action_plan_status_index');
            $table->index(['status', 'review_on'], 'employee_action_plan_review_index');
        });
        DB::statement('ALTER TABLE employee_action_plans ADD CONSTRAINT employee_action_plan_review_date_check CHECK (review_on IS NULL OR review_on >= issued_on)');

        Schema::create('appraisal_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('performance_review_id');
            $table->foreignId('proposed_designation_id')->nullable()->constrained('designations')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('change_type', ['appraisal', 'promotion', 'salary_revision', 'combined']);
            $table->decimal('proposed_increase_percent', 7, 3)->nullable();
            $table->date('effective_on')->nullable();
            $table->enum('status', ['draft', 'pending_approval', 'approved', 'rejected', 'withdrawn'])->default('draft');
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique('performance_review_id', 'appraisal_review_unique');
            $table->foreign(['performance_review_id', 'employee_id'], 'appraisal_review_employee_fk')->references(['id', 'employee_id'])->on('performance_reviews')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'effective_on'], 'appraisal_employee_status_index');
        });
        DB::statement('ALTER TABLE appraisal_records ADD CONSTRAINT appraisal_increase_nonnegative_check CHECK (proposed_increase_percent IS NULL OR proposed_increase_percent >= 0)');

        Schema::create('incentive_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('projects')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('supporting_document_id')->nullable()->constrained('employee_documents')->restrictOnDelete();
            $table->decimal('requested_amount', 14, 2);
            $table->char('currency', 3)->default('INR');
            $table->string('achievement', 500);
            $table->text('justification');
            $table->json('performance_metrics')->nullable();
            $table->enum('status', ['submitted', 'hr_review', 'pending_authorized_approval', 'approved', 'rejected', 'withdrawn'])->default('submitted');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps(6);
            $table->index(['employee_id', 'status', 'created_at'], 'incentive_employee_status_index');
            $table->index(['project_id', 'status'], 'incentive_project_status_index');
            $table->index(['status', 'created_at'], 'incentive_review_queue_index');
        });
        DB::statement('ALTER TABLE incentive_requests ADD CONSTRAINT incentive_request_amount_check CHECK (requested_amount > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('incentive_requests');
        Schema::dropIfExists('appraisal_records');
        Schema::dropIfExists('employee_action_plans');
        Schema::dropIfExists('performance_reviews');
        Schema::dropIfExists('employee_kpi_records');
        Schema::dropIfExists('performance_cycles');
        Schema::dropIfExists('kpi_templates');
    }
};
