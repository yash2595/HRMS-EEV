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
        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('document_type', 64);
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->string('mime_type', 127)->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->nullable();
            $table->enum('verification_status', ['pending', 'verified', 'rejected'])->default('pending');
            $table->text('review_notes')->nullable();
            $table->dateTime('uploaded_at_utc', 6);
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['id', 'employee_id'], 'employee_document_identity_unique');
            $table->index(['employee_id', 'document_type', 'verification_status'], 'employee_document_status_index');
            $table->index(['verification_status', 'uploaded_at_utc'], 'employee_document_review_queue_index');
        });

        DB::statement('ALTER TABLE employee_documents ADD CONSTRAINT employee_document_size_check CHECK (size_bytes > 0)');

        Schema::create('employee_personal_details', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees')->restrictOnDelete();
            $table->string('father_name', 160)->nullable();
            $table->string('mother_name', 160)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 32)->nullable();
            $table->string('personal_email', 254)->nullable();
            $table->string('mobile_number', 32)->nullable();
            $table->string('alternate_number', 32)->nullable();
            $table->timestamps(6);
            $table->index('date_of_birth', 'employee_personal_dob_index');
        });

        Schema::create('employee_addresses', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->enum('address_type', ['current', 'permanent']);
            $table->string('line_1', 190);
            $table->string('line_2', 190)->nullable();
            $table->string('locality', 120)->nullable();
            $table->string('city', 120);
            $table->string('district', 120)->nullable();
            $table->string('state', 120);
            $table->string('postal_code', 24)->nullable();
            $table->char('country_code', 2)->default('IN');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs('CASE WHEN `effective_to` IS NULL THEN `employee_id` ELSE NULL END');
            $table->enum('verification_status', ['unverified', 'pending', 'verified', 'rejected'])->default('unverified');
            $table->timestamps(6);
            $table->unique(['employee_id', 'address_type', 'effective_from'], 'employee_address_period_unique');
            $table->unique(['active_employee_id', 'address_type'], 'employee_active_address_type_unique');
            $table->index(['employee_id', 'address_type', 'effective_from'], 'employee_address_history_index');
        });

        DB::statement('ALTER TABLE employee_addresses ADD CONSTRAINT employee_address_period_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('employee_emergency_contacts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('contact_name', 160);
            $table->string('relationship', 80);
            $table->string('phone_number', 32);
            $table->string('alternate_phone_number', 32)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedBigInteger('active_primary_employee_id')->nullable()->storedAs('CASE WHEN `is_primary` = 1 AND `effective_to` IS NULL THEN `employee_id` ELSE NULL END');
            $table->timestamps(6);
            $table->unique('active_primary_employee_id', 'employee_active_primary_emergency_unique');
            $table->unique(['employee_id', 'phone_number', 'effective_from'], 'employee_emergency_identity_unique');
            $table->index(['employee_id', 'effective_to'], 'employee_emergency_history_index');
        });

        DB::statement('ALTER TABLE employee_emergency_contacts ADD CONSTRAINT employee_emergency_period_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('educational_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('certificate_document_id')->nullable();
            $table->string('qualification', 160);
            $table->string('course', 160)->nullable();
            $table->string('institution', 190);
            $table->string('board_or_university', 190)->nullable();
            $table->unsignedSmallInteger('passing_year')->nullable();
            $table->enum('score_type', ['percentage', 'cgpa', 'other'])->nullable();
            $table->decimal('score_value', 7, 3)->nullable();
            $table->enum('verification_status', ['pending', 'verified', 'rejected'])->default('pending');
            $table->timestamps(6);
            $table->unique(['employee_id', 'qualification', 'institution', 'passing_year'], 'employee_education_identity_unique');
            $table->index(['employee_id', 'verification_status'], 'employee_education_status_index');
            $table->foreign(['certificate_document_id', 'employee_id'], 'education_document_employee_fk')->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE educational_records ADD CONSTRAINT education_score_nonnegative_check CHECK (score_value IS NULL OR score_value >= 0)');

        Schema::create('employment_history', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('company_name', 190);
            $table->string('company_address', 255)->nullable();
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->string('designation', 160)->nullable();
            $table->string('department', 160)->nullable();
            $table->string('reporting_manager_name', 160)->nullable();
            $table->string('reporting_manager_email', 254)->nullable();
            $table->string('reporting_manager_phone', 32)->nullable();
            $table->decimal('last_drawn_annual_ctc', 14, 2)->nullable();
            $table->decimal('last_drawn_monthly_ctc', 14, 2)->nullable();
            $table->decimal('last_drawn_in_hand_salary', 14, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->timestamps(6);
            $table->index(['employee_id', 'joined_on'], 'employment_history_employee_joined_index');
        });

        DB::statement('ALTER TABLE employment_history ADD CONSTRAINT employment_history_dates_check CHECK (left_on IS NULL OR left_on >= joined_on)');
        DB::statement('ALTER TABLE employment_history ADD CONSTRAINT employment_history_salary_nonnegative_check CHECK ((last_drawn_annual_ctc IS NULL OR last_drawn_annual_ctc >= 0) AND (last_drawn_monthly_ctc IS NULL OR last_drawn_monthly_ctc >= 0) AND (last_drawn_in_hand_salary IS NULL OR last_drawn_in_hand_salary >= 0))');

        Schema::table('employee_invitations', function (Blueprint $table): void {
            $table->unique(['id', 'employee_id'], 'employee_invitation_identity_unique');
        });

        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedBigInteger('employee_invitation_id')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('submission_version')->default(1);
            $table->enum('status', ['draft', 'in_progress', 'submitted', 'correction_required', 'approved', 'rejected', 'completed'])->default('draft');
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->dateTime('reviewed_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->text('review_notes')->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN `status` IN ('draft','in_progress','submitted','correction_required') THEN `employee_id` ELSE NULL END");
            $table->timestamps(6);
            $table->unique(['employee_id', 'submission_version'], 'onboarding_employee_version_unique');
            $table->unique('active_employee_id', 'onboarding_active_employee_unique');
            $table->foreign(['employee_invitation_id', 'employee_id'], 'onboarding_invitation_employee_fk')->references(['id', 'employee_id'])->on('employee_invitations')->restrictOnDelete();
            $table->index(['status', 'submitted_at_utc'], 'onboarding_review_queue_index');
        });

        Schema::create('policy_documents', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('policy_type', 64);
            $table->string('version', 32);
            $table->string('title', 190);
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512);
            $table->char('sha256', 64);
            $table->boolean('mandatory')->default(true);
            $table->enum('status', ['draft', 'published', 'retired'])->default('draft');
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('effective_from_utc', 6)->nullable();
            $table->dateTime('retired_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['policy_type', 'version'], 'policy_document_version_unique');
            $table->index(['status', 'mandatory', 'effective_from_utc'], 'policy_document_current_index');
        });

        Schema::create('employee_policy_acceptances', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('policy_document_id')->constrained('policy_documents')->restrictOnDelete();
            $table->dateTime('scrolled_to_end_at_utc', 6);
            $table->dateTime('accepted_at_utc', 6);
            $table->json('evidence')->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'policy_document_id'], 'employee_policy_acceptance_unique');
            $table->index(['employee_id', 'accepted_at_utc'], 'employee_policy_acceptance_history_index');
        });

        DB::statement('ALTER TABLE employee_policy_acceptances ADD CONSTRAINT policy_acceptance_order_check CHECK (accepted_at_utc >= scrolled_to_end_at_utc)');

        Schema::create('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('content_version', 64);
            $table->unsignedInteger('duration_seconds');
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->unsignedBigInteger('watched_seconds')->default(0);
            $table->dateTime('last_watched_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'content_version'], 'orientation_progress_version_unique');
            $table->index(['employee_id', 'completed_at_utc'], 'orientation_completion_index');
        });

        DB::statement('ALTER TABLE employee_orientation_video_progress ADD CONSTRAINT orientation_progress_position_check CHECK (duration_seconds > 0 AND last_position_seconds <= duration_seconds)');

        Schema::create('employee_import_batches', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('issued_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('storage_disk', 32)->default('private');
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->char('file_sha256', 64);
            $table->enum('status', ['queued', 'processing', 'completed', 'completed_with_errors', 'failed', 'cancelled'])->default('queued');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('created_rows')->default(0);
            $table->unsignedInteger('rejected_rows')->default(0);
            $table->text('failure_summary')->nullable();
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['status', 'created_at'], 'employee_import_status_created_index');
            $table->index(['issued_by_user_id', 'created_at'], 'employee_import_issuer_index');
        });

        Schema::create('employee_import_rows', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_import_batch_id')->constrained('employee_import_batches')->restrictOnDelete();
            $table->unsignedInteger('row_number');
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->char('source_row_sha256', 64)->nullable();
            $table->enum('status', ['pending', 'created', 'rejected', 'skipped'])->default('pending');
            $table->json('validation_errors')->nullable();
            $table->timestamps(6);
            $table->unique(['employee_import_batch_id', 'row_number'], 'employee_import_row_number_unique');
            $table->index(['employee_id', 'status'], 'employee_import_row_employee_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_import_rows');
        Schema::dropIfExists('employee_import_batches');
        Schema::dropIfExists('employee_orientation_video_progress');
        Schema::dropIfExists('employee_policy_acceptances');
        Schema::dropIfExists('policy_documents');
        Schema::dropIfExists('employee_onboarding_records');
        Schema::dropIfExists('employment_history');
        Schema::dropIfExists('educational_records');
        Schema::dropIfExists('employee_emergency_contacts');
        Schema::dropIfExists('employee_addresses');
        Schema::dropIfExists('employee_personal_details');
        Schema::dropIfExists('employee_documents');
        Schema::table('employee_invitations', function (Blueprint $table): void {
            $table->dropUnique('employee_invitation_identity_unique');
        });
    }
};
