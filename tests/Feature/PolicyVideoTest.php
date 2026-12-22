<?php

namespace Tests\Feature;

use App\Models\PolicyVideo;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * E2V Policy Videos (2026-12-17): seeded Trailer + E1–E13 chapters,
 * Admin/HR-only link editing with URL validation, employee forbidden,
 * and idempotent per-user progress. Minimal SQLite schema, same
 * pattern as HolidayCalendarImportTest; the real migration creates
 * and seeds the policy video tables.
 */
class PolicyVideoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $migration = require database_path('migrations/2026_12_17_120000_create_policy_videos_tables.php');
        $migration->up();
        // Idempotent: a second run neither duplicates nor overwrites.
        $migration->up();
        $uploadMigration = require database_path('migrations/2026_12_17_130000_add_upload_columns_to_policy_videos.php');
        $uploadMigration->up();
        $uploadMigration->up();
        Storage::fake('private');
    }

    public function test_employee_lists_seeded_chapters_coming_soon_and_can_search(): void
    {
        $employee = $this->makeUser('Employee', 'pv-employee@example.test', 'E2V-PV-01');
        $this->authenticate($employee, 'Employee');

        $response = $this->getJson('/api/v1/policy-videos');
        $response->assertOk()
            ->assertJsonPath('meta.total', 14)
            ->assertJsonPath('meta.available', 0)
            ->assertJsonPath('meta.can_manage', false)
            ->assertJsonPath('data.0.episode_code', 'Trailer')
            ->assertJsonPath('data.0.video_url', null)
            ->assertJsonPath('data.0.progress', null)
            ->assertJsonPath('data.13.episode_code', 'E13');
        self::assertCount(14, $response->json('data'));
        self::assertSame(14, DB::table('policy_videos')->count());

        $this->getJson('/api/v1/policy-videos?q=leave')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'leave');
        self::assertCount(1, $this->getJson('/api/v1/policy-videos?q=leave')->json('data'));
        self::assertCount(14, $this->getJson('/api/v1/policy-videos?filter=coming_soon')->json('data'));
        self::assertCount(0, $this->getJson('/api/v1/policy-videos?filter=available')->json('data'));
    }

    public function test_admin_and_hr_can_set_valid_links_and_clear_them(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin@example.test', 'E2V-PV-02');
        $this->authenticate($admin, 'Admin');
        $leave = PolicyVideo::query()->where('slug', 'leave')->firstOrFail();

        $this->patchJson("/api/v1/policy-videos/{$leave->id}", [
            'video_url' => 'https://www.youtube.com/watch?v=abcDEF123_-',
            'duration_seconds' => 165,
        ])->assertOk()
            ->assertJsonPath('data.video_kind', 'youtube')
            ->assertJsonPath('data.embed_url', 'https://www.youtube-nocookie.com/embed/abcDEF123_-?rel=0&enablejsapi=1')
            ->assertJsonPath('data.duration_seconds', 165);
        self::assertSame($admin->id, (int) DB::table('policy_videos')->where('id', $leave->id)->value('updated_by_user_id'));

        $hr = $this->makeUser('HR', 'pv-hr@example.test', 'E2V-PV-03');
        $this->authenticate($hr, 'HR');
        $pay = PolicyVideo::query()->where('slug', 'pay')->firstOrFail();
        $this->patchJson("/api/v1/policy-videos/{$pay->id}", [
            'video_url' => 'https://hrms.e2vllp.com/videos/policy-pay.mp4',
        ])->assertOk()->assertJsonPath('data.video_kind', 'mp4')
            ->assertJsonPath('data.embed_url', null);

        // Clearing returns the chapter to "coming soon".
        $this->patchJson("/api/v1/policy-videos/{$pay->id}", ['video_url' => null])
            ->assertOk()->assertJsonPath('data.video_url', null);
    }

    public function test_invalid_video_links_are_rejected(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin2@example.test', 'E2V-PV-04');
        $this->authenticate($admin, 'Admin');
        $video = PolicyVideo::query()->where('slug', 'conduct')->firstOrFail();

        foreach ([
            'http://www.youtube.com/watch?v=abcDEF123_-',
            'https://example.com/not-a-video',
            'https://example.com/movie.mov',
            'javascript:alert(1)',
            'https://www.youtube.com/watch?v=!!bad!!',
            'https://localhost/policy.mp4',
            'not a url',
        ] as $bad) {
            $this->patchJson("/api/v1/policy-videos/{$video->id}", ['video_url' => $bad])
                ->assertStatus(422)
                ->assertJsonValidationErrors('video_url');
        }
        self::assertNull(DB::table('policy_videos')->where('id', $video->id)->value('video_url'));
    }

    public function test_employee_cannot_edit_links(): void
    {
        $employee = $this->makeUser('Employee', 'pv-employee2@example.test', 'E2V-PV-05');
        $this->authenticate($employee, 'Employee');
        $video = PolicyVideo::query()->where('slug', 'welcome')->firstOrFail();

        $this->patchJson("/api/v1/policy-videos/{$video->id}", [
            'video_url' => 'https://youtu.be/abcDEF123_-',
        ])->assertForbidden();
        self::assertNull(DB::table('policy_videos')->where('id', $video->id)->value('video_url'));
    }

    public function test_progress_save_is_idempotent_monotonic_and_per_user(): void
    {
        $employee = $this->makeUser('Employee', 'pv-employee3@example.test', 'E2V-PV-06');
        $this->authenticate($employee, 'Employee');
        $video = PolicyVideo::query()->where('slug', 'working-day')->firstOrFail();
        $payload = [
            'watched_seconds' => 75,
            'last_position_seconds' => 75,
            'duration_seconds' => 150,
        ];

        $this->putJson("/api/v1/policy-videos/{$video->id}/progress", $payload)
            ->assertOk()
            ->assertJsonPath('data.percent', 50)
            ->assertJsonPath('data.completed', false)
            ->assertJsonPath('data.last_position_seconds', 75);
        // Exact replay: still one row, same values.
        $this->putJson("/api/v1/policy-videos/{$video->id}/progress", $payload)
            ->assertOk()->assertJsonPath('data.percent', 50);
        self::assertSame(1, DB::table('policy_video_progress')->count());

        // A stale lower report never moves totals backwards; resume
        // position follows the latest report.
        $this->putJson("/api/v1/policy-videos/{$video->id}/progress", [
            'watched_seconds' => 10,
            'last_position_seconds' => 10,
            'duration_seconds' => 150,
        ])->assertOk()
            ->assertJsonPath('data.watched_seconds', 75)
            ->assertJsonPath('data.percent', 50)
            ->assertJsonPath('data.last_position_seconds', 10);

        // Crossing 95% completes and sticks.
        $this->putJson("/api/v1/policy-videos/{$video->id}/progress", [
            'watched_seconds' => 150,
            'last_position_seconds' => 150,
            'duration_seconds' => 150,
        ])->assertOk()
            ->assertJsonPath('data.percent', 100)
            ->assertJsonPath('data.completed', true);
        self::assertNotNull(DB::table('policy_video_progress')->value('completed_at'));

        $list = $this->getJson('/api/v1/policy-videos?filter=completed')->assertOk();
        self::assertCount(1, $list->json('data'));
        $list->assertJsonPath('meta.completed', 1);

        // Another user sees none of this progress.
        $other = $this->makeUser('Employee', 'pv-employee4@example.test', 'E2V-PV-07');
        $this->authenticate($other, 'Employee');
        $this->getJson('/api/v1/policy-videos')
            ->assertOk()
            ->assertJsonPath('meta.completed', 0)
            ->assertJsonPath('data.2.progress', null);
    }


    public function test_admin_upload_publishes_latest_and_employee_streams_it(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin3@example.test', 'E2V-PV-08');
        $this->authenticate($admin, 'Admin');
        $leave = PolicyVideo::query()->where('slug', 'leave')->firstOrFail();

        $response = $this->post("/api/v1/policy-videos/{$leave->id}/upload", [
            'file' => $this->fakeMp4('Leave Policy Final.mp4'),
            'duration_seconds' => 165,
        ]);
        $response->assertCreated()
            ->assertJsonPath('data.source_type', 'upload')
            ->assertJsonPath('data.video_kind', 'upload')
            ->assertJsonPath('data.video_url', "/api/v1/policy-videos/{$leave->id}/content")
            ->assertJsonPath('data.current_version', 1)
            ->assertJsonPath('data.original_filename', 'Leave Policy Final.mp4');

        $row = DB::table('policy_videos')->where('id', $leave->id)->first();
        self::assertSame('private', $row->storage_disk);
        self::assertStringStartsWith('policy-videos/leave/', $row->storage_key);
        self::assertStringEndsWith('.mp4', $row->storage_key);
        self::assertStringNotContainsString('Leave Policy', $row->storage_key);
        Storage::disk('private')->assertExists($row->storage_key);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'policy_video.uploaded')
            ->where('actor_user_id', $admin->id)->count());

        // Employee sees the latest upload (no publish details) and streams it.
        $employee = $this->makeUser('Employee', 'pv-employee5@example.test', 'E2V-PV-09');
        $this->authenticate($employee, 'Employee');
        $list = $this->getJson('/api/v1/policy-videos?q=leave')->assertOk();
        $list->assertJsonPath('data.0.current_version', 1)
            ->assertJsonPath('data.0.original_filename', null)
            ->assertJsonPath('meta.available', 1);

        $content = $this->get("/api/v1/policy-videos/{$leave->id}/content");
        $content->assertOk();
        self::assertSame('video/mp4', $content->headers->get('Content-Type'));
        self::assertStringContainsString('ftypisom', $content->streamedContent());

        $range = $this->withHeaders(['Range' => 'bytes=0-3'])
            ->get("/api/v1/policy-videos/{$leave->id}/content");
        $range->assertStatus(206);
        self::assertSame(4, strlen($range->streamedContent()));
    }

    public function test_replace_deletes_old_file_and_only_latest_remains(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin4@example.test', 'E2V-PV-10');
        $this->authenticate($admin, 'Admin');
        $pay = PolicyVideo::query()->where('slug', 'pay')->firstOrFail();

        $this->post("/api/v1/policy-videos/{$pay->id}/upload", [
            'file' => $this->fakeMp4('pay-v1.mp4'),
        ])->assertCreated()->assertJsonPath('data.current_version', 1);
        $oldKey = DB::table('policy_videos')->where('id', $pay->id)->value('storage_key');
        Storage::disk('private')->assertExists($oldKey);

        // Replace with a WebM: version increments, OLD FILE DELETED.
        $this->post("/api/v1/policy-videos/{$pay->id}/upload", [
            'file' => $this->fakeWebm('pay-v2.webm'),
        ])->assertCreated()
            ->assertJsonPath('data.current_version', 2)
            ->assertJsonPath('data.original_filename', 'pay-v2.webm');
        $newKey = DB::table('policy_videos')->where('id', $pay->id)->value('storage_key');
        self::assertNotSame($oldKey, $newKey);
        Storage::disk('private')->assertMissing($oldKey);
        Storage::disk('private')->assertExists($newKey);
        self::assertCount(1, Storage::disk('private')->allFiles('policy-videos/pay'));
        // No history table for old files.
        self::assertFalse(Schema::hasTable('policy_video_versions'));
        self::assertSame(2, DB::table('audit_logs')->where('action', 'policy_video.uploaded')->count());

        // Employee gets the latest (WebM) only.
        $employee = $this->makeUser('Employee', 'pv-employee6@example.test', 'E2V-PV-11');
        $this->authenticate($employee, 'Employee');
        $content = $this->get("/api/v1/policy-videos/{$pay->id}/content")->assertOk();
        self::assertSame('video/webm', $content->headers->get('Content-Type'));
    }

    public function test_remove_deletes_file_and_chapter_returns_to_coming_soon(): void
    {
        $hr = $this->makeUser('HR', 'pv-hr2@example.test', 'E2V-PV-12');
        $this->authenticate($hr, 'HR');
        $conduct = PolicyVideo::query()->where('slug', 'conduct')->firstOrFail();
        $this->post("/api/v1/policy-videos/{$conduct->id}/upload", [
            'file' => $this->fakeMp4('conduct.mp4'),
        ])->assertCreated();
        $key = DB::table('policy_videos')->where('id', $conduct->id)->value('storage_key');

        $this->deleteJson("/api/v1/policy-videos/{$conduct->id}/video")
            ->assertOk()
            ->assertJsonPath('data.video_url', null)
            ->assertJsonPath('data.source_type', null)
            ->assertJsonPath('data.current_version', null);
        Storage::disk('private')->assertMissing($key);
        self::assertSame(1, DB::table('audit_logs')->where('action', 'policy_video.removed')
            ->where('actor_user_id', $hr->id)->count());

        $employee = $this->makeUser('Employee', 'pv-employee7@example.test', 'E2V-PV-13');
        $this->authenticate($employee, 'Employee');
        $this->getJson('/api/v1/policy-videos?filter=coming_soon')->assertOk();
        self::assertCount(14, $this->getJson('/api/v1/policy-videos?filter=coming_soon')->json('data'));
        $this->get("/api/v1/policy-videos/{$conduct->id}/content")->assertNotFound();

        // Remove again is idempotent for Admin/HR.
        $this->authenticate($hr, 'HR');
        $this->deleteJson("/api/v1/policy-videos/{$conduct->id}/video")->assertOk();
    }

    public function test_upload_rejects_invalid_type_and_oversize(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin5@example.test', 'E2V-PV-14');
        $this->authenticate($admin, 'Admin');
        $video = PolicyVideo::query()->where('slug', 'welcome')->firstOrFail();

        // Wrong extension.
        $this->post("/api/v1/policy-videos/{$video->id}/upload", [
            'file' => UploadedFile::fake()->createWithContent('welcome.mov', $this->mp4Bytes()),
        ])->assertStatus(422)->assertJsonValidationErrors('file');
        // Renamed text file: header sniff rejects it.
        $this->post("/api/v1/policy-videos/{$video->id}/upload", [
            'file' => UploadedFile::fake()->createWithContent('welcome.mp4', 'this is not a video at all'),
        ])->assertStatus(422)->assertJsonValidationErrors('file');
        // Oversize against a 1 MB configured cap (default is 500 MB).
        self::assertSame(500, (int) config('policy_videos.max_upload_mb'));
        config(['policy_videos.max_upload_mb' => 1]);
        $this->post("/api/v1/policy-videos/{$video->id}/upload", [
            'file' => UploadedFile::fake()->createWithContent(
                'welcome.mp4', $this->mp4Bytes().str_repeat("\0", 1024 * 1024),
            ),
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        self::assertNull(DB::table('policy_videos')->where('id', $video->id)->value('storage_key'));
        self::assertCount(0, Storage::disk('private')->allFiles());
    }

    public function test_employee_cannot_upload_or_remove(): void
    {
        $employee = $this->makeUser('Employee', 'pv-employee8@example.test', 'E2V-PV-15');
        $this->authenticate($employee, 'Employee');
        $video = PolicyVideo::query()->where('slug', 'welcome')->firstOrFail();

        $this->post("/api/v1/policy-videos/{$video->id}/upload", [
            'file' => $this->fakeMp4('welcome.mp4'),
        ])->assertForbidden();
        $this->deleteJson("/api/v1/policy-videos/{$video->id}/video")->assertForbidden();
        self::assertCount(0, Storage::disk('private')->allFiles());
    }

    public function test_publishing_link_after_upload_deletes_uploaded_file(): void
    {
        $admin = $this->makeUser('Admin', 'pv-admin6@example.test', 'E2V-PV-16');
        $this->authenticate($admin, 'Admin');
        $video = PolicyVideo::query()->where('slug', 'speak-up')->firstOrFail();
        $this->post("/api/v1/policy-videos/{$video->id}/upload", [
            'file' => $this->fakeMp4('speak-up.mp4'),
        ])->assertCreated();
        $key = DB::table('policy_videos')->where('id', $video->id)->value('storage_key');

        $this->patchJson("/api/v1/policy-videos/{$video->id}", [
            'video_url' => 'https://youtu.be/abcDEF123_-',
        ])->assertOk()
            ->assertJsonPath('data.source_type', 'link')
            ->assertJsonPath('data.current_version', 2);
        Storage::disk('private')->assertMissing($key);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/policy-videos')->assertUnauthorized();
    }


    private function mp4Bytes(): string
    {
        return "\x00\x00\x00\x18ftypisom\x00\x00\x00\x00isomiso2".str_repeat("\0", 256);
    }

    private function fakeMp4(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->mp4Bytes());
    }

    private function fakeWebm(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name, "\x1A\x45\xDF\xA3\x93\x42\x82\x88webm".str_repeat("\0", 256),
        );
    }

    private function makeUser(string $roleName, string $email, string $employeeNumber): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return $user;
    }

    private function authenticate(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
