<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('supporting_document_id')->nullable()->after('work_description');
            $table->index(['employee_id', 'supporting_document_id'], 'official_duty_support_document_index');
            $table->foreign(['supporting_document_id', 'employee_id'], 'official_duty_support_document_employee_fk')
                ->references(['id', 'employee_id'])->on('employee_documents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('official_duty_requests', function (Blueprint $table): void {
            $table->dropForeign('official_duty_support_document_employee_fk');
            $table->dropIndex('official_duty_support_document_index');
            $table->dropColumn('supporting_document_id');
        });
    }
};
