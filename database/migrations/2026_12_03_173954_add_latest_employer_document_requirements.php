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
            $table->date('employment_evidence_period')->nullable()->default(null);
            $table->unique(['id', 'employee_id', 'employment_history_id'], 'employee_document_employer_identity_unique');
            $table->unique([
                'id', 'employee_id', 'employment_history_id', 'document_type', 'employment_evidence_period',
            ], 'employee_document_period_version_identity_unique');
            $table->index([
                'supersedes_document_id', 'employee_id', 'employment_history_id', 'document_type', 'employment_evidence_period',
            ], 'employee_document_period_parent_index');
            $table->foreign([
                'supersedes_document_id', 'employee_id', 'employment_history_id', 'document_type', 'employment_evidence_period',
            ], 'employee_document_salary_period_parent_fk')
                ->references(['id', 'employee_id', 'employment_history_id', 'document_type', 'employment_evidence_period'])
                ->on('employee_documents')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::statement('ALTER TABLE employee_documents DROP CHECK employee_document_employer_type_check');
        DB::statement(<<<'SQL'
            ALTER TABLE employee_documents
            ADD CONSTRAINT employee_document_employer_type_check CHECK (
                employment_history_id IS NULL OR document_type IN (
                    'employment_proof', 'employment_experience_certificate', 'employment_service_certificate',
                    'employment_relieving_letter', 'employment_combined_letter', 'employment_alternative_proof',
                    'employment_salary_slip', 'employment_letter_of_recommendation',
                    'employment_professional_reference', 'employment_previous_offer', 'employment_appointment_letter',
                    'employment_contract_excerpt', 'employment_salary_revision', 'employment_promotion_letter',
                    'employment_resignation_acceptance', 'employment_full_and_final',
                    'employment_clearance_certificate', 'employment_salary_certificate',
                    'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate'
                )
            ),
            ADD CONSTRAINT employee_document_salary_period_check CHECK (
                (document_type = 'employment_salary_slip'
                    AND employment_history_id IS NOT NULL
                    AND employment_evidence_period IS NOT NULL
                    AND DAYOFMONTH(employment_evidence_period) = 1)
                OR (document_type <> 'employment_salary_slip' AND employment_evidence_period IS NULL)
            )
            SQL);

        Schema::create('employee_employment_document_requirements', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('employment_history_id');
            $table->string('requirement_code', 64);
            $table->string('applicability_status', 24)->default('pending_review');
            $table->boolean('onboarding_blocking')->default(false);
            $table->string('resolution_status', 32)->default('open');
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('evidence_document_id')->nullable();
            $table->string('decision_reason_code', 64)->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'employment_history_id', 'requirement_code'], 'employee_employment_requirement_unique');
            $table->foreign(['employment_history_id', 'employee_id'], 'employee_requirement_employer_fk')
                ->references(['id', 'employee_id'])->on('employment_history')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['evidence_document_id', 'employee_id', 'employment_history_id'], 'employee_requirement_document_fk')
                ->references(['id', 'employee_id', 'employment_history_id'])->on('employee_documents')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('reviewed_by_user_id', 'employee_requirement_reviewer_fk')
                ->references('id')->on('users')->restrictOnDelete()->restrictOnUpdate();
            $table->index(['employee_id', 'employment_history_id', 'onboarding_blocking'], 'employee_requirement_readiness_index');
            $table->index(['applicability_status', 'resolution_status', 'updated_at'], 'employee_requirement_review_queue_index');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE employee_employment_document_requirements
            ADD CONSTRAINT employee_requirement_code_check CHECK (requirement_code IN (
                'experience_certificate', 'relieving_letter', 'salary_slips_last_three',
                'final_regular_salary_slip', 'letter_of_recommendation', 'professional_reference_letter',
                'professional_reference_contact', 'previous_offer_letter', 'appointment_letter',
                'employment_contract_excerpt', 'salary_revision_letter', 'promotion_letter',
                'resignation_acceptance_letter', 'full_and_final_settlement', 'no_dues_clearance',
                'salary_certificate', 'service_certificate', 'salary_tds_declaration',
                'annual_salary_tds_certificate', 'approved_alternative_employment_proof'
            )),
            ADD CONSTRAINT employee_requirement_applicability_check CHECK (
                applicability_status IN ('pending_review', 'required', 'not_applicable')
            ),
            ADD CONSTRAINT employee_requirement_resolution_check CHECK (
                resolution_status IN ('open', 'pending_issuance', 'exception_requested', 'exception_approved', 'exception_rejected')
            ),
            ADD CONSTRAINT employee_requirement_reviewed_check CHECK (
                (reviewed_by_user_id IS NULL AND reviewed_at_utc IS NULL)
                OR (reviewed_by_user_id IS NOT NULL AND reviewed_at_utc IS NOT NULL)
            ),
            ADD CONSTRAINT employee_requirement_decision_check CHECK (
                (applicability_status = 'pending_review' AND onboarding_blocking = FALSE)
                OR (applicability_status = 'not_applicable' AND onboarding_blocking = FALSE)
                OR applicability_status = 'required'
            ),
            ADD CONSTRAINT employee_requirement_due_date_check CHECK (
                resolution_status <> 'pending_issuance' OR due_date IS NOT NULL
            ),
            ADD CONSTRAINT employee_requirement_exception_check CHECK (
                resolution_status <> 'exception_approved'
                OR (reviewed_by_user_id IS NOT NULL AND reviewed_at_utc IS NOT NULL AND decision_reason_code IS NOT NULL)
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $newDocumentTypes = [
            'employment_salary_slip', 'employment_letter_of_recommendation', 'employment_professional_reference',
            'employment_previous_offer', 'employment_appointment_letter', 'employment_contract_excerpt',
            'employment_salary_revision', 'employment_promotion_letter', 'employment_resignation_acceptance',
            'employment_full_and_final', 'employment_clearance_certificate', 'employment_salary_certificate',
            'employment_salary_tds_declaration', 'employment_annual_salary_tds_certificate',
        ];
        if (DB::table('employee_employment_document_requirements')->exists()
            || DB::table('employee_documents')->whereNotNull('employment_evidence_period')->exists()
            || DB::table('employee_documents')->whereIn('document_type', $newDocumentTypes)->exists()) {
            throw new RuntimeException('Export and reconcile K03.06C evidence before rolling back this migration.');
        }

        Schema::drop('employee_employment_document_requirements');
        DB::statement('ALTER TABLE employee_documents DROP CHECK employee_document_salary_period_check, DROP CHECK employee_document_employer_type_check');
        Schema::table('employee_documents', function (Blueprint $table): void {
            $table->dropForeign('employee_document_salary_period_parent_fk');
            $table->dropIndex('employee_document_period_parent_index');
            $table->dropUnique('employee_document_period_version_identity_unique');
            $table->dropUnique('employee_document_employer_identity_unique');
            $table->dropColumn('employment_evidence_period');
        });
        DB::statement(<<<'SQL'
            ALTER TABLE employee_documents
            ADD CONSTRAINT employee_document_employer_type_check CHECK (
                employment_history_id IS NULL OR document_type IN (
                    'employment_proof', 'employment_experience_certificate', 'employment_service_certificate',
                    'employment_relieving_letter', 'employment_combined_letter', 'employment_alternative_proof'
                )
            )
            SQL);
    }
};
