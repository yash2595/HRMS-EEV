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
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('status', ['pending', 'submitted'])->default('pending');
            $table->text('regular_work_summary')->nullable();
            $table->unsignedSmallInteger('regular_minutes')->default(0);
            $table->text('after_hours_work_summary')->nullable();
            $table->unsignedSmallInteger('after_hours_minutes')->default(0);
            $table->text('remarks')->nullable();
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->timestamps(6);

            $table->unique('attendance_day_id', 'work_summary_day_unique');
            $table->foreign(['attendance_day_id', 'employee_id'], 'work_summary_day_employee_fk')
                ->references(['id', 'employee_id'])->on('attendance_days')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'attendance_day_id'], 'work_summary_employee_status_index');
        });
        DB::statement("ALTER TABLE attendance_work_summaries ADD CONSTRAINT work_summary_state_check CHECK ((status = 'pending' AND submitted_by_user_id IS NULL AND submitted_at_utc IS NULL AND regular_work_summary IS NULL AND regular_minutes = 0 AND after_hours_work_summary IS NULL AND after_hours_minutes = 0 AND remarks IS NULL) OR (status = 'submitted' AND submitted_by_user_id IS NOT NULL AND submitted_at_utc IS NOT NULL AND regular_minutes + after_hours_minutes > 0 AND ((regular_minutes = 0 AND regular_work_summary IS NULL) OR (regular_minutes > 0 AND regular_work_summary IS NOT NULL AND CHAR_LENGTH(TRIM(regular_work_summary)) > 0)) AND ((after_hours_minutes = 0 AND after_hours_work_summary IS NULL) OR (after_hours_minutes > 0 AND after_hours_work_summary IS NOT NULL AND CHAR_LENGTH(TRIM(after_hours_work_summary)) > 0))))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attendance_work_summaries');
    }
};
