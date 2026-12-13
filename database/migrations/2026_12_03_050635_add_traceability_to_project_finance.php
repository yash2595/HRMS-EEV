<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addColumn('project_invoice_payments', 'idempotency_key', fn (Blueprint $table) => $table->char('idempotency_key', 64)->nullable());
        $this->addColumn('project_invoice_payments', 'entry_type', fn (Blueprint $table) => $table->enum('entry_type', ['receipt', 'reversal'])->default('receipt'));
        $this->addColumn('project_invoice_payments', 'reverses_payment_id', fn (Blueprint $table) => $table->unsignedBigInteger('reverses_payment_id')->nullable());
        $this->addIndex('project_invoice_payments', 'invoice_payment_idempotency_unique', fn (Blueprint $table) => $table->unique('idempotency_key', 'invoice_payment_idempotency_unique'));
        $this->addIndex('project_invoice_payments', 'invoice_payment_reversal_unique', fn (Blueprint $table) => $table->unique('reverses_payment_id', 'invoice_payment_reversal_unique'));
        $this->addIndex('project_invoice_payments', 'invoice_payment_identity_unique', fn (Blueprint $table) => $table->unique(['id', 'project_invoice_id'], 'invoice_payment_identity_unique'));
        $this->addForeignKey('project_invoice_payments', 'invoice_payment_reversal_invoice_fk', fn (Blueprint $table) => $table->foreign(['reverses_payment_id', 'project_invoice_id'], 'invoice_payment_reversal_invoice_fk')->references(['id', 'project_invoice_id'])->on('project_invoice_payments')->restrictOnDelete());

        $this->addColumn('project_revenue_records', 'financial_bucket', fn (Blueprint $table) => $table->enum('financial_bucket', ['contract', 'earned'])->nullable());
        $this->addColumn('project_revenue_records', 'amount_direction', fn (Blueprint $table) => $table->enum('amount_direction', ['credit', 'debit', 'legacy_unknown'])->default('legacy_unknown'));
        $this->addColumn('project_revenue_records', 'reverses_revenue_record_id', fn (Blueprint $table) => $table->unsignedBigInteger('reverses_revenue_record_id')->nullable());
        $this->addIndex('project_revenue_records', 'project_revenue_reversal_unique', fn (Blueprint $table) => $table->unique('reverses_revenue_record_id', 'project_revenue_reversal_unique'));
        $this->addForeignKey('project_revenue_records', 'project_revenue_reversal_fk', fn (Blueprint $table) => $table->foreign('reverses_revenue_record_id', 'project_revenue_reversal_fk')->references('id')->on('project_revenue_records')->restrictOnDelete());

        if ($this->hasIndex('employee_project_cost_allocations', 'employee_project_cost_allocations_tcr_entry_id_unique')) {
            Schema::table('employee_project_cost_allocations', fn (Blueprint $table) => $table->dropUnique('employee_project_cost_allocations_tcr_entry_id_unique'));
        }
        $this->addColumn('employee_project_cost_allocations', 'allocation_version', fn (Blueprint $table) => $table->unsignedSmallInteger('allocation_version')->default(1));
        $this->addColumn('employee_project_cost_allocations', 'supersedes_allocation_id', fn (Blueprint $table) => $table->unsignedBigInteger('supersedes_allocation_id')->nullable());
        $this->addColumn('employee_project_cost_allocations', 'salary_record_id', fn (Blueprint $table) => $table->unsignedBigInteger('salary_record_id')->nullable());
        $this->addColumn('employee_project_cost_allocations', 'monthly_employer_cost', fn (Blueprint $table) => $table->decimal('monthly_employer_cost', 16, 2)->nullable());
        $this->addColumn('employee_project_cost_allocations', 'cost_basis_hours', fn (Blueprint $table) => $table->unsignedSmallInteger('cost_basis_hours')->nullable());
        $this->addColumn('employee_project_cost_allocations', 'tcr_report_id', fn (Blueprint $table) => $table->unsignedBigInteger('tcr_report_id')->nullable());
        $this->addColumn('employee_project_cost_allocations', 'tcr_report_version', fn (Blueprint $table) => $table->unsignedSmallInteger('tcr_report_version')->nullable());
        $this->addColumn('employee_project_cost_allocations', 'adjustment_reason', fn (Blueprint $table) => $table->text('adjustment_reason')->nullable());
        $this->addIndex('employee_project_cost_allocations', 'employee_cost_entry_version_unique', fn (Blueprint $table) => $table->unique(['tcr_entry_id', 'allocation_version'], 'employee_cost_entry_version_unique'));
        $this->addIndex('employee_project_cost_allocations', 'employee_cost_successor_unique', fn (Blueprint $table) => $table->unique('supersedes_allocation_id', 'employee_cost_successor_unique'));
        $this->addForeignKey('employee_project_cost_allocations', 'employee_cost_supersedes_fk', fn (Blueprint $table) => $table->foreign('supersedes_allocation_id', 'employee_cost_supersedes_fk')->references('id')->on('employee_project_cost_allocations')->restrictOnDelete());
        $this->addForeignKey('employee_project_cost_allocations', 'employee_cost_salary_identity_fk', fn (Blueprint $table) => $table->foreign(['salary_record_id', 'employee_id'], 'employee_cost_salary_identity_fk')->references(['id', 'employee_id'])->on('employee_salary_records')->restrictOnDelete());
        $this->addForeignKey('employee_project_cost_allocations', 'employee_cost_tcr_report_identity_fk', fn (Blueprint $table) => $table->foreign(['tcr_report_id', 'employee_id'], 'employee_cost_tcr_report_identity_fk')->references(['id', 'employee_id'])->on('daily_tcr_reports')->restrictOnDelete());
        $this->addIndex('employee_project_cost_allocations', 'employee_cost_tcr_revision_index', fn (Blueprint $table) => $table->index(['project_id', 'tcr_report_id', 'tcr_report_version'], 'employee_cost_tcr_revision_index'));

        if (! Schema::hasTable('project_expense_documents')) {
            Schema::create('project_expense_documents', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->foreignId('project_expense_id')->constrained('project_expenses')->restrictOnDelete();
                $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
                $table->string('storage_disk', 32)->default('local');
                $table->string('storage_key', 512);
                $table->string('original_filename', 255);
                $table->string('mime_type', 127)->nullable();
                $table->unsignedBigInteger('file_size_bytes');
                $table->char('file_sha256', 64)->nullable();
                $table->enum('status', ['available', 'quarantined', 'removed'])->default('available');
                $table->timestamps(6);
                $table->unique(['storage_disk', 'storage_key'], 'project_expense_document_storage_unique');
                $table->index(['project_expense_id', 'status', 'created_at'], 'project_expense_document_status_index');
            });
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE expense_categories MODIFY cost_class ENUM('employee','fixed','vendor','other') NOT NULL");
            $this->addCheck('project_invoice_payments', 'invoice_payment_reversal_type_check', "entry_type = 'receipt' AND reverses_payment_id IS NULL OR entry_type = 'reversal' AND reverses_payment_id IS NOT NULL");
            $this->addCheck('employee_project_cost_allocations', 'employee_cost_snapshot_check', '(salary_record_id IS NULL AND monthly_employer_cost IS NULL AND cost_basis_hours IS NULL) OR (salary_record_id IS NOT NULL AND monthly_employer_cost IS NOT NULL AND cost_basis_hours > 0)');
            $this->addCheck('employee_project_cost_allocations', 'employee_cost_tcr_snapshot_check', '(tcr_report_id IS NULL AND tcr_report_version IS NULL) OR (tcr_report_id IS NOT NULL AND tcr_report_version IS NOT NULL)');
            $this->addCheck('employee_project_cost_allocations', 'employee_cost_version_history_check', '(allocation_version = 1 AND supersedes_allocation_id IS NULL AND adjustment_reason IS NULL) OR (allocation_version > 1 AND supersedes_allocation_id IS NOT NULL AND adjustment_reason IS NOT NULL AND CHAR_LENGTH(TRIM(adjustment_reason)) > 0)');
            $this->addCheck('project_expense_documents', 'project_expense_document_size_check', 'file_size_bytes > 0');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            if (DB::table('expense_categories')->where('cost_class', 'employee')->exists()) {
                throw new RuntimeException('Remove employee cost categories through an approved retention process before rolling back this migration.');
            }
            if (DB::table('project_expense_documents')->exists()
                || DB::table('project_invoice_payments')->whereNotNull('idempotency_key')->orWhere('entry_type', 'reversal')->exists()
                || DB::table('project_revenue_records')->whereNotNull('financial_bucket')->orWhereNotNull('reverses_revenue_record_id')->orWhere('amount_direction', '<>', 'legacy_unknown')->exists()
                || DB::table('employee_project_cost_allocations')->whereNotNull('salary_record_id')->orWhereNotNull('tcr_report_id')->orWhere('allocation_version', '>', 1)->exists()) {
                throw new RuntimeException('Finance traceability records exist; rollback would remove financial history and is blocked.');
            }
        }

        Schema::dropIfExists('project_expense_documents');
        $this->dropCheck('employee_project_cost_allocations', 'employee_cost_version_history_check');
        $this->dropCheck('employee_project_cost_allocations', 'employee_cost_tcr_snapshot_check');
        $this->dropCheck('employee_project_cost_allocations', 'employee_cost_snapshot_check');
        $this->dropCheck('project_invoice_payments', 'invoice_payment_reversal_type_check');

        $this->dropForeignKey('employee_project_cost_allocations', 'employee_cost_tcr_report_identity_fk');
        $this->dropForeignKey('employee_project_cost_allocations', 'employee_cost_salary_identity_fk');
        $this->dropForeignKey('employee_project_cost_allocations', 'employee_cost_supersedes_fk');
        $this->dropIndex('employee_project_cost_allocations', 'employee_cost_tcr_revision_index');
        $this->dropIndex('employee_project_cost_allocations', 'employee_cost_successor_unique');
        $this->dropIndex('employee_project_cost_allocations', 'employee_cost_entry_version_unique');
        $columns = ['allocation_version', 'supersedes_allocation_id', 'salary_record_id', 'monthly_employer_cost', 'cost_basis_hours', 'tcr_report_id', 'tcr_report_version', 'adjustment_reason'];
        Schema::table('employee_project_cost_allocations', function (Blueprint $table) use ($columns): void {
            $table->dropColumn(array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('employee_project_cost_allocations', $column))));
        });
        if (! $this->hasIndex('employee_project_cost_allocations', 'employee_project_cost_allocations_tcr_entry_id_unique')) {
            Schema::table('employee_project_cost_allocations', fn (Blueprint $table) => $table->unique('tcr_entry_id', 'employee_project_cost_allocations_tcr_entry_id_unique'));
        }

        $this->dropForeignKey('project_revenue_records', 'project_revenue_reversal_fk');
        $this->dropIndex('project_revenue_records', 'project_revenue_reversal_unique');
        $this->dropColumns('project_revenue_records', ['financial_bucket', 'amount_direction', 'reverses_revenue_record_id']);

        $this->dropForeignKey('project_invoice_payments', 'invoice_payment_reversal_invoice_fk');
        $this->dropIndex('project_invoice_payments', 'invoice_payment_identity_unique');
        $this->dropIndex('project_invoice_payments', 'invoice_payment_reversal_unique');
        $this->dropIndex('project_invoice_payments', 'invoice_payment_idempotency_unique');
        $this->dropColumns('project_invoice_payments', ['idempotency_key', 'entry_type', 'reverses_payment_id']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE expense_categories MODIFY cost_class ENUM('fixed','vendor','other') NOT NULL");
        }
    }

    private function addColumn(string $tableName, string $column, Closure $definition): void
    {
        if (! Schema::hasColumn($tableName, $column)) {
            Schema::table($tableName, $definition);
        }
    }

    private function addIndex(string $tableName, string $index, Closure $definition): void
    {
        if (! $this->hasIndex($tableName, $index)) {
            Schema::table($tableName, $definition);
        }
    }

    private function addForeignKey(string $tableName, string $foreignKey, Closure $definition): void
    {
        if (! $this->hasForeignKey($tableName, $foreignKey)) {
            Schema::table($tableName, $definition);
        }
    }

    private function addCheck(string $tableName, string $name, string $expression): void
    {
        if (! $this->hasCheck($tableName, $name)) {
            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    private function dropColumns(string $tableName, array $columns): void
    {
        $existing = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($tableName, $column)));
        if ($existing !== []) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($existing));
        }
    }

    private function dropIndex(string $tableName, string $index): void
    {
        if ($this->hasIndex($tableName, $index)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($index));
        }
    }

    private function dropForeignKey(string $tableName, string $foreignKey): void
    {
        if ($this->hasForeignKey($tableName, $foreignKey)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($foreignKey));
        }
    }

    private function dropCheck(string $tableName, string $name): void
    {
        if ($this->hasCheck($tableName, $name)) {
            DB::statement("ALTER TABLE {$tableName} DROP CHECK {$name}");
        }
    }

    private function hasIndex(string $tableName, string $index): bool
    {
        return Schema::hasIndex($tableName, $index);
    }

    private function hasForeignKey(string $tableName, string $foreignKey): bool
    {
        if (DB::getDriverName() === 'mysql') {
            return DB::table('information_schema.table_constraints')->where('constraint_schema', DB::getDatabaseName())->where('table_name', $tableName)->where('constraint_name', $foreignKey)->where('constraint_type', 'FOREIGN KEY')->exists();
        }

        return Schema::hasForeignKey($tableName, $this->foreignKeyColumns($foreignKey));
    }

    private function hasCheck(string $tableName, string $name): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return false;
        }

        return DB::table('information_schema.table_constraints')->where('constraint_schema', DB::getDatabaseName())->where('table_name', $tableName)->where('constraint_name', $name)->where('constraint_type', 'CHECK')->exists();
    }

    private function foreignKeyColumns(string $foreignKey): array
    {
        return match ($foreignKey) {
            'invoice_payment_reversal_invoice_fk' => ['reverses_payment_id', 'project_invoice_id'],
            'employee_cost_supersedes_fk' => ['supersedes_allocation_id'],
            'employee_cost_salary_identity_fk' => ['salary_record_id', 'employee_id'],
            'employee_cost_tcr_report_identity_fk' => ['tcr_report_id', 'employee_id'],
            'project_revenue_reversal_fk' => ['reverses_revenue_record_id'],
            default => throw new RuntimeException('Unknown finance migration foreign key.'),
        };
    }
};
