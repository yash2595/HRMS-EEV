<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->char('playback_session_id', 36)->nullable()->after('watched_seconds');
            $table->char('last_event_id', 36)->nullable()->after('playback_session_id');
            $table->unsignedInteger('last_event_sequence')->default(0)->after('last_event_id');
            $table->enum('tracking_state', ['legacy', 'server_tracked'])->default('legacy')->after('last_event_sequence');
        });

        DB::statement("ALTER TABLE employee_orientation_video_progress ADD CONSTRAINT orientation_tracking_state_check CHECK ((tracking_state = 'legacy' AND playback_session_id IS NULL AND last_event_id IS NULL AND last_event_sequence = 0) OR (tracking_state = 'server_tracked' AND playback_session_id IS NOT NULL AND last_event_id IS NOT NULL AND last_event_sequence >= 1))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employee_orientation_video_progress DROP CHECK orientation_tracking_state_check');
        Schema::table('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->dropColumn(['playback_session_id', 'last_event_id', 'last_event_sequence', 'tracking_state']);
        });
    }
};
