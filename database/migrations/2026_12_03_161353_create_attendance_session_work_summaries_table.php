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
        Schema::create('attendance_session_work_summaries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->enum('status', ['draft', 'submitted'])->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->text('completed_work')->nullable();
            $table->text('pending_work')->nullable();
            $table->text('progress_outcome')->nullable();
            $table->text('challenges')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedSmallInteger('regular_minutes')->default(0);
            $table->unsignedSmallInteger('after_hours_minutes')->default(0);
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->timestamps(6);

            $table->unique('attendance_session_id', 'session_work_summary_session_unique');
            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'session_work_summary_identity_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'attendance_day_id'], 'session_work_summary_employee_status_index');
            $table->index(['attendance_day_id', 'status'], 'session_work_summary_day_status_index');
        });
        DB::statement("ALTER TABLE attendance_session_work_summaries ADD CONSTRAINT session_work_summary_state_check CHECK ((status = 'draft' AND submitted_at_utc IS NULL AND submitted_by_user_id IS NULL) OR (status = 'submitted' AND submitted_at_utc IS NOT NULL AND submitted_by_user_id IS NOT NULL AND completed_work IS NOT NULL AND CHAR_LENGTH(TRIM(completed_work)) >= 3))");
        DB::statement('ALTER TABLE attendance_session_work_summaries ADD CONSTRAINT session_work_summary_minutes_check CHECK (regular_minutes + after_hours_minutes <= 1440 AND version >= 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_session_work_summaries');
    }
};
