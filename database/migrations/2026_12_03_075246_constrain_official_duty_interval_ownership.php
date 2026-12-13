<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->unique(['id', 'employee_id'], 'official_duty_request_employee_identity');
        });
        Schema::table('official_duty_intervals', function (Blueprint $table): void {
            $table->dropForeign(['official_duty_request_id']);
            $table->foreign(['official_duty_request_id', 'employee_id'], 'official_duty_interval_request_employee_fk')
                ->references(['id', 'employee_id'])->on('official_duty_requests')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE official_duty_requests DROP CHECK official_duty_reason_check');
        DB::statement("ALTER TABLE official_duty_requests ADD CONSTRAINT official_duty_reason_check CHECK (CHAR_LENGTH(TRIM(purpose)) > 0 AND CHAR_LENGTH(TRIM(work_timezone)) > 0 AND (status <> 'rejected' OR (decision_reason IS NOT NULL AND CHAR_LENGTH(TRIM(decision_reason)) > 0)))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE official_duty_requests DROP CHECK official_duty_reason_check');
        DB::statement("ALTER TABLE official_duty_requests ADD CONSTRAINT official_duty_reason_check CHECK (CHAR_LENGTH(TRIM(purpose)) > 0 AND CHAR_LENGTH(TRIM(work_timezone)) > 0 AND (status <> 'rejected' OR CHAR_LENGTH(TRIM(decision_reason)) > 0))");
        Schema::table('official_duty_intervals', function (Blueprint $table): void {
            $table->dropForeign('official_duty_interval_request_employee_fk');
            $table->foreign('official_duty_request_id')->references('id')->on('official_duty_requests')->restrictOnDelete();
        });
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->dropUnique('official_duty_request_employee_identity');
        });
    }
};
