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
        Schema::create('salary_components', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 120)->unique();
            $table->enum('component_type', ['earning', 'deduction', 'employer_contribution']);
            $table->boolean('taxable')->default(false);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps(6);
        });

        Schema::create('employee_salary_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('supersedes_salary_record_id')->nullable()->constrained('employee_salary_records')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->enum('pay_frequency', ['monthly', 'annual', 'hourly'])->default('monthly');
            $table->decimal('gross_amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->enum('status', ['draft', 'active', 'superseded', 'archived'])->default('draft');
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN `status` = 'active' THEN `employee_id` ELSE NULL END");
            $table->timestamps(6);
            $table->unique(['employee_id', 'effective_from'], 'employee_salary_effective_from_unique');
            $table->unique(['id', 'employee_id'], 'employee_salary_identity_unique');
            $table->unique('active_employee_id', 'employee_active_salary_unique');
            $table->index(['employee_id', 'effective_from', 'effective_to'], 'employee_salary_history_index');
        });
        DB::statement('ALTER TABLE employee_salary_records ADD CONSTRAINT employee_salary_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');
        DB::statement('ALTER TABLE employee_salary_records ADD CONSTRAINT employee_salary_amount_check CHECK (gross_amount >= 0)');

        Schema::create('employee_salary_components', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_salary_record_id');
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('salary_component_id')->constrained('salary_components')->restrictOnDelete();
            $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->timestamps(6);
            $table->unique(['employee_salary_record_id', 'salary_component_id'], 'salary_record_component_unique');
            $table->foreign(['employee_salary_record_id', 'employee_id'], 'salary_component_employee_record_fk')->references(['id', 'employee_id'])->on('employee_salary_records')->restrictOnDelete();
            $table->index(['employee_id', 'salary_component_id'], 'employee_salary_component_employee_index');
        });
        DB::statement('ALTER TABLE employee_salary_components ADD CONSTRAINT employee_salary_component_amount_check CHECK (amount >= 0)');

        Schema::create('salary_slips', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_salary_record_id')->nullable();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->nullable();
            $table->enum('status', ['available', 'superseded', 'revoked'])->default('available');
            $table->dateTime('uploaded_at_utc', 6);
            $table->timestamps(6);
            $table->unique(['employee_id', 'period_year', 'period_month'], 'employee_salary_slip_period_unique');
            $table->foreign(['employee_salary_record_id', 'employee_id'], 'salary_slip_salary_employee_fk')->references(['id', 'employee_id'])->on('employee_salary_records')->restrictOnDelete();
            $table->index(['employee_id', 'period_year', 'period_month'], 'salary_slip_employee_period_index');
        });
        DB::statement('ALTER TABLE salary_slips ADD CONSTRAINT salary_slip_period_check CHECK (period_year >= 2000 AND period_month BETWEEN 1 AND 12 AND size_bytes > 0)');

        Schema::create('form16_documents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('assessment_year', 9);
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->nullable();
            $table->enum('status', ['available', 'superseded', 'revoked'])->default('available');
            $table->dateTime('uploaded_at_utc', 6);
            $table->timestamps(6);
            $table->unique(['employee_id', 'assessment_year'], 'employee_form16_year_unique');
            $table->index(['assessment_year', 'status'], 'form16_year_status_index');
        });
        DB::statement('ALTER TABLE form16_documents ADD CONSTRAINT form16_document_size_check CHECK (size_bytes > 0)');

        Schema::create('salary_adjustment_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_salary_record_id')->nullable();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('adjustment_type', ['salary_revision', 'one_time_earning', 'one_time_deduction', 'payroll_adjustment']);
            $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->date('effective_on')->nullable();
            $table->text('reason');
            $table->enum('status', ['submitted', 'hr_review', 'pending_approval', 'approved', 'rejected', 'withdrawn'])->default('submitted');
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps(6);
            $table->foreign(['employee_salary_record_id', 'employee_id'], 'salary_adjustment_record_employee_fk')->references(['id', 'employee_id'])->on('employee_salary_records')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'effective_on'], 'salary_adjustment_employee_status_index');
            $table->index(['status', 'created_at'], 'salary_adjustment_review_queue_index');
        });
        DB::statement('ALTER TABLE salary_adjustment_requests ADD CONSTRAINT salary_adjustment_amount_check CHECK (amount > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('salary_adjustment_requests');
        Schema::dropIfExists('form16_documents');
        Schema::dropIfExists('salary_slips');
        Schema::dropIfExists('employee_salary_components');
        Schema::dropIfExists('employee_salary_records');
        Schema::dropIfExists('salary_components');
    }
};
