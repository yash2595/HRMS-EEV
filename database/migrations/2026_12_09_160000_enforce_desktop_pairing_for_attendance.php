<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('audit_logs', 'actor_role')) {
            Schema::table('audit_logs', fn (Blueprint $table) => $table->string('actor_role', 64)->nullable());
        }
        if (! Schema::hasColumn('audit_logs', 'ip_address')) {
            Schema::table('audit_logs', fn (Blueprint $table) => $table->string('ip_address', 45)->nullable());
        }

        if (! Schema::hasColumn('attendance_sessions', 'desktop_device_id')) {
            Schema::table('attendance_sessions', fn (Blueprint $table) => $table->unsignedBigInteger('desktop_device_id')->nullable()->after('employee_id'));
        }
        if (! Schema::hasColumn('attendance_sessions', 'desktop_pairing_enforced')) {
            Schema::table('attendance_sessions', fn (Blueprint $table) => $table->boolean('desktop_pairing_enforced')->default(false)->after('desktop_device_id'));
        }
        if (! Schema::hasIndex('attendance_sessions', 'attendance_session_desktop_closure_index')) {
            Schema::table('attendance_sessions', fn (Blueprint $table) => $table->index(
                ['desktop_device_id', 'check_out_at_utc'], 'attendance_session_desktop_closure_index'));
        }
        if (! Schema::hasColumn('attendance_sessions', 'check_out_reason')) {
            Schema::table('attendance_sessions', fn (Blueprint $table) => $table->string('check_out_reason', 64)->nullable()->after('check_out_source'));
        }

        if (! Schema::hasTable('desktop_clock_in_exemptions')) {
            Schema::create('desktop_clock_in_exemptions', function (Blueprint $table): void {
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
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('decision_reason')->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->index(['employee_id', 'status', 'valid_from_utc', 'valid_to_utc', 'revoked_at_utc'], 'desktop_clock_exemption_active_index');
            });
        }

        if (! Schema::hasTable('desktop_clock_in_exemption_audit')) {
            Schema::create('desktop_clock_in_exemption_audit', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('exemption_id');
                $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
                $table->string('actor_role', 64);
                $table->string('action', 32);
                $table->json('old_value')->nullable();
                $table->json('new_value')->nullable();
                $table->text('reason');
                $table->string('ip_address', 45)->nullable();
                $table->dateTime('occurred_at_utc', 6);
                $table->index(['exemption_id', 'occurred_at_utc'], 'desktop_clock_exemption_audit_lookup_index');
            });
        }
        if (DB::getDriverName() === 'mysql') {
            self::ensureAppendOnlyAuditTriggers();
        }

        if (! Schema::hasTable('legacy_attendance_session_flags')) {
            Schema::create('legacy_attendance_session_flags', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedBigInteger('attendance_session_id')->unique();
                $table->unsignedBigInteger('employee_id');
                $table->dateTime('check_in_at_utc', 6);
                $table->string('work_mode', 32);
                $table->string('reason', 64)->default('no paired device');
                $table->dateTime('flagged_at_utc', 6);
                $table->index(['employee_id', 'check_in_at_utc'], 'legacy_attendance_session_review_index');
            });
        }

        // Snapshot already-open, unpaired portal sessions into a sidecar table.
        // Never update attendance_sessions or any derived attendance totals.
        if (Schema::hasColumn('attendance_sessions', 'desktop_device_id')) {
            $flaggedAt = now('UTC')->format('Y-m-d H:i:s.u');
            AttendanceSessionSnapshot::copyOpenUnpaired($flaggedAt);
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE attendance_sessions MODIFY check_out_source ENUM('biometric','manual_import','manual_entry','approved_correction','system') NULL");
            if (self::hasCheckConstraint('attendance_work_mode_intervals', 'work_mode_end_state_check')) {
                DB::statement('ALTER TABLE attendance_work_mode_intervals DROP CHECK work_mode_end_state_check');
            }
            DB::statement("ALTER TABLE attendance_work_mode_intervals MODIFY ended_reason ENUM('switched','break_started','session_ended','logout','access_revoked','account_inactive','wfh_expired','heartbeat_lost') NULL");
            if (! self::hasCheckConstraint('attendance_work_mode_intervals', 'work_mode_end_state_check')) {
                DB::statement("ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_end_state_check CHECK ((ended_at_utc IS NULL AND ended_by_user_id IS NULL AND ended_reason IS NULL) OR (ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_reason IS NOT NULL AND ((ended_reason IN ('account_inactive','wfh_expired','heartbeat_lost') AND ended_by_user_id IS NULL) OR (ended_reason IN ('switched','break_started','session_ended','logout','access_revoked') AND ended_by_user_id IS NOT NULL))))");
            }
            DB::statement("ALTER TABLE employee_task_time_intervals MODIFY end_reason ENUM('paused','switched','stopped','break_started','session_ended','authorization_revoked','account_inactive','assignment_ended','task_closed','project_closed','membership_ended','device_revoked','access_session_ended','attendance_session_ended','official_duty_ended','wfh_revoked','heartbeat_lost') NULL");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('desktop_clock_in_exemptions') && DB::table('desktop_clock_in_exemptions')->exists()) {
            throw new RuntimeException('Desktop clock-in exemption records exist. Archive them before rolling back this migration.');
        }
        if (Schema::hasTable('desktop_clock_in_exemption_audit') && DB::table('desktop_clock_in_exemption_audit')->exists()) {
            throw new RuntimeException('Desktop clock-in exemption audit records exist. Archive them before rolling back this migration.');
        }
        if (Schema::hasTable('legacy_attendance_session_flags') && DB::table('legacy_attendance_session_flags')->exists()) {
            throw new RuntimeException('Legacy attendance review flags exist. Export them before rolling back this migration.');
        }
        if (Schema::hasColumn('attendance_sessions', 'desktop_device_id')
            && DB::table('attendance_sessions')->whereNotNull('desktop_device_id')->exists()) {
            throw new RuntimeException('Desktop-bound attendance sessions exist. Archive them before rolling back this migration.');
        }

        if (DB::getDriverName() === 'mysql') {
            if (DB::table('attendance_sessions')->where('check_out_source', 'system')->exists()
                || DB::table('attendance_work_mode_intervals')->where('ended_reason', 'heartbeat_lost')->exists()
                || DB::table('employee_task_time_intervals')->where('end_reason', 'heartbeat_lost')->exists()) {
                throw new RuntimeException('Heartbeat-loss records exist. Archive them before rolling back the desktop attendance migration.');
            }

            DB::statement("ALTER TABLE employee_task_time_intervals MODIFY end_reason ENUM('paused','switched','stopped','break_started','session_ended','authorization_revoked','account_inactive','assignment_ended','task_closed','project_closed','membership_ended','device_revoked','access_session_ended','attendance_session_ended','official_duty_ended','wfh_revoked') NULL");
            if (self::hasCheckConstraint('attendance_work_mode_intervals', 'work_mode_end_state_check')) {
                DB::statement('ALTER TABLE attendance_work_mode_intervals DROP CHECK work_mode_end_state_check');
            }
            DB::statement("ALTER TABLE attendance_work_mode_intervals MODIFY ended_reason ENUM('switched','break_started','session_ended','logout','access_revoked','account_inactive','wfh_expired') NULL");
            if (! self::hasCheckConstraint('attendance_work_mode_intervals', 'work_mode_end_state_check')) {
                DB::statement("ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_end_state_check CHECK ((ended_at_utc IS NULL AND ended_by_user_id IS NULL AND ended_reason IS NULL) OR (ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_reason IS NOT NULL AND ((ended_reason IN ('account_inactive','wfh_expired') AND ended_by_user_id IS NULL) OR (ended_reason IN ('switched','break_started','session_ended','logout','access_revoked') AND ended_by_user_id IS NOT NULL))))");
            }
            DB::statement("ALTER TABLE attendance_sessions MODIFY check_out_source ENUM('biometric','manual_import','manual_entry','approved_correction') NULL");
        }

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_desktop_clock_exemption_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_desktop_clock_exemption_audit_no_delete');
        }
        Schema::dropIfExists('desktop_clock_in_exemption_audit');
        Schema::dropIfExists('desktop_clock_in_exemptions');
        Schema::dropIfExists('legacy_attendance_session_flags');
        if (Schema::hasIndex('attendance_sessions', 'attendance_session_desktop_closure_index')) {
            Schema::table('attendance_sessions', fn (Blueprint $table) => $table->dropIndex('attendance_session_desktop_closure_index'));
        }
        foreach (['desktop_pairing_enforced', 'desktop_device_id', 'check_out_reason'] as $column) {
            if (Schema::hasColumn('attendance_sessions', $column)) {
                Schema::table('attendance_sessions', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        // Keep the audit columns on rollback so any records written after the
        // migration remain intact and can still be inspected.
    }

    private static function hasCheckConstraint(string $table, string $constraint): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())->where('table_name', $table)
            ->where('constraint_name', $constraint)->where('constraint_type', 'CHECK')->exists();
    }

    private static function ensureAppendOnlyAuditTriggers(): void
    {
        $triggers = DB::table('information_schema.triggers')->selectRaw('TRIGGER_NAME AS trigger_name')
            ->where('trigger_schema', DB::getDatabaseName())
            ->whereIn('trigger_name', ['trg_desktop_clock_exemption_audit_no_update', 'trg_desktop_clock_exemption_audit_no_delete'])
            ->pluck('trigger_name')->all();
        if (! in_array('trg_desktop_clock_exemption_audit_no_update', $triggers, true)) {
            DB::unprepared("CREATE TRIGGER trg_desktop_clock_exemption_audit_no_update BEFORE UPDATE ON desktop_clock_in_exemption_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Desktop clock-in exemption audit is append-only'");
        }
        if (! in_array('trg_desktop_clock_exemption_audit_no_delete', $triggers, true)) {
            DB::unprepared("CREATE TRIGGER trg_desktop_clock_exemption_audit_no_delete BEFORE DELETE ON desktop_clock_in_exemption_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Desktop clock-in exemption audit is append-only'");
        }
    }
};

/** Idempotent snapshot helper keeps source attendance rows immutable. */
final class AttendanceSessionSnapshot
{
    public static function copyOpenUnpaired(string $flaggedAt): void
    {
        if (! Schema::hasTable('legacy_attendance_session_flags')) {
            return;
        }

        DB::table('attendance_sessions')->where('status', 'active')->whereNull('check_out_at_utc')
            ->whereNull('desktop_device_id')->orderBy('id')->chunkById(500,
                static function ($sessions) use ($flaggedAt): void {
                    $rows = $sessions->map(static fn ($session): array => [
                        'attendance_session_id' => (int) $session->id,
                        'employee_id' => (int) $session->employee_id,
                        'check_in_at_utc' => $session->check_in_at_utc,
                        'work_mode' => (string) $session->work_mode,
                        'reason' => 'no paired device',
                        'flagged_at_utc' => $flaggedAt,
                    ])->all();
                    if ($rows !== []) {
                        DB::table('legacy_attendance_session_flags')->insertOrIgnore($rows);
                    }
                });
    }
}
