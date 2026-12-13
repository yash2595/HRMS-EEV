<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('overtime_work_reports', function (Blueprint $table): void {
            $table->text('regular_work_summary')->nullable()->after('work_summary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('overtime_work_reports', function (Blueprint $table): void {
            $table->dropColumn('regular_work_summary');
        });
    }
};
