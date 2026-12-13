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
        Schema::table('employment_history', function (Blueprint $table): void {
            $table->enum('experience_kind', ['professional', 'internship'])->nullable()->default(null);
            $table->unique(['id', 'employee_id'], 'employment_history_identity_employee_unique');
        });
        Schema::table('employee_onboarding_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('latest_employment_history_id')->nullable()->default(null);
            $table->char('employment_history_confirmed_hash', 64)->charset('ascii')->collation('ascii_bin')->nullable()->default(null);
            $table->index(['latest_employment_history_id', 'employee_id'], 'onboarding_latest_employment_employee_index');
            $table->foreign(['latest_employment_history_id', 'employee_id'], 'onboarding_latest_employment_employee_fk')
                ->references(['id', 'employee_id'])->on('employment_history')->restrictOnDelete()->restrictOnUpdate();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE employee_onboarding_records
            ADD CONSTRAINT onboarding_employment_confirmation_check CHECK (
                (latest_employment_history_id IS NULL AND employment_history_confirmed_hash IS NULL)
                OR (latest_employment_history_id IS NOT NULL AND employment_history_confirmed_hash IS NOT NULL
                    AND REGEXP_LIKE(employment_history_confirmed_hash, '^[0-9a-f]{64}$', 'c'))
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE employee_onboarding_records DROP CHECK onboarding_employment_confirmation_check');
        Schema::table('employee_onboarding_records', function (Blueprint $table): void {
            $table->dropForeign('onboarding_latest_employment_employee_fk');
            $table->dropIndex('onboarding_latest_employment_employee_index');
            $table->dropColumn(['latest_employment_history_id', 'employment_history_confirmed_hash']);
        });
        Schema::table('employment_history', function (Blueprint $table): void {
            $table->dropUnique('employment_history_identity_employee_unique');
            $table->dropColumn('experience_kind');
        });
    }
};
