<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('first_login_otps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invitation_id')->constrained('employee_invitations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('email', 255);
            // SHA-256 hash of the 6-digit code; the plain code is only ever
            // sent by email, never stored.
            $table->char('code_hash', 64);
            $table->dateTime('expires_at_utc', 6);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->dateTime('used_at_utc', 6)->nullable();
            $table->timestamps(6);
            $table->index(['invitation_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('first_login_otps');
    }
};
