<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_workflows', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('workflow_code', 64);
            $table->unsignedSmallInteger('version');
            $table->string('request_type', 64);
            $table->string('name', 190);
            $table->json('conditions')->nullable();
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->dateTime('effective_from_utc', 6)->nullable();
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['workflow_code', 'version'], 'approval_workflow_version_unique');
            $table->unique(['id', 'request_type'], 'approval_workflow_request_identity');
            $table->index(['request_type', 'status'], 'approval_workflow_request_status_index');
        });
        DB::statement('ALTER TABLE approval_workflows ADD CONSTRAINT approval_workflow_version_check CHECK (version > 0)');
        DB::statement('ALTER TABLE approval_workflows ADD CONSTRAINT approval_workflow_period_check CHECK (effective_to_utc IS NULL OR effective_from_utc IS NULL OR effective_to_utc > effective_from_utc)');

        Schema::create('approval_workflow_steps', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('approval_workflow_id')->constrained('approval_workflows')->restrictOnDelete();
            $table->unsignedSmallInteger('step_number');
            $table->string('step_name', 120);
            $table->enum('approver_type', ['role', 'user', 'reporting_manager', 'department_manager']);
            $table->foreignId('role_id')->nullable()->constrained('roles')->restrictOnDelete();
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('approval_mode', ['any_one', 'all', 'quorum'])->default('any_one');
            $table->unsignedSmallInteger('required_approvals')->default(1);
            $table->json('approver_config')->nullable();
            $table->timestamps(6);
            $table->unique(['approval_workflow_id', 'step_number'], 'approval_workflow_step_number_unique');
            $table->unique(['approval_workflow_id', 'step_number', 'id'], 'approval_workflow_step_identity');
            $table->index(['approver_type', 'role_id', 'approver_user_id'], 'approval_workflow_step_approver_index');
        });
        DB::statement("ALTER TABLE approval_workflow_steps ADD CONSTRAINT approval_workflow_step_approver_check CHECK (((approver_type = 'role') AND role_id IS NOT NULL AND approver_user_id IS NULL) OR ((approver_type = 'user') AND role_id IS NULL AND approver_user_id IS NOT NULL) OR (approver_type IN ('reporting_manager','department_manager') AND role_id IS NULL AND approver_user_id IS NULL))");
        DB::statement("ALTER TABLE approval_workflow_steps ADD CONSTRAINT approval_workflow_step_quorum_check CHECK (step_number > 0 AND required_approvals > 0 AND (approval_mode = 'quorum' OR required_approvals = 1))");

        Schema::table('approval_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('approval_workflow_id')->nullable();
            $table->unsignedBigInteger('approval_workflow_step_id')->nullable();
            $table->index(['approval_workflow_id', 'approval_workflow_step_id'], 'approval_record_workflow_step_index');
            $table->foreign(['approval_workflow_id', 'request_type'], 'approval_record_workflow_request_fk')
                ->references(['id', 'request_type'])->on('approval_workflows')->restrictOnDelete();
            $table->foreign(['approval_workflow_id', 'step_number', 'approval_workflow_step_id'], 'approval_record_workflow_step_fk')
                ->references(['approval_workflow_id', 'step_number', 'id'])->on('approval_workflow_steps')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE approval_records ADD CONSTRAINT approval_record_workflow_pair_check CHECK ((approval_workflow_id IS NULL AND approval_workflow_step_id IS NULL) OR (approval_workflow_id IS NOT NULL AND approval_workflow_step_id IS NOT NULL))');

        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('approval_record_id')->constrained('approval_records')->restrictOnDelete();
            $table->unsignedInteger('event_number');
            $table->foreignId('acted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('event_type', ['created', 'assigned', 'approved', 'rejected', 'clarification_requested', 'delegated', 'cancelled', 'reopened', 'commented']);
            $table->enum('from_decision', ['pending', 'approved', 'rejected', 'clarification_requested', 'delegated', 'cancelled'])->nullable();
            $table->enum('to_decision', ['pending', 'approved', 'rejected', 'clarification_requested', 'delegated', 'cancelled']);
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('occurred_at_utc', 6);
            $table->timestamp('created_at', 6)->nullable();
            $table->unique(['approval_record_id', 'event_number'], 'approval_record_history_sequence_unique');
            $table->index(['acted_by_user_id', 'occurred_at_utc'], 'approval_history_actor_timeline_index');
            $table->index(['to_decision', 'occurred_at_utc'], 'approval_history_decision_timeline_index');
        });
        DB::statement('ALTER TABLE approval_record_history ADD CONSTRAINT approval_record_history_sequence_check CHECK (event_number > 0)');
        DB::statement("ALTER TABLE approval_record_history ADD CONSTRAINT approval_record_history_reason_check CHECK (event_type NOT IN ('rejected','clarification_requested') OR (reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0))");
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_record_history');
        DB::statement('ALTER TABLE approval_records DROP CHECK approval_record_workflow_pair_check');
        Schema::table('approval_records', function (Blueprint $table): void {
            $table->dropForeign('approval_record_workflow_step_fk');
            $table->dropForeign('approval_record_workflow_request_fk');
            $table->dropIndex('approval_record_workflow_step_index');
            $table->dropColumn(['approval_workflow_id', 'approval_workflow_step_id']);
        });
        Schema::dropIfExists('approval_workflow_steps');
        Schema::dropIfExists('approval_workflows');
    }
};
