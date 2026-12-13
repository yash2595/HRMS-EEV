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
        Schema::create('attendance_days', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->restrictOnDelete();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->date('work_date')->comment('Local work date; overnight work uses the scheduled shift start date.');
            $table->string('work_timezone', 64);
            $table->enum('status', ['open', 'review_required', 'finalized', 'void'])->default('open');
            $table->timestamps(6);

            $table->unique(['employee_id', 'work_date'], 'attendance_employee_work_date_unique');
            $table->unique(['id', 'employee_id'], 'attendance_day_identity_unique');
            $table->index(['office_id', 'work_date'], 'attendance_office_work_date_index');
            $table->index(['shift_id', 'work_date'], 'attendance_shift_work_date_index');
            $table->index(['status', 'work_date'], 'attendance_status_work_date_index');
        });

        DB::statement('ALTER TABLE attendance_days ADD CONSTRAINT attendance_timezone_nonempty_check CHECK (CHAR_LENGTH(work_timezone) BETWEEN 1 AND 64)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_days');
    }
};
