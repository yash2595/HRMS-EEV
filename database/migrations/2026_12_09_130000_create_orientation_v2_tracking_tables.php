<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('onboarding_orientation_configs')) {
            Schema::table('onboarding_orientation_configs', function (Blueprint $table): void {
                if (! Schema::hasColumn('onboarding_orientation_configs', 'captions_json')) {
                    $table->text('captions_json')->nullable()->after('max_playback_rate');
                }
                if (! Schema::hasColumn('onboarding_orientation_configs', 'requires_rewatch')) {
                    $table->boolean('requires_rewatch')->default(false)->after('captions_json');
                }
            });
        }

        if (! Schema::hasTable('orientation_playback_sessions')) {
            Schema::create('orientation_playback_sessions', function (Blueprint $table): void {
                $table->char('id', 36)->primary();
                $table->unsignedBigInteger('employee_id');
                $table->string('content_version', 120);
                $table->string('token_hash', 64);
                $table->string('device', 190)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->string('ip_address', 64)->nullable();
                $table->string('status', 32)->default('active');
                $table->char('superseded_by_session_id', 36)->nullable();
                $table->timestamp('started_at_utc');
                $table->timestamp('last_heartbeat_at_utc')->nullable();
                $table->timestamp('ended_at_utc')->nullable();
                $table->timestamps();
                $table->index(['employee_id', 'content_version', 'status'], 'orient_sessions_emp_ver_status_idx');
            });
        }

        if (! Schema::hasTable('orientation_watched_segments')) {
            Schema::create('orientation_watched_segments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->string('content_version', 120);
                $table->longText('segments_json');
                $table->unsignedInteger('last_position_seconds')->default(0);
                $table->unsignedInteger('verified_up_to_seconds')->default(0);
                $table->unsignedInteger('total_wall_seconds')->default(0);
                $table->unsignedInteger('muted_seconds')->default(0);
                $table->unsignedInteger('hidden_seconds')->default(0);
                $table->decimal('max_rate_used', 4, 2)->default(1.00);
                $table->unsignedInteger('sessions_count')->default(0);
                $table->unsignedInteger('last_seq')->default(0);
                $table->text('flags_json')->nullable();
                $table->timestamps();
                $table->unique(['employee_id', 'content_version'], 'orient_segments_emp_ver_unique');
            });
        }

        if (! Schema::hasTable('orientation_playback_events')) {
            Schema::create('orientation_playback_events', function (Blueprint $table): void {
                $table->id();
                $table->char('session_id', 36);
                $table->unsignedBigInteger('employee_id');
                $table->unsignedInteger('seq');
                $table->string('event_type', 64);
                $table->text('payload_json')->nullable();
                $table->timestamp('created_at');
                $table->index(['employee_id', 'session_id', 'seq'], 'orient_events_emp_sess_seq_idx');
                $table->index(['created_at'], 'orient_events_created_idx');
            });
        }

        if (! Schema::hasTable('orientation_completion_records')) {
            Schema::create('orientation_completion_records', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->string('content_version', 120);
                $table->timestamp('completed_at_utc');
                $table->decimal('coverage_pct', 5, 2);
                $table->unsignedInteger('total_wall_seconds');
                $table->decimal('max_rate_used', 4, 2);
                $table->unsignedInteger('sessions_count');
                $table->char('evidence_hash', 64);
                $table->boolean('is_override')->default(false);
                $table->unsignedBigInteger('override_by_user_id')->nullable();
                $table->text('override_reason')->nullable();
                $table->boolean('accessibility_accommodation')->default(false);
                $table->timestamp('created_at');
                $table->unique(['employee_id', 'content_version'], 'orient_completion_emp_ver_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('orientation_completion_records');
        Schema::dropIfExists('orientation_playback_events');
        Schema::dropIfExists('orientation_watched_segments');
        Schema::dropIfExists('orientation_playback_sessions');
        if (Schema::hasTable('onboarding_orientation_configs')) {
            Schema::table('onboarding_orientation_configs', function (Blueprint $table): void {
                if (Schema::hasColumn('onboarding_orientation_configs', 'requires_rewatch')) {
                    $table->dropColumn('requires_rewatch');
                }
                if (Schema::hasColumn('onboarding_orientation_configs', 'captions_json')) {
                    $table->dropColumn('captions_json');
                }
            });
        }
    }
};
