<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_media_chunks', function (Blueprint $table): void {
            $table->foreignId('policy_document_id')->constrained('policy_documents')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->longText('payload_base64');
            $table->primary(['policy_document_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_media_chunks');
    }
};
