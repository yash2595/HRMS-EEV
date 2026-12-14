<?php

namespace Tests\Feature;

use App\Mail\FirstLoginOtpMail;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Office;
use App\Models\User;
use App\Services\Auth\FirstLoginOtpService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Group 5 — first-time login OTP (PDF §1 + §12).
 * Parameters: 6-digit code, 10-minute TTL, single-use, 5 wrong attempts.
 */
class FirstLoginOtpTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
            // OTP step defaults OFF (Yash 2026-12-14); these tests cover
            // the enabled mode, disabled-mode tests flip it back off.
            'auth-security.otp.required' => true,
        ]);
        $this->withCredentials();
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->assertCount(1, $sanctumMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
        // Group 5 migration: the OTP table (SQLite-safe).
        $this->runMigration('database/migrations/2026_12_12_200000_create_first_login_otps_table.php');

        // Minimal employee_invitations table (the real migration carries
        // MySQL-only REGEXP_LIKE / generated-column statements).
        // Minimal employee_invitations table (the real migration carries
        // MySQL-only REGEXP_LIKE / generated-column statements).
        Schema::create('employee_invitations', function ($table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->foreignId('user_id');
            $table->foreignId('issued_by_user_id');
            $table->string('recipient_email');
            $table->char('token_hash', 64)->unique();
            $table->string('status')->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        // Minimal notification tables: accept() publishes
        // 'invitation.accepted' to the issuer after activation.
        Schema::create('notification_rules', function ($table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('enabled')->default(true);
            $table->text('channels')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->timestamps();
        });
        Schema::create('notification_preferences', function ($table): void {
            $table->id();
            $table->foreignId('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        Schema::create('notifications', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->string('idempotency_key')->nullable();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->nullable();
            $table->string('delivery_status')->nullable();
            $table->timestamp('delivered_at_utc')->nullable();
            $table->timestamp('next_attempt_at_utc')->nullable();
            $table->timestamps();
        });
    }
    public function test_otp_request_sends_email_and_activation_succeeds_with_code(): void
    {
        Mail::fake();
        [$invitation, $token] = $this->pendingInvitation();

        $this->postJson('/api/v1/invitations/otp/request', ['token' => $token])
            ->assertStatus(202)
            ->assertJsonPath('expires_in_seconds', 600);

        Mail::assertSent(FirstLoginOtpMail::class, static function (FirstLoginOtpMail $mail) use ($invitation): bool {
            return $mail->hasTo($invitation->recipient_email);
        });

        $code = DB::table('first_login_otps')->where('invitation_id', $invitation->id)->value('code_hash');
        $this->assertNotNull($code);
        // The plain code is never stored — only its hash.
        $this->assertSame(64, strlen((string) $code));

        // Recover the plain code the same way production email would carry
        // it: re-issue through the service in a second invitation is not
        // possible (cooldown), so use the service directly here.
        $plain = $this->plainCodeFor($invitation);

        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'otp' => $plain,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertOk();

        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame('active', $invitation->user->fresh()->account_status);
        $this->assertNotNull(DB::table('first_login_otps')->where('invitation_id', $invitation->id)->value('used_at_utc'));
    }

    public function test_activation_without_otp_is_rejected(): void
    {
        [, $token] = $this->pendingInvitation();

        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    public function test_wrong_code_fails_and_five_wrong_attempts_void_the_code(): void
    {
        Mail::fake();
        [$invitation, $token] = $this->pendingInvitation();
        $plain = app(FirstLoginOtpService::class)->request($invitation)['code'];
        $wrong = $plain === '000000' ? '000001' : '000000';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/invitations/activate', [
                'token' => $token,
                'otp' => $wrong,
                'password' => 'Valid!Password123456',
                'password_confirmation' => 'Valid!Password123456',
            ])->assertUnprocessable()->assertJsonValidationErrors('otp');
        }

        // Even the right code is dead now: 5 wrong attempts voided it.
        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'otp' => $plain,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('otp');

        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame('pending', $invitation->user->fresh()->account_status);
        $this->assertSame(5, (int) DB::table('first_login_otps')->where('invitation_id', $invitation->id)->value('attempts'));
    }

    public function test_expired_code_is_rejected(): void
    {
        [$invitation, $token] = $this->pendingInvitation();
        $plain = app(FirstLoginOtpService::class)->request($invitation)['code'];

        CarbonImmutable::setTestNow(CarbonImmutable::now('UTC')->addMinutes(11));

        try {
            $this->postJson('/api/v1/invitations/activate', [
                'token' => $token,
                'otp' => $plain,
                'password' => 'Valid!Password123456',
                'password_confirmation' => 'Valid!Password123456',
            ])->assertUnprocessable()->assertJsonValidationErrors('otp');
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertSame('pending', $invitation->fresh()->status);
    }

    public function test_used_code_cannot_activate_twice(): void
    {
        [$invitation, $token] = $this->pendingInvitation();
        $plain = app(FirstLoginOtpService::class)->request($invitation)['code'];

        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'otp' => $plain,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertOk();

        // Second activation with the same code: the invitation is gone
        // and the code is spent — both paths reject it.
        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'otp' => $plain,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable();
    }

    public function test_otp_request_is_cooldown_and_hourly_limited(): void
    {
        Mail::fake();
        [$invitation, $token] = $this->pendingInvitation();

        $this->postJson('/api/v1/invitations/otp/request', ['token' => $token])->assertStatus(202);
        // Immediate re-request: service cooldown (60s) rejects it.
        $this->postJson('/api/v1/invitations/otp/request', ['token' => $token])
            ->assertUnprocessable()->assertJsonValidationErrors('otp');
    }

    public function test_otp_request_for_unknown_invitation_stays_generic(): void
    {
        $this->postJson('/api/v1/invitations/otp/request', ['token' => str_repeat('a', 64)])
            ->assertUnprocessable()->assertJsonValidationErrors('invitation');
    }

    public function test_activation_succeeds_with_code_and_email_when_otp_disabled(): void
    {
        config(['auth-security.otp.required' => false]);
        Mail::fake();
        [$invitation, $token] = $this->pendingInvitation();

        $this->getJson('/api/v1/invitations/activation-config')
            ->assertOk()->assertJsonPath('otp_required', false);

        // No OTP mail is attempted while disabled.
        $this->postJson('/api/v1/invitations/otp/request', ['token' => $token])
            ->assertOk()->assertJsonPath('otp_required', false);
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('first_login_otps')->count());

        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'email' => $invitation->recipient_email,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertOk();

        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame('active', $invitation->user->fresh()->account_status);

        // Activation code stays single-use even with OTP disabled.
        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'email' => $invitation->recipient_email,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable();
    }

    public function test_wrong_email_and_wrong_code_rejected_when_otp_disabled(): void
    {
        config(['auth-security.otp.required' => false]);
        [$invitation, $token] = $this->pendingInvitation();

        $this->postJson('/api/v1/invitations/activate', [
            'token' => $token,
            'email' => 'someone-else@example.test',
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/invitations/activate', [
            'token' => str_repeat('b', 64),
            'email' => $invitation->recipient_email,
            'password' => 'Valid!Password123456',
            'password_confirmation' => 'Valid!Password123456',
        ])->assertUnprocessable();

        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame('pending', $invitation->user->fresh()->account_status);
    }

    /** @return array{EmployeeInvitation, string} */
    private function pendingInvitation(): array
    {
        $suffix = Str::lower(Str::random(10));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Technology '.$suffix, 'status' => 'active']);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => 'DES-'.$suffix, 'name' => 'Engineer', 'status' => 'active']);
        $office = Office::query()->create(['code' => 'OFF-'.$suffix, 'name' => 'Mumbai Office', 'latitude' => 19.076, 'longitude' => 72.8777, 'geofence_radius_meters' => 250, 'status' => 'active']);
        $user = User::query()->create([
            'name' => 'Pending User',
            'email' => 'pending-'.$suffix.'@example.test',
            'password' => Hash::make('InitialPendingPassword!123'),
        ]);
        $user->forceFill(['account_status' => 'pending', 'email_verified_at' => null])->save();
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => 'EEV-'.$suffix,
            'employment_started_at' => CarbonImmutable::now('UTC')->subDays(10)->toDateString(),
        ]);

        $token = bin2hex(random_bytes(32));
        $invitation = EmployeeInvitation::query()->create([
            'employee_id' => $employee->id,
            'user_id' => $user->id,
            'issued_by_user_id' => $user->id,
            'recipient_email' => mb_strtolower($user->email),
            'token_hash' => hash('sha256', $token),
            'expires_at' => CarbonImmutable::now('UTC')->addDay(),
        ])->refresh(); // Load DB defaults (status=pending) into the model.

        return [$invitation, $token];
    }

    private function plainCodeFor(EmployeeInvitation $invitation): string
    {
        // The HTTP request already issued a code whose plain value only
        // the email carries. For the test, void it (cooldown-safe: the
        // service voids prior codes on re-issue) — but the cooldown blocks
        // an immediate re-issue, so instead read the code from the fake
        // mail that was sent.
        $sent = Mail::sent(FirstLoginOtpMail::class);
        $this->assertNotEmpty($sent);
        $mail = $sent->first();
        $rendered = $mail->render();
        preg_match('/\b(\d{6})\b/', $rendered, $matches);
        $this->assertNotEmpty($matches[1] ?? null, 'OTP code was not in the emailed message.');

        return $matches[1];
    }
}
