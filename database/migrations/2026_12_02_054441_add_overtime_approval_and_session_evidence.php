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
        Schema::table('overtime_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('eligible_minutes')->nullable()->after('requested_minutes');
            $table->unsignedSmallInteger('approved_minutes')->nullable()->after('eligible_minutes');
            $table->dateTime('evidence_calculated_at_utc', 6)->nullable()->after('approved_minutes');
        });
        DB::statement('ALTER TABLE overtime_requests ADD CONSTRAINT overtime_approved_minutes_check CHECK (approved_minutes IS NULL OR (approved_minutes > 0 AND eligible_minutes IS NOT NULL AND approved_minutes <= requested_minutes AND approved_minutes <= eligible_minutes))');

        Schema::create('overtime_request_sessions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('overtime_request_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('observed_check_in_at_utc', 6);
            $table->dateTime('observed_check_out_at_utc', 6);
            $table->unsignedSmallInteger('recorded_minutes');
            $table->unsignedSmallInteger('eligible_minutes');
            $table->timestamps(6);
            $table->foreign(['overtime_request_id', 'employee_id'], 'overtime_evidence_request_employee_fk')
                ->references(['id', 'employee_id'])->on('overtime_requests')->restrictOnDelete();
            $table->foreign(['attendance_session_id', 'attendance_day_id', 'employee_id'], 'overtime_evidence_session_identity_fk')
                ->references(['id', 'attendance_day_id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->unique('attendance_session_id', 'overtime_evidence_session_unique');
            $table->index(['overtime_request_id', 'employee_id'], 'overtime_evidence_request_index');
        });
        DB::statement('ALTER TABLE overtime_request_sessions ADD CONSTRAINT overtime_evidence_period_check CHECK (observed_check_out_at_utc > observed_check_in_at_utc)');
        DB::statement('ALTER TABLE overtime_request_sessions ADD CONSTRAINT overtime_evidence_minutes_check CHECK (eligible_minutes <= recorded_minutes)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('overtime_request_sessions');
        DB::statement('ALTER TABLE overtime_requests DROP CHECK overtime_approved_minutes_check');
        Schema::table('overtime_requests', function (Blueprint $table): void {
            $table->dropColumn(['eligible_minutes', 'approved_minutes', 'evidence_calculated_at_utc']);
        });
    }
};
