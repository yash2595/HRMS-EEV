<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->unique(
                ['id', 'attendance_session_id', 'attendance_day_id', 'employee_id'],
                'work_mode_desktop_evidence_identity_unique',
            );
        });

        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('registered_by_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_device_uuid');
            $table->string('device_name', 120);
            $table->enum('platform', ['windows', 'macos', 'linux']);
            $table->string('app_version', 32)->nullable();
            $table->enum('status', ['pending', 'active', 'revoked'])->default('pending');
            $table->char('enrollment_token_hash', 64)->nullable()->unique('desktop_device_enrollment_hash_unique');
            $table->dateTime('enrollment_expires_at_utc', 6)->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->foreignId('access_token_id')->nullable()->unique('desktop_device_access_token_unique')
                ->constrained('personal_access_tokens')->restrictOnDelete();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
            $table->dateTime('credential_rotated_at_utc', 6)->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('last_heartbeat_at_utc', 6)->nullable();
            $table->enum('last_activity_state', ['system_active', 'system_idle', 'unknown'])->default('unknown');
            $table->enum('last_work_state', ['system_work', 'non_system_work', 'break', 'unknown'])->default('unknown');
            $table->uuid('offline_lease_id')->nullable()->unique('desktop_device_offline_lease_unique');
            $table->dateTime('offline_lease_from_utc', 6)->nullable();
            $table->dateTime('offline_lease_until_utc', 6)->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->char('active_client_device_uuid', 36)->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN client_device_uuid ELSE NULL END",
            );
            $table->timestamps(6);

            $table->unique(['id', 'employee_id'], 'desktop_device_employee_identity_unique');
            $table->unique(['employee_id', 'active_client_device_uuid'], 'desktop_device_employee_client_unique');
            $table->foreign(['offline_attendance_session_id', 'offline_attendance_day_id', 'employee_id'], 'desktop_device_lease_session_employee_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['offline_work_mode_interval_id', 'offline_attendance_session_id', 'offline_attendance_day_id', 'employee_id'], 'desktop_device_lease_mode_identity_fk')
                ->references(['id', 'attendance_session_id', 'attendance_day_id', 'employee_id'])->on('attendance_work_mode_intervals')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'last_heartbeat_at_utc'], 'desktop_device_employee_presence_index');
            $table->index(['status', 'enrollment_expires_at_utc'], 'desktop_device_enrollment_expiry_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE desktop_devices
            ADD CONSTRAINT desktop_device_lifecycle_check CHECK (
                (status = 'pending' AND enrollment_token_hash IS NOT NULL AND enrollment_expires_at_utc IS NOT NULL
                    AND enrolled_at_utc IS NULL AND access_token_id IS NULL AND credential_expires_at_utc IS NULL
                    AND revoked_at_utc IS NULL AND revoked_by_user_id IS NULL)
                OR (status = 'active' AND enrollment_token_hash IS NULL AND enrollment_expires_at_utc IS NULL
                    AND enrolled_at_utc IS NOT NULL AND access_token_id IS NOT NULL AND credential_expires_at_utc IS NOT NULL
                    AND revoked_at_utc IS NULL AND revoked_by_user_id IS NULL)
                OR (status = 'revoked' AND enrollment_token_hash IS NULL AND enrollment_expires_at_utc IS NULL
                    AND revoked_at_utc IS NOT NULL AND revoked_by_user_id IS NOT NULL
                    AND ((access_token_id IS NULL AND credential_expires_at_utc IS NULL)
                        OR (access_token_id IS NOT NULL AND credential_expires_at_utc IS NOT NULL)))
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE desktop_devices
            ADD CONSTRAINT desktop_device_offline_lease_check CHECK (
                (offline_lease_id IS NULL AND offline_lease_from_utc IS NULL AND offline_lease_until_utc IS NULL
                    AND offline_attendance_session_id IS NULL AND offline_attendance_day_id IS NULL AND offline_work_mode_interval_id IS NULL)
                OR (offline_lease_id IS NOT NULL AND offline_lease_from_utc IS NOT NULL AND offline_lease_until_utc IS NOT NULL
                    AND offline_attendance_session_id IS NOT NULL AND offline_attendance_day_id IS NOT NULL
                    AND offline_work_mode_interval_id IS NOT NULL AND offline_lease_until_utc > offline_lease_from_utc)
            )
            SQL);

        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('desktop_device_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('work_mode_interval_id');
            $table->uuid('offline_lease_id');
            $table->uuid('client_event_uuid');
            $table->enum('activity_state', ['system_active', 'system_idle']);
            $table->dateTime('started_at_utc', 6);
            $table->dateTime('ended_at_utc', 6);
            $table->char('payload_hash', 64);
            $table->dateTime('received_at_utc', 6);

            $table->unique(['desktop_device_id', 'client_event_uuid'], 'desktop_activity_device_event_unique');
            $table->foreign(['desktop_device_id', 'employee_id'], 'desktop_activity_device_employee_fk')
                ->references(['id', 'employee_id'])->on('desktop_devices')->restrictOnDelete();
            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'desktop_activity_session_employee_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['work_mode_interval_id', 'attendance_session_id', 'attendance_day_id', 'employee_id'], 'desktop_activity_work_mode_identity_fk')
                ->references(['id', 'attendance_session_id', 'attendance_day_id', 'employee_id'])->on('attendance_work_mode_intervals')->restrictOnDelete();
            $table->index(['attendance_session_id', 'started_at_utc', 'ended_at_utc'], 'desktop_activity_session_time_index');
            $table->index(['employee_id', 'started_at_utc'], 'desktop_activity_employee_time_index');
            $table->index(['desktop_device_id', 'received_at_utc'], 'desktop_activity_device_received_index');
        });
        DB::statement('ALTER TABLE desktop_activity_intervals ADD CONSTRAINT desktop_activity_time_check CHECK (ended_at_utc > started_at_utc)');
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_activity_intervals');
        Schema::dropIfExists('desktop_devices');
        Schema::table('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->dropUnique('work_mode_desktop_evidence_identity_unique');
        });
    }
};
