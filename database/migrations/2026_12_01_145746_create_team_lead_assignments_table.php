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
        Schema::create('team_lead_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('team_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['scheduled', 'active', 'ended', 'cancelled'])->default('active');
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->foreignId('terminated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('termination_recorded_at', 6)->nullable();
            $table->enum('termination_reason', ['completed', 'removed', 'replaced', 'membership_transfer', 'employee_archived'])->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->enum('cancellation_reason', ['removed', 'membership_transfer', 'employee_archived'])->nullable();
            $table->unsignedBigInteger('active_team_id')->nullable()->storedAs(
                "CASE WHEN `status` = 'active' THEN `team_id` ELSE NULL END"
            );
            $table->timestamps(6);

            $table->unique('active_team_id', 'team_lead_active_team_unique');
            $table->unique(['team_id', 'employee_id', 'effective_from'], 'team_lead_assignment_start_unique');
            $table->index(['team_id', 'status', 'effective_from', 'effective_to'], 'team_lead_team_status_period_index');
            $table->index(['employee_id', 'status', 'effective_from'], 'team_lead_employee_status_from_index');
            $table->index(['assigned_by_user_id', 'created_at'], 'team_lead_assigner_created_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE team_lead_assignments
            ADD CONSTRAINT team_lead_effective_dates_check
                CHECK (effective_to IS NULL OR effective_to > effective_from)
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE team_lead_assignments
            ADD CONSTRAINT team_lead_cancellation_state_check
                CHECK (
                    (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancellation_reason IS NOT NULL)
                    OR (status <> 'cancelled' AND cancelled_at IS NULL AND cancelled_by_user_id IS NULL AND cancellation_reason IS NULL)
                )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE team_lead_assignments
            ADD CONSTRAINT team_lead_termination_state_check
                CHECK (
                    (termination_recorded_at IS NULL AND terminated_by_user_id IS NULL AND termination_reason IS NULL)
                    OR (termination_recorded_at IS NOT NULL AND termination_reason IS NOT NULL)
                )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE team_lead_assignments
            ADD CONSTRAINT team_lead_ended_state_check
                CHECK (status <> 'ended' OR (effective_to IS NOT NULL AND termination_recorded_at IS NOT NULL AND termination_reason IS NOT NULL))
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_lead_assignments');
    }
};
