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
        Schema::create('leave_types', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_paid')->default(true);
            $table->boolean('requires_supporting_document')->default(false);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps(6);
            $table->index(['status', 'is_paid'], 'leave_types_status_paid_index');
        });

        Schema::create('leave_policies', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48);
            $table->unsignedSmallInteger('version');
            $table->string('name', 160);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['code', 'version'], 'leave_policy_version_unique');
            $table->index(['status', 'effective_from', 'effective_to'], 'leave_policy_effective_index');
        });

        DB::statement('ALTER TABLE leave_policies ADD CONSTRAINT leave_policy_dates_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('leave_policy_leave_types', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('leave_policy_id')->constrained('leave_policies')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->unsignedSmallInteger('minimum_service_months')->default(0);
            $table->decimal('annual_entitlement_days', 8, 3)->default(0);
            $table->decimal('monthly_accrual_days', 8, 3)->default(0);
            $table->decimal('maximum_carry_forward_days', 8, 3)->default(0);
            $table->boolean('allow_half_day')->default(true);
            $table->timestamps(6);
            $table->unique(['leave_policy_id', 'leave_type_id'], 'leave_policy_type_unique');
        });

        DB::statement('ALTER TABLE leave_policy_leave_types ADD CONSTRAINT leave_policy_type_amounts_check CHECK (annual_entitlement_days >= 0 AND monthly_accrual_days >= 0 AND maximum_carry_forward_days >= 0)');

        Schema::create('leave_balances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->foreignId('leave_policy_id')->constrained('leave_policies')->restrictOnDelete();
            $table->unsignedSmallInteger('period_year');
            $table->decimal('opening_days', 8, 3)->default(0);
            $table->decimal('accrued_days', 8, 3)->default(0);
            $table->decimal('used_days', 8, 3)->default(0);
            $table->decimal('pending_days', 8, 3)->default(0);
            $table->decimal('adjusted_days', 8, 3)->default(0);
            $table->timestamps(6);
            $table->unique(['employee_id', 'leave_type_id', 'period_year'], 'employee_leave_balance_period_unique');
            $table->unique(['id', 'employee_id'], 'leave_balance_employee_identity');
            $table->foreign(['leave_policy_id', 'leave_type_id'], 'leave_balance_policy_type_fk')->references(['leave_policy_id', 'leave_type_id'])->on('leave_policy_leave_types')->restrictOnDelete();
            $table->index(['employee_id', 'period_year'], 'leave_balance_employee_year_index');
        });

        DB::statement('ALTER TABLE leave_balances ADD CONSTRAINT leave_balance_amounts_check CHECK (opening_days >= 0 AND accrued_days >= 0 AND used_days >= 0 AND pending_days >= 0)');

        Schema::create('leave_applications', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained('leave_types')->restrictOnDelete();
            $table->foreignId('leave_policy_id')->constrained('leave_policies')->restrictOnDelete();
            $table->foreignId('supporting_document_id')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('requested_days', 7, 3);
            $table->boolean('half_day')->default(false);
            $table->enum('pay_classification', ['policy_decided', 'paid', 'unpaid'])->default('policy_decided');
            $table->text('reason');
            $table->enum('status', ['pending', 'approved', 'rejected', 'withdrawn', 'clarification_required'])->default('pending');
            $table->dateTime('submitted_at_utc', 6);
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'employee_id'], 'leave_application_identity_unique');
            $table->foreign(['leave_policy_id', 'leave_type_id'], 'leave_application_policy_type_fk')->references(['leave_policy_id', 'leave_type_id'])->on('leave_policy_leave_types')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'starts_on'], 'leave_application_employee_status_index');
            $table->index(['reviewed_by_user_id', 'status', 'submitted_at_utc'], 'leave_application_review_queue_index');
            $table->foreign(['supporting_document_id', 'employee_id'], 'leave_support_document_employee_fk')->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE leave_applications ADD CONSTRAINT leave_application_dates_check CHECK (ends_on >= starts_on)');
        DB::statement('ALTER TABLE leave_applications ADD CONSTRAINT leave_application_days_check CHECK (requested_days > 0 AND requested_days <= (DATEDIFF(ends_on, starts_on) + 1))');

        Schema::create('leave_balance_transactions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('leave_balance_id');
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedBigInteger('leave_application_id')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('transaction_type', ['accrual', 'usage', 'reversal', 'adjustment', 'expiry']);
            $table->decimal('days_delta', 8, 3);
            $table->decimal('balance_after_days', 8, 3);
            $table->char('idempotency_key', 64)->unique();
            $table->string('reason', 255)->nullable();
            $table->date('effective_date');
            $table->dateTime('created_at_utc', 6);
            $table->foreign(['leave_balance_id', 'employee_id'], 'leave_transaction_balance_employee_fk')->references(['id', 'employee_id'])->on('leave_balances')->restrictOnDelete();
            $table->foreign(['leave_application_id', 'employee_id'], 'leave_transaction_application_employee_fk')->references(['id', 'employee_id'])->on('leave_applications')->restrictOnDelete();
            $table->index(['leave_balance_id', 'effective_date'], 'leave_balance_transaction_history_index');
        });

        DB::statement('ALTER TABLE leave_balance_transactions ADD CONSTRAINT leave_balance_transaction_balance_check CHECK (balance_after_days >= 0 AND days_delta <> 0)');

        Schema::create('holidays', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->unsignedBigInteger('scope_office_id')->nullable()->storedAs('COALESCE(`office_id`, 0)');
            $table->string('name', 160);
            $table->date('holiday_date');
            $table->enum('holiday_type', ['public', 'company', 'optional'])->default('company');
            $table->enum('status', ['active', 'cancelled'])->default('active');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->unique(['scope_office_id', 'holiday_date'], 'holiday_scope_date_unique');
            $table->index(['holiday_date', 'status'], 'holiday_date_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('leave_balance_transactions');
        Schema::dropIfExists('leave_applications');
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_policy_leave_types');
        Schema::dropIfExists('leave_policies');
        Schema::dropIfExists('leave_types');
    }
};
