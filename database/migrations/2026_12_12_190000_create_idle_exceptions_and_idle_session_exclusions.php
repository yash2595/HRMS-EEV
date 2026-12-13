<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('idle_exceptions')) {
            Schema::create('idle_exceptions', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('attendance_day_id')->nullable()->constrained('attendance_days')->restrictOnDelete();
                $table->foreignId('attendance_session_id')->nullable()->constrained('attendance_sessions')->restrictOnDelete();
                $table->foreignId('desktop_activity_interval_id')->nullable()->constrained('desktop_activity_intervals')->restrictOnDelete();
                $table->dateTime('started_at_utc', 6);
                $table->dateTime('ended_at_utc', 6);
                $table->text('reason');
                $table->string('status', 16)->default('pending');
                $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('decision_reason')->nullable();
                $table->dateTime('decided_at_utc', 6)->nullable();
                $table->timestamps(6);
                $table->index(['employee_id', 'status', 'started_at_utc'], 'idle_exception_queue_index');
                $table->index(['status', 'created_at'], 'idle_exception_created_index');
            });
        }

        if (! Schema::hasTable('idle_session_exclusions')) {
            Schema::create('idle_session_exclusions', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->foreignId('idle_exception_id')->nullable()->constrained('idle_exceptions')->restrictOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('attendance_day_id')->nullable()->constrained('attendance_days')->restrictOnDelete();
                $table->dateTime('started_at_utc', 6);
                $table->dateTime('ended_at_utc', 6);
                $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('revoke_reason')->nullable();
                $table->dateTime('revoked_at_utc', 6)->nullable();
                $table->timestamps(6);
                $table->index(['employee_id', 'started_at_utc', 'ended_at_utc'], 'idle_session_exclusion_employee_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('idle_session_exclusions');
        Schema::dropIfExists('idle_exceptions');
    }
};
