<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server visibility for rejected desktop activity intervals
 * (2026-12-14): previously a rejected batch left no server-side trace,
 * so "4 rejected retained" on the companion was unexplainable from the
 * portal. One row per interval in a rejected sync (batch or singleton),
 * written outside the sync transaction so the rejection itself is
 * recorded even though the batch rolled back.
 *
 * There is deliberately NO requeue: a rejected interval is evidence the
 * server refused (outside session, overlap, stale, lease invalid...).
 * Re-accepting it later would rewrite attendance history; corrections
 * go through the attendance-correction flow instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('desktop_sync_rejections')) {
            return;
        }

        Schema::create('desktop_sync_rejections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('desktop_device_id')->nullable()->constrained('desktop_devices')->nullOnDelete();
            $table->string('client_event_uuid', 64)->nullable();
            $table->string('error_code', 64);
            $table->string('message', 500)->nullable();
            $table->dateTime('interval_started_at_utc', 6)->nullable();
            $table->dateTime('interval_ended_at_utc', 6)->nullable();
            $table->dateTime('created_at', 6)->nullable();

            $table->index(['employee_id', 'created_at'], 'desktop_sync_rejections_employee_time_index');
            $table->index(['error_code', 'created_at'], 'desktop_sync_rejections_code_time_index');
            $table->index('client_event_uuid', 'desktop_sync_rejections_event_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_sync_rejections');
    }
};
