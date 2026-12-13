<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->enum('period_type', ['full_day', 'partial_day'])->default('partial_day')->after('origin');
            $table->index(['employee_id', 'duty_date', 'period_type'], 'official_duty_period_type_index');
        });
    }

    public function down(): void
    {
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->dropIndex('official_duty_period_type_index');
            $table->dropColumn('period_type');
        });
    }
};
