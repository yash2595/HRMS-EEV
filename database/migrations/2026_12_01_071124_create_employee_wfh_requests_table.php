<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_wfh_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->enum('period_type', ['full_day', 'partial_day', 'multi_day']);
            $table->text('reason');
            $table->string('work_timezone', 64);
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled', 'revoked'])->default('pending');
            $table->dateTime('requested_at_utc', 6);
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at_utc', 6)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps(6);

            $table->foreign(['employee_id', 'requested_by_user_id'], 'employee_wfh_request_identity_fk')
                ->references(['id', 'user_id'])->on('employees')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'starts_at_utc', 'ends_at_utc'], 'employee_wfh_overlap_index');
            $table->index(['employee_id', 'requested_at_utc'], 'employee_wfh_history_index');
            $table->index(['status', 'starts_at_utc', 'ends_at_utc'], 'employee_wfh_status_window_index');
            $table->index(['decided_by_user_id', 'decided_at_utc'], 'employee_wfh_decision_actor_index');
        });

        DB::statement('ALTER TABLE employee_wfh_requests ADD CONSTRAINT employee_wfh_period_check CHECK (ends_at_utc > starts_at_utc)');
        DB::statement('ALTER TABLE employee_wfh_requests ADD CONSTRAINT employee_wfh_reason_check CHECK (CHAR_LENGTH(TRIM(reason)) > 0 AND CHAR_LENGTH(TRIM(work_timezone)) > 0)');
        DB::statement("ALTER TABLE employee_wfh_requests ADD CONSTRAINT employee_wfh_state_check CHECK (((status = 'pending') AND decided_by_user_id IS NULL AND decided_at_utc IS NULL AND cancelled_by_user_id IS NULL AND cancelled_at_utc IS NULL AND revoked_by_user_id IS NULL AND revoked_at_utc IS NULL) OR ((status IN ('approved','rejected')) AND decided_by_user_id IS NOT NULL AND decided_at_utc IS NOT NULL AND cancelled_by_user_id IS NULL AND cancelled_at_utc IS NULL AND revoked_by_user_id IS NULL AND revoked_at_utc IS NULL) OR ((status = 'cancelled') AND decided_by_user_id IS NULL AND decided_at_utc IS NULL AND cancelled_by_user_id IS NOT NULL AND cancelled_at_utc IS NOT NULL AND revoked_by_user_id IS NULL AND revoked_at_utc IS NULL) OR ((status = 'revoked') AND decided_by_user_id IS NOT NULL AND decided_at_utc IS NOT NULL AND cancelled_by_user_id IS NULL AND cancelled_at_utc IS NULL AND revoked_by_user_id IS NOT NULL AND revoked_at_utc IS NOT NULL))");
        DB::statement("ALTER TABLE employee_wfh_requests ADD CONSTRAINT employee_wfh_rejection_reason_check CHECK (status <> 'rejected' OR (decision_reason IS NOT NULL AND CHAR_LENGTH(TRIM(decision_reason)) > 0))");
        DB::statement("ALTER TABLE employee_wfh_requests ADD CONSTRAINT employee_wfh_terminal_reason_check CHECK ((status <> 'revoked' OR (revocation_reason IS NOT NULL AND CHAR_LENGTH(TRIM(revocation_reason)) > 0)) AND (status <> 'cancelled' OR cancellation_reason IS NULL OR CHAR_LENGTH(TRIM(cancellation_reason)) > 0))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_wfh_requests');
    }
};
