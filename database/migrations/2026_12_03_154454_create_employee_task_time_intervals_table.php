<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_task_assignments', function (Blueprint $table): void {
            $table->unique(
                ['id', 'project_task_id', 'employee_id'],
                'task_assignment_timer_identity_unique',
            );
        });

        Schema::create('employee_task_time_intervals', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('project_task_id');
            $table->unsignedBigInteger('project_task_assignment_id');
            $table->unsignedBigInteger('attendance_day_id')->nullable();
            $table->unsignedBigInteger('attendance_session_id')->nullable();
            $table->unsignedBigInteger('official_duty_request_id')->nullable();
            $table->unsignedBigInteger('system_access_session_id');
            $table->unsignedBigInteger('desktop_device_id')->nullable();
            $table->unsignedBigInteger('started_by_user_id');
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('source', ['browser', 'desktop']);
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6)->nullable();
            $table->enum('end_reason', [
                'paused', 'switched', 'stopped', 'break_started', 'session_ended',
                'authorization_revoked', 'account_inactive', 'assignment_ended',
                'task_closed', 'project_closed', 'membership_ended', 'device_revoked',
                'access_session_ended', 'attendance_session_ended', 'official_duty_ended',
                'wfh_revoked',
            ])->nullable();
            $table->char('started_event_id', 36);
            $table->char('started_event_hash', 64);
            $table->char('ended_event_id', 36)->nullable();
            $table->char('ended_event_hash', 64)->nullable();
            $table->unsignedBigInteger('open_employee_id')->nullable()->storedAs(
                'CASE WHEN ended_at_utc IS NULL THEN employee_id ELSE NULL END',
            );
            $table->timestamps(6);

            $table->foreign('employee_id', 'task_time_employee_fk')
                ->references('id')->on('employees')->restrictOnDelete();
            $table->foreign(['project_task_id', 'project_id'], 'task_time_task_project_fk')
                ->references(['id', 'project_id'])->on('project_tasks')->restrictOnDelete();
            $table->foreign(
                ['project_task_assignment_id', 'project_task_id', 'employee_id'],
                'task_time_assignment_employee_fk',
            )->references(['id', 'project_task_id', 'employee_id'])
                ->on('project_task_assignments')->restrictOnDelete();
            $table->foreign(
                ['attendance_session_id', 'attendance_day_id', 'employee_id'],
                'task_time_attendance_identity_fk',
            )->references(['id', 'attendance_day_id', 'employee_id'])
                ->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['system_access_session_id', 'employee_id'], 'task_time_access_identity_fk')
                ->references(['id', 'employee_id'])->on('system_access_sessions')->restrictOnDelete();
            $table->foreign(['official_duty_request_id', 'employee_id'], 'task_time_duty_identity_fk')
                ->references(['id', 'employee_id'])->on('official_duty_requests')->restrictOnDelete();
            $table->foreign(['desktop_device_id', 'employee_id'], 'task_time_device_identity_fk')
                ->references(['id', 'employee_id'])->on('desktop_devices')->restrictOnDelete();
            $table->foreign(['employee_id', 'started_by_user_id'], 'task_time_start_actor_fk')
                ->references(['id', 'user_id'])->on('employees')->restrictOnDelete();
            $table->unique('open_employee_id', 'task_time_one_open_employee_unique');
            $table->unique(['employee_id', 'started_event_id'], 'task_time_start_event_unique');
            $table->unique(['employee_id', 'ended_event_id'], 'task_time_end_event_unique');
            $table->index(['employee_id', 'started_at_utc', 'ended_at_utc'], 'task_time_employee_range_index');
            $table->index(['project_id', 'started_at_utc'], 'task_time_project_start_index');
            $table->index(['project_task_id', 'started_at_utc'], 'task_time_task_start_index');
            $table->index(['project_task_assignment_id', 'started_at_utc'], 'task_time_assignment_start_index');
            $table->index(['attendance_day_id', 'employee_id', 'started_at_utc'], 'task_time_day_employee_index');
            $table->index(['system_access_session_id', 'employee_id'], 'task_time_access_session_index');
            $table->index(['official_duty_request_id', 'employee_id'], 'task_time_duty_request_index');
            $table->index(['desktop_device_id', 'employee_id', 'started_at_utc'], 'task_time_device_history_index');
        });

        DB::statement('ALTER TABLE employee_task_time_intervals ADD CONSTRAINT task_time_period_check CHECK (ended_at_utc IS NULL OR ended_at_utc > started_at_utc)');
        DB::statement(<<<'SQL'
            ALTER TABLE employee_task_time_intervals
            ADD CONSTRAINT task_time_end_state_check CHECK (
                (ended_at_utc IS NULL AND end_reason IS NULL AND ended_by_user_id IS NULL
                    AND ended_event_id IS NULL AND ended_event_hash IS NULL)
                OR (ended_at_utc IS NOT NULL AND end_reason IS NOT NULL
                    AND ended_event_id IS NOT NULL AND ended_event_hash IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE employee_task_time_intervals
            ADD CONSTRAINT task_time_context_check CHECK (
                ((attendance_day_id IS NULL AND attendance_session_id IS NULL)
                    OR (attendance_day_id IS NOT NULL AND attendance_session_id IS NOT NULL))
                AND (attendance_session_id IS NOT NULL OR official_duty_request_id IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE employee_task_time_intervals
            ADD CONSTRAINT task_time_source_device_check CHECK (
                (source = 'browser' AND desktop_device_id IS NULL)
                OR (source = 'desktop' AND desktop_device_id IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE employee_task_time_intervals
            ADD CONSTRAINT task_time_user_end_check CHECK (
                end_reason NOT IN ('paused', 'switched', 'stopped', 'break_started')
                OR ended_by_user_id IS NOT NULL
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_task_time_intervals');

        Schema::table('project_task_assignments', function (Blueprint $table): void {
            $table->dropUnique('task_assignment_timer_identity_unique');
        });
    }
};
