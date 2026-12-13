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
        Schema::create('approved_work_locations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 160);
            $table->enum('location_type', ['office', 'remote', 'field']);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedInteger('geofence_radius_meters');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'expired', 'revoked'])->default('pending');
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['employee_id', 'status', 'effective_from'], 'work_location_employee_status_index');
            $table->index(['office_id', 'status'], 'work_location_office_status_index');
        });
        DB::statement("ALTER TABLE approved_work_locations ADD CONSTRAINT work_location_scope_check CHECK ((location_type = 'office' AND office_id IS NOT NULL AND employee_id IS NULL) OR (location_type IN ('remote','field') AND employee_id IS NOT NULL AND office_id IS NULL))");
        DB::statement('ALTER TABLE approved_work_locations ADD CONSTRAINT work_location_geo_check CHECK (latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180 AND geofence_radius_meters > 0)');
        DB::statement('ALTER TABLE approved_work_locations ADD CONSTRAINT work_location_period_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->char('session_fingerprint', 64)->unique();
            $table->string('device_information', 255)->nullable();
            $table->string('browser_information', 512)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('logged_in_at_utc', 6);
            $table->dateTime('logged_out_at_utc', 6)->nullable();
            $table->enum('status', ['active', 'closed', 'flagged', 'corrected', 'revoked'])->default('active');
            $table->string('closure_reason', 255)->nullable();
            $table->foreignId('corrected_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('corrected_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'employee_id'], 'system_access_session_employee_unique');
            $table->index(['employee_id', 'logged_in_at_utc'], 'system_access_employee_login_index');
            $table->index(['status', 'logged_in_at_utc'], 'system_access_status_login_index');
            $table->index(['employee_id', 'logged_out_at_utc'], 'system_access_employee_logout_index');
        });
        DB::statement('ALTER TABLE system_access_sessions ADD CONSTRAINT system_access_session_time_check CHECK (logged_out_at_utc IS NULL OR logged_out_at_utc >= logged_in_at_utc)');

        Schema::create('attendance_location_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('system_access_session_id')->nullable();
            $table->foreignId('approved_work_location_id')->nullable()->constrained('approved_work_locations')->restrictOnDelete();
            $table->enum('event_type', ['login', 'logout', 'attendance_checkin', 'attendance_checkout']);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->dateTime('captured_at_utc', 6);
            $table->enum('verification_status', ['not_provided', 'pending', 'verified', 'outside_geofence', 'inaccurate', 'denied', 'unavailable'])->default('pending');
            $table->timestamps(6);
            $table->foreign(['system_access_session_id', 'employee_id'], 'attendance_location_access_employee_fk')->references(['id', 'employee_id'])->on('system_access_sessions')->restrictOnDelete();
            $table->index(['employee_id', 'captured_at_utc'], 'attendance_location_employee_time_index');
            $table->index(['approved_work_location_id', 'verification_status'], 'attendance_location_site_status_index');
        });
        DB::statement('ALTER TABLE attendance_location_records ADD CONSTRAINT attendance_location_coordinate_pair_check CHECK ((latitude IS NULL AND longitude IS NULL) OR (latitude IS NOT NULL AND longitude IS NOT NULL))');
        DB::statement('ALTER TABLE attendance_location_records ADD CONSTRAINT attendance_location_coordinate_range_check CHECK ((latitude IS NULL OR latitude BETWEEN -90 AND 90) AND (longitude IS NULL OR longitude BETWEEN -180 AND 180) AND (accuracy_meters IS NULL OR accuracy_meters >= 0))');

        Schema::create('attendance_reconciliations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('attendance_day_id');
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('daily_tcr_report_id')->nullable();
            $table->enum('biometric_status', ['present', 'missing', 'partial', 'unknown']);
            $table->enum('system_session_status', ['present', 'missing', 'partial', 'unknown']);
            $table->enum('tcr_status', ['submitted', 'missing', 'pending', 'unknown']);
            $table->enum('result_status', ['verified', 'exception', 'tcr_pending', 'review_required', 'pending'])->default('pending');
            $table->unsignedSmallInteger('rules_version')->default(1);
            $table->dateTime('reconciled_at_utc', 6);
            $table->timestamps(6);
            $table->unique('attendance_day_id', 'attendance_reconciliation_day_unique');
            $table->unique(['id', 'employee_id'], 'attendance_reconciliation_employee_identity');
            $table->foreign(['attendance_day_id', 'employee_id'], 'reconciliation_day_employee_fk')->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->foreign(['daily_tcr_report_id', 'employee_id'], 'reconciliation_tcr_employee_fk')->references(['id', 'employee_id'])->on('daily_tcr_reports')->restrictOnDelete();
            $table->index(['result_status', 'reconciled_at_utc'], 'attendance_reconciliation_result_index');
            $table->index(['employee_id', 'result_status'], 'attendance_reconciliation_employee_index');
        });

        Schema::create('attendance_exceptions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('attendance_reconciliation_id');
            $table->foreignId('attendance_day_id');
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('exception_code', 64);
            $table->enum('source', ['biometric', 'system_session', 'tcr', 'location', 'policy', 'other']);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->enum('status', ['open', 'under_review', 'resolved', 'waived'])->default('open');
            $table->text('description')->nullable();
            $table->dateTime('raised_at_utc', 6);
            $table->dateTime('resolved_at_utc', 6)->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps(6);
            $table->unique(['attendance_day_id', 'exception_code'], 'attendance_exception_day_code_unique');
            $table->foreign(['attendance_reconciliation_id', 'employee_id'], 'attendance_exception_reconciliation_employee_fk')->references(['id', 'employee_id'])->on('attendance_reconciliations')->restrictOnDelete();
            $table->foreign(['attendance_day_id', 'employee_id'], 'attendance_exception_day_employee_fk')->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'raised_at_utc'], 'attendance_exception_employee_status_index');
            $table->index(['status', 'severity', 'raised_at_utc'], 'attendance_exception_review_queue_index');
        });
        DB::statement("ALTER TABLE attendance_exceptions ADD CONSTRAINT attendance_exception_resolution_check CHECK ((status IN ('resolved','waived') AND resolved_at_utc IS NOT NULL AND resolved_by_user_id IS NOT NULL) OR (status NOT IN ('resolved','waived') AND resolved_at_utc IS NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_exceptions');
        Schema::dropIfExists('attendance_reconciliations');
        Schema::dropIfExists('attendance_location_records');
        Schema::dropIfExists('system_access_sessions');
        Schema::dropIfExists('approved_work_locations');
    }
};
