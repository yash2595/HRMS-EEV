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
        Schema::table('biometric_attendance_punches', function (Blueprint $table): void {
            // Supports composite foreign keys so a session cannot claim another employee's punch.
            $table->unique(['id', 'employee_id'], 'biometric_punch_id_employee_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('biometric_attendance_punches', function (Blueprint $table): void {
            $table->dropUnique('biometric_punch_id_employee_unique');
        });
    }
};
