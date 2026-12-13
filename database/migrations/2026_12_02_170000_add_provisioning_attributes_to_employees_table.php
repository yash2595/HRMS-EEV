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
            $table->date('pre_onboarding_date')->nullable()->after('employment_started_at');
            $table->string('employment_type', 32)->nullable()->after('pre_onboarding_date');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE employees
            ADD CONSTRAINT employees_pre_onboarding_date_check
                CHECK (pre_onboarding_date IS NULL OR pre_onboarding_date <= employment_started_at)
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employees DROP CHECK employees_pre_onboarding_date_check');

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn(['pre_onboarding_date', 'employment_type']);
        });
    }
};
