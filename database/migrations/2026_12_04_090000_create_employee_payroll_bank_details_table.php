<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_payroll_bank_details', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees')->restrictOnDelete();
            $table->string('account_holder_name', 160);
            $table->string('bank_name', 120);
            $table->text('account_number');
            $table->char('ifsc_code', 11);
            $table->foreignId('proof_document_id')->nullable();
            $table->enum('verification_status', ['pending', 'verified', 'rejected'])->default('pending');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->foreign(['proof_document_id', 'employee_id'], 'payroll_bank_proof_employee_fk')
                ->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
            $table->index(['verification_status', 'updated_at'], 'payroll_bank_review_queue_index');
        });

        DB::statement("ALTER TABLE employee_payroll_bank_details ADD CONSTRAINT payroll_bank_review_state_check CHECK ((verification_status = 'pending' AND reviewed_by_user_id IS NULL AND reviewed_at_utc IS NULL) OR (verification_status IN ('verified','rejected') AND reviewed_by_user_id IS NOT NULL AND reviewed_at_utc IS NOT NULL))");
    }

    public function down(): void
    {
        if (Schema::hasTable('employee_payroll_bank_details')
            && DB::table('employee_payroll_bank_details')->exists()) {
            throw new RuntimeException('Payroll bank details contain sensitive records; archive them under the approved retention policy before rollback.');
        }

        Schema::dropIfExists('employee_payroll_bank_details');
    }
};
