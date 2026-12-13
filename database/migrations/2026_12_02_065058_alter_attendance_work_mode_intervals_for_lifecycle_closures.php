<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE attendance_work_mode_intervals DROP CHECK work_mode_end_state_check');
        DB::statement("ALTER TABLE attendance_work_mode_intervals MODIFY ended_by_user_id BIGINT UNSIGNED NULL, MODIFY ended_reason ENUM('switched','break_started','session_ended','logout','access_revoked','account_inactive','wfh_expired') NULL");
        DB::statement("ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_end_state_check CHECK ((ended_at_utc IS NULL AND ended_by_user_id IS NULL AND ended_reason IS NULL) OR (ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_reason IS NOT NULL AND ((ended_reason IN ('account_inactive','wfh_expired') AND ended_by_user_id IS NULL) OR (ended_reason IN ('switched','break_started','session_ended','logout','access_revoked') AND ended_by_user_id IS NOT NULL))))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('attendance_work_mode_intervals')->whereNull('ended_by_user_id')->whereNotNull('ended_at_utc')->exists()) {
            throw new RuntimeException('Lifecycle closure history prevents rolling back actorless work-mode reasons.');
        }

        $hasCheck = DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('table_name', 'attendance_work_mode_intervals')
            ->where('constraint_name', 'work_mode_end_state_check')->exists();
        if ($hasCheck) {
            DB::statement('ALTER TABLE attendance_work_mode_intervals DROP CHECK work_mode_end_state_check');
        }
        DB::statement('ALTER TABLE attendance_work_mode_intervals DROP FOREIGN KEY attendance_work_mode_intervals_ended_by_user_id_foreign');
        DB::statement("ALTER TABLE attendance_work_mode_intervals MODIFY ended_by_user_id BIGINT UNSIGNED NOT NULL, MODIFY ended_reason ENUM('switched','break_started','session_ended','logout','access_revoked','account_inactive') NULL");
        DB::statement('ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT attendance_work_mode_intervals_ended_by_user_id_foreign FOREIGN KEY (ended_by_user_id) REFERENCES users(id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE attendance_work_mode_intervals ADD CONSTRAINT work_mode_end_state_check CHECK ((ended_at_utc IS NULL AND ended_by_user_id IS NULL AND ended_reason IS NULL) OR (ended_at_utc IS NOT NULL AND ended_at_utc > started_at_utc AND ended_by_user_id IS NOT NULL AND ended_reason IS NOT NULL))');
    }
};
