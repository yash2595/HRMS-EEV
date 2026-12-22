<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E2V Policy Videos admin upload (Yash, 2026-12-17): Admin/HR upload
 * a chapter video file from their end so changes can be published
 * accordingly. Only the LATEST video is kept — replacing deletes the
 * old file from disk, removing deletes the file and the chapter goes
 * back to "coming soon". There is deliberately NO history table for
 * old files and no restore; only an audit-log entry (who/when) is
 * recorded for each publish/replace/remove action.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('policy_videos')) {
            return;
        }
        Schema::table('policy_videos', function (Blueprint $table): void {
            if (! Schema::hasColumn('policy_videos', 'source_type')) {
                $table->string('source_type', 20)->nullable(); // upload | link
            }
            if (! Schema::hasColumn('policy_videos', 'storage_disk')) {
                $table->string('storage_disk', 50)->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'storage_key')) {
                $table->string('storage_key', 500)->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'original_filename')) {
                $table->string('original_filename', 255)->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'mime')) {
                $table->string('mime', 100)->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'size_bytes')) {
                $table->unsignedBigInteger('size_bytes')->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'sha256')) {
                $table->char('sha256', 64)->nullable();
            }
            if (! Schema::hasColumn('policy_videos', 'version')) {
                $table->unsignedInteger('version')->default(0);
            }
            if (! Schema::hasColumn('policy_videos', 'uploaded_at')) {
                $table->timestamp('uploaded_at')->nullable();
            }
        });

        // Chapters already published as links count as version 1.
        DB::table('policy_videos')
            ->whereNotNull('video_url')
            ->where('video_url', '!=', '')
            ->where(function ($query): void {
                $query->whereNull('source_type')->orWhere('version', 0);
            })
            ->update(['source_type' => 'link', 'version' => 1]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('policy_videos')) {
            return;
        }
        Schema::table('policy_videos', function (Blueprint $table): void {
            foreach ([
                'uploaded_at', 'version', 'sha256', 'size_bytes', 'mime',
                'original_filename', 'storage_key', 'storage_disk', 'source_type',
            ] as $column) {
                if (Schema::hasColumn('policy_videos', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
