<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['project_revenue_records', 'project_invoices', 'project_expenses'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'deleted_at')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->softDeletes();
                });
            }
        }

        if (Schema::hasTable('project_expenses')) {
            Schema::table('project_expenses', function (Blueprint $table): void {
                $table->unique(['vendor_id', 'vendor_invoice_number'], 'expense_vendor_invoice_unique');
            });
        }

        if (! Schema::hasTable('finance_period_locks')) {
            Schema::create('finance_period_locks', function (Blueprint $table): void {
                $table->id();
                $table->string('period_month', 7)->unique();
                $table->unsignedBigInteger('locked_by_user_id');
                $table->string('reason', 1000);
                $table->timestamp('locked_at_utc');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_period_locks');

        if (Schema::hasTable('project_expenses')) {
            Schema::table('project_expenses', function (Blueprint $table): void {
                $table->dropUnique('expense_vendor_invoice_unique');
            });
        }

        foreach (['project_revenue_records', 'project_invoices', 'project_expenses'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'deleted_at')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropSoftDeletes();
                });
            }
        }
    }
};
