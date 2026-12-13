<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('reports_to_employee_id')->constrained('employees')->restrictOnDelete();
            $table->enum('relationship_type', ['primary', 'matrix', 'functional'])->default('primary');
            $table->enum('status', ['active', 'scheduled', 'ended', 'cancelled'])->default('active');
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->unsignedBigInteger('active_primary_employee_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' AND `relationship_type` = 'primary' THEN `employee_id` ELSE NULL END"
            );
            $table->unsignedBigInteger('active_assignment_employee_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END"
            );
            $table->unsignedBigInteger('active_assignment_manager_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `reports_to_employee_id` ELSE NULL END"
            );
            $table->string('active_assignment_type', 16)->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `relationship_type` ELSE NULL END"
            );
            $table->timestamps();

            $table->unique('active_primary_employee_id', 'reporting_active_primary_employee_unique');
            $table->unique(
                ['active_assignment_employee_id', 'active_assignment_manager_id', 'active_assignment_type'],
                'reporting_active_assignment_unique'
            );
            $table->unique(
                ['employee_id', 'reports_to_employee_id', 'relationship_type', 'effective_from'],
                'reporting_assignment_start_unique'
            );
            $table->index(['employee_id', 'status', 'effective_from'], 'reporting_employee_status_from_index');
            $table->index(['reports_to_employee_id', 'status', 'effective_from'], 'reporting_manager_status_from_index');
            $table->index('effective_to');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE reporting_relationships
            ADD CONSTRAINT reporting_relationship_not_self_check
                CHECK (employee_id <> reports_to_employee_id)
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE reporting_relationships
            ADD CONSTRAINT reporting_effective_dates_check
                CHECK (effective_to IS NULL OR effective_to > effective_from)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('reporting_relationships');
    }
};
