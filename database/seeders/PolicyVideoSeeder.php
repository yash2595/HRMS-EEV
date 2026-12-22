<?php

namespace Database\Seeders;

use App\Models\PolicyVideo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotent seed of the E2V policy video chapters (Trailer + E1–E13).
 * The migration already seeds them; this seeder exists so the chapter
 * list can be restored/extended without a new migration. Existing
 * rows and Admin/HR-published links are never overwritten.
 */
class PolicyVideoSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('policy_videos')) {
            return;
        }
        PolicyVideo::ensureDefaults();
    }
}
