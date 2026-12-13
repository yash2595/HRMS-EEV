<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table): void {
            $table->enum('half_day_period', ['first_half', 'second_half'])->nullable()->after('half_day');
            $table->unsignedInteger('request_version')->default(1)->after('half_day_period');
            $table->decimal('paid_days', 7, 3)->nullable()->after('requested_days');
            $table->decimal('unpaid_days', 7, 3)->nullable()->after('paid_days');
        });

        Schema::table('attendance_days', function (Blueprint $table): void {
            $table->unsignedBigInteger('leave_application_id')->nullable()->after('status');
            $table->enum('leave_status', ['on_leave', 'half_day_leave'])->nullable()->after('leave_application_id');
            $table->index(['leave_application_id', 'work_date'], 'attendance_leave_application_date_index');
            $table->foreign(['leave_application_id', 'employee_id'], 'attendance_leave_application_employee_fk')
                ->references(['id', 'employee_id'])->on('leave_applications')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE leave_applications ADD CONSTRAINT leave_application_pay_split_check CHECK ((paid_days IS NULL AND unpaid_days IS NULL) OR (paid_days >= 0 AND unpaid_days >= 0 AND paid_days + unpaid_days = requested_days))');
        DB::statement('ALTER TABLE attendance_days ADD CONSTRAINT attendance_leave_marker_check CHECK ((leave_application_id IS NULL AND leave_status IS NULL) OR (leave_application_id IS NOT NULL AND leave_status IS NOT NULL))');
        DB::statement("ALTER TABLE attendance_reconciliations MODIFY result_status ENUM('verified','exception','tcr_pending','review_required','pending','excused') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (DB::table('leave_applications')->where('request_version', '>', 1)
            ->orWhereNotNull('half_day_period')->orWhereNotNull('paid_days')->orWhereNotNull('unpaid_days')->exists()
            || DB::table('attendance_days')->whereNotNull('leave_application_id')->orWhereNotNull('leave_status')->exists()
            || DB::table('attendance_reconciliations')->where('result_status', 'excused')->exists()) {
            throw new RuntimeException('Leave workflow data uses these fields; rollback is blocked to prevent data loss.');
        }

        DB::statement("ALTER TABLE attendance_reconciliations MODIFY result_status ENUM('verified','exception','tcr_pending','review_required','pending') NOT NULL DEFAULT 'pending'");
        DB::statement('ALTER TABLE attendance_days DROP CHECK attendance_leave_marker_check');
        DB::statement('ALTER TABLE leave_applications DROP CHECK leave_application_pay_split_check');
        Schema::table('attendance_days', function (Blueprint $table): void {
            $table->dropForeign('attendance_leave_application_employee_fk');
            $table->dropIndex('attendance_leave_application_date_index');
            $table->dropColumn(['leave_status', 'leave_application_id']);
        });
        Schema::table('leave_applications', function (Blueprint $table): void {
            $table->dropColumn(['half_day_period', 'request_version', 'paid_days', 'unpaid_days']);
        });
    }
};
