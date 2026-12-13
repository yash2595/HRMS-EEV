<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('biometric_attendance_punches')) {
            Schema::create('biometric_attendance_punches', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->id();
                $table->unsignedBigInteger('ingestion_record_id')->unique('biometric_punch_record_unique');
                $table->unsignedBigInteger('device_id');
                $table->unsignedBigInteger('employee_id')->nullable();
                $table->unsignedBigInteger('mapping_id')->nullable();
                $table->string('source_record_id', 191)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->dateTime('occurred_at_utc', 6);
                $table->enum('classification', ['accepted', 'unmapped', 'ambiguous_duplicate']);
                $table->unsignedBigInteger('possible_duplicate_of_punch_id')->nullable();
                $table->dateTime('created_at', 6)->useCurrent();

                $table->unique(['device_id', 'source_record_id'], 'biometric_punch_source_unique');
                $table->index(['employee_id', 'occurred_at_utc', 'id'], 'biometric_punch_employee_time_index');
                $table->index(['device_id', 'occurred_at_utc', 'id'], 'biometric_punch_device_time_index');
                $table->index(['mapping_id', 'occurred_at_utc'], 'biometric_punch_mapping_time_index');
                $table->index(['classification', 'occurred_at_utc'], 'biometric_punch_classification_time_index');
            });
        }

        $this->addForeignKeyIfMissing(
            'biometric_punch_possible_duplicate_fk',
            'ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_possible_duplicate_fk FOREIGN KEY (possible_duplicate_of_punch_id) REFERENCES biometric_attendance_punches (id) ON DELETE RESTRICT',
        );
        $this->addForeignKeyIfMissing(
            'biometric_punch_record_device_fk',
            'ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_record_device_fk FOREIGN KEY (ingestion_record_id, device_id) REFERENCES biometric_ingestion_records (id, device_id) ON DELETE RESTRICT',
        );
        $this->addForeignKeyIfMissing(
            'biometric_punch_mapping_identity_fk',
            'ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_mapping_identity_fk FOREIGN KEY (mapping_id, device_id, employee_id) REFERENCES biometric_device_employee_mappings (id, device_id, employee_id) ON DELETE RESTRICT',
        );

        $this->addCheckIfMissing(
            'biometric_punch_mapping_pair_check',
            'ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_mapping_pair_check CHECK ((mapping_id IS NULL AND employee_id IS NULL) OR (mapping_id IS NOT NULL AND employee_id IS NOT NULL))',
        );
        $this->addCheckIfMissing(
            'biometric_punch_classification_check',
            "ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_classification_check CHECK ((classification = 'accepted' AND mapping_id IS NOT NULL AND possible_duplicate_of_punch_id IS NULL) OR (classification = 'unmapped' AND mapping_id IS NULL AND employee_id IS NULL AND possible_duplicate_of_punch_id IS NULL) OR (classification = 'ambiguous_duplicate' AND possible_duplicate_of_punch_id IS NOT NULL))",
        );
        $this->addCheckIfMissing(
            'biometric_punch_source_identity_check',
            "ALTER TABLE biometric_attendance_punches ADD CONSTRAINT biometric_punch_source_identity_check CHECK (source_record_id IS NULL OR REGEXP_LIKE(source_record_id, '^[ -~]+$', 'c'))",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_attendance_punches');
    }

    private function addForeignKeyIfMissing(string $name, string $statement): void
    {
        if (! $this->constraintExists($name)) {
            DB::statement($statement);
        }
    }

    private function addCheckIfMissing(string $name, string $statement): void
    {
        if (! $this->constraintExists($name)) {
            DB::statement($statement);
        }
    }

    private function constraintExists(string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('table_name', 'biometric_attendance_punches')
            ->where('constraint_name', $name)
            ->exists();
    }
};
