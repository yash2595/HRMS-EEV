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
        Schema::create('weekly_work_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['code', 'version'], 'weekly_schedules_code_version_unique');
            $table->index(['department_id', 'status']);
        });

        DB::statement("ALTER TABLE weekly_work_schedules ADD CONSTRAINT weekly_schedules_archive_state_check CHECK ((status = 'archived' AND archived_at IS NOT NULL) OR (status <> 'archived' AND archived_at IS NULL))");

        Schema::create('weekly_work_schedule_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('weekly_work_schedule_id')->constrained('weekly_work_schedules')->restrictOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->foreignId('shift_id')->nullable()->constrained('shifts')->restrictOnDelete();
            $table->boolean('is_weekly_off')->default(false);
            $table->timestamps();

            $table->unique(['weekly_work_schedule_id', 'day_of_week'], 'weekly_schedule_day_unique');
            $table->index(['shift_id', 'is_weekly_off']);
        });

        DB::statement('ALTER TABLE weekly_work_schedule_days ADD CONSTRAINT weekly_schedule_day_range_check CHECK (day_of_week BETWEEN 0 AND 6)');
        DB::statement('ALTER TABLE weekly_work_schedule_days ADD CONSTRAINT weekly_schedule_day_shift_check CHECK ((is_weekly_off = 1 AND shift_id IS NULL) OR (is_weekly_off = 0 AND shift_id IS NOT NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('weekly_work_schedule_days');
        Schema::dropIfExists('weekly_work_schedules');
    }
};
