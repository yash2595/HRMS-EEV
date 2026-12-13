<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('attendance_correction_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('boundary', ['check_in', 'check_out']);
            $table->enum('action', ['add', 'change', 'remove']);
            $table->dateTime('original_at_utc', 6)->nullable();
            $table->dateTime('proposed_at_utc', 6)->nullable();
            $table->string('reason', 1000);
            $table->enum('status', ['pending', 'approved', 'rejected', 'withdrawn'])->default('pending');
            $table->dateTime('reviewed_at', 6)->nullable();
            $table->string('resolution_note', 1000)->nullable();
            $table->timestamps(6);

            $table->foreign(['attendance_day_id', 'employee_id'], 'attendance_correction_day_employee_fk')
                ->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'attendance_correction_session_identity_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'created_at'], 'attendance_correction_employee_status_index');
            $table->index(['attendance_day_id', 'created_at'], 'attendance_correction_day_created_index');
            $table->index(['requested_by_user_id', 'created_at'], 'attendance_correction_requester_index');
            $table->index(['reviewed_by_user_id', 'reviewed_at'], 'attendance_correction_reviewer_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE attendance_correction_requests
            ADD CONSTRAINT attendance_correction_action_values_check CHECK (
                (action = 'add' AND original_at_utc IS NULL AND proposed_at_utc IS NOT NULL)
                OR (action = 'change' AND original_at_utc IS NOT NULL AND proposed_at_utc IS NOT NULL AND original_at_utc <> proposed_at_utc)
                OR (action = 'remove' AND original_at_utc IS NOT NULL AND proposed_at_utc IS NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_correction_requests
            ADD CONSTRAINT attendance_correction_session_target_check CHECK (action = 'add' OR attendance_session_id IS NOT NULL)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_correction_requests
            ADD CONSTRAINT attendance_correction_review_state_check CHECK (
                (status IN ('approved', 'rejected') AND reviewed_by_user_id IS NOT NULL AND reviewed_at IS NOT NULL)
                OR (status NOT IN ('approved', 'rejected') AND reviewed_by_user_id IS NULL AND reviewed_at IS NULL)
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_correction_requests');
    }
};
