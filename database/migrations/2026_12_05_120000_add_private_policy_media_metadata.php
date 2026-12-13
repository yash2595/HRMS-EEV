<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_documents', function (Blueprint $table): void {
            $table->string('media_type', 8)->default('pdf');
            $table->string('original_filename', 180)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('policy_documents', function (Blueprint $table): void {
            $table->dropColumn(['media_type', 'original_filename', 'size_bytes']);
        });
    }
};
