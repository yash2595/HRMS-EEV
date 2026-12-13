<?php

// Approved K03.02 follow-up: optional, ownership-constrained address proof reference.
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_addresses', function (Blueprint $table): void {
            $table->unsignedBigInteger('proof_document_id')->nullable();
            $table->foreign(['proof_document_id', 'employee_id'], 'address_proof_employee_fk')
                ->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_addresses', function (Blueprint $table): void {
            $table->dropForeign('address_proof_employee_fk');
            $table->dropColumn('proof_document_id');
        });
    }
};
