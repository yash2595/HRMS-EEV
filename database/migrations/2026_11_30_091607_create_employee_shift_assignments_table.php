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
        Schema::create('employee_shift_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('weekly_work_schedule_id')->constrained('weekly_work_schedules')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->enum('status', ['scheduled', 'active', 'ended', 'cancelled'])->default('scheduled');
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END"
            );
            $table->timestamps();

            $table->unique('active_employee_id', 'employee_shift_one_active_unique');
            $table->unique(['employee_id', 'effective_from'], 'employee_shift_start_unique');
            $table->index(['employee_id', 'status', 'effective_from'], 'employee_shift_employee_status_from_index');
            $table->index(['weekly_work_schedule_id', 'effective_from'], 'employee_shift_schedule_from_index');
            $table->index('effective_to');
        });

        DB::statement('ALTER TABLE employee_shift_assignments ADD CONSTRAINT employee_shift_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_shift_assignments');
    }
};
