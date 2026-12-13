<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_events', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('event_type', ['custom', 'meeting']);
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->string('timezone', 64);
            $table->boolean('all_day')->default(false);
            $table->boolean('is_private')->default(false);
            $table->enum('status', ['scheduled', 'completed', 'cancelled'])->default('scheduled');
            $table->timestamps(6);
            $table->index(['starts_at_utc', 'status'], 'calendar_event_start_status_index');
            $table->index(['ends_at_utc', 'status'], 'calendar_event_end_status_index');
        });
        DB::statement('ALTER TABLE calendar_events ADD CONSTRAINT calendar_event_period_check CHECK (ends_at_utc > starts_at_utc)');
        DB::statement('ALTER TABLE calendar_events ADD CONSTRAINT calendar_event_timezone_check CHECK (CHAR_LENGTH(timezone) BETWEEN 1 AND 64)');

        Schema::create('calendar_event_audiences', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('calendar_event_id')->constrained('calendar_events')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->string('audience_key', 64)->storedAs("CASE WHEN employee_id IS NOT NULL THEN CONCAT('employee:', employee_id) WHEN team_id IS NOT NULL THEN CONCAT('team:', team_id) WHEN department_id IS NOT NULL THEN CONCAT('department:', department_id) ELSE CONCAT('office:', office_id) END");
            $table->timestamp('created_at', 6)->nullable();
            $table->unique(['calendar_event_id', 'audience_key'], 'calendar_event_audience_unique');
            $table->index(['employee_id', 'calendar_event_id'], 'calendar_audience_employee_index');
            $table->index(['team_id', 'calendar_event_id'], 'calendar_audience_team_index');
            $table->index(['department_id', 'calendar_event_id'], 'calendar_audience_department_index');
            $table->index(['office_id', 'calendar_event_id'], 'calendar_audience_office_index');
        });
        DB::statement('ALTER TABLE calendar_event_audiences ADD CONSTRAINT calendar_event_audience_scope_check CHECK ((employee_id IS NOT NULL) + (team_id IS NOT NULL) + (department_id IS NOT NULL) + (office_id IS NOT NULL) = 1)');

        Schema::create('meetings', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('calendar_event_id')->unique()->constrained('calendar_events')->restrictOnDelete();
            $table->foreignId('organizer_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('meeting_type', ['one_to_one', 'team', 'project', 'appraisal', 'other'])->default('other');
            $table->text('agenda')->nullable();
            $table->string('location', 255)->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'calendar_event_id'], 'meeting_event_identity_unique');
        });

        Schema::create('meeting_participants', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('meeting_id')->constrained('meetings')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('external_name', 190)->nullable();
            $table->string('external_email', 254)->nullable();
            $table->enum('participant_role', ['required', 'optional', 'presenter'])->default('required');
            $table->enum('response_status', ['invited', 'accepted', 'declined', 'attended', 'no_show'])->default('invited');
            $table->timestamps(6);
            $table->unique(['meeting_id', 'employee_id'], 'meeting_employee_participant_unique');
            $table->unique(['meeting_id', 'external_email'], 'meeting_external_participant_unique');
            $table->index(['meeting_id', 'response_status'], 'meeting_participant_response_index');
        });
        DB::statement('ALTER TABLE meeting_participants ADD CONSTRAINT meeting_participant_identity_check CHECK ((employee_id IS NOT NULL AND external_name IS NULL AND external_email IS NULL) OR (employee_id IS NULL AND external_name IS NOT NULL AND CHAR_LENGTH(TRIM(external_name)) > 0))');

        Schema::create('meeting_minutes', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('meeting_id')->constrained('meetings')->restrictOnDelete();
            $table->foreignId('authored_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->unsignedBigInteger('supersedes_minutes_id')->nullable();
            $table->unsignedSmallInteger('supersedes_version')->nullable();
            $table->longText('summary');
            $table->json('decisions')->nullable();
            $table->json('action_items')->nullable();
            $table->dateTime('finalized_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['meeting_id', 'version'], 'meeting_minutes_version_unique');
            $table->unique(['id', 'meeting_id', 'version'], 'meeting_minutes_identity_unique');
            $table->unique('supersedes_minutes_id', 'meeting_minutes_successor_unique');
            $table->foreign(['supersedes_minutes_id', 'meeting_id', 'supersedes_version'], 'meeting_minutes_revision_fk')
                ->references(['id', 'meeting_id', 'version'])->on('meeting_minutes')->restrictOnDelete();
            $table->index(['meeting_id', 'finalized_at_utc'], 'meeting_minutes_finalized_index');
        });
        DB::statement('ALTER TABLE meeting_minutes ADD CONSTRAINT meeting_minutes_revision_check CHECK ((version = 1 AND supersedes_minutes_id IS NULL AND supersedes_version IS NULL) OR (version > 1 AND supersedes_minutes_id IS NOT NULL AND supersedes_version IS NOT NULL AND version = supersedes_version + 1))');

        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('attendance_day_id')->nullable();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('work_date');
            $table->dateTime('planned_start_at_utc', 6);
            $table->dateTime('planned_end_at_utc', 6);
            $table->unsignedSmallInteger('requested_minutes');
            $table->text('reason');
            $table->enum('status', ['draft', 'submitted', 'approved', 'rejected', 'cancelled', 'reported', 'closed'])->default('draft');
            $table->timestamps(6);
            $table->unique(['id', 'employee_id'], 'overtime_request_employee_identity');
            $table->foreign(['attendance_day_id', 'employee_id'], 'overtime_attendance_employee_fk')
                ->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->index(['employee_id', 'work_date', 'status'], 'overtime_employee_date_status_index');
            $table->index(['status', 'work_date'], 'overtime_status_date_index');
        });
        DB::statement('ALTER TABLE overtime_requests ADD CONSTRAINT overtime_request_period_check CHECK (planned_end_at_utc > planned_start_at_utc)');
        DB::statement('ALTER TABLE overtime_requests ADD CONSTRAINT overtime_request_minutes_check CHECK (requested_minutes > 0)');

        Schema::create('overtime_work_reports', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('overtime_request_id');
            $table->foreignId('employee_id');
            $table->foreignId('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->dateTime('actual_start_at_utc', 6);
            $table->dateTime('actual_end_at_utc', 6);
            $table->unsignedSmallInteger('reported_minutes');
            $table->text('work_summary');
            $table->enum('status', ['draft', 'submitted', 'accepted', 'rejected', 'revision_requested'])->default('draft');
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->foreign(['overtime_request_id', 'employee_id'], 'overtime_report_request_employee_fk')
                ->references(['id', 'employee_id'])->on('overtime_requests')->restrictOnDelete();
            $table->unique(['overtime_request_id', 'version'], 'overtime_report_version_unique');
            $table->index(['employee_id', 'status', 'actual_start_at_utc'], 'overtime_report_employee_status_index');
        });
        DB::statement('ALTER TABLE overtime_work_reports ADD CONSTRAINT overtime_report_period_check CHECK (actual_end_at_utc > actual_start_at_utc)');
        DB::statement('ALTER TABLE overtime_work_reports ADD CONSTRAINT overtime_report_minutes_check CHECK (reported_minutes > 0 AND version > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_work_reports');
        Schema::dropIfExists('overtime_requests');
        Schema::dropIfExists('meeting_minutes');
        Schema::dropIfExists('meeting_participants');
        Schema::dropIfExists('meetings');
        Schema::dropIfExists('calendar_event_audiences');
        Schema::dropIfExists('calendar_events');
    }
};
