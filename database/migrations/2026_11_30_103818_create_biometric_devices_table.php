<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('office_id')->constrained('offices')->restrictOnDelete();
            $table->foreignId('registered_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('manufacturer', 80)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('source_timezone', 64);
            $table->enum('status', ['active', 'inactive', 'maintenance', 'archived'])->default('active');
            $table->dateTime('last_seen_at', 6)->nullable();
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->timestamps(6);

            $table->unique(['office_id', 'code'], 'biometric_devices_office_code_unique');
            $table->index(['office_id', 'status'], 'biometric_devices_office_status_index');
            $table->index(['status', 'last_synced_at'], 'biometric_devices_status_sync_index');
        });

        DB::statement("ALTER TABLE biometric_devices ADD CONSTRAINT biometric_devices_archive_state_check CHECK ((status = 'archived' AND archived_at IS NOT NULL) OR (status <> 'archived' AND archived_at IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_devices');
    }
};
