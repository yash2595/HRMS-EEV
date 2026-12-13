<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $publishedIds = DB::table('policy_documents')
            ->where('status', 'published')
            ->orderByDesc('effective_from_utc')
            ->orderByDesc('id')
            ->pluck('id')
            ->all();

        if (count($publishedIds) > 1) {
            $superseded = array_slice($publishedIds, 1);
            $now = now('UTC');

            DB::table('policy_documents')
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
