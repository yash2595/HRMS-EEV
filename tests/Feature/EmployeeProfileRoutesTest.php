<?php

namespace Tests\Feature;

use App\Http\Middleware\Employees\EnsureEmployeeProfileOwner;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PDO;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeProfileRoutesTest extends TestCase
{
    private ?string $previousConnection = null;

    private int $locationSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('ORG_TEST_DB_PASSWORD')) {
            $this->markTestSkipped('The shared isolated MySQL environment is required for login-to-profile tests.');
        }
        $this->previousConnection = config('database.default');
        config(['database.connections.profile_api_test' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '13318',
            'database' => 'eev_workforce_test', 'username' => 'eev_test_runner',
            'password' => getenv('ORG_TEST_DB_PASSWORD'), 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ], 'cache.default' => 'array', 'cache.stores.mfa' => ['driver' => 'array'],
            'hashing.argon.memory' => 8192, 'hashing.argon.threads' => 1, 'hashing.argon.time' => 1,
            'session.driver' => 'array',
            'sanctum.middleware.validate_csrf_token' => EnforcedProfileCsrfMiddleware::class,
        ]);
        DB::purge('profile_api_test');
        DB::setDefaultConnection('profile_api_test');
        $identity = DB::selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        DB::beginTransaction();
        $this->seed(DatabaseSeeder::class);
        $this->app->bind(PreventRequestForgery::class, EnforcedProfileCsrfMiddleware::class);
        $this->withCredentials();
        $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('profile_api_test');
        }
        parent::tearDown();
    }

    public function test_module_is_registered_once_in_the_common_api_group(): void
    {
        $this->assertTrue(Route::has('api.v1.employees.employment-history.index'));
        $route = Route::getRoutes()->getByName('api.v1.employees.employment-history.index');
        $this->assertSame('api/v1/employees/{employee}/employment-history', $route->uri());
    }

    public function test_every_registered_profile_route_has_shared_auth_workspace_and_owner_protection(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array(EnsureEmployeeProfileOwner::class, $route->gatherMiddleware(), true));

        $this->assertCount(17, $routes);
        $this->prepareCsrf();

        foreach ($routes as $route) {
            $this->assertContains('auth:sanctum', $route->gatherMiddleware());
            $this->assertContains('account.eligible', $route->gatherMiddleware());
            $this->assertContains('workspace.context', $route->gatherMiddleware());
            $this->assertContains(EnsureEmployeeProfileOwner::class, $route->gatherMiddleware());
            $this->assertContains('throttle:60,1', $route->gatherMiddleware());
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $uri = '/'.str_replace(['{employee}', '{record}'], ['1', '1'], $route->uri());
            $this->json($method, $uri)->assertUnauthorized();
        }
    }

    public function test_shared_spa_login_can_create_read_and_update_own_employment_history(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/employment-history';
        $headers = [];
        $created = $this->postJson($uri, ['company_name' => 'Example', 'joined_on' => '2020-01-01'], $headers)
            ->assertCreated()->assertJsonPath('data.company_name', 'Example');
        $recordId = $created->json('data.id');
        $this->getJson($uri, $headers)->assertOk()->assertJsonPath('meta.per_page', 15)->assertJsonCount(1, 'data');
        $this->patchJson($uri.'/'.$recordId, ['left_on' => '2019-12-31'], $headers)->assertUnprocessable()->assertJsonValidationErrors('left_on');
        $this->patchJson($uri.'/'.$recordId, ['designation' => 'Engineer'], $headers)->assertOk()->assertJsonPath('data.designation', 'Engineer');
        $this->patchJson($uri.'/'.$recordId, ['last_drawn_annual_ctc' => 1], $headers)->assertUnprocessable()->assertJsonValidationErrors('last_drawn_annual_ctc');
        $this->deleteJson($uri.'/'.$recordId, [], $headers)->assertStatus(405);
        $this->assertDatabaseCount('employment_history', 1);
    }

    public function test_expired_database_session_is_rejected_by_shared_session_handler(): void
    {
        [$user, $employee] = $this->owner();
        config([
            'session.driver' => 'database',
            'session.connection' => 'profile_api_test',
            'session.table' => 'sessions',
        ]);
        $this->app['session']->forgetDrivers();

        $csrfResponse = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $csrfSessionId = $this->sessionIdFromResponse($csrfResponse);
        $this->withCookie(config('session.cookie'), $csrfSessionId);
        $csrfToken = $this->app['session']->driver()->token();
        $this->withSession(['_token' => $csrfToken])->withHeader('X-CSRF-TOKEN', $csrfToken);

        $loginResponse = $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'FixturePassword!123',
            'location' => [
                'latitude' => 19.076,
                'longitude' => 72.8777,
                'accuracy_meters' => 20,
                'captured_at' => now('UTC')->toIso8601String(),
            ],
        ])->assertOk();
        $sessionId = $this->sessionIdFromResponse($loginResponse);
        $this->withCookie(config('session.cookie'), $sessionId);

        $sessions = DB::connection('profile_api_test');
        $this->assertSame(1, $sessions->table('sessions')->where('id', $sessionId)->count());
        $uri = '/api/v1/employees/'.$employee->id.'/profile';
        $this->getJson($uri)->assertOk();

        $sessions->table('sessions')->where('id', $sessionId)->update([
            'last_activity' => now('UTC')->subMinutes((int) config('session.lifetime') + 1)->timestamp,
        ]);
        $this->assertSame('', $this->app['session']->driver()->getHandler()->read($sessionId));

        // A test application keeps managers alive between HTTP requests. Clear their
        // cached state so this request must authenticate from the persisted session.
        $this->app->forgetInstance('session.store');
        $this->app['session']->forgetDrivers();
        $this->app['auth']->forgetGuards();

        $this->withCookie(config('session.cookie'), $sessionId)
            ->getJson($uri)
            ->assertUnauthorized();
    }

    public function test_cross_employee_access_is_denied_even_when_shared_gate_grants_all_abilities(): void
    {
        [$user] = $this->owner();
        [, $otherEmployee] = $this->owner();
        Gate::before(static fn () => true);
        $this->login($user)->getJson('/api/v1/employees/'.$otherEmployee->id.'/employment-history')->assertForbidden();
    }

    public function test_foreign_child_record_cannot_be_updated_through_own_parent_url(): void
    {
        [$user, $employee] = $this->owner();
        [, $otherEmployee] = $this->owner();
        $record = $otherEmployee->employmentHistory()->create(['company_name' => 'Private', 'joined_on' => '2020-01-01']);
        $this->login($user)->patchJson('/api/v1/employees/'.$employee->id.'/employment-history/'.$record->id, ['company_name' => 'Changed'])->assertNotFound();
        $this->assertSame('Private', $record->fresh()->company_name);
    }

    public function test_disabled_actor_and_archived_employee_are_rejected(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $user->account_status = 'disabled';
        $user->save();
        $uri = '/api/v1/employees/'.$employee->id.'/employment-history';
        $this->app['auth']->forgetGuards();
        $this->getJson($uri)->assertUnauthorized();
        $user->account_status = 'active';
        $user->save();
        $this->login($user);
        $employee->forceFill(['status' => 'archived', 'archived_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson($uri)->assertUnauthorized();
    }

    public function test_paginated_list_contains_only_owned_records_and_has_stable_order(): void
    {
        [$user, $employee] = $this->owner();
        [, $otherEmployee] = $this->owner();
        $otherEmployee->employmentHistory()->create(['company_name' => 'Private', 'joined_on' => '2025-01-01']);

        for ($i = 0; $i < 16; $i++) {
            $employee->employmentHistory()->create(['company_name' => 'Example '.$i, 'joined_on' => '2020-01-01']);
        }

        $this->login($user)->getJson('/api/v1/employees/'.$employee->id.'/employment-history')
            ->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 16)->assertJsonPath('data.0.company_name', 'Example 15');
    }

    public function test_personal_details_allow_contact_updates_and_reject_read_only_fields(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/profile';
        $this->getJson($uri)->assertOk()->assertJsonPath('data.personal_email', null);
        $this->patchJson($uri, ['personal_email' => 'employee@example.test'])->assertCreated()
            ->assertJsonPath('data.personal_email', 'employee@example.test');
        $this->patchJson($uri, ['mobile_number' => '+910000000001'])->assertOk()
            ->assertJsonPath('data.mobile_number', '+910000000001');
        $this->patchJson($uri, ['father_name' => 'Protected'])->assertUnprocessable()->assertJsonValidationErrors('father_name');
        $this->assertSame(1, DB::table('employee_personal_details')->where('employee_id', $employee->id)->count());
        $this->assertDatabaseHas('employee_personal_details', ['employee_id' => $employee->id, 'father_name' => null]);
    }

    public function test_address_updates_and_closure_respect_verification_and_preserve_the_row(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/addresses';
        $created = $this->postJson($uri, [
            'address_type' => 'current', 'line_1' => '12 Example Road', 'city' => 'Pune', 'state' => 'Maharashtra',
        ])->assertCreated()->assertJsonPath('data.verification_status', 'unverified');
        $id = $created->json('data.id');
        $this->getJson($uri)->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson($uri.'/'.$id, ['city' => 'Mumbai'])->assertOk()->assertJsonPath('data.city', 'Mumbai');
        $this->patchJson($uri.'/'.$id, ['verification_status' => 'verified'])->assertUnprocessable();
        DB::table('employee_addresses')->where('id', $id)->update(['verification_status' => 'verified']);
        $this->patchJson($uri.'/'.$id, ['city' => 'Changed'])->assertForbidden();
        $this->deleteJson($uri.'/'.$id)->assertForbidden();
        DB::table('employee_addresses')->where('id', $id)->update(['verification_status' => 'unverified']);
        $this->deleteJson($uri.'/'.$id)->assertNoContent();
        $this->assertSame(1, DB::table('employee_addresses')->where('employee_id', $employee->id)->count());
        $this->assertDatabaseHas('employee_addresses', ['id' => $id, 'city' => 'Mumbai', 'effective_to' => now()->toDateString()]);
        $this->patchJson($uri.'/'.$id, ['city' => 'Changed'])->assertForbidden();
    }

    public function test_emergency_primary_switch_and_closure_keep_history(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/emergency-contacts';
        $first = $this->postJson($uri, [
            'contact_name' => 'Example Sister', 'relationship' => 'sister', 'phone_number' => '+910000000001', 'alternate_phone_number' => '+910000000011', 'is_primary' => true,
        ])->assertCreated()->json('data.id');
        $second = $this->postJson($uri, [
            'contact_name' => 'Example Brother', 'relationship' => 'brother', 'phone_number' => '+910000000002', 'alternate_phone_number' => '+910000000012', 'is_primary' => true,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('employee_emergency_contacts', ['id' => $first, 'is_primary' => false]);
        $this->assertDatabaseHas('employee_emergency_contacts', ['id' => $second, 'is_primary' => true]);
        $this->getJson($uri)->assertOk()->assertJsonCount(2, 'data');
        $this->patchJson($uri.'/'.$first, ['is_primary' => true])->assertOk();
        $this->assertDatabaseHas('employee_emergency_contacts', ['id' => $second, 'is_primary' => false]);
        $this->deleteJson($uri.'/'.$first)->assertNoContent();
        $this->patchJson($uri.'/'.$first, ['contact_name' => 'Changed'])->assertForbidden();
        $this->assertSame(2, DB::table('employee_emergency_contacts')->where('employee_id', $employee->id)->count());
        $this->assertSame(now()->toDateString(), $employee->emergencyContacts()->findOrFail($first)->effective_to->toDateString());
    }

    public function test_education_review_lifecycle_and_certificate_link_protection(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/education-records';
        $id = $this->postJson($uri, ['qualification' => 'BSc', 'institution' => 'Example University'])
            ->assertCreated()->assertJsonPath('data.verification_status', 'pending')->json('data.id');
        DB::table('educational_records')->where('id', $id)->update(['verification_status' => 'rejected']);
        $this->patchJson($uri.'/'.$id, ['course' => 'Computer Science'])->assertOk()->assertJsonPath('data.verification_status', 'pending');
        $this->getJson($uri)->assertOk()->assertJsonCount(1, 'data');
        DB::table('educational_records')->where('id', $id)->update(['verification_status' => 'verified']);
        $this->patchJson($uri.'/'.$id, ['course' => 'Changed'])->assertForbidden();
        $this->deleteJson($uri.'/'.$id)->assertForbidden();
        $documentId = DB::table('employee_documents')->insertGetId([
            'employee_id' => $employee->id, 'document_type' => 'degree',
            'storage_key' => 'synthetic/does-not-exist', 'original_filename' => 'synthetic.pdf',
            'size_bytes' => 1, 'uploaded_at_utc' => now('UTC'),
        ]);
        DB::table('educational_records')->where('id', $id)->update(['verification_status' => 'pending', 'certificate_document_id' => $documentId]);
        $this->deleteJson($uri.'/'.$id)->assertForbidden();
        DB::table('educational_records')->where('id', $id)->update(['certificate_document_id' => null]);
        $this->deleteJson($uri.'/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('educational_records', ['id' => $id]);
    }

    public function test_shared_eligibility_rejects_bearer_tokens_for_profile_routes(): void
    {
        [$user, $employee] = $this->owner();
        $token = $user->createToken('synthetic-profile-token')->plainTextToken;
        $this->getJson('/api/v1/employees/'.$employee->id.'/profile', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_active_workspace_permissions_are_not_combined_across_assigned_roles(): void
    {
        [$user, $employee] = $this->owner();
        $manager = Role::findByName('Manager', 'web');
        $manager->revokePermissionTo(Permission::findByName('employees.profile.manage-own', 'web'));
        $user->assignRole($manager);
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/profile';
        $this->getJson($uri)->assertOk();
        Gate::before(static fn () => true);
        $this->patchJson($uri, ['mobile_number' => '+910000000001'])->assertForbidden();
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Employee', 'web')->id])
            ->assertOk()->assertJsonPath('data.active_workspace.name', 'Employee');
        $this->patchJson($uri, ['mobile_number' => '+910000000001'])->assertCreated();
    }

    public function test_removed_active_workspace_requires_reselection_before_profile_access(): void
    {
        [$user, $employee] = $this->owner();
        $user->assignRole(Role::findByName('HR', 'web'));
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/profile';
        $this->getJson($uri)->assertOk();
        $this->getJson('/api/v1/me/workspace')->assertOk()->assertJsonPath('data.active_workspace.name', 'HR');
        $user->removeRole('HR');
        $this->getJson($uri)->assertStatus(409)->assertJsonPath('code', 'workspace_invalidated');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Employee', 'web')->id])->assertOk();
        $this->getJson($uri)->assertOk();
    }

    public function test_profile_mutations_require_the_shared_csrf_protection(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $this->withHeader('X-CSRF-TOKEN', '');
        $this->postJson('/api/v1/employees/'.$employee->id.'/employment-history', [
            'company_name' => 'Synthetic Company', 'joined_on' => '2020-01-01',
        ])->assertStatus(419);
        $this->assertSame(0, $employee->employmentHistory()->count());
    }

    public function test_shared_profile_audits_exclude_sensitive_field_values(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $uri = '/api/v1/employees/'.$employee->id.'/profile';
        $privateEmail = 'private-synthetic@example.test';
        $this->patchJson($uri, ['personal_email' => $privateEmail])->assertCreated();
        $this->getJson($uri)->assertOk();
        $events = DB::table('audit_logs')->where('actor_user_id', $user->id)->where('entity_type', 'employee_profile')->get();
        $this->assertCount(2, $events);
        $this->assertEqualsCanonicalizing(['api.v1.employees.profile.show', 'api.v1.employees.profile.update'], $events->pluck('action')->all());
        $this->assertStringNotContainsString($privateEmail, $events->toJson());
        foreach ($events as $event) {
            $this->assertSame($employee->id, $event->entity_id);
            $this->assertNull($event->before_state);
            $this->assertNull($event->after_state);
        }
    }

    public function test_profile_write_rolls_back_if_shared_audit_recording_fails(): void
    {
        [$user, $employee] = $this->owner();
        $this->login($user);
        $audit = $this->mock(OrganizationAudit::class);
        $audit->shouldReceive('record')->once()->andThrow(new RuntimeException('Synthetic audit failure'));
        $this->withoutExceptionHandling();
        try {
            $this->patchJson('/api/v1/employees/'.$employee->id.'/profile', ['mobile_number' => '+910000000001']);
            $this->fail('An unaudited profile mutation must not commit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit failure', $exception->getMessage());
        }
        $this->assertSame(0, $employee->personalDetails()->count());
    }

    public function test_profile_history_listing_keeps_database_queries_bounded(): void
    {
        [$user, $employee] = $this->owner();
        for ($i = 0; $i < 16; $i++) {
            $employee->employmentHistory()->create(['company_name' => 'Synthetic Company '.$i, 'joined_on' => '2020-01-01']);
        }
        $this->login($user);
        DB::connection()->enableQueryLog();
        $this->getJson('/api/v1/employees/'.$employee->id.'/employment-history')->assertOk()->assertJsonCount(15, 'data');
        $queries = collect(DB::connection()->getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '`employment_history`'));
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
        $this->assertCount(2, $queries);
        $this->assertTrue($queries->contains(fn (array $query): bool => str_contains($query['query'], 'limit 15')));
    }

    private function prepareCsrf(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $token = $this->app['session']->driver()->token();
        $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token);
    }

    private function sessionIdFromResponse(object $response): string
    {
        $cookie = collect($response->headers->getCookies())->first(
            fn ($cookie): bool => $cookie->getName() === config('session.cookie'),
        );
        $this->assertNotNull($cookie, 'The response must issue a session cookie.');

        $sessionId = CookieValuePrefix::validate(
            config('session.cookie'),
            Crypt::decryptString($cookie->getValue()),
            $this->app['encrypter']->getAllKeys(),
        );
        $this->assertNotNull($sessionId, 'The session cookie must pass integrity validation.');

        return $sessionId;
    }

    private function login(User $user): static
    {
        $this->prepareCsrf();
        $loginResponse = $this->postJson('/login', [
            'email' => $user->email, 'password' => 'FixturePassword!123',
            'location' => ['latitude' => 19.076, 'longitude' => 72.8777, 'accuracy_meters' => 20,
                'captured_at' => now('UTC')->addSeconds(++$this->locationSequence)->toIso8601String()],
        ])->assertOk();
        $this->withCookie(config('session.cookie'), $this->sessionIdFromResponse($loginResponse));
        $this->withHeader('X-CSRF-TOKEN', $this->app['session']->driver()->token());

        return $this;
    }

    private function owner(): array
    {
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Profile Department '.$suffix]);
        $designation = $department->designations()->create(['code' => 'DSG-'.$suffix, 'name' => 'Profile Engineer']);
        $office = Office::query()->create([
            'code' => 'OFF-'.$suffix,
            'name' => 'Profile Office '.$suffix,
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
            'status' => 'active',
        ]);
        $user = new User;
        $user->forceFill([
            'name' => 'Synthetic Employee', 'email' => $suffix.'@example.test',
            'password' => 'FixturePassword!123', 'account_status' => 'active',
            'email_verified_at' => now('UTC'), 'must_change_password' => false, 'password_changed_at' => now('UTC'),
        ])->save();
        $user->assignRole(Role::findByName('Employee', 'web'));
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => 'EMP-'.$suffix, 'employment_started_at' => '2020-01-01',
        ])->refresh();

        return [$user, $employee];
    }
}

class EnforcedProfileCsrfMiddleware extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
