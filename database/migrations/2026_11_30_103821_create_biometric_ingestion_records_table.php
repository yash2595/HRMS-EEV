<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_ingestion_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('device_id');
            $table->unsignedInteger('row_number');
            $table->string('source_record_id', 191)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->string('external_employee_identifier', 128)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->string('original_timestamp', 64)->nullable();
            $table->string('source_timezone', 64)->nullable();
            $table->dateTime('occurred_at_utc', 6)->nullable();
            $table->string('source_event_type', 32)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->char('event_fingerprint', 64)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->unsignedBigInteger('mapping_id')->nullable();
            $table->enum('result', ['accepted', 'unmapped', 'duplicate', 'ambiguous_duplicate', 'rejected']);
            $table->foreignId('duplicate_of_record_id')->nullable()->constrained('biometric_ingestion_records')->restrictOnDelete();
            $table->string('safe_error_code', 64)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(['batch_id', 'row_number'], 'biometric_record_batch_row_unique');
            $table->unique(['id', 'device_id'], 'biometric_record_identity_unique');
            $table->foreign(['batch_id', 'device_id'], 'biometric_record_batch_device_fk')
                ->references(['id', 'device_id'])->on('biometric_ingestion_batches')->restrictOnDelete();
            $table->foreign(['mapping_id', 'device_id', 'employee_id'], 'biometric_record_mapping_identity_fk')
                ->references(['id', 'device_id', 'employee_id'])->on('biometric_device_employee_mappings')->restrictOnDelete();
            $table->index(['device_id', 'source_record_id'], 'biometric_record_source_lookup_index');
            $table->index(['device_id', 'event_fingerprint'], 'biometric_record_fingerprint_index');
            $table->index(['batch_id', 'result', 'row_number'], 'biometric_record_batch_result_index');
            $table->index(['employee_id', 'occurred_at_utc'], 'biometric_record_employee_time_index');
            $table->index(['mapping_id', 'occurred_at_utc'], 'biometric_record_mapping_time_index');
        });

        DB::statement("ALTER TABLE biometric_ingestion_records ADD CONSTRAINT biometric_record_source_identity_check CHECK (source_record_id IS NULL OR REGEXP_LIKE(source_record_id, '^[ -~]+$', 'c'))");
        DB::statement("ALTER TABLE biometric_ingestion_records ADD CONSTRAINT biometric_record_fingerprint_check CHECK (event_fingerprint IS NULL OR REGEXP_LIKE(event_fingerprint, '^[0-9a-f]{64}$', 'c'))");
        DB::statement('ALTER TABLE biometric_ingestion_records ADD CONSTRAINT biometric_record_mapping_pair_check CHECK ((mapping_id IS NULL AND employee_id IS NULL) OR (mapping_id IS NOT NULL AND employee_id IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_ingestion_records');
    }
};
