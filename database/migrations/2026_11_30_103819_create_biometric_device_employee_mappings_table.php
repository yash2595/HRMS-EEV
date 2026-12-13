<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_device_employee_mappings', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('device_id')->constrained('biometric_devices')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('external_employee_identifier', 128)->charset('ascii')->collation('ascii_bin');
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->enum('status', ['scheduled', 'active', 'ended', 'cancelled'])->default('scheduled');
            $table->unsignedBigInteger('active_device_id')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `device_id` ELSE NULL END");
            $table->string('active_external_identifier', 128)->charset('ascii')->collation('ascii_bin')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `external_employee_identifier` ELSE NULL END");
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END");
            $table->timestamps(6);

            $table->unique(['active_device_id', 'active_external_identifier'], 'biometric_active_external_unique');
            $table->unique(['active_device_id', 'active_employee_id'], 'biometric_active_employee_unique');
            $table->unique(['device_id', 'external_employee_identifier', 'effective_from'], 'biometric_mapping_identity_start_unique');
            $table->unique(['id', 'device_id', 'employee_id'], 'biometric_mapping_identity_unique');
            $table->index(['device_id', 'external_employee_identifier', 'effective_from'], 'biometric_mapping_external_period_index');
            $table->index(['employee_id', 'effective_from', 'effective_to'], 'biometric_mapping_employee_period_index');
            $table->index(['device_id', 'status', 'effective_from'], 'biometric_mapping_device_status_index');
        });

        DB::statement('ALTER TABLE biometric_device_employee_mappings ADD CONSTRAINT biometric_mapping_dates_check CHECK (effective_to IS NULL OR effective_to > effective_from)');
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_device_employee_mappings');
    }
};
