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
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedSmallInteger('session_number');
            $table->dateTime('check_in_at_utc', 6)->nullable();
            $table->enum('check_in_source', ['biometric', 'manual_import', 'manual_entry', 'approved_correction'])->nullable();
            $table->unsignedBigInteger('check_in_punch_id')->nullable();
            $table->dateTime('check_out_at_utc', 6)->nullable();
            $table->enum('check_out_source', ['biometric', 'manual_import', 'manual_entry', 'approved_correction'])->nullable();
            $table->unsignedBigInteger('check_out_punch_id')->nullable();
            $table->enum('work_mode', ['office', 'remote', 'field'])->default('office');
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->enum('status', ['active', 'void'])->default('active');
            $table->timestamps(6);

            $table->unique(['attendance_day_id', 'session_number'], 'attendance_session_day_number_unique');
            $table->unique(['id', 'attendance_day_id', 'employee_id'], 'attendance_session_identity_unique');
            $table->unique('check_in_punch_id', 'attendance_session_checkin_punch_unique');
            $table->unique('check_out_punch_id', 'attendance_session_checkout_punch_unique');
            $table->foreign(['attendance_day_id', 'employee_id'], 'attendance_session_day_employee_fk')
                ->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->foreign(['check_in_punch_id', 'employee_id'], 'attendance_session_checkin_employee_fk')
                ->references(['id', 'employee_id'])->on('biometric_attendance_punches')->restrictOnDelete();
            $table->foreign(['check_out_punch_id', 'employee_id'], 'attendance_session_checkout_employee_fk')
                ->references(['id', 'employee_id'])->on('biometric_attendance_punches')->restrictOnDelete();
            $table->index(['employee_id', 'check_in_at_utc'], 'attendance_session_employee_checkin_index');
            $table->index(['employee_id', 'check_out_at_utc'], 'attendance_session_employee_checkout_index');
            $table->index(['attendance_day_id', 'status'], 'attendance_session_day_status_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
            ADD CONSTRAINT attendance_session_boundary_state_check CHECK (
                (check_in_at_utc IS NULL AND check_in_source IS NULL AND check_in_punch_id IS NULL)
                OR (check_in_at_utc IS NOT NULL AND check_in_source IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
            ADD CONSTRAINT attendance_session_checkout_state_check CHECK (
                (check_out_at_utc IS NULL AND check_out_source IS NULL AND check_out_punch_id IS NULL)
                OR (check_out_at_utc IS NOT NULL AND check_out_source IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
            ADD CONSTRAINT attendance_session_biometric_source_check CHECK (
                (check_in_source <> 'biometric' OR check_in_punch_id IS NOT NULL)
                AND (check_out_source <> 'biometric' OR check_out_punch_id IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
            ADD CONSTRAINT attendance_session_time_order_check CHECK (
                (check_in_at_utc IS NOT NULL OR check_out_at_utc IS NOT NULL)
                AND (check_in_at_utc IS NULL OR check_out_at_utc IS NULL OR check_out_at_utc > check_in_at_utc)
                AND (check_in_punch_id IS NULL OR check_out_punch_id IS NULL OR check_in_punch_id <> check_out_punch_id)
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE attendance_sessions
            ADD CONSTRAINT attendance_session_office_mode_check CHECK (work_mode <> 'office' OR office_id IS NOT NULL)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_sessions');
    }
};
