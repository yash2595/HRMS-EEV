<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_policy_decisions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('attendance_session_id')->nullable()->constrained('attendance_sessions')->restrictOnDelete();
            $table->foreignId('desktop_activity_interval_id')->nullable()->constrained('desktop_activity_intervals')->restrictOnDelete();
            $table->string('decision_source', 32);
            $table->boolean('allowed');
            $table->string('window_type', 32);
            $table->string('location_status', 48);
            $table->boolean('countable');
            $table->string('count_reason', 64)->nullable();
            $table->string('approval_ref', 128)->nullable();
            $table->string('required_action', 64)->nullable();
            $table->json('flags')->nullable();
            $table->string('policy_version', 64);
            $table->string('overtime_status', 24)->nullable();
            $table->unsignedInteger('overtime_auto_approved_minutes')->default(0);
            $table->unsignedInteger('overtime_pending_minutes')->default(0);
            $table->dateTime('evaluated_at_utc', 6);
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['employee_id', 'evaluated_at_utc'], 'attendance_policy_employee_time_index');
            $table->index(['attendance_session_id', 'evaluated_at_utc'], 'attendance_policy_session_time_index');
            $table->index(['desktop_activity_interval_id', 'evaluated_at_utc'], 'attendance_policy_interval_time_index');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE attendance_location_records MODIFY event_type ENUM('login','logout','attendance_checkin','attendance_checkout','continuous_sample') NOT NULL");
        }

        DB::table('desktop_activity_intervals')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('attendance_policy_decisions as policy_decisions')
                ->whereColumn('policy_decisions.desktop_activity_interval_id', 'desktop_activity_intervals.id'))
            ->orderBy('id')->chunkById(500, function ($intervals): void {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $rows = $intervals->map(static fn (object $interval): array => [
                'employee_id' => $interval->employee_id,
                'attendance_session_id' => $interval->attendance_session_id,
                'desktop_activity_interval_id' => $interval->id,
                'decision_source' => 'activity_interval',
                'allowed' => true,
                'window_type' => 'UNKNOWN',
                'location_status' => 'UNVERIFIABLE',
                'countable' => false,
                'count_reason' => 'LEGACY_UNVERIFIED',
                'approval_ref' => null,
                'required_action' => 'REVIEW_LEGACY_ACTIVITY',
                'flags' => json_encode(['LEGACY_UNVERIFIED'], JSON_THROW_ON_ERROR),
                'policy_version' => 'legacy-unverified-v1',
                'overtime_status' => null,
                'overtime_auto_approved_minutes' => 0,
                'overtime_pending_minutes' => 0,
                'evaluated_at_utc' => $interval->received_at_utc,
                'created_at' => $now,
            ])->all();
            if ($rows !== []) {
                DB::table('attendance_policy_decisions')->insert($rows);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_policy_decisions')
            && DB::table('attendance_policy_decisions')->exists()) {
            throw new \RuntimeException('Attendance policy decisions exist. Export the append-only audit history before rolling back this migration.');
        }
        if (DB::getDriverName() === 'mysql'
            && DB::table('attendance_location_records')->where('event_type', 'continuous_sample')->exists()) {
            throw new \RuntimeException('Continuous location samples exist. Archive them under the approved retention process before rolling back this migration.');
        }

        Schema::dropIfExists('attendance_policy_decisions');

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE attendance_location_records MODIFY event_type ENUM('login','logout','attendance_checkin','attendance_checkout') NOT NULL");
        }
    }
};
