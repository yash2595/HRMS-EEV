<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deny-list for the additive JWT path (JwtTokenService). A revoked
        // jti stays listed until its token would have expired, then it can
        // be pruned; verification rejects any listed jti outright.
        Schema::create('jwt_revoked_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('jti', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('expires_at_utc', 6);
            $table->dateTime('revoked_at_utc', 6);
            $table->timestamps(6);
            $table->index(['user_id', 'revoked_at_utc']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jwt_revoked_tokens');
    }
};
