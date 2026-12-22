<?php

use App\Models\PolicyVideo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E2V Policy Videos (Yash, 2026-12-17): chapter-wise 2–3 minute HR
 * policy videos on the employee dashboard. Creates the chapter table
 * (video_url nullable = "coming soon" until Admin/HR publishes a
 * link) and the per-user progress table, then seeds the fixed
 * Trailer + E1–E13 chapter rows idempotently (insert-or-ignore, so
 * re-running never duplicates or overwrites a published link).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('policy_videos')) {
            Schema::create('policy_videos', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 80)->unique();
                $table->string('episode_code', 20);
                $table->string('title', 190);
                $table->text('description')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->string('video_url', 2048)->nullable();
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('updated_by_user_id')->nullable()
                    ->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['is_active', 'sort_order'], 'policy_videos_active_sort_idx');
            });
        }

        if (! Schema::hasTable('policy_video_progress')) {
            Schema::create('policy_video_progress', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('policy_video_id')
                    ->constrained('policy_videos')->cascadeOnDelete();
                $table->foreignId('user_id')
                    ->constrained('users')->cascadeOnDelete();
                $table->unsignedInteger('watched_seconds')->default(0);
                $table->unsignedInteger('last_position_seconds')->default(0);
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->unsignedTinyInteger('percent')->default(0);
                $table->boolean('completed')->default(false);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['user_id', 'policy_video_id'], 'policy_video_progress_user_video_unique');
            });
        }

        $now = now();
        DB::table('policy_videos')->insertOrIgnore(array_map(
            static fn (array $chapter, int $index): array => [
                'slug' => $chapter['slug'],
                'episode_code' => $chapter['episode_code'],
                'title' => $chapter['title'],
                'description' => $chapter['description'],
                'sort_order' => $index,
                'video_url' => null,
                'duration_seconds' => null,
                'is_active' => true,
                'updated_by_user_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            PolicyVideo::CHAPTERS,
            array_keys(PolicyVideo::CHAPTERS),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_video_progress');
        Schema::dropIfExists('policy_videos');
    }
};
