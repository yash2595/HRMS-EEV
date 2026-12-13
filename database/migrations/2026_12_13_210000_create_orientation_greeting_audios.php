<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orientation_greeting_audios')) {
            Schema::create('orientation_greeting_audios', function (Blueprint $table): void {
                $table->id();
                // Nullable: a clip may cover a batch of names without being
                // tied to one employee row; resolution falls back to the
                // spoken-name match below.
                $table->unsignedBigInteger('employee_id')->nullable();
                // The name as spoken in the clip.
                $table->string('candidate_name', 190);
                // JSON list of names this clip covers (batch greetings);
                // null when the clip covers only candidate_name.
                $table->text('candidate_names_json')->nullable();
                // 'upload' = HR manual override clip; 'generated' = cached
                // clip produced on demand by the configured AI voice provider.
                $table->string('source', 16)->default('upload');
                $table->string('storage_key', 255);
                $table->char('sha256', 64);
                $table->string('mime', 64);
                // Null for generated clips (no human uploader).
                $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
                $table->timestamps();
                $table->index('employee_id', 'orient_greeting_emp_idx');
                $table->index('candidate_name', 'orient_greeting_name_idx');
            });
        }

        if (Schema::hasTable('orientation_completion_records')) {
            Schema::table('orientation_completion_records', function (Blueprint $table): void {
                if (! Schema::hasColumn('orientation_completion_records', 'acknowledged_at_utc')) {
                    $table->timestamp('acknowledged_at_utc')->nullable()->after('completed_at_utc');
                }
                if (! Schema::hasColumn('orientation_completion_records', 'acknowledged_by_user_id')) {
                    $table->unsignedBigInteger('acknowledged_by_user_id')->nullable()->after('acknowledged_at_utc');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orientation_completion_records')) {
            Schema::table('orientation_completion_records', function (Blueprint $table): void {
                if (Schema::hasColumn('orientation_completion_records', 'acknowledged_by_user_id')) {
                    $table->dropColumn('acknowledged_by_user_id');
                }
                if (Schema::hasColumn('orientation_completion_records', 'acknowledged_at_utc')) {
                    $table->dropColumn('acknowledged_at_utc');
                }
            });
        }
        Schema::dropIfExists('orientation_greeting_audios');
    }
};
