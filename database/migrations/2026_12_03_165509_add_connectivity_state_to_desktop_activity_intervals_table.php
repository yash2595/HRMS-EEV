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
        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->enum('connectivity_state', ['connected', 'offline', 'unknown'])
                ->default('unknown')->after('activity_state');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->dropColumn('connectivity_state');
        });
    }
};
