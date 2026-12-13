<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'employee_onboarding_submission_history';
        $created = ! Schema::hasTable($tableName);
        if ($created) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees', 'id', 'eosh_employee_fk')->restrictOnDelete();
                $table->foreignId('employee_onboarding_record_id')
                    ->constrained('employee_onboarding_records', 'id', 'eosh_record_fk')->restrictOnDelete();
                $table->unsignedSmallInteger('submission_version');
                $table->enum('status', ['submitted', 'approved', 'correction_required', 'rejected'])->default('submitted');
                $table->dateTime('submitted_at_utc', 6);
                $table->foreignId('reviewed_by_user_id')->nullable()
                    ->constrained('users', 'id', 'eosh_reviewer_fk')->restrictOnDelete();
                $table->dateTime('reviewed_at_utc', 6)->nullable();
                $table->text('review_notes')->nullable();
                $table->json('snapshot');
                $table->timestamps(6);

                $table->unique(['employee_id', 'submission_version'], 'onboarding_submission_employee_version_unique');
                $table->index(['status', 'submitted_at_utc'], 'onboarding_submission_review_queue_index');
            });
        }

        if (DB::getDriverName() !== 'mysql' || $created) {
            return;
        }

        // MySQL DDL is not transactional. Repair a table left by a failed
        // earlier attempt instead of marking an incomplete schema as applied.
        foreach (['id', 'employee_id', 'employee_onboarding_record_id', 'submission_version', 'status',
            'submitted_at_utc', 'reviewed_by_user_id', 'reviewed_at_utc', 'review_notes', 'snapshot', 'created_at', 'updated_at'] as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                throw new RuntimeException("Cannot repair {$tableName}: required column {$column} is missing.");
            }
        }

        foreach ([
            ['employee_id', 'employees', 'eosh_employee_fk'],
            ['employee_onboarding_record_id', 'employee_onboarding_records', 'eosh_record_fk'],
            ['reviewed_by_user_id', 'users', 'eosh_reviewer_fk'],
        ] as [$column, $parentTable, $constraintName]) {
            $constraintExists = DB::table('information_schema.key_column_usage')
                ->where('constraint_schema', DB::getDatabaseName())
                ->where('table_name', $tableName)
                ->where('column_name', $column)
                ->where('referenced_table_name', $parentTable)
                ->exists();

            if (! $constraintExists) {
                Schema::table($tableName, fn (Blueprint $table) => $table->foreign($column, $constraintName)
                    ->references('id')->on($parentTable)->restrictOnDelete());
            }
        }

        if (! Schema::hasIndex($tableName, 'onboarding_submission_employee_version_unique')) {
            Schema::table($tableName, fn (Blueprint $table) => $table->unique(
                ['employee_id', 'submission_version'], 'onboarding_submission_employee_version_unique'));
        }
        if (! Schema::hasIndex($tableName, 'onboarding_submission_review_queue_index')) {
            Schema::table($tableName, fn (Blueprint $table) => $table->index(
                ['status', 'submitted_at_utc'], 'onboarding_submission_review_queue_index'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_onboarding_submission_history');
    }
};
