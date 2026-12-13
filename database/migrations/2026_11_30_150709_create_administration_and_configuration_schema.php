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
        Schema::create('company_profiles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48)->unique();
            $table->string('legal_name', 190);
            $table->string('display_name', 190)->nullable();
            $table->string('registration_number', 80)->nullable();
            $table->string('support_email', 254)->nullable();
            $table->string('support_phone', 32)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('business_timezone', 64)->default('Asia/Kolkata');
            $table->char('default_currency', 3)->default('INR');
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps(6);
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('setting_key', 120)->unique();
            $table->string('category', 64);
            $table->json('setting_value')->nullable();
            $table->string('external_secret_reference', 255)->nullable();
            $table->text('description')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->index('category', 'system_setting_category_index');
        });
        DB::statement('ALTER TABLE system_settings ADD CONSTRAINT system_setting_value_source_check CHECK (setting_value IS NULL OR external_secret_reference IS NULL)');

        Schema::create('attendance_rule_sets', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48);
            $table->unsignedSmallInteger('version');
            $table->string('name', 160);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedSmallInteger('minimum_work_minutes')->nullable();
            $table->unsignedSmallInteger('grace_period_minutes')->default(0);
            $table->unsignedSmallInteger('maximum_location_accuracy_meters')->nullable();
            $table->enum('location_policy', ['office_only', 'approved_locations', 'any_location', 'location_optional'])->default('location_optional');
            $table->boolean('require_location')->default(false);
            $table->json('rule_parameters')->nullable();
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->unique(['code', 'version'], 'attendance_rule_set_version_unique');
            $table->index(['status', 'effective_from', 'effective_to'], 'attendance_rule_effective_index');
        });
        DB::statement('ALTER TABLE attendance_rule_sets ADD CONSTRAINT attendance_rule_set_period_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('incentive_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 48);
            $table->unsignedSmallInteger('version');
            $table->string('name', 160);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('eligibility_and_calculation_rules');
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->unique(['code', 'version'], 'incentive_rule_version_unique');
            $table->index(['status', 'effective_from', 'effective_to'], 'incentive_rule_effective_index');
        });
        DB::statement('ALTER TABLE incentive_rules ADD CONSTRAINT incentive_rule_period_check CHECK (effective_to IS NULL OR effective_to >= effective_from)');

        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('code', 64);
            $table->unsignedSmallInteger('version');
            $table->string('event_key', 100);
            $table->json('channels');
            $table->json('recipient_rules');
            $table->json('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('enabled')->default(false);
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps(6);
            $table->unique(['code', 'version'], 'notification_rule_version_unique');
            $table->index(['event_key', 'status', 'enabled'], 'notification_rule_event_status_index');
        });

        Schema::create('notices', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->string('title', 190);
            $table->longText('body');
            $table->enum('audience_type', ['all', 'department', 'team', 'selected_employees'])->default('all');
            $table->enum('status', ['draft', 'scheduled', 'published', 'expired', 'withdrawn'])->default('draft');
            $table->dateTime('publish_at_utc', 6)->nullable();
            $table->dateTime('expires_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['status', 'publish_at_utc', 'expires_at_utc'], 'notice_publication_window_index');
            $table->index(['department_id', 'status'], 'notice_department_status_index');
            $table->index(['team_id', 'status'], 'notice_team_status_index');
        });
        DB::statement("ALTER TABLE notices ADD CONSTRAINT notice_audience_scope_check CHECK ((audience_type = 'all' AND department_id IS NULL AND team_id IS NULL) OR (audience_type = 'department' AND department_id IS NOT NULL AND team_id IS NULL) OR (audience_type = 'team' AND team_id IS NOT NULL) OR (audience_type = 'selected_employees' AND department_id IS NULL AND team_id IS NULL))");
        DB::statement('ALTER TABLE notices ADD CONSTRAINT notice_publication_dates_check CHECK (expires_at_utc IS NULL OR publish_at_utc IS NULL OR expires_at_utc > publish_at_utc)');

        Schema::create('notice_recipients', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('notice_id')->constrained('notices')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->dateTime('read_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['notice_id', 'employee_id'], 'notice_recipient_unique');
            $table->index(['employee_id', 'read_at_utc'], 'notice_employee_read_index');
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->uuid('id')->primary();
            $table->string('type', 255);
            $table->string('notifiable_type', 255);
            $table->unsignedBigInteger('notifiable_id');
            $table->json('data');
            $table->dateTime('read_at')->nullable();
            $table->timestamps(6);
            $table->index(['notifiable_type', 'notifiable_id'], 'notifications_notifiable_index');
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_unread_index');
        });

        Schema::create('employee_exit_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('initiated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('exit_type', ['resignation', 'termination', 'retirement', 'contract_end', 'other']);
            $table->enum('status', ['draft', 'notice_period', 'pending_clearance', 'completed', 'cancelled'])->default('draft');
            $table->date('notice_given_on')->nullable();
            $table->date('last_working_day')->nullable();
            $table->enum('asset_clearance_status', ['not_started', 'pending', 'cleared', 'exception'])->default('not_started');
            $table->text('reason')->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN `status` IN ('draft','notice_period','pending_clearance') THEN `employee_id` ELSE NULL END");
            $table->timestamps(6);
            $table->unique(['id', 'employee_id'], 'employee_exit_identity_unique');
            $table->unique('active_employee_id', 'employee_active_exit_unique');
            $table->index(['employee_id', 'status', 'last_working_day'], 'employee_exit_status_date_index');
        });
        DB::statement('ALTER TABLE employee_exit_records ADD CONSTRAINT employee_exit_dates_check CHECK (last_working_day IS NULL OR notice_given_on IS NULL OR last_working_day >= notice_given_on)');

        Schema::create('assets', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('office_id')->nullable()->constrained('offices')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('asset_tag', 64)->unique();
            $table->string('asset_type', 80);
            $table->string('name', 160);
            $table->string('manufacturer', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->date('purchased_on')->nullable();
            $table->enum('status', ['in_stock', 'assigned', 'maintenance', 'retired', 'lost'])->default('in_stock');
            $table->text('notes')->nullable();
            $table->timestamps(6);
            $table->index(['asset_type', 'status'], 'asset_type_status_index');
            $table->index(['office_id', 'status'], 'asset_office_status_index');
        });

        Schema::create('asset_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_exit_record_id')->nullable();
            $table->foreignId('issued_by_user_id')->constrained('users')->restrictOnDelete();
            $table->date('issued_on');
            $table->string('condition_at_issue', 80)->nullable();
            $table->date('returned_on')->nullable();
            $table->string('condition_at_return', 80)->nullable();
            $table->enum('status', ['issued', 'returned', 'lost', 'cleared'])->default('issued');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('active_asset_id')->nullable()->storedAs("CASE WHEN `status` = 'issued' THEN `asset_id` ELSE NULL END");
            $table->timestamps(6);
            $table->unique('active_asset_id', 'asset_active_assignment_unique');
            $table->unique(['id', 'employee_id'], 'asset_assignment_employee_identity');
            $table->foreign(['employee_exit_record_id', 'employee_id'], 'asset_assignment_exit_employee_fk')->references(['id', 'employee_id'])->on('employee_exit_records')->restrictOnDelete();
            $table->index(['employee_id', 'status', 'issued_on'], 'asset_employee_assignment_history_index');
        });
        DB::statement('ALTER TABLE asset_assignments ADD CONSTRAINT asset_assignment_return_date_check CHECK (returned_on IS NULL OR returned_on >= issued_on)');

        Schema::create('approval_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('request_type', 64);
            $table->unsignedBigInteger('request_id');
            $table->unsignedSmallInteger('step_number')->default(1);
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('decision', ['pending', 'approved', 'rejected', 'clarification_requested', 'delegated', 'cancelled'])->default('pending');
            $table->text('reason')->nullable();
            $table->json('decision_metadata')->nullable();
            $table->dateTime('requested_at_utc', 6);
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['request_type', 'request_id', 'step_number'], 'approval_request_step_unique');
            $table->index(['assigned_to_user_id', 'decision', 'requested_at_utc'], 'approval_assignee_queue_index');
            $table->index(['request_type', 'request_id', 'decision'], 'approval_request_status_index');
        });
        DB::statement("ALTER TABLE approval_records ADD CONSTRAINT approval_decision_timestamp_check CHECK ((decision = 'pending' AND decided_at_utc IS NULL) OR (decision <> 'pending' AND decided_at_utc IS NOT NULL))");
        DB::statement("ALTER TABLE approval_records ADD CONSTRAINT approval_rejection_reason_check CHECK (decision NOT IN ('rejected','clarification_requested') OR (reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0))");

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 100);
            $table->string('entity_type', 100);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->text('reason')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->dateTime('occurred_at_utc', 6);
            $table->index(['entity_type', 'entity_id', 'occurred_at_utc'], 'audit_entity_timeline_index');
            $table->index(['actor_user_id', 'occurred_at_utc'], 'audit_actor_timeline_index');
            $table->index(['action', 'occurred_at_utc'], 'audit_action_timeline_index');
            $table->index('correlation_id', 'audit_correlation_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('approval_records');
        Schema::dropIfExists('asset_assignments');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('employee_exit_records');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('notice_recipients');
        Schema::dropIfExists('notices');
        Schema::dropIfExists('notification_rules');
        Schema::dropIfExists('incentive_rules');
        Schema::dropIfExists('attendance_rule_sets');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('company_profiles');
    }
};
