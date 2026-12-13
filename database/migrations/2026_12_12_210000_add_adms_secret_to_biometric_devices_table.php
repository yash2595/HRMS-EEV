<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // H3 (security fix, Dec 2026 — Worker C): per-device shared secret
        // for ADMS iclock ingestion. The secret is stored ENCRYPTED with
        // the application key (Crypt::encryptString), not hashed: HMAC
        // verification needs the shared secret server-side to recompute
        // HMAC(secret, payload) — a one-way hash could only verify a
        // presented secret (Bearer), never an HMAC. The database alone
        // therefore does not reveal any device secret; the plaintext is
        // shown once to the admin at issue time and never stored or
        // returned again. Devices with a NULL secret have none issued yet
        // — with enforcement on (the default) their iclock requests are
        // rejected with 401 until an admin issues one.
        Schema::table('biometric_devices', function (Blueprint $table): void {
            $table->text('api_secret_encrypted')->nullable()->after('serial_number');
            $table->dateTime('api_secret_rotated_at', 6)->nullable()->after('api_secret_encrypted');
        });
    }

    public function down(): void
    {
        Schema::table('biometric_devices', function (Blueprint $table): void {
            $table->dropColumn(['api_secret_encrypted', 'api_secret_rotated_at']);
        });
    }
};
