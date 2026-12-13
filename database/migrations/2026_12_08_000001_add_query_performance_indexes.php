<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(['notifiable_type', 'notifiable_id', 'channel', 'read_at', 'created_at'], 'notifications_in_app_user_index');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->index(['status', 'archived_at', 'employment_ended_at'], 'employees_active_scope_index');
        });

        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->index(['status', 'last_heartbeat_at_utc'], 'desktop_devices_status_heartbeat_index');
        });
    }

    public function down(): void
    {
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->dropIndex('desktop_devices_status_heartbeat_index');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_active_scope_index');
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_in_app_user_index');
        });
    }
};
