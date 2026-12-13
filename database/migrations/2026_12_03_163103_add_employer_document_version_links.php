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
        Schema::table('employee_documents', function (Blueprint $table): void {
            $table->unsignedBigInteger('employment_history_id')->nullable()->default(null);
            $table->unsignedBigInteger('supersedes_document_id')->nullable()->default(null);
            $table->unique(['id', 'employee_id', 'employment_history_id', 'document_type'], 'employee_document_version_identity_unique');
            $table->unique('supersedes_document_id', 'employee_document_successor_unique');
            $table->index(['employment_history_id', 'employee_id', 'document_type', 'id'], 'employment_document_history_type_index');
            $table->index(['supersedes_document_id', 'employee_id', 'employment_history_id', 'document_type'], 'employment_document_version_parent_index');
            $table->foreign(['employment_history_id', 'employee_id'], 'employee_document_employer_fk')
                ->references(['id', 'employee_id'])->on('employment_history')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['supersedes_document_id', 'employee_id', 'employment_history_id', 'document_type'], 'employee_document_version_parent_fk')
                ->references(['id', 'employee_id', 'employment_history_id', 'document_type'])->on('employee_documents')
                ->restrictOnDelete()->restrictOnUpdate();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE employee_documents
            ADD CONSTRAINT employee_document_employer_type_check CHECK (
                employment_history_id IS NULL OR document_type IN (
                    'employment_proof', 'employment_experience_certificate', 'employment_service_certificate',
                    'employment_relieving_letter', 'employment_combined_letter', 'employment_alternative_proof'
                )
            ),
            ADD CONSTRAINT employee_document_version_context_check CHECK (
                supersedes_document_id IS NULL OR employment_history_id IS NOT NULL
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE employee_documents DROP CHECK employee_document_employer_type_check, DROP CHECK employee_document_version_context_check');
        Schema::table('employee_documents', function (Blueprint $table): void {
            $table->dropForeign('employee_document_version_parent_fk');
            $table->dropForeign('employee_document_employer_fk');
            $table->dropIndex('employment_document_version_parent_index');
            $table->dropIndex('employment_document_history_type_index');
            $table->dropUnique('employee_document_successor_unique');
            $table->dropUnique('employee_document_version_identity_unique');
            $table->dropColumn(['employment_history_id', 'supersedes_document_id']);
        });
    }
};
