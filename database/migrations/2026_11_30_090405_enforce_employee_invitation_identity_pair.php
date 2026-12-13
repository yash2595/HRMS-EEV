<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->unique(['id', 'user_id'], 'employees_id_user_unique');
        });

        Schema::table('employee_invitations', function (Blueprint $table): void {
            $table->foreign(['employee_id', 'user_id'], 'invitation_employee_user_fk')
                ->references(['id', 'user_id'])
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_invitations', function (Blueprint $table): void {
            $table->dropForeign('invitation_employee_user_fk');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique('employees_id_user_unique');
        });
    }
};
