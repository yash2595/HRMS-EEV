<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('designation_id')->constrained('designations')->restrictOnDelete();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->string('employee_number', 32)->unique();
            $table->date('employment_started_at');
            $table->date('employment_ended_at')->nullable();
            $table->enum('status', ['active', 'inactive', 'suspended', 'archived'])->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['designation_id', 'status']);
            $table->index(['office_id', 'status']);
            $table->index(['status', 'archived_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE employees
            ADD CONSTRAINT employees_employment_dates_check
                CHECK (employment_ended_at IS NULL OR employment_ended_at >= employment_started_at)
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE employees
            ADD CONSTRAINT employees_archive_state_check
                CHECK (
                    (status = 'archived' AND archived_at IS NOT NULL)
                    OR (status <> 'archived' AND archived_at IS NULL)
                )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
