<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hot-path org-wide query indexes (2026-12-14 round-2 load sweep).
 *
 * The per-employee indexes already exist; these cover the org-wide
 * shapes the 15s dashboard/presence polls and approval queues run:
 * - desktop_devices(status, last_heartbeat_at_utc): presence list,
 *   org snapshot and admin-live presence scan active devices ordered
 *   by heartbeat; the existing index leads with employee_id.
 * - attendance_days(work_date, employee_id): admin-live late logins
 *   and presence joins fetch today's day rows for the whole org;
 *   existing composites lead with employee/office/shift/status.
 * - overtime_requests(work_date, status): admin-live overtime panel
 *   fetches today's requests; existing composite leads with status.
 * - daily_tcr_reports(status, submitted_at_utc): central approvals
 *   queue filters pending statuses ordered by submission time.
 * - attendance_sessions(employee_id, status, check_in_at_utc): the
 *   open-session lookup repeated by heartbeat, presence, clock-in
 *   conflict check and live updates.
 *
 * Idempotent (hasIndex guards) like the 160000 presence migration.
 */
return new class extends Migration
{
    /** @var array<string, array{0: list<string>, 1: string}> */
    private array $indexes = [
        'desktop_devices' => [['status', 'last_heartbeat_at_utc'], 'desktop_device_status_heartbeat_index'],
        'attendance_days' => [['work_date', 'employee_id'], 'attendance_day_work_date_employee_index'],
        'overtime_requests' => [['work_date', 'status'], 'overtime_work_date_status_index'],
        'daily_tcr_reports' => [['status', 'submitted_at_utc'], 'tcr_status_submitted_index'],
        'attendance_sessions' => [['employee_id', 'status', 'check_in_at_utc'], 'attendance_session_employee_status_checkin_index'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => [$columns, $name]) {
            if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
                continue;
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue 2;
                }
            }
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => [, $name]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }
};
