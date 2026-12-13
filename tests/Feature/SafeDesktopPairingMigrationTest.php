<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SafeDesktopPairingMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSourceSchema();
    }

    public function test_migration_snapshots_legacy_sessions_without_changing_attendance_or_reconciliation(): void
    {
        $employeeId = DB::table('employees')->insertGetId(['user_id' => null, 'employee_number' => 'LEGACY-1']);
        $sessionId = DB::table('attendance_sessions')->insertGetId([
            'employee_id' => $employeeId, 'check_in_at_utc' => '2026-12-01 09:00:00.000000',
            'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'status' => 'active',
        ]);
        DB::table('attendance_reconciliations')->insert(['attendance_session_id' => $sessionId, 'result' => 'unchanged']);
        $sessionColumns = ['id', 'employee_id', 'check_in_at_utc', 'check_out_at_utc', 'check_in_source', 'check_out_source', 'work_mode', 'status'];
        $sessionsBefore = DB::table('attendance_sessions')->get($sessionColumns)->toArray();
        $reconciliationsBefore = DB::table('attendance_reconciliations')->get()->toArray();
        $totalsBefore = $this->attendanceTotals();

        $migration = require base_path('database/migrations/2026_12_09_160000_enforce_desktop_pairing_for_attendance.php');
        $migration->up();

        $this->assertEquals($sessionsBefore, DB::table('attendance_sessions')->get($sessionColumns)->toArray());
        $this->assertEquals($reconciliationsBefore, DB::table('attendance_reconciliations')->get()->toArray());
        $this->assertSame($totalsBefore, $this->attendanceTotals());
        $this->assertSame(1, DB::table('legacy_attendance_session_flags')->where('attendance_session_id', $sessionId)->count());
        $flag = DB::table('legacy_attendance_session_flags')->where('attendance_session_id', $sessionId)->first();
        $this->assertSame('no paired device', $flag->reason);
        $this->assertSame('office', $flag->work_mode);

        $migration->up();
        $this->assertEquals($sessionsBefore, DB::table('attendance_sessions')->get($sessionColumns)->toArray());
        $this->assertEquals($reconciliationsBefore, DB::table('attendance_reconciliations')->get()->toArray());
        $this->assertSame($totalsBefore, $this->attendanceTotals());
        $this->assertSame(1, DB::table('legacy_attendance_session_flags')->where('attendance_session_id', $sessionId)->count());
    }

    public function test_migration_down_removes_empty_sidecars_and_pairing_columns(): void
    {
        $migration = require base_path('database/migrations/2026_12_09_160000_enforce_desktop_pairing_for_attendance.php');
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasTable('legacy_attendance_session_flags'));
        $this->assertFalse(Schema::hasColumn('attendance_sessions', 'desktop_device_id'));
        $this->assertFalse(Schema::hasColumn('attendance_sessions', 'check_out_reason'));
    }

    public function test_client_end_reason_migration_preserves_existing_rows_and_rolls_back_cleanly(): void
    {
        Schema::create('desktop_activity_intervals', function (Blueprint $table): void {
            $table->id();
            $table->string('connectivity_state')->default('unknown');
        });
        DB::table('desktop_activity_intervals')->insert([
            ['connectivity_state' => 'connected'],
            ['connectivity_state' => 'offline'],
        ]);
        $before = DB::table('desktop_activity_intervals')->get()->toArray();

        $migration = require base_path('database/migrations/2026_12_10_090000_add_client_end_reason_to_desktop_activity_intervals_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('desktop_activity_intervals', 'client_end_reason'));
        $this->assertEquals($before, DB::table('desktop_activity_intervals')->get(['id', 'connectivity_state'])->toArray());
        $this->assertSame(2, DB::table('desktop_activity_intervals')->whereNull('client_end_reason')->count());

        DB::table('desktop_activity_intervals')->where('id', 1)->update(['client_end_reason' => 'screen_locked']);
        try {
            $migration->down();
            $this->fail('Rollback must preserve recorded client end reasons.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Archive them before rolling back', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('desktop_activity_intervals', 'client_end_reason'));
        $this->assertSame('screen_locked', DB::table('desktop_activity_intervals')->where('id', 1)->value('client_end_reason'));
        DB::table('desktop_activity_intervals')->where('id', 1)->update(['client_end_reason' => null]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('desktop_activity_intervals', 'client_end_reason'));
        $this->assertEquals($before, DB::table('desktop_activity_intervals')->get()->toArray());
    }

    private function createSourceSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void { $table->id(); $table->string('name'); });
        Schema::create('employees', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('user_id')->nullable(); $table->string('employee_number'); });
        Schema::create('audit_logs', function (Blueprint $table): void { $table->id(); });
        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('employee_id'); $table->dateTime('check_in_at_utc', 6);
            $table->dateTime('check_out_at_utc', 6)->nullable(); $table->string('check_in_source')->nullable();
            $table->string('check_out_source')->nullable(); $table->string('work_mode'); $table->string('status');
        });
        Schema::create('attendance_reconciliations', function (Blueprint $table): void { $table->id(); $table->unsignedBigInteger('attendance_session_id'); $table->string('result'); });
        Schema::create('attendance_work_mode_intervals', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('attendance_session_id')->nullable(); $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('ended_at_utc', 6)->nullable(); $table->unsignedBigInteger('ended_by_user_id')->nullable(); $table->string('ended_reason')->nullable();
        });
        Schema::create('employee_task_time_intervals', function (Blueprint $table): void { $table->id(); $table->string('end_reason')->nullable(); });
    }

    /** @return array{attendance_sessions:int, open_sessions:int, reconciliation_records:int, unchanged_reconciliations:int} */
    private function attendanceTotals(): array
    {
        return [
            'attendance_sessions' => DB::table('attendance_sessions')->count(),
            'open_sessions' => DB::table('attendance_sessions')->whereNull('check_out_at_utc')->count(),
            'reconciliation_records' => DB::table('attendance_reconciliations')->count(),
            'unchanged_reconciliations' => DB::table('attendance_reconciliations')->where('result', 'unchanged')->count(),
        ];
    }
}
