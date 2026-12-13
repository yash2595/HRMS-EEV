<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->char('idempotency_key', 64)->nullable()->unique('notification_idempotency_unique');
            $table->string('category', 64)->nullable();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->enum('channel', ['in_app', 'email'])->default('in_app');
            $table->enum('delivery_status', ['pending', 'delivered', 'failed', 'suppressed'])->default('delivered');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->index(['channel', 'delivery_status', 'next_attempt_at_utc'], 'notification_delivery_queue_index');
            $table->index(['reference_type', 'reference_id'], 'notification_reference_index');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notification_reference_index');
            $table->dropIndex('notification_delivery_queue_index');
            $table->dropUnique('notification_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'category', 'reference_type', 'reference_id', 'channel',
                'delivery_status', 'attempt_count', 'last_error_code', 'next_attempt_at_utc', 'delivered_at_utc']);
        });
    }
};
