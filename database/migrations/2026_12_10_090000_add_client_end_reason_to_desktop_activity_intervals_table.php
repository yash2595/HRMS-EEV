<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('desktop_activity_intervals', 'client_end_reason')) {
            Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
                $table->string('client_end_reason', 64)->nullable()->after('connectivity_state');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('desktop_activity_intervals', 'client_end_reason')) {
            return;
        }
        if (\Illuminate\Support\Facades\DB::table('desktop_activity_intervals')->whereNotNull('client_end_reason')->exists()) {
            throw new RuntimeException('Desktop activity end reasons exist. Archive them before rolling back this migration.');
        }

        Schema::table('desktop_activity_intervals', function (Blueprint $table): void {
            $table->dropColumn('client_end_reason');
        });
    }
};
