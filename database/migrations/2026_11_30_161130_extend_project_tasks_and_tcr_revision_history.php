<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_task_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_task_id')->constrained('project_tasks')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->enum('status', ['active', 'ended', 'cancelled'])->default('active');
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN status = 'active' AND employee_id IS NOT NULL THEN employee_id ELSE NULL END");
            $table->unsignedBigInteger('active_team_id')->nullable()->storedAs("CASE WHEN status = 'active' AND team_id IS NOT NULL THEN team_id ELSE NULL END");
            $table->timestamps(6);
            $table->unique(['project_task_id', 'active_employee_id'], 'task_active_employee_assignment_unique');
            $table->unique(['project_task_id', 'active_team_id'], 'task_active_team_assignment_unique');
            $table->index(['employee_id', 'status', 'effective_from_utc'], 'task_assignment_employee_period_index');
            $table->index(['team_id', 'status', 'effective_from_utc'], 'task_assignment_team_period_index');
        });
        DB::statement('ALTER TABLE project_task_assignments ADD CONSTRAINT task_assignment_target_check CHECK ((employee_id IS NOT NULL AND team_id IS NULL) OR (employee_id IS NULL AND team_id IS NOT NULL))');
        DB::statement('ALTER TABLE project_task_assignments ADD CONSTRAINT task_assignment_period_check CHECK (effective_to_utc IS NULL OR effective_to_utc > effective_from_utc)');

        Schema::create('project_task_comments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_task_id')->constrained('project_tasks')->restrictOnDelete();
            $table->foreignId('author_user_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->dateTime('edited_at_utc', 6)->nullable();
            $table->softDeletes('deleted_at', 6);
            $table->timestamps(6);
            $table->index(['project_task_id', 'created_at'], 'task_comment_timeline_index');
        });

        Schema::create('project_task_attachments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_task_id')->constrained('project_tasks')->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('storage_disk', 32);
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('file_size_bytes');
            $table->char('file_sha256', 64)->nullable();
            $table->enum('status', ['pending', 'available', 'quarantined', 'removed'])->default('pending');
            $table->timestamps(6);
            $table->unique(['storage_disk', 'storage_key'], 'task_attachment_storage_identity_unique');
            $table->index(['project_task_id', 'status'], 'task_attachment_status_index');
        });
        DB::statement('ALTER TABLE project_task_attachments ADD CONSTRAINT task_attachment_size_check CHECK (file_size_bytes > 0)');

        Schema::create('project_task_status_history', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_task_id')->constrained('project_tasks')->restrictOnDelete();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('from_status', ['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold', 'delayed', 'cancelled'])->nullable();
            $table->enum('to_status', ['not_started', 'in_progress', 'pending_review', 'completed', 'on_hold', 'delayed', 'cancelled']);
            $table->text('reason')->nullable();
            $table->dateTime('changed_at_utc', 6);
            $table->timestamp('created_at', 6)->nullable();
            $table->index(['project_task_id', 'changed_at_utc'], 'task_status_history_timeline_index');
            $table->index(['to_status', 'changed_at_utc'], 'task_status_history_status_index');
        });

        Schema::table('daily_tcr_reports', function (Blueprint $table): void {
            $table->dropUnique('tcr_employee_work_date_unique');
            $table->unsignedBigInteger('supersedes_report_id')->nullable();
            $table->unsignedSmallInteger('supersedes_version')->nullable();
            $table->text('revision_reason')->nullable();
            $table->unique(['employee_id', 'work_date', 'version'], 'tcr_employee_date_version_unique');
            $table->unique(['id', 'employee_id', 'work_date', 'version'], 'tcr_revision_identity_unique');
            $table->unique('supersedes_report_id', 'tcr_report_successor_unique');
            $table->foreign(['supersedes_report_id', 'employee_id', 'work_date', 'supersedes_version'], 'tcr_revision_parent_fk')
                ->references(['id', 'employee_id', 'work_date', 'version'])->on('daily_tcr_reports')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE daily_tcr_reports ADD CONSTRAINT tcr_revision_link_check CHECK ((supersedes_report_id IS NULL AND supersedes_version IS NULL) OR (supersedes_report_id IS NOT NULL AND supersedes_version IS NOT NULL AND version = supersedes_version + 1 AND revision_reason IS NOT NULL AND CHAR_LENGTH(TRIM(revision_reason)) > 0))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE daily_tcr_reports DROP CHECK tcr_revision_link_check');
        Schema::table('daily_tcr_reports', function (Blueprint $table): void {
            $table->dropForeign('tcr_revision_parent_fk');
            $table->dropUnique('tcr_report_successor_unique');
            $table->dropUnique('tcr_revision_identity_unique');
            $table->dropUnique('tcr_employee_date_version_unique');
            $table->dropColumn(['supersedes_report_id', 'supersedes_version', 'revision_reason']);
            $table->unique(['employee_id', 'work_date'], 'tcr_employee_work_date_unique');
        });
        Schema::dropIfExists('project_task_status_history');
        Schema::dropIfExists('project_task_attachments');
        Schema::dropIfExists('project_task_comments');
        Schema::dropIfExists('project_task_assignments');
    }
};
