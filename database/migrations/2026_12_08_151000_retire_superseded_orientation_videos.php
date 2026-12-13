<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('onboarding_orientation_configs')) {
            return;
        }

        $publishedIds = DB::table('onboarding_orientation_configs')
            ->where('status', 'published')
            ->orderByDesc('published_at_utc')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        if (count($publishedIds) > 1) {
            $superseded = array_slice($publishedIds, 1);
            $now = now('UTC');

            DB::table('onboarding_orientation_configs')
                ->whereIn('id', $superseded)
                ->update([
                    'status' => 'retired',
                    'retired_at_utc' => $now,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // One-time cleanup migration; no destructive rollback needed.
    }
};
