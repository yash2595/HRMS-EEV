<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_days')) {
            Schema::table('attendance_days', function (Blueprint $table): void {
                if (! Schema::hasColumn('attendance_days', 'final_status')) {
                    $table->string('final_status', 32)->nullable()->after('status');
                    $table->foreignId('finalized_by_user_id')->nullable()->after('final_status')
                        ->constrained('users')->nullOnDelete();
                    $table->dateTime('finalized_at_utc', 6)->nullable()->after('finalized_by_user_id');
                    $table->string('override_reason', 500)->nullable()->after('finalized_at_utc');
                }
                $table->index(['work_date', 'employee_id'], 'attendance_work_date_employee_index');
            });
        }

        if (Schema::hasTable('attendance_sessions')) {
            Schema::table('attendance_sessions', function (Blueprint $table): void {
                $table->index(['employee_id', 'check_in_at_utc'], 'attendance_sessions_emp_checkin_index');
            });
        }

        if (Schema::hasTable('attendance_exceptions')) {
            Schema::table('attendance_exceptions', function (Blueprint $table): void {
                $table->index(['status', 'attendance_day_id'], 'attendance_exceptions_status_day_index');
            });
        }

        if (Schema::hasTable('system_access_sessions')) {
            Schema::table('system_access_sessions', function (Blueprint $table): void {
                $table->index(['employee_id', 'logged_in_at_utc'], 'system_access_emp_login_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('system_access_sessions')) {
            Schema::table('system_access_sessions', function (Blueprint $table): void {
                $table->dropIndex('system_access_emp_login_index');
            });
        }

        if (Schema::hasTable('attendance_exceptions')) {
            Schema::table('attendance_exceptions', function (Blueprint $table): void {
                $table->dropIndex('attendance_exceptions_status_day_index');
            });
        }

        if (Schema::hasTable('attendance_sessions')) {
            Schema::table('attendance_sessions', function (Blueprint $table): void {
                $table->dropIndex('attendance_sessions_emp_checkin_index');
            });
        }

        if (Schema::hasTable('attendance_days')) {
            Schema::table('attendance_days', function (Blueprint $table): void {
                $table->dropIndex('attendance_work_date_employee_index');
                if (Schema::hasColumn('attendance_days', 'finalized_by_user_id')) {
                    $table->dropConstrainedForeignId('finalized_by_user_id');
                }
                if (Schema::hasColumn('attendance_days', 'final_status')) {
                    $table->dropColumn(['final_status', 'finalized_at_utc', 'override_reason']);
                }
            });
        }
    }
};
