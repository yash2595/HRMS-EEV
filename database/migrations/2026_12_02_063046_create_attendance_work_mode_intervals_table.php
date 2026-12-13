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
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->foreignId('started_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('mode', ['SYSTEM_WORK', 'NON_SYSTEM_WORK']);
            $table->string('non_system_category', 64)->nullable();
            $table->string('description', 500)->nullable();
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->enum('ended_reason', ['switched', 'break_started', 'session_ended', 'logout', 'access_revoked', 'account_inactive'])->nullable();
            $table->unsignedBigInteger('active_attendance_session_id')->nullable()->storedAs('CASE WHEN ended_at_utc IS NULL THEN attendance_session_id ELSE NULL END');
            $table->timestamps(6);
            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'work_mode_attendance_identity_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->unique('active_attendance_session_id', 'work_mode_one_active_session_unique');
            $table->index(['attendance_session_id', 'started_at_utc'], 'work_mode_session_timeline_index');
            $table->index(['employee_id', 'started_at_utc'], 'work_mode_employee_timeline_index');
            $table->index(['attendance_day_id', 'started_at_utc'], 'work_mode_day_timeline_index');
        });
        DB::statement("ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_details_check CHECK ((mode = 'SYSTEM_WORK' AND non_system_category IS NULL AND description IS NULL) OR (mode = 'NON_SYSTEM_WORK' AND non_system_category IS NOT NULL AND CHAR_LENGTH(TRIM(non_system_category)) > 0 AND description IS NOT NULL AND CHAR_LENGTH(TRIM(description)) > 0))");
        DB::statement('ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_end_state_check CHECK ((ended_at_utc IS NULL AND ended_by_user_id IS NULL AND ended_reason IS NULL) OR (ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_by_user_id IS NOT NULL AND ended_reason IS NOT NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_work_mode_intervals');
    }
};
