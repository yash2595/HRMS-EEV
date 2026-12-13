<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('issued_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('recipient_email');
            $table->char('token_hash', 64)->unique();
            $table->enum('status', ['pending', 'accepted', 'cancelled'])->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('active_user_id')->nullable()->storedAs("CASE WHEN status = 'pending' THEN user_id ELSE NULL END");
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs("CASE WHEN status = 'pending' THEN employee_id ELSE NULL END");
            $table->unique('active_user_id');
            $table->unique('active_employee_id');
            $table->index(['employee_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        DB::statement("ALTER TABLE employee_invitations ADD CONSTRAINT employee_invitations_state_check CHECK ((status = 'pending' AND accepted_at IS NULL AND cancelled_at IS NULL) OR (status = 'accepted' AND accepted_at IS NOT NULL AND cancelled_at IS NULL) OR (status = 'cancelled' AND cancelled_at IS NOT NULL AND accepted_at IS NULL))");
        DB::statement('ALTER TABLE employee_invitations ADD CONSTRAINT employee_invitations_expiry_check CHECK (expires_at > created_at)');
        DB::statement("ALTER TABLE employee_invitations ADD CONSTRAINT employee_invitations_token_hash_check CHECK (REGEXP_LIKE(token_hash, '^[0-9a-f]{64}$', 'c'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_invitations');
    }
};
