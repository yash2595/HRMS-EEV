<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Group 5 — multi-device list/manage UI backend (PDF §1 + §12).
 * The user lists web sessions, API tokens and desktop devices, and can
 * revoke a session or token; revocation invalidates server-side — the
 * revoked token gets 401 on its next use.
 */
class MySessionsTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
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
        // web_session_id is already in the trait's system_access_sessions
        // table (mirrors migration 2026_12_12_200002).
    }

    public function test_sessions_list_shows_web_sessions_and_api_tokens(): void
    {
        [$user] = $this->createActiveEmployee('sessions-list@example.test');
        $user = $this->asRole($user, 'Employee');
        $token = $user->createToken('laptop')->plainTextToken;

        $other = $user->createToken('phone')->plainTextToken;

        // A populated web session row: the list mapping reads
        // ip_address / browser_information / device_information, so a
        // row must be present or the mapping is never exercised (this
        // 500d live on 2026-12-12 before the trait gained those columns).
        DB::table('system_access_sessions')->insert([
            'employee_id' => $user->employee->getKey(),
            'session_fingerprint' => hash('sha256', 'list-browser-session'),
            'web_session_id' => 'list-browser-session',
            'device_information' => 'Office PC',
            'browser_information' => 'Test Browser 1.0',
            'ip_address' => '127.0.0.1',
            'logged_in_at_utc' => CarbonImmutable::now('UTC')->subHour(),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        $response = $this->withToken($token)->getJson('/api/v1/me/sessions')->assertOk();
        $data = $response->json('data');
        $this->assertCount(2, $data['api_tokens']);
        $this->assertSame('laptop', collect($data['api_tokens'])->firstWhere('is_current', true)['name']);
        $this->assertSame('phone', collect($data['api_tokens'])->firstWhere('is_current', false)['name']);
        $this->assertCount(1, $data['web_sessions']);
        $this->assertSame('127.0.0.1', $data['web_sessions'][0]['ip_address']);
        $this->assertSame('Test Browser 1.0', $data['web_sessions'][0]['browser_information']);
        $this->assertSame('Office PC', $data['web_sessions'][0]['device_information']);
        $this->assertFalse($data['web_sessions'][0]['is_current']);
        $this->assertIsArray($data['desktop_devices']);

        // The second token still works — listing does not revoke anything.
        Auth::forgetGuards();
        $this->withToken($other)->getJson('/api/v1/me/sessions')->assertOk();
    }

    public function test_revoked_api_token_gets_401_on_next_use(): void
    {
        [$user] = $this->createActiveEmployee('sessions-revoke@example.test');
        $user = $this->asRole($user, 'Employee');
        $victim = $user->createToken('victim-device');
        $actor = $user->createToken('this-device')->plainTextToken;

        $this->withToken($victim->plainTextToken)->getJson('/api/v1/me/sessions')->assertOk();

        Auth::forgetGuards();
        $this->withToken($actor)
            ->postJson('/api/v1/me/api-tokens/'.$victim->accessToken->getKey().'/revoke')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $victim->accessToken->getKey()]);

        // The revoked token is dead: 401 on its next call.
        Auth::forgetGuards();
        $this->withToken($victim->plainTextToken)->getJson('/api/v1/me/sessions')->assertUnauthorized();
        // The actor token still works.
        Auth::forgetGuards();
        $this->withToken($actor)->getJson('/api/v1/me/sessions')->assertOk();
    }

    public function test_revoking_another_users_token_is_404(): void
    {
        [$user] = $this->createActiveEmployee('sessions-owner@example.test');
        [$other] = $this->createActiveEmployee('sessions-other@example.test');
        $user = $this->asRole($user, 'Employee');
        $actor = $user->createToken('actor')->plainTextToken;
        $foreign = $other->createToken('foreign');

        $this->withToken($actor)
            ->postJson('/api/v1/me/api-tokens/'.$foreign->accessToken->getKey().'/revoke')
            ->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->accessToken->getKey()]);
    }

    public function test_revoked_web_session_closes_the_access_session_and_deletes_its_row(): void
    {
        [$user] = $this->createActiveEmployee('sessions-web@example.test');
        $user = $this->asRole($user, 'Employee');
        $actor = $user->createToken('actor')->plainTextToken;
        $employeeId = $user->employee->getKey();

        $accessSessionId = DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $employeeId,
            'session_fingerprint' => hash('sha256', 'other-browser-session'),
            'web_session_id' => 'other-browser-session',
            'logged_in_at_utc' => CarbonImmutable::now('UTC')->subHour(),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        DB::table('sessions')->insert([
            'id' => 'other-browser-session',
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Other Browser',
            'payload' => 'test',
            'last_activity' => time(),
        ]);

        $this->withToken($actor)
            ->postJson('/api/v1/me/sessions/'.$accessSessionId.'/revoke')
            ->assertOk();

        $this->assertSame('revoked', DB::table('system_access_sessions')->where('id', $accessSessionId)->value('status'));
        $this->assertNotNull(DB::table('system_access_sessions')->where('id', $accessSessionId)->value('logged_out_at_utc'));
        $this->assertSame(0, DB::table('sessions')->where('id', 'other-browser-session')->count());
    }

    public function test_revoking_another_employees_web_session_is_404(): void
    {
        [$user] = $this->createActiveEmployee('sessions-web-owner@example.test');
        [$other] = $this->createActiveEmployee('sessions-web-other@example.test');
        $user = $this->asRole($user, 'Employee');
        $actor = $user->createToken('actor')->plainTextToken;

        $foreignSessionId = DB::table('system_access_sessions')->insertGetId([
            'employee_id' => $other->employee->getKey(),
            'session_fingerprint' => hash('sha256', 'foreign-session'),
            'web_session_id' => 'foreign-session',
            'logged_in_at_utc' => CarbonImmutable::now('UTC')->subHour(),
            'status' => 'active',
            'created_at' => CarbonImmutable::now('UTC'),
            'updated_at' => CarbonImmutable::now('UTC'),
        ]);

        $this->withToken($actor)
            ->postJson('/api/v1/me/sessions/'.$foreignSessionId.'/revoke')
            ->assertNotFound();
        $this->assertSame('active', DB::table('system_access_sessions')->where('id', $foreignSessionId)->value('status'));
    }

    public function test_sessions_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/me/sessions')->assertUnauthorized();
    }
}
