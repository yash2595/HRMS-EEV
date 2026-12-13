<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->foreignId('device_id')->constrained('biometric_devices')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('source', ['automatic_sync', 'manual_import']);
            $table->char('idempotency_key', 64)->charset('ascii')->collation('ascii_bin');
            $table->char('request_fingerprint', 64)->charset('ascii')->collation('ascii_bin');
            $table->enum('status', ['queued', 'processing', 'completed', 'completed_with_errors', 'failed', 'cancelled'])->default('queued');
            $table->unsignedInteger('records_seen')->default(0);
            $table->unsignedInteger('records_accepted')->default(0);
            $table->unsignedInteger('records_unmapped')->default(0);
            $table->unsignedInteger('records_duplicate')->default(0);
            $table->unsignedInteger('records_ambiguous')->default(0);
            $table->unsignedInteger('records_rejected')->default(0);
            $table->string('checkpoint_before', 512)->nullable();
            $table->string('checkpoint_after', 512)->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->dateTime('retry_after', 6)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->timestamps(6);

            $table->unique(['device_id', 'idempotency_key'], 'biometric_batch_idempotency_unique');
            $table->unique(['id', 'device_id'], 'biometric_batch_identity_unique');
            $table->index(['device_id', 'status', 'created_at'], 'biometric_batch_device_status_index');
            $table->index(['status', 'retry_after'], 'biometric_batch_retry_index');
            $table->index(['issued_by_user_id', 'created_at'], 'biometric_batch_issuer_index');
        });

        DB::statement("ALTER TABLE biometric_ingestion_batches ADD CONSTRAINT biometric_batch_issuer_source_check CHECK ((source = 'manual_import' AND issued_by_user_id IS NOT NULL) OR (source = 'automatic_sync' AND issued_by_user_id IS NULL))");
        DB::statement("ALTER TABLE biometric_ingestion_batches ADD CONSTRAINT biometric_batch_state_check CHECK ((status = 'queued' AND started_at IS NULL AND completed_at IS NULL) OR (status = 'processing' AND started_at IS NOT NULL AND completed_at IS NULL) OR (status IN ('completed', 'completed_with_errors', 'failed', 'cancelled') AND started_at IS NOT NULL AND completed_at IS NOT NULL))");
        DB::statement("ALTER TABLE biometric_ingestion_batches ADD CONSTRAINT biometric_batch_fingerprints_check CHECK (REGEXP_LIKE(idempotency_key, '^[0-9a-f]{64}$', 'c') AND REGEXP_LIKE(request_fingerprint, '^[0-9a-f]{64}$', 'c'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_ingestion_batches');
    }
};
