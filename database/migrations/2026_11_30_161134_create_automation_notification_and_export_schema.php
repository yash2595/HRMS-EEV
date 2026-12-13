<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('rule_code', 64);
            $table->unsignedSmallInteger('version');
            $table->string('event_key', 100);
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->timestamps(6);
            $table->unique(['rule_code', 'version'], 'automation_rule_version_unique');
            $table->index(['event_key', 'status'], 'automation_rule_event_status_index');
        });
        DB::statement('ALTER TABLE automation_rules ADD CONSTRAINT automation_rule_version_check CHECK (version > 0)');

        Schema::create('automation_executions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('automation_rule_id')->constrained('automation_rules')->restrictOnDelete();
            $table->char('idempotency_key', 64)->unique();
            $table->string('source_entity_type', 100)->nullable();
            $table->unsignedBigInteger('source_entity_id')->nullable();
            $table->enum('status', ['queued', 'running', 'succeeded', 'failed', 'skipped', 'cancelled'])->default('queued');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->json('result_metadata')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->dateTime('triggered_at_utc', 6);
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['automation_rule_id', 'status', 'triggered_at_utc'], 'automation_execution_rule_status_index');
            $table->index(['source_entity_type', 'source_entity_id', 'triggered_at_utc'], 'automation_execution_source_index');
        });
        DB::statement("ALTER TABLE automation_executions ADD CONSTRAINT automation_execution_completion_check CHECK ((status IN ('queued','running') AND completed_at_utc IS NULL) OR (status IN ('succeeded','failed','skipped','cancelled') AND completed_at_utc IS NOT NULL))");

        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('event_key', 100);
            $table->enum('channel', ['in_app', 'email']);
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestamps(6);
            $table->unique(['employee_id', 'event_key', 'channel'], 'notification_preference_identity_unique');
            $table->index(['employee_id', 'enabled', 'channel'], 'notification_preference_delivery_index');
        });
        DB::statement('ALTER TABLE notification_preferences ADD CONSTRAINT notification_quiet_hours_check CHECK ((quiet_hours_start IS NULL AND quiet_hours_end IS NULL) OR (quiet_hours_start IS NOT NULL AND quiet_hours_end IS NOT NULL))');

        Schema::create('data_export_batches', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('export_type', 100);
            $table->enum('file_format', ['csv', 'xlsx', 'pdf']);
            $table->enum('status', ['queued', 'processing', 'completed', 'failed', 'cancelled', 'expired'])->default('queued');
            $table->json('filters')->nullable();
            $table->string('storage_disk', 32)->nullable();
            $table->string('storage_key', 512)->nullable();
            $table->unsignedBigInteger('record_count')->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->dateTime('requested_at_utc', 6);
            $table->dateTime('started_at_utc', 6)->nullable();
            $table->dateTime('completed_at_utc', 6)->nullable();
            $table->dateTime('expires_at_utc', 6)->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_summary')->nullable();
            $table->timestamps(6);
            $table->index(['requested_by_user_id', 'status', 'requested_at_utc'], 'export_requester_status_index');
            $table->index(['status', 'requested_at_utc'], 'export_queue_status_index');
            $table->index(['expires_at_utc', 'status'], 'export_expiry_status_index');
        });
        DB::statement('ALTER TABLE data_export_batches ADD CONSTRAINT export_storage_pair_check CHECK ((storage_disk IS NULL AND storage_key IS NULL) OR (storage_disk IS NOT NULL AND storage_key IS NOT NULL))');
        DB::statement("ALTER TABLE data_export_batches ADD CONSTRAINT export_completion_file_check CHECK (status NOT IN ('completed','expired') OR (storage_disk IS NOT NULL AND storage_key IS NOT NULL AND completed_at_utc IS NOT NULL))");
        DB::statement('ALTER TABLE data_export_batches ADD CONSTRAINT export_expiry_check CHECK (expires_at_utc IS NULL OR completed_at_utc IS NULL OR expires_at_utc > completed_at_utc)');

        Schema::create('data_export_downloads', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('data_export_batch_id')->constrained('data_export_batches')->restrictOnDelete();
            $table->foreignId('downloaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum('result', ['downloaded', 'denied', 'expired', 'failed']);
            $table->ipAddress('source_ip')->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->dateTime('occurred_at_utc', 6);
            $table->index(['data_export_batch_id', 'occurred_at_utc'], 'export_download_timeline_index');
            $table->index(['downloaded_by_user_id', 'occurred_at_utc'], 'export_download_user_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_export_downloads');
        Schema::dropIfExists('data_export_batches');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('automation_executions');
        Schema::dropIfExists('automation_rules');
    }
};
