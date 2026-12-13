<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->enum('employment_category', ['fresher', 'experienced'])->nullable();
            $table->unsignedSmallInteger('declared_experience_years')->nullable();
            $table->unsignedTinyInteger('declared_experience_months')->nullable();
            $table->unsignedSmallInteger('previous_employer_count')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE employees
            ADD CONSTRAINT employees_employment_classification_check CHECK ((
                CASE
                    WHEN employment_category IS NULL THEN
                        declared_experience_years IS NULL
                        AND declared_experience_months IS NULL
                        AND previous_employer_count IS NULL
                    WHEN employment_category = 'fresher' THEN
                        declared_experience_years IS NULL
                        AND declared_experience_months IS NULL
                        AND previous_employer_count IS NULL
                    WHEN employment_category = 'experienced' THEN
                        declared_experience_years IS NOT NULL
                        AND declared_experience_months IS NOT NULL
                        AND previous_employer_count IS NOT NULL
                        AND
                        declared_experience_years BETWEEN 0 AND 100
                        AND declared_experience_months BETWEEN 0 AND 11
                        AND (declared_experience_years > 0 OR declared_experience_months > 0)
                        AND previous_employer_count BETWEEN 1 AND 100
                    ELSE FALSE
                END
            ) = TRUE)
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employees DROP CHECK employees_employment_classification_check');

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn([
                'employment_category',
                'declared_experience_years',
                'declared_experience_months',
                'previous_employer_count',
            ]);
        });
    }
};
