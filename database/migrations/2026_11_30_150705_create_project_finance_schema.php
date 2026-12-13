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
        Schema::create('vendors', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('vendor_code', 48)->unique();
            $table->string('name', 190);
            $table->string('contact_name', 160)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address', 255)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps(6);
            $table->index(['name', 'status'], 'vendor_name_status_index');
        });

        Schema::create('project_revenue_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('revenue_type', ['contract_value', 'earned', 'adjustment']);
            $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->date('recognized_on');
            $table->string('reference', 120)->nullable();
            $table->text('description')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'void'])->default('pending');
            $table->timestamps(6);
            $table->index(['project_id', 'status', 'recognized_on'], 'project_revenue_status_date_index');
            $table->index(['revenue_type', 'recognized_on'], 'project_revenue_type_date_index');
        });
        DB::statement('ALTER TABLE project_revenue_records ADD CONSTRAINT project_revenue_amount_check CHECK (amount >= 0)');

        Schema::create('project_invoices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('invoice_number', 80);
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->decimal('amount_before_tax', 16, 2);
            $table->decimal('tax_amount', 16, 2)->default(0);
            $table->char('currency', 3)->default('INR');
            $table->enum('status', ['draft', 'pending_approval', 'issued', 'partially_paid', 'paid', 'overdue', 'cancelled'])->default('draft');
            $table->string('storage_key', 512)->nullable();
            $table->timestamps(6);
            $table->unique(['project_id', 'invoice_number'], 'project_invoice_number_unique');
            $table->unique(['id', 'project_id'], 'project_invoice_identity_unique');
            $table->index(['status', 'due_on'], 'project_invoice_status_due_index');
            $table->index(['project_id', 'issued_on'], 'project_invoice_project_issued_index');
        });
        DB::statement('ALTER TABLE project_invoices ADD CONSTRAINT project_invoice_dates_check CHECK (due_on IS NULL OR due_on >= issued_on)');
        DB::statement('ALTER TABLE project_invoices ADD CONSTRAINT project_invoice_amount_check CHECK (amount_before_tax >= 0 AND tax_amount >= 0)');

        Schema::create('project_invoice_payments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_invoice_id')->constrained('project_invoices')->restrictOnDelete();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('paid_on');
            $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->string('payment_reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps(6);
            $table->index(['project_invoice_id', 'paid_on'], 'invoice_payment_date_index');
        });
        DB::statement('ALTER TABLE project_invoice_payments ADD CONSTRAINT invoice_payment_amount_check CHECK (amount > 0)');

        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('name', 120)->unique();
            $table->enum('cost_class', ['fixed', 'vendor', 'other']);
            $table->enum('allocation_method', ['direct', 'equal', 'by_project_hours', 'manual'])->default('direct');
            $table->boolean('approval_required')->default(true);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps(6);
        });

        Schema::create('project_expenses', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained('projects')->restrictOnDelete();
            $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('description', 500);
            $table->string('vendor_invoice_number', 100)->nullable();
            $table->date('expense_date');
            $table->date('paid_on')->nullable();
            $table->decimal('amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->enum('approval_status', ['pending', 'approved', 'rejected', 'cancelled'])->default('pending');
            $table->enum('payment_status', ['unpaid', 'partially_paid', 'paid', 'not_applicable'])->default('unpaid');
            $table->string('storage_key', 512)->nullable();
            $table->timestamps(6);
            $table->index(['project_id', 'expense_date', 'approval_status'], 'expense_project_date_status_index');
            $table->index(['vendor_id', 'vendor_invoice_number'], 'expense_vendor_invoice_index');
            $table->index(['expense_category_id', 'expense_date'], 'expense_category_date_index');
        });
        DB::statement('ALTER TABLE project_expenses ADD CONSTRAINT project_expense_amount_check CHECK (amount >= 0)');
        DB::statement('ALTER TABLE project_expenses ADD CONSTRAINT project_expense_paid_date_check CHECK (paid_on IS NULL OR paid_on >= expense_date)');

        Schema::create('project_expense_allocations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('project_expense_id')->constrained('project_expenses')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->decimal('allocated_amount', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->enum('allocation_method', ['manual', 'equal', 'by_project_hours', 'direct']);
            $table->foreignId('allocated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('allocated_at_utc', 6);
            $table->timestamps(6);
            $table->unique(['project_expense_id', 'project_id'], 'project_expense_allocation_unique');
            $table->index(['project_id', 'allocated_at_utc'], 'project_expense_allocation_project_index');
        });
        DB::statement('ALTER TABLE project_expense_allocations ADD CONSTRAINT project_expense_allocation_amount_check CHECK (allocated_amount > 0)');

        Schema::create('employee_project_cost_allocations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('tcr_entry_id')->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->unsignedSmallInteger('approved_minutes');
            $table->decimal('hourly_cost_rate', 14, 4);
            $table->decimal('allocated_cost', 16, 2);
            $table->char('currency', 3)->default('INR');
            $table->unsignedSmallInteger('calculation_version')->default(1);
            $table->dateTime('calculated_at_utc', 6);
            $table->timestamps(6);
            $table->foreign(['tcr_entry_id', 'employee_id', 'project_id'], 'cost_allocation_tcr_identity_fk')->references(['id', 'employee_id', 'project_id'])->on('tcr_entries')->restrictOnDelete();
            $table->index(['project_id', 'calculated_at_utc'], 'employee_cost_project_date_index');
            $table->index(['employee_id', 'calculated_at_utc'], 'employee_cost_employee_date_index');
        });
        DB::statement('ALTER TABLE employee_project_cost_allocations ADD CONSTRAINT employee_project_cost_values_check CHECK (approved_minutes > 0 AND hourly_cost_rate >= 0 AND allocated_cost >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_project_cost_allocations');
        Schema::dropIfExists('project_expense_allocations');
        Schema::dropIfExists('project_expenses');
        Schema::dropIfExists('expense_categories');
        Schema::dropIfExists('project_invoice_payments');
        Schema::dropIfExists('project_invoices');
        Schema::dropIfExists('project_revenue_records');
        Schema::dropIfExists('vendors');
    }
};
