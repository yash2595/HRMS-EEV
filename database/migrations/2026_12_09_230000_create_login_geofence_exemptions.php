<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_geofence_exemptions')) {
            Schema::create('login_geofence_exemptions', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
                $table->text('reason');
                $table->dateTime('valid_from_utc', 6);
                $table->dateTime('valid_to_utc', 6);
                $table->string('status', 16)->default('pending');
                $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('decision_reason')->nullable();
                $table->dateTime('decided_at_utc', 6)->nullable();
                $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('revocation_reason')->nullable();
                $table->dateTime('revoked_at_utc', 6)->nullable();
                $table->timestamps(6);
                $table->index(['employee_id', 'status', 'valid_from_utc', 'valid_to_utc'], 'login_geofence_exemption_active_index');
                $table->index(['status', 'created_at'], 'login_geofence_exemption_queue_index');
            });
        }

        if (! Schema::hasTable('login_geofence_exemption_audit')) {
            Schema::create('login_geofence_exemption_audit', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('exemption_id')->nullable()->index();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->string('actor_role', 64)->nullable();
                $table->string('action', 64);
                $table->json('old_value')->nullable();
                $table->json('new_value')->nullable();
                $table->text('reason')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->dateTime('occurred_at_utc', 6);
            });
        }

        $this->installAppendOnlyTriggers();
    }

    public function down(): void
    {
        // Check before dropping guards so a refused rollback makes no schema change.
        if (Schema::hasTable('login_geofence_exemptions') && DB::table('login_geofence_exemptions')->exists()) {
            throw new RuntimeException('Cannot roll back geofence exemption schema while exemption records exist; export/retain the records and use a forward migration.');
        }
        if (Schema::hasTable('login_geofence_exemption_audit') && DB::table('login_geofence_exemption_audit')->exists()) {
            throw new RuntimeException('Cannot roll back geofence exemption schema while audit records exist; append-only evidence must be retained.');
        }

        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_delete');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_delete');
        }

        Schema::dropIfExists('login_geofence_exemptions');
        Schema::dropIfExists('login_geofence_exemption_audit');
    }

    private function installAppendOnlyTriggers(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_delete');
            DB::unprepared("CREATE TRIGGER trg_login_geofence_exemption_audit_no_update BEFORE UPDATE ON login_geofence_exemption_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Geofence exemption audit is append-only'");
            DB::unprepared("CREATE TRIGGER trg_login_geofence_exemption_audit_no_delete BEFORE DELETE ON login_geofence_exemption_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Geofence exemption audit is append-only'");
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_login_geofence_exemption_audit_no_delete');
            DB::unprepared("CREATE TRIGGER trg_login_geofence_exemption_audit_no_update BEFORE UPDATE ON login_geofence_exemption_audit BEGIN SELECT RAISE(ABORT, 'Geofence exemption audit is append-only'); END");
            DB::unprepared("CREATE TRIGGER trg_login_geofence_exemption_audit_no_delete BEFORE DELETE ON login_geofence_exemption_audit BEGIN SELECT RAISE(ABORT, 'Geofence exemption audit is append-only'); END");
        }
    }
};
