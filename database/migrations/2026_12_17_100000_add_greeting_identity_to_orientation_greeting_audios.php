<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orientation_greeting_audios')) {
            return;
        }
        Schema::table('orientation_greeting_audios', function (Blueprint $table): void {
            if (! Schema::hasColumn('orientation_greeting_audios', 'designation_name')) {
                $table->string('designation_name', 190)->nullable();
            }
            if (! Schema::hasColumn('orientation_greeting_audios', 'greeting_text')) {
                $table->string('greeting_text', 255)->nullable();
            }
            if (! Schema::hasColumn('orientation_greeting_audios', 'greeting_identity')) {
                $table->char('greeting_identity', 64)->nullable();
                $table->index('greeting_identity', 'orient_greeting_identity_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orientation_greeting_audios')) {
            return;
        }
        Schema::table('orientation_greeting_audios', function (Blueprint $table): void {
            foreach (['greeting_identity', 'greeting_text', 'designation_name'] as $column) {
                if (Schema::hasColumn('orientation_greeting_audios', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
