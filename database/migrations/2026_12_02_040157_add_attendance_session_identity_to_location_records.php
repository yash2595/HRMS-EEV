<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->unique(['id', 'employee_id'], 'attendance_session_employee_link_unique');
        });

        Schema::table('attendance_location_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('attendance_session_id')->nullable()->after('system_access_session_id');
            $table->foreign(['attendance_session_id', 'employee_id'], 'attendance_location_session_employee_fk')
                ->references(['id', 'employee_id'])->on('attendance_sessions')->restrictOnDelete();
            $table->index(['attendance_session_id', 'event_type', 'captured_at_utc'], 'attendance_location_session_event_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attendance_location_records', function (Blueprint $table): void {
            $table->dropForeign('attendance_location_session_employee_fk');
            $table->dropIndex('attendance_location_session_event_index');
            $table->dropColumn('attendance_session_id');
        });

        Schema::table('attendance_sessions', function (Blueprint $table): void {
            $table->dropUnique('attendance_session_employee_link_unique');
        });
    }
};
