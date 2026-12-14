<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asana-style anyone-to-anyone task assignment + deadline extension
 * (Yash spec 2026-12-14).
 *
 * work_tasks: a task any employee can assign to any other employee,
 * independent of projects (optional project link). Decline rules and
 * hierarchy visibility are enforced in WorkTaskService from
 * reporting_relationships / team_lead_assignments at request time;
 * can_decline is snapshotted at assignment (and refreshed on
 * reassign) so a later hierarchy change cannot silently flip the
 * rule the assignee was shown.
 *
 * deadline_extension_requests: ONE polymorphic table for every
 * deadline-extension case — work_tasks, project_tasks and projects —
 * so the employee -> TL -> assigner (Director) routing, history
 * preservation and decision flow are identical everywhere.
 * subject_type is a short string ('work_task' | 'project_task' |
 * 'project'), not a class name, so it stays stable across refactors.
 * original_due_date is captured at request time and never rewritten;
 * approving updates the subject's current due date only.
 *
 * Idempotent (hasTable guards) and additive only: no existing table
 * is altered, so live data is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('work_tasks')) {
            Schema::create('work_tasks', function (Blueprint $table): void {
                $table->id();
                $table->string('title', 190);
                $table->text('description')->nullable();
                $table->foreignId('assigner_employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('assignee_employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
                $table->date('due_date');
                $table->date('original_due_date');
                $table->string('priority', 16)->default('medium');
                $table->string('status', 24)->default('not_started');
                $table->unsignedTinyInteger('progress_percent')->default(0);
                $table->boolean('can_decline')->default(true);
                $table->text('decline_reason')->nullable();
                $table->dateTime('declined_at_utc', 6)->nullable();
                $table->dateTime('completed_at_utc', 6)->nullable();
                $table->timestamps(6);

                $table->index(['assignee_employee_id', 'status', 'due_date'], 'work_tasks_assignee_status_due_index');
                $table->index(['assigner_employee_id', 'status', 'due_date'], 'work_tasks_assigner_status_due_index');
                $table->index(['project_id', 'status'], 'work_tasks_project_status_index');
            });
        }

        if (! Schema::hasTable('work_task_comments')) {
            Schema::create('work_task_comments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('work_task_id')->constrained('work_tasks')->cascadeOnDelete();
                $table->foreignId('author_employee_id')->constrained('employees')->restrictOnDelete();
                $table->text('body');
                $table->timestamps(6);

                $table->index(['work_task_id', 'id'], 'work_task_comments_task_index');
            });
        }

        if (! Schema::hasTable('deadline_extension_requests')) {
            Schema::create('deadline_extension_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('subject_type', 24);
                $table->unsignedBigInteger('subject_id');
                $table->foreignId('requested_by_employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('decider_employee_id')->constrained('employees')->restrictOnDelete();
                // Director case: the assignee's TL who must forward first.
                $table->foreignId('forwarding_tl_employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->string('status', 32)->default('pending_decision');
                $table->date('original_due_date');
                $table->date('proposed_due_date');
                $table->unsignedTinyInteger('progress_percent')->default(0);
                $table->text('reason');
                $table->boolean('tl_support')->nullable();
                $table->text('tl_note')->nullable();
                $table->dateTime('tl_forwarded_at_utc', 6)->nullable();
                $table->text('decision_reason')->nullable();
                $table->foreignId('decided_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
                $table->dateTime('decided_at_utc', 6)->nullable();
                $table->timestamps(6);

                $table->index(['subject_type', 'subject_id', 'id'], 'deadline_extensions_subject_index');
                $table->index(['decider_employee_id', 'status'], 'deadline_extensions_decider_status_index');
                $table->index(['forwarding_tl_employee_id', 'status'], 'deadline_extensions_tl_status_index');
                $table->index(['requested_by_employee_id', 'status'], 'deadline_extensions_requester_status_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deadline_extension_requests');
        Schema::dropIfExists('work_task_comments');
        Schema::dropIfExists('work_tasks');
    }
};
