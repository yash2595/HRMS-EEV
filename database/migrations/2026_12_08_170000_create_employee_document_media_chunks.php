<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_document_media_chunks', function (Blueprint $table): void {
            $table->foreignId('employee_document_id')->constrained('employee_documents')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->longText('payload_base64');
            $table->primary(['employee_document_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_document_media_chunks');
    }
};
