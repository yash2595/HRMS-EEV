<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_orientation_configs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('title', 190);
            $table->string('version', 64)->unique('orientation_config_version_unique');
            $table->enum('provider', ['private_file', 'youtube'])->default('private_file');
            $table->string('storage_disk', 32)->nullable();
            $table->string('storage_key', 512)->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('youtube_video_id', 32)->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->decimal('max_playback_rate', 3, 2)->default(1.00);
            $table->enum('status', ['draft', 'published', 'retired'])->default('draft');
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('published_at_utc', 6)->nullable();
            $table->dateTime('retired_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['status', 'published_at_utc'], 'orientation_config_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_orientation_configs');
    }
};
