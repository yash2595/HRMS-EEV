<?php

namespace Tests\Unit;

use App\Services\Desktop\DesktopSessionHandoffService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// Regression: 2026-12-13 the live Render portal ran SESSION_DRIVER=file, so
// the Laravel `sessions` table froze at 06:56:16 UTC and every desktop
// session-handoff consume failed with browser_session_inactive, even while
// the portal was open and pulsing. Liveness must come from the app's own
// system_access_sessions row (updated_at is refreshed by session-pulse),
// never from the Laravel sessions table.
class DesktopSessionLivenessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('employee_number');
            $table->string('full_name');
            $table->string('official_email');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->char('session_fingerprint', 64)->unique();
            $table->dateTime('logged_in_at_utc', 6);
            $table->dateTime('logged_out_at_utc', 6)->nullable();
            $table->enum('status', ['active', 'closed', 'flagged', 'corrected', 'revoked'])->default('active');
            $table->timestamps(6);
        });
        // NOTE: no `sessions` table is created on purpose — the check must
        // not need it (this is the Render file-driver situation).
    }

    public function test_fresh_access_session_is_live_without_a_laravel_sessions_table(): void
    {
        [$userId, $fingerprint] = $this->seedAccessSession(CarbonImmutable::now('UTC'));

        $this->assertTrue($this->isLive($userId, $fingerprint));
    }

    public function test_stale_access_session_is_not_live(): void
    {
        [$userId, $fingerprint] = $this->seedAccessSession(CarbonImmutable::now('UTC')->subHours(3));

        $this->assertFalse($this->isLive($userId, $fingerprint));
    }

    public function test_missing_or_logged_out_access_session_is_not_live(): void
    {
        [$userId, $fingerprint] = $this->seedAccessSession(CarbonImmutable::now('UTC'));

        $this->assertFalse($this->isLive($userId, str_repeat('0', 64)));

        DB::table('system_access_sessions')->update([
            'status' => 'closed',
            'logged_out_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertFalse($this->isLive($userId, $fingerprint));
    }

    /** @return array{0: int, 1: string} */
    private function seedAccessSession(CarbonImmutable $updatedAt): array
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Liveness Worker',
            'email' => 'liveness@example.com',
            'password' => 'secret',
        ]);
        $employeeId = DB::table('employees')->insertGetId([
            'user_id' => $userId,
            'employee_number' => 'EMP-LIVE',
            'full_name' => 'Liveness Worker',
            'official_email' => 'liveness@example.com',
            'status' => 'active',
        ]);
        $fingerprint = hash('sha256', 'test-browser-session');
        DB::table('system_access_sessions')->insert([
            'employee_id' => $employeeId,
            'session_fingerprint' => $fingerprint,
            'logged_in_at_utc' => $updatedAt->subHours(1)->format('Y-m-d H:i:s.u'),
            'status' => 'active',
            'created_at' => $updatedAt->format('Y-m-d H:i:s.u'),
            'updated_at' => $updatedAt->format('Y-m-d H:i:s.u'),
        ]);

        return [(int) $userId, $fingerprint];
    }

    private function isLive(int $userId, string $fingerprint): bool
    {
        $method = new \ReflectionMethod(DesktopSessionHandoffService::class, 'isLiveBrowserSession');

        return (bool) $method->invoke(
            app(DesktopSessionHandoffService::class),
            $userId,
            $fingerprint,
            CarbonImmutable::now('UTC'),
        );
    }
}
