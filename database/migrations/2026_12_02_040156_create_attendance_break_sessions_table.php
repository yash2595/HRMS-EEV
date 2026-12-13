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
        Schema::create('attendance_break_sessions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('employee_id');
            $table->foreignId('started_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('break_type', ['scheduled', 'unscheduled'])->default('scheduled');
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->enum('status', ['active', 'ended', 'void'])->default('active');
            $table->timestamps(6);

            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'attendance_break_session_identity_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->index(['attendance_session_id', 'status', 'started_at_utc'], 'attendance_break_session_status_index');
            $table->index(['employee_id', 'started_at_utc'], 'attendance_break_employee_time_index');
            $table->index(['attendance_day_id', 'status'], 'attendance_break_day_status_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE attendance_break_sessions
            ADD CONSTRAINT attendance_break_state_check CHECK (
                (status = 'active' AND ended_at_utc IS NULL AND ended_by_user_id IS NULL)
                OR (status IN ('ended', 'void') AND ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_by_user_id IS NOT NULL)
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_break_sessions');
    }
};
