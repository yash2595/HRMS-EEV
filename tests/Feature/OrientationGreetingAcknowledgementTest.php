<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\OrientationVoiceProviderFactory;
use App\Services\Employees\OrientationVoiceProviders\ElevenLabsVoiceProvider;
use App\Services\Employees\OrientationVoiceProviders\NullVoiceProvider;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\TransientToken;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrientationGreetingAcknowledgementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->createMinimalSchema();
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
            $table->timestamp('temporary_password_expires_at')->nullable();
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
            $table->string('employee_number')->unique();
            $table->string('mobile_number')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->date('joining_date')->nullable();
            $table->string('employment_type')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });

        Schema::create('designations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('status')->default('active');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('submission_version')->default(1);
            $table->string('status')->default('in_progress');
            $table->timestamps();
        });

        Schema::create('policy_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('policy_type');
            $table->string('title');
            $table->string('version');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('sha256')->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->string('status')->default('published');
            $table->timestamp('effective_from_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_policy_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('policy_document_id');
            $table->string('policy_type');
            $table->string('version');
            $table->timestamp('scrolled_to_end_at_utc')->nullable();
            $table->timestamp('accepted_at_utc')->nullable();
            $table->text('evidence_json')->nullable();
            $table->timestamps();
        });

        Schema::create('onboarding_orientation_configs', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('version')->unique();
            $table->string('provider');
            $table->string('storage_disk')->nullable();
            $table->string('storage_key')->nullable();
            $table->string('sha256')->nullable();
            $table->string('youtube_video_id')->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->decimal('max_playback_rate', 4, 2)->default(1.50);
            $table->text('captions_json')->nullable();
            $table->boolean('requires_rewatch')->default(false);
            $table->string('status')->default('published');
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->timestamp('published_at_utc')->nullable();
            $table->timestamp('retired_at_utc')->nullable();
            $table->timestamps();
        });

        Schema::create('employee_orientation_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('content_version');
            $table->unsignedInteger('duration_seconds');
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->char('playback_session_id', 36)->nullable();
            $table->char('last_event_id', 36)->nullable();
            $table->unsignedInteger('last_event_sequence')->default(0);
            $table->string('tracking_state')->default('server_tracked');
            $table->timestamp('last_watched_at_utc')->nullable();
            $table->timestamp('completed_at_utc')->nullable();
            $table->timestamps();
        });

        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role', 64)->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 120)->unique();
            $table->string('category', 64);
            $table->json('setting_value')->nullable();
            $table->string('external_secret_reference', 255)->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 255);
            $table->string('notifiable_type', 255);
            $table->unsignedBigInteger('notifiable_id');
            $table->json('data');
            $table->dateTime('read_at')->nullable();
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->string('category', 64)->nullable();
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel', 16)->default('in_app');
            $table->string('delivery_status', 16)->default('delivered');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->timestamps(6);
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->unsignedSmallInteger('version');
            $table->string('event_key', 100);
            $table->json('channels');
            $table->json('recipient_rules');
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key', 100);
            $table->string('channel', 16);
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestamps();
        });

        $migration = require base_path('database/migrations/2026_12_09_130000_create_orientation_v2_tracking_tables.php');
        $migration->up();
        $greetingMigration = require base_path('database/migrations/2026_12_13_210000_create_orientation_greeting_audios.php');
        $greetingMigration->up();
        (require base_path('database/migrations/2026_12_17_100000_add_greeting_identity_to_orientation_greeting_audios.php'))->up();
    }

    private function seedRolesAndEmployee(): array
    {
        foreach (['Admin', 'HR', 'Manager', 'Team Leader', 'Employee'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }
        foreach (['employees.profile.view-own', 'employees.profile.manage-own', 'employees.provision', 'employees.onboarding.review'] as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }
        Role::findByName('Employee', 'web')->givePermissionTo(['employees.profile.view-own', 'employees.profile.manage-own']);
        Role::findByName('HR', 'web')->givePermissionTo(['employees.provision', 'employees.onboarding.review']);

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $hr = User::factory()->create(['name' => 'HR Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $hr->assignRole('HR');

        $manager = User::factory()->create(['name' => 'Manager Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $manager->assignRole('Manager');

        // The manager is a real employee with approved onboarding, so the
        // eligibility middleware lets the request reach the service gate
        // (which must then deny it with 403 for non-HR/Admin roles).
        $managerEmpId = DB::table('employees')->insertGetId([
            'user_id' => $manager->id,
            'employee_number' => 'EEV-MGR01',
            'mobile_number' => '9999900097',
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $managerEmpId,
            'submission_version' => 1,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $empUser = User::factory()->create(['name' => 'Orientation Tester', 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $empUser->assignRole('Employee');

        $designationId = DB::table('designations')->insertGetId(['name' => 'Web Developer Intern', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $empUser->id,
            'designation_id' => $designationId,
            'employee_number' => 'EEV-9001',
            'mobile_number' => '9999900099',
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $employee = Employee::query()->findOrFail($empId);

        $hrEmpId = DB::table('employees')->insertGetId([
            'user_id' => $hr->id,
            'employee_number' => 'EEV-HR01',
            'mobile_number' => '9999900098',
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $hrEmpId,
            'submission_version' => 1,
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id,
            'submission_version' => 1,
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('onboarding_orientation_configs')->insert([
            'title' => 'E2V Mandatory Orientation',
            'version' => 'orient-test-v1',
            'provider' => 'youtube',
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'duration_seconds' => 4500,
            'max_playback_rate' => 1.5,
            'status' => 'published',
            'uploaded_by_user_id' => $hr->id,
            'published_at_utc' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => 'nda',
            'title' => 'NDA',
            'version' => 'v1',
            'is_mandatory' => true,
            'status' => 'published',
            'effective_from_utc' => now()->subDay(),
            'retired_at_utc' => null,
            'published_at_utc' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_policy_acceptances')->insert([
            'employee_id' => $employee->id,
            'policy_document_id' => $policyId,
            'policy_type' => 'nda',
            'version' => 'v1',
            'scrolled_to_end_at_utc' => now(),
            'accepted_at_utc' => now(),
            'evidence_json' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$hr, $manager, $empUser, $employee, $policyId];
    }

    private function makeOrientationReadyEmployee(string $name, string $number, int $policyId): array
    {
        $user = User::factory()->create(['name' => $name, 'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now()]);
        $user->assignRole('Employee');
        $empId = DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $number,
            'joining_date' => now()->toDateString(),
            'employment_type' => 'full_time',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $empId,
            'submission_version' => 1,
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('employee_policy_acceptances')->insert([
            'employee_id' => $empId,
            'policy_document_id' => $policyId,
            'policy_type' => 'nda',
            'version' => 'v1',
            'scrolled_to_end_at_utc' => now(),
            'accepted_at_utc' => now(),
            'evidence_json' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$user, Employee::query()->findOrFail($empId)];
    }

    private function mp3Bytes(): string
    {
        return 'ID3'.str_repeat("\x00", 200);
    }

    private function wavBytes(): string
    {
        return 'RIFF'.pack('V', 36).'WAVE'.str_repeat("\x00", 100);
    }

    private function fakeMp3(string $name = 'greeting.mp3'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->mp3Bytes());
    }

    private function storeVoiceSetting(string $suffix, string $value): void
    {
        DB::table('system_settings')->insert([
            'setting_key' => 'orientation.voice.'.$suffix,
            'category' => 'orientation',
            'setting_value' => json_encode(['value' => $value]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function configureElevenLabs(string $voiceId = 'voice-123', string $apiKey = 'test-elevenlabs-key'): void
    {
        $this->storeVoiceSetting('provider', 'elevenlabs');
        $this->storeVoiceSetting('voice_id', $voiceId);
        $this->storeVoiceSetting('api_key', $apiKey);
    }

    private function fakeElevenLabs(string $audio): void
    {
        Http::fake([
            'https://api.elevenlabs.io/*' => Http::response($audio, 200, ['Content-Type' => 'audio/mpeg']),
        ]);
    }

    private function insertCompletion(int $employeeId, string $version = 'orient-test-v1'): int
    {
        return DB::table('orientation_completion_records')->insertGetId([
            'employee_id' => $employeeId,
            'content_version' => $version,
            'completed_at_utc' => now('UTC'),
            'coverage_pct' => 99.00,
            'total_wall_seconds' => 4500,
            'max_rate_used' => 1.00,
            'sessions_count' => 1,
            'evidence_hash' => hash('sha256', 'test-evidence-'.$employeeId),
            'is_override' => false,
            'override_by_user_id' => null,
            'override_reason' => null,
            'accessibility_accommodation' => false,
            'created_at' => now('UTC'),
        ]);
    }

    private function actAs(User $user, string $role): void
    {
        // Same pattern as EmployeeDocumentStorageTest::authenticate(): drop
        // the cached guards so a mid-test user switch really switches, and
        // seed the workspace role through the session (restored per request
        // by the workspace.context middleware).
        Auth::forgetGuards();
        $user = $user->fresh()->withAccessToken(new TransientToken);
        $this->actingAs($user, 'web');
        $roleId = $user->roles()->where('name', $role)->value('roles.id');
        $this->withSession(['auth.active_workspace_role_id' => ['user_id' => (int) $user->id, 'role_id' => (int) $roleId]]);
    }

    public function test_factory_returns_null_provider_when_unconfigured_and_throws_for_azure(): void
    {
        $factory = app(OrientationVoiceProviderFactory::class);

        self::assertInstanceOf(NullVoiceProvider::class, $factory->make([]));
        self::assertInstanceOf(NullVoiceProvider::class, $factory->make(['provider' => 'manual']));
        self::assertInstanceOf(ElevenLabsVoiceProvider::class, $factory->make(['provider' => 'elevenlabs']));

        $this->expectException(RuntimeException::class);
        $factory->make(['provider' => 'azure']);
    }

    public function test_null_provider_throws_clear_not_configured_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No orientation voice provider is configured.');
        (new NullVoiceProvider())->generateSpeech('Hi Test, welcome to the Employment Express onboarding.', []);
    }

    public function test_elevenlabs_provider_builds_correct_request(): void
    {
        $audio = $this->mp3Bytes();
        $this->fakeElevenLabs($audio);

        $bytes = (new ElevenLabsVoiceProvider())->generateSpeech(
            'Hi Orientation Tester, welcome to the Employment Express onboarding.',
            ['voice_id' => 'voice-123', 'model' => 'eleven_multilingual_v2', 'api_key' => 'secret-key'],
        );

        self::assertSame($audio, $bytes);
        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.elevenlabs.io/v1/text-to-speech/voice-123'
                && ($request->header('xi-api-key')[0] ?? null) === 'secret-key'
                && $request->data()['text'] === 'Hi Orientation Tester, welcome to the Employment Express onboarding.'
                && $request->data()['model_id'] === 'eleven_multilingual_v2';
        });
    }

    public function test_elevenlabs_provider_throws_on_http_error(): void
    {
        Http::fake(['https://api.elevenlabs.io/*' => Http::response(['detail' => 'invalid key'], 401)]);

        $this->expectException(RuntimeException::class);
        (new ElevenLabsVoiceProvider())->generateSpeech('Hi Test, welcome.', ['voice_id' => 'voice-123', 'api_key' => 'bad-key']);
    }

    public function test_show_returns_cached_clip_without_calling_provider(): void
    {
        [$hr, , $empUser, $employee] = $this->seedRolesAndEmployee();
        Http::fake();

        $this->actAs($hr, 'HR');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => $this->fakeMp3(),
        ])->assertCreated()->assertJsonPath('data.candidate_name', 'Orientation Tester');

        $this->actAs($empUser, 'Employee');
        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.candidate_name', 'Orientation Tester')
            ->assertJsonPath('data.greeting.audio_missing', false)
            ->assertJsonPath('data.greeting.voice_configured', false);
        self::assertNotNull($this->getJson('/api/v1/onboarding/orientation')->json('data.greeting.audio_url'));

        Http::assertNothingSent();
    }

    public function test_resolver_generates_and_caches_on_miss_second_call_hits_cache(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();
        $this->configureElevenLabs();
        $generated = $this->mp3Bytes();
        $this->fakeElevenLabs($generated);

        $this->actAs($empUser, 'Employee');
        $first = $this->getJson('/api/v1/onboarding/orientation')->assertOk();
        self::assertNotNull($first->json('data.greeting.audio_url'));
        self::assertFalse($first->json('data.greeting.audio_missing'));
        self::assertTrue($first->json('data.greeting.voice_configured'));
        self::assertSame('Orientation', $first->json('data.greeting.first_name'));
        self::assertSame('Web Developer Intern', $first->json('data.greeting.designation'));
        self::assertSame('Welcome Orientation, Web Developer Intern.', $first->json('data.greeting.greeting_text'));
        Http::assertSent(fn ($request) => ($request->data()['text'] ?? null) === 'Welcome Orientation, Web Developer Intern.');

        $row = DB::table('orientation_greeting_audios')->first();
        self::assertNotNull($row);
        self::assertSame('generated', $row->source);
        self::assertSame('Orientation Tester', $row->candidate_name);
        self::assertSame('Web Developer Intern', $row->designation_name);
        self::assertSame('Welcome Orientation, Web Developer Intern.', $row->greeting_text);
        self::assertNotNull($row->greeting_identity);
        self::assertSame('audio/mpeg', $row->mime);
        self::assertNull($row->uploaded_by_user_id);
        self::assertSame(1, DB::table('orientation_greeting_audios')->count());

        // Second open must hit the cache: provider called exactly once.
        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.audio_missing', false);
        Http::assertSentCount(1);
        self::assertSame(1, DB::table('orientation_greeting_audios')->count());

        // The cached clip streams with Range support.
        $stream = $this->get('/api/v1/onboarding/orientation/greeting-audio');
        $stream->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
        self::assertSame($generated, $stream->streamedContent());

        $ranged = $this->call('GET', '/api/v1/onboarding/orientation/greeting-audio', [], [], [], ['HTTP_RANGE' => 'bytes=0-2']);
        $ranged->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-2/'.strlen($generated));
        self::assertSame(substr($generated, 0, 3), $ranged->streamedContent());
    }

    public function test_designation_change_regenerates_greeting_instead_of_stale_clip(): void
    {
        [, , $empUser, $employee] = $this->seedRolesAndEmployee();
        $this->configureElevenLabs();
        $this->fakeElevenLabs($this->mp3Bytes());
        $this->actAs($empUser, 'Employee');
        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.greeting_text', 'Welcome Orientation, Web Developer Intern.');
        Http::assertSentCount(1);

        $newDesignationId = DB::table('designations')->insertGetId(['name' => 'Software Engineer', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employees')->where('id', $employee->id)->update(['designation_id' => $newDesignationId]);

        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.designation', 'Software Engineer')
            ->assertJsonPath('data.greeting.greeting_text', 'Welcome Orientation, Software Engineer.')
            ->assertJsonPath('data.greeting.audio_missing', false);
        Http::assertSentCount(2);
        self::assertSame(2, DB::table('orientation_greeting_audios')->count());
    }

    public function test_resolver_returns_null_and_audio_missing_when_unconfigured(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();
        Http::fake();

        $this->actAs($empUser, 'Employee');
        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.audio_url', null)
            ->assertJsonPath('data.greeting.audio_missing', true)
            ->assertJsonPath('data.greeting.voice_configured', false);

        $this->get('/api/v1/onboarding/orientation/greeting-audio')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_generation_failure_never_breaks_show(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();
        $this->configureElevenLabs();
        Http::fake(['https://api.elevenlabs.io/*' => Http::response(['detail' => 'boom'], 500)]);

        $this->actAs($empUser, 'Employee');
        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.greeting.audio_url', null)
            ->assertJsonPath('data.greeting.audio_missing', true)
            ->assertJsonPath('data.greeting.voice_configured', true);
        self::assertSame(0, DB::table('orientation_greeting_audios')->count());
    }

    public function test_voice_config_endpoint_validation_and_key_never_returned(): void
    {
        [$hr] = $this->seedRolesAndEmployee();
        $this->actAs($hr, 'HR');

        $this->postJson('/api/v1/onboarding/orientation/voice-config', ['provider' => 'watson'])
            ->assertStatus(422);
        $this->postJson('/api/v1/onboarding/orientation/voice-config', ['provider' => 'elevenlabs'])
            ->assertStatus(422);

        $ok = $this->postJson('/api/v1/onboarding/orientation/voice-config', [
            'provider' => 'elevenlabs',
            'voice_id' => 'voice-123',
            'model' => 'eleven_multilingual_v2',
            'api_key' => 'super-secret-key',
        ])->assertOk();
        $ok->assertJsonPath('data.provider', 'elevenlabs')
            ->assertJsonPath('data.voice_id', 'voice-123')
            ->assertJsonPath('data.model', 'eleven_multilingual_v2')
            ->assertJsonPath('data.configured', true);
        self::assertStringNotContainsString('super-secret-key', $ok->getContent());
        self::assertArrayNotHasKey('api_key', $ok->json('data'));

        // manageList surfaces the voice config — still never the key.
        $manage = $this->getJson('/api/v1/onboarding/orientation/manage')->assertOk();
        $manage->assertJsonPath('data.voice.provider', 'elevenlabs')
            ->assertJsonPath('data.voice.voice_id', 'voice-123')
            ->assertJsonPath('data.voice.configured', true);
        self::assertStringNotContainsString('super-secret-key', $manage->getContent());
    }

    public function test_voice_config_rejects_non_manager(): void
    {
        [, $manager] = $this->seedRolesAndEmployee();
        $this->actAs($manager, 'Manager');
        $this->postJson('/api/v1/onboarding/orientation/voice-config', [
            'provider' => 'manual',
        ])->assertStatus(403);
    }

    public function test_upload_override_wins_over_generated_clip(): void
    {
        [$hr, , $empUser, $employee] = $this->seedRolesAndEmployee();
        $this->configureElevenLabs();
        $generated = $this->mp3Bytes();
        $this->fakeElevenLabs($generated);

        $this->actAs($empUser, 'Employee');
        $this->getJson('/api/v1/onboarding/orientation')->assertOk();
        self::assertSame('generated', DB::table('orientation_greeting_audios')->value('source'));

        $upload = $this->wavBytes();
        $this->actAs($hr, 'HR');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => UploadedFile::fake()->createWithContent('override.wav', $upload),
        ])->assertCreated()
            ->assertJsonPath('data.employee_id', $employee->id)
            ->assertJsonPath('data.candidate_name', 'Orientation Tester');

        self::assertSame(1, DB::table('orientation_greeting_audios')->count());
        $row = DB::table('orientation_greeting_audios')->first();
        self::assertSame('upload', $row->source);
        self::assertSame('audio/wav', $row->mime);

        // Provider was called once (first open); the override short-circuits it.
        Http::assertSentCount(1);

        $this->actAs($empUser, 'Employee');
        $stream = $this->get('/api/v1/onboarding/orientation/greeting-audio');
        $stream->assertOk()->assertHeader('Content-Type', 'audio/wav');
        self::assertSame($upload, $stream->streamedContent());
        Http::assertSentCount(1);
    }

    public function test_batch_clip_does_not_serve_wrong_name_or_designation(): void
    {
        [$hr, , $empUser, $employee, $policyId] = $this->seedRolesAndEmployee();
        Http::fake();

        $this->actAs($hr, 'HR');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => $this->fakeMp3(),
            'candidate_names' => 'second candidate, Third Candidate',
        ])->assertCreated();

        [$secondUser] = $this->makeOrientationReadyEmployee('Second Candidate', 'EEV-9002', $policyId);
        $this->actAs($secondUser, 'Employee');
        $show = $this->getJson('/api/v1/onboarding/orientation')->assertOk();
        // A clip spoken for another name/designation must never play for
        // this candidate; with no voice configured she gets the name card.
        $show->assertJsonPath('data.greeting.candidate_name', 'Second Candidate')
            ->assertJsonPath('data.greeting.audio_missing', true);
        self::assertNull($show->json('data.greeting.audio_url'));
        $this->get('/api/v1/onboarding/orientation/greeting-audio')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_upload_rejected_wrong_mime_bad_magic_too_large_and_non_hr(): void
    {
        [$hr, $manager, , $employee] = $this->seedRolesAndEmployee();

        $this->actAs($manager, 'Manager');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => $this->fakeMp3(),
        ])->assertStatus(403);

        $this->actAs($hr, 'HR');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => UploadedFile::fake()->createWithContent('note.txt', 'hello'),
        ])->assertStatus(422);
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => UploadedFile::fake()->createWithContent('bad.mp3', 'not audio at all, just text'),
        ])->assertStatus(422);
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => UploadedFile::fake()->createWithContent('big.mp3', 'ID3'.str_repeat("\x00", 2 * 1024 * 1024 + 1)),
        ])->assertStatus(422);

        self::assertSame(0, DB::table('orientation_greeting_audios')->count());
    }

    public function test_reupload_replaces_previous_clip_and_file(): void
    {
        [$hr, , $empUser, $employee] = $this->seedRolesAndEmployee();
        Http::fake();

        $this->actAs($hr, 'HR');
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => $this->fakeMp3('first.mp3'),
        ])->assertCreated();
        $firstKey = DB::table('orientation_greeting_audios')->value('storage_key');
        self::assertTrue(Storage::disk('private')->exists($firstKey));

        $second = $this->wavBytes();
        $this->postJson("/api/v1/onboarding/orientation/employees/{$employee->id}/greeting-audio", [
            'audio' => UploadedFile::fake()->createWithContent('second.wav', $second),
        ])->assertCreated();

        self::assertSame(1, DB::table('orientation_greeting_audios')->count());
        self::assertFalse(Storage::disk('private')->exists($firstKey));

        $this->actAs($empUser, 'Employee');
        $stream = $this->get('/api/v1/onboarding/orientation/greeting-audio');
        $stream->assertOk();
        self::assertSame($second, $stream->streamedContent());
    }

    public function test_acknowledge_before_completion_422(): void
    {
        [, , $empUser] = $this->seedRolesAndEmployee();
        $this->actAs($empUser, 'Employee');

        $this->postJson('/api/v1/onboarding/orientation/acknowledge', [])
            ->assertStatus(422)
            ->assertJsonPath('errors.orientation.0', 'Complete the orientation video before acknowledging it.');
    }

    public function test_acknowledge_after_completion_201_notifies_hr_and_is_idempotent(): void
    {
        [$hr, , $empUser, $employee] = $this->seedRolesAndEmployee();
        $this->insertCompletion($employee->id);

        $this->actAs($empUser, 'Employee');
        $first = $this->postJson('/api/v1/onboarding/orientation/acknowledge', ['confirmed' => true])
            ->assertCreated();
        $first->assertJsonPath('data.notified', true)
            ->assertJsonPath('data.already_acknowledged', false);
        $acknowledgedAt = $first->json('data.acknowledged_at_utc');
        self::assertNotNull($acknowledgedAt);

        $record = DB::table('orientation_completion_records')->where('employee_id', $employee->id)->first();
        self::assertNotNull($record->acknowledged_at_utc);
        self::assertSame($empUser->id, (int) $record->acknowledged_by_user_id);

        $notifications = DB::table('notifications')->where('data->event_key', 'onboarding.orientation_acknowledged')->get();
        self::assertSame(1, $notifications->count());
        self::assertSame($hr->id, (int) $notifications->first()->notifiable_id);
        self::assertSame('in_app', $notifications->first()->channel);

        // show() now surfaces the acknowledgement timestamp (same instant,
        // DB stores it at second precision).
        $shownAt = $this->getJson('/api/v1/onboarding/orientation')->assertOk()->json('data.acknowledged_at_utc');
        self::assertNotNull($shownAt);
        self::assertSame(Carbon::parse($acknowledgedAt)->toDateTimeString(), Carbon::parse($shownAt)->toDateTimeString());

        // Second call: 200, same timestamp, no duplicate notification.
        $second = $this->postJson('/api/v1/onboarding/orientation/acknowledge', [])
            ->assertOk();
        $second->assertJsonPath('data.acknowledged_at_utc', $acknowledgedAt)
            ->assertJsonPath('data.already_acknowledged', true);
        self::assertSame(1, DB::table('notifications')->where('data->event_key', 'onboarding.orientation_acknowledged')->count());
    }

    public function test_acknowledge_rejects_unconfirmed_flag(): void
    {
        [, , $empUser, $employee] = $this->seedRolesAndEmployee();
        $this->insertCompletion($employee->id);
        $this->actAs($empUser, 'Employee');

        $this->postJson('/api/v1/onboarding/orientation/acknowledge', ['confirmed' => false])
            ->assertStatus(422);
    }
}
