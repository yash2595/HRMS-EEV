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
        Schema::create('employee_office_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('office_id')->constrained('offices')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['active', 'scheduled', 'cancelled'])->default('scheduled');
            $table->dateTime('effective_from_utc', 6);
            $table->dateTime('effective_to_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'effective_from_utc'], 'employee_office_start_unique');
            $table->index(['employee_id', 'status', 'effective_from_utc', 'effective_to_utc'], 'employee_office_effective_index');
            $table->index(['office_id', 'status', 'effective_to_utc'], 'employee_office_scope_index');
        });
        DB::statement('ALTER TABLE employee_office_assignments ADD CONSTRAINT employee_office_period_check CHECK (effective_to_utc IS NULL OR effective_to_utc > effective_from_utc)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_office_assignments');
    }
};
