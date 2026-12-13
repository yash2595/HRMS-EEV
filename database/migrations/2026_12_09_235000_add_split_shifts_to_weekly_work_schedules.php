<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'weekly_work_schedule_day_shifts';
        $created = ! Schema::hasTable($tableName);

        if ($created) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('weekly_work_schedule_day_id')
                    ->constrained('weekly_work_schedule_days', 'id', 'wwsds_day_fk')->cascadeOnDelete();
                $table->foreignId('shift_id')
                    ->constrained('shifts', 'id', 'wwsds_shift_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['weekly_work_schedule_day_id', 'shift_id'], 'weekly_schedule_day_shift_unique');
                $table->index('shift_id', 'weekly_schedule_shift_index');
            });
        }

        if (DB::getDriverName() !== 'mysql' || $created) {
            return;
        }

        // MySQL DDL is not transactional. Detect a partially-created table
        // from an earlier failed deploy and repair its missing constraints.
        foreach (['id', 'weekly_work_schedule_day_id', 'shift_id', 'created_at', 'updated_at'] as $column) {
            if (! Schema::hasColumn($tableName, $column)) {
                throw new RuntimeException("Cannot repair {$tableName}: required column {$column} is missing.");
            }
        }

        foreach ([
            ['weekly_work_schedule_day_id', 'weekly_work_schedule_days', 'wwsds_day_fk', 'cascade'],
            ['shift_id', 'shifts', 'wwsds_shift_fk', 'restrict'],
        ] as [$column, $parentTable, $constraintName, $deleteAction]) {
            $constraintExists = DB::table('information_schema.key_column_usage')
                ->where('constraint_schema', DB::getDatabaseName())
                ->where('table_name', $tableName)
                ->where('column_name', $column)
                ->where('referenced_table_name', $parentTable)
                ->exists();

            if (! $constraintExists) {
                Schema::table($tableName, fn (Blueprint $table) => $table->foreign($column, $constraintName)
                    ->references('id')->on($parentTable)
                    ->{$deleteAction === 'cascade' ? 'cascadeOnDelete' : 'restrictOnDelete'}());
            }
        }

        if (! Schema::hasIndex($tableName, 'weekly_schedule_day_shift_unique')) {
            Schema::table($tableName, fn (Blueprint $table) => $table->unique(
                ['weekly_work_schedule_day_id', 'shift_id'], 'weekly_schedule_day_shift_unique'));
        }
        if (! Schema::hasIndex($tableName, 'weekly_schedule_shift_index')) {
            Schema::table($tableName, fn (Blueprint $table) => $table->index('shift_id', 'weekly_schedule_shift_index'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_work_schedule_day_shifts');
    }
};
