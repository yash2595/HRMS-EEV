<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TCR monthly flow (Yash spec 2026-12-14): daily logout reports stay in the
 * employee's own account all month; at month end the employee submits the
 * compiled month to TL + Manager + Admin and the month locks. Corrections
 * after submission go through a TL-approved correction request.
 *
 * Idempotent / safe on live data: every create/add is guarded, nothing is
 * altered destructively. `tcr_entries.work_task_id` is a plain indexed
 * nullable column with NO foreign key — the work_tasks table belongs to the
 * task-assignment build and may land before or after this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tcr_monthly_submissions')) {
            Schema::create('tcr_monthly_submissions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->char('month', 7); // yyyy-mm, employee-local month
                $table->enum('status', ['draft', 'submitted', 'locked'])->default('draft');
                $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->dateTime('submitted_at_utc', 6)->nullable();
                $table->date('deadline_date')->nullable();
                $table->unsignedInteger('total_minutes')->default(0);
                $table->unsignedInteger('tracked_minutes')->default(0);
                $table->boolean('mismatch')->default(false);
                $table->timestamps(6);
                $table->unique(['employee_id', 'month'], 'tcr_monthly_employee_month_unique');
                $table->index(['status', 'month'], 'tcr_monthly_status_month_index');
            });
        }

        if (! Schema::hasTable('tcr_correction_requests')) {
            Schema::create('tcr_correction_requests', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tcr_monthly_submission_id')->constrained('tcr_monthly_submissions')->restrictOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->char('month', 7);
                $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->json('changes');
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
                $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('decision_reason')->nullable();
                $table->dateTime('decided_at_utc', 6)->nullable();
                $table->timestamps(6);
                $table->index(['employee_id', 'month', 'status'], 'tcr_correction_employee_month_index');
                $table->index(['status', 'created_at'], 'tcr_correction_status_created_index');
            });
        }

        if (Schema::hasTable('tcr_entries') && ! Schema::hasColumn('tcr_entries', 'work_task_id')) {
            Schema::table('tcr_entries', function (Blueprint $table): void {
                // No FK constraint by design (see class docblock).
                $table->unsignedBigInteger('work_task_id')->nullable()->index('tcr_entry_work_task_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tcr_correction_requests');
        Schema::dropIfExists('tcr_monthly_submissions');
        if (Schema::hasTable('tcr_entries') && Schema::hasColumn('tcr_entries', 'work_task_id')) {
            Schema::table('tcr_entries', function (Blueprint $table): void {
                $table->dropIndex('tcr_entry_work_task_index');
                $table->dropColumn('work_task_id');
            });
        }
    }
};
