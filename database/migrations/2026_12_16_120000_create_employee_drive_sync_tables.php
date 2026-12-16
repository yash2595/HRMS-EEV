<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee Google Drive folder sync (2026-12-16). Additive only:
 * two new tables + nullable drive columns on employee_documents.
 * No existing column is altered or dropped; the feature is off by
 * default (config/google-drive.php) so this migration is inert until
 * an operator configures Drive credentials and enables the flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_drive_folders')) {
            Schema::create('employee_drive_folders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('employee_id')->unique()->constrained('employees')->cascadeOnDelete();
                $table->string('folder_name', 255);
                // Master folder this employee folder lives in; when Admin
                // changes the master, new saves go to a new folder there
                // and the old master's folders are left untouched.
                $table->string('master_folder_id', 255)->nullable();
                $table->string('drive_folder_id', 255)->nullable();
                $table->string('drive_folder_link', 1024)->nullable();
                // {"Documents": {"id": "...", "link": "..."}, ...}
                $table->json('subfolders')->nullable();
                $table->string('status', 32)->default('pending'); // pending|synced|failed
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('synced_at_utc')->nullable();
                $table->timestamps();
                $table->index('status', 'employee_drive_folders_status_index');
            });
        }

        if (! Schema::hasTable('employee_drive_sync_items')) {
            Schema::create('employee_drive_sync_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                // folder|document|snapshot|tcr_xlsx|tcr_pdf|orientation
                $table->string('kind', 32);
                $table->string('reference_type', 64)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                // Idempotency key: one sync row per logical file, retries
                // update the same row and the same Drive file.
                $table->string('dedupe_key', 191)->unique();
                $table->string('target_subfolder', 64)->nullable();
                $table->string('file_name', 255)->nullable();
                $table->string('mime_type', 191)->nullable();
                $table->string('status', 32)->default('pending'); // pending|synced|failed|skipped
                $table->string('drive_file_id', 255)->nullable();
                $table->string('drive_file_link', 1024)->nullable();
                // Integrity: verified Drive size + MD5 checksum per file.
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->string('checksum_md5', 64)->nullable();
                // Append-only retry semantics: adopt an existing same-name
                // file (lost-response retry) vs upload a new version.
                $table->boolean('adopt_existing')->default(true);
                $table->text('note')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->foreignId('queued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('synced_at_utc')->nullable();
                $table->timestamps();
                $table->index(['employee_id', 'status'], 'employee_drive_sync_items_employee_status_index');
                $table->index(['reference_type', 'reference_id'], 'employee_drive_sync_items_reference_index');
            });
        }

        if (Schema::hasTable('employee_documents') && ! Schema::hasColumn('employee_documents', 'drive_sync_status')) {
            Schema::table('employee_documents', function (Blueprint $table): void {
                $table->string('drive_sync_status', 32)->nullable()->after('verification_status');
                $table->string('drive_file_id', 255)->nullable()->after('drive_sync_status');
                $table->string('drive_file_link', 1024)->nullable()->after('drive_file_id');
                $table->text('drive_sync_error')->nullable()->after('drive_file_link');
                $table->unsignedBigInteger('drive_size_bytes')->nullable()->after('drive_sync_error');
                $table->string('drive_checksum_md5', 64)->nullable()->after('drive_size_bytes');
                $table->timestamp('drive_synced_at_utc')->nullable()->after('drive_checksum_md5');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('employee_documents') && Schema::hasColumn('employee_documents', 'drive_sync_status')) {
            Schema::table('employee_documents', function (Blueprint $table): void {
                $table->dropColumn([
                    'drive_sync_status', 'drive_file_id', 'drive_file_link',
                    'drive_sync_error', 'drive_size_bytes', 'drive_checksum_md5',
                    'drive_synced_at_utc',
                ]);
            });
        }
        Schema::dropIfExists('employee_drive_sync_items');
        Schema::dropIfExists('employee_drive_folders');
    }
};
