<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employment_history', function (Blueprint $table): void {
            $table->unsignedSmallInteger('onboarding_sort_order')->nullable();
            $table->unique(['employee_id', 'onboarding_sort_order'], 'employment_history_employee_onboarding_order_unique');
        });
    }

    public function down(): void
    {
        Schema::table('employment_history', function (Blueprint $table): void {
            $table->dropUnique('employment_history_employee_onboarding_order_unique');
            $table->dropColumn('onboarding_sort_order');
        });
    }
};
