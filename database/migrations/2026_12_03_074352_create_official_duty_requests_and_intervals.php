<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('official_duty_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employee_user_id');
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('origin', ['employee', 'manager']);
            $table->date('duty_date');
            $table->string('work_timezone', 64);
            $table->text('purpose');
            $table->text('work_description')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'cancelled', 'revoked'])->default('pending');
            $table->boolean('field_access_approved')->default(false);
            $table->dateTime('requested_at_utc', 6);
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at_utc', 6)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps(6);
            $table->foreign(['employee_id', 'employee_user_id'], 'official_duty_employee_identity_fk')
                ->references(['id', 'user_id'])->on('employees')->restrictOnDelete();
            $table->index(['employee_id', 'duty_date', 'status'], 'official_duty_employee_day_index');
            $table->index(['status', 'duty_date', 'requested_at_utc'], 'official_duty_review_index');
        });
        DB::statement("ALTER TABLE official_duty_requests ADD CONSTRAINT official_duty_state_check CHECK ((status = 'pending' AND decided_by_user_id IS NULL AND decided_at_utc IS NULL AND cancelled_by_user_id IS NULL AND cancelled_at_utc IS NULL) OR (status IN ('approved','rejected','revoked') AND decided_by_user_id IS NOT NULL AND decided_at_utc IS NOT NULL AND cancelled_by_user_id IS NULL AND cancelled_at_utc IS NULL) OR (status = 'cancelled' AND cancelled_by_user_id IS NOT NULL AND cancelled_at_utc IS NOT NULL))");
        DB::statement("ALTER TABLE official_duty_requests ADD CONSTRAINT official_duty_access_check CHECK (field_access_approved = 0 OR status = 'approved')");
        DB::statement("ALTER TABLE official_duty_requests ADD CONSTRAINT official_duty_reason_check CHECK (CHAR_LENGTH(TRIM(purpose)) > 0 AND CHAR_LENGTH(TRIM(work_timezone)) > 0 AND (status <> 'rejected' OR CHAR_LENGTH(TRIM(decision_reason)) > 0))");

        Schema::create('official_duty_intervals', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('official_duty_request_id')->constrained('official_duty_requests')->restrictOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('starts_at_utc', 6);
            $table->dateTime('ends_at_utc', 6);
            $table->string('visit_location', 255);
            $table->text('work_description')->nullable();
            $table->timestamps(6);
            $table->foreign('employee_id', 'official_duty_interval_employee_fk')->references('id')->on('employees')->restrictOnDelete();
            $table->unique(['official_duty_request_id', 'starts_at_utc'], 'official_duty_interval_start_unique');
            $table->index(['employee_id', 'starts_at_utc', 'ends_at_utc'], 'official_duty_interval_overlap_index');
        });
        DB::statement('ALTER TABLE official_duty_intervals ADD CONSTRAINT official_duty_interval_period_check CHECK (ends_at_utc > starts_at_utc)');
        DB::statement('ALTER TABLE official_duty_intervals ADD CONSTRAINT official_duty_interval_location_check CHECK (CHAR_LENGTH(TRIM(visit_location)) > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('official_duty_intervals');
        Schema::dropIfExists('official_duty_requests');
    }
};
