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
        Schema::create('shifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name', 120);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_duration_minutes')->default(0);
            $table->unsignedSmallInteger('arrival_grace_minutes')->default(0);
            $table->unsignedSmallInteger('departure_grace_minutes')->default(0);
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['code', 'version'], 'shifts_code_version_unique');
            $table->index(['status', 'code']);
        });

        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_duration_check CHECK (start_time <> end_time AND break_duration_minutes < CASE WHEN TIME_TO_SEC(end_time) > TIME_TO_SEC(start_time) THEN (TIME_TO_SEC(end_time) - TIME_TO_SEC(start_time)) / 60 ELSE 1440 - (TIME_TO_SEC(start_time) - TIME_TO_SEC(end_time)) / 60 END)');
        DB::statement('ALTER TABLE shifts ADD CONSTRAINT shifts_grace_check CHECK (arrival_grace_minutes <= 240 AND departure_grace_minutes <= 240)');
        DB::statement("ALTER TABLE shifts ADD CONSTRAINT shifts_archive_state_check CHECK ((status = 'archived' AND archived_at IS NOT NULL) OR (status <> 'archived' AND archived_at IS NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shifts');
    }
};
