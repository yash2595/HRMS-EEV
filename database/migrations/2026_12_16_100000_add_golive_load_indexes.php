<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Go-live load audit 2026-12-16 (additive, index-only):
 *
 * - Idle-episode lookup on desktop_activity_intervals was the one hot
 *   query with type=ALL / key=NULL / filesort in live EXPLAINs. The
 *   composite matches device + state + time-range episode scans.
 * - Queue pop on jobs only had (queue); the worker query filters by
 *   queue + reserved_at + available_at, so index that exact shape.
 *
 * Both are safe on a live table at current scale (intervals empty at
 * go-live); on a large existing table run during a quiet window.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('desktop_activity_intervals')
            && Schema::hasColumn('desktop_activity_intervals', 'desktop_device_id')
            && Schema::hasColumn('desktop_activity_intervals', 'activity_state')
            && Schema::hasColumn('desktop_activity_intervals', 'ended_at_utc')
            && Schema::hasColumn('desktop_activity_intervals', 'started_at_utc')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->index(
                    ['desktop_device_id', 'activity_state', 'ended_at_utc', 'started_at_utc'],
                    'desktop_activity_idle_episode_index'
                );
            });
        }

        if (Schema::hasTable('jobs')
            && Schema::hasColumn('jobs', 'queue')
            && Schema::hasColumn('jobs', 'reserved_at')
            && Schema::hasColumn('jobs', 'available_at')) {
            Schema::table('jobs', function (Blueprint $table): void {
                $table->index(
                    ['queue', 'reserved_at', 'available_at', 'id'],
                    'jobs_queue_reserved_available_index'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('desktop_activity_intervals')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->dropIndex('desktop_activity_idle_episode_index');
            });
        }

        if (Schema::hasTable('jobs')) {
            Schema::table('jobs', function (Blueprint $table): void {
                $table->dropIndex('jobs_queue_reserved_available_index');
            });
        }
    }
};
