<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('team_id')->constrained('teams')->restrictOnDelete();
            $table->enum('membership_type', ['primary', 'secondary'])->default('primary');
            $table->enum('status', ['active', 'scheduled', 'ended', 'cancelled'])->default('active');
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END"
            );
            $table->unsignedBigInteger('active_team_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `team_id` ELSE NULL END"
            );
            $table->unsignedBigInteger('active_primary_employee_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' AND `membership_type` = 'primary' THEN `employee_id` ELSE NULL END"
            );
            $table->timestamps();

            $table->unique(['active_employee_id', 'active_team_id'], 'team_members_active_pair_unique');
            $table->unique('active_primary_employee_id', 'team_members_active_primary_employee_unique');
            $table->index(['employee_id', 'status', 'effective_from'], 'team_members_employee_status_from_index');
            $table->index(['team_id', 'status', 'effective_from'], 'team_members_team_status_from_index');
            $table->index('effective_to');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE team_members
            ADD CONSTRAINT team_members_effective_dates_check
                CHECK (effective_to IS NULL OR effective_to > effective_from)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('team_members');
    }
};
