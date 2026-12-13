<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_activity')) {
            Schema::create('login_activity', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
                $table->foreignId('system_access_session_id')->nullable()->constrained('system_access_sessions')->nullOnDelete();
                // login | logout (a logout with location_result=replaced_by_new_login
                // means the session was closed by a newer sign-in, see
                // SystemAccessSessionService::recordLogin).
                $table->string('event', 16);
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                // web | desktop (Electron companion) | unknown
                $table->string('client_type', 32)->nullable();
                // verified | not_provided | outside_geofence | inaccurate | unavailable | replaced_by_new_login
                $table->string('location_result', 32)->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->decimal('accuracy_meters', 10, 2)->nullable();
                $table->dateTime('occurred_at_utc', 6);
                $table->timestamps(6);
                $table->index(['user_id', 'occurred_at_utc'], 'login_activity_user_time_index');
                $table->index(['employee_id', 'occurred_at_utc'], 'login_activity_employee_time_index');
                $table->index(['event', 'occurred_at_utc'], 'login_activity_event_time_index');
            });
        }
    }

    public function down(): void
    {
        // Login activity is an audit trail: refuse to drop it while rows exist.
        if (Schema::hasTable('login_activity') && DB::table('login_activity')->exists()) {
            throw new RuntimeException('Cannot roll back the login_activity table while login activity records exist; export/retain the records and use a forward migration.');
        }

        Schema::dropIfExists('login_activity');
    }
};
