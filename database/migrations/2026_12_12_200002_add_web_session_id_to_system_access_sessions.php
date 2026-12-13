<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Raw web session id (the `sessions` table primary key) for the
        // system access session created at login. It lets "revoke this
        // session" delete exactly that browser session row server-side;
        // the fingerprint column is a one-way hash and cannot be reversed
        // to find the row. The value never leaves the server.
        Schema::table('system_access_sessions', function (Blueprint $table): void {
            $table->string('web_session_id', 64)->nullable()->after('session_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('system_access_sessions', function (Blueprint $table): void {
            $table->dropColumn('web_session_id');
        });
    }
};
