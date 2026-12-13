<?php

// Approved K03.03 additive fields; existing rows retain nullable values.
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('educational_records', function (Blueprint $table): void {
            $table->string('specialization', 160)->nullable();
            $table->string('qualification_status', 32)->nullable();
            $table->decimal('score_max', 7, 3)->nullable();
            $table->unsignedBigInteger('marksheet_document_id')->nullable();
            $table->foreign(['marksheet_document_id', 'employee_id'], 'education_marksheet_employee_fk')
                ->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('educational_records', function (Blueprint $table): void {
            $table->dropForeign('education_marksheet_employee_fk');
            $table->dropColumn(['specialization', 'qualification_status', 'score_max', 'marksheet_document_id']);
        });
    }
};
