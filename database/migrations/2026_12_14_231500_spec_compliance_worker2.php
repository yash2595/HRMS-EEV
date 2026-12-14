<?php

use App\Services\Employees\WorkflowEventNotifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec-compliance worker 2 (2026-12-14):
 *  - employee_action_plans.plan_type gains warning/appraisal/promotion
 *    letter record types (MySQL enum widened; other drivers store text).
 *  - asset_documents + DB media chunks (supporting documents for assets,
 *    same durable-chunk pattern as employee documents).
 *  - location_notice_acceptances (first-login/clock-in location notice
 *    acknowledgement, versioned by notice-text hash).
 *  - notification_rules seeds (in_app + email, enabled) for the newly
 *    wired workflow events — only where Admin has not already created
 *    a rule for that event, so admin configuration is never clobbered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_action_plans') && DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE employee_action_plans MODIFY plan_type ENUM('pip','dap','cap','tap','warning_letter','appraisal_letter','promotion_letter') NOT NULL");
        }

        if (! Schema::hasTable('asset_documents')) {
            Schema::create('asset_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
                $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
                $table->string('title', 190);
                $table->string('document_kind', 48)->default('supporting');
                $table->string('original_filename', 190);
                $table->string('mime_type', 120);
                $table->unsignedBigInteger('size_bytes');
                $table->char('sha256', 64);
                $table->enum('status', ['available', 'withdrawn'])->default('available');
                $table->dateTime('uploaded_at_utc', 6);
                $table->timestamps(6);
                $table->index(['asset_id', 'status'], 'asset_document_asset_status_index');
            });
        }

        if (! Schema::hasTable('asset_document_media_chunks')) {
            Schema::create('asset_document_media_chunks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('asset_document_id')->constrained('asset_documents')->cascadeOnDelete();
                $table->unsignedInteger('chunk_index');
                $table->longText('payload_base64');
                $table->unique(['asset_document_id', 'chunk_index'], 'asset_document_chunk_unique');
            });
        }

        if (! Schema::hasTable('location_notice_acceptances')) {
            Schema::create('location_notice_acceptances', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('notice_version', 64);
                $table->char('notice_text_sha256', 64);
                $table->dateTime('accepted_at_utc', 6);
                $table->json('evidence')->nullable();
                $table->timestamps(6);
                $table->unique(['employee_id', 'notice_version'], 'location_notice_acceptance_unique');
                $table->index(['employee_id', 'accepted_at_utc'], 'location_notice_employee_index');
            });
        }

        if (Schema::hasTable('notification_rules')) {
            $now = now('UTC');
            foreach (WorkflowEventNotifier::EVENTS as $event => $recipients) {
                if (DB::table('notification_rules')->where('event_key', $event)->exists()) {
                    continue;
                }
                DB::table('notification_rules')->insert([
                    'code' => 'SPEC_'.strtoupper(str_replace('.', '_', $event)),
                    'version' => 1,
                    'event_key' => $event,
                    'channels' => json_encode(['in_app', 'email'], JSON_THROW_ON_ERROR),
                    'recipient_rules' => json_encode($recipients, JSON_THROW_ON_ERROR),
                    'conditions' => json_encode(['after_minutes' => 60, 'repeat_minutes' => 1440], JSON_THROW_ON_ERROR),
                    'delay_minutes' => 0,
                    'enabled' => true,
                    'status' => 'active',
                    'updated_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('notification_rules')) {
            $codes = array_map(
                static fn (string $event): string => 'SPEC_'.strtoupper(str_replace('.', '_', $event)),
                array_keys(WorkflowEventNotifier::EVENTS),
            );
            DB::table('notification_rules')->whereIn('code', $codes)->where('version', 1)->delete();
        }
        Schema::dropIfExists('location_notice_acceptances');
        Schema::dropIfExists('asset_document_media_chunks');
        Schema::dropIfExists('asset_documents');
        // Only narrow the enum back when no letter records exist —
        // otherwise the rollback would destroy those rows' type.
        if (Schema::hasTable('employee_action_plans') && DB::connection()->getDriverName() === 'mysql'
            && ! DB::table('employee_action_plans')->whereIn('plan_type', ['warning_letter', 'appraisal_letter', 'promotion_letter'])->exists()) {
            DB::statement("ALTER TABLE employee_action_plans MODIFY plan_type ENUM('pip','dap','cap','tap') NOT NULL");
        }
    }
};
