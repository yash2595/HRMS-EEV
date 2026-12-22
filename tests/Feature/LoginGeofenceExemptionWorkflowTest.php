<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\LoginGeofenceExemptionController;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\LoginLocationDecisionService;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginGeofenceExemptionWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        $migration = require base_path('database/migrations/2026_12_09_230000_create_login_geofence_exemptions.php');
        $migration->up();
    }

    public function test_exemption_request_requires_review_and_approval_revocation_are_audited(): void
    {
        [$employeeUser, $employee] = $this->identity('worker@example.test', 'Employee');
        [$requestingHr] = $this->identity('requesting-hr@example.test', 'HR');
        [$reviewer] = $this->identity('reviewer@example.test', 'Admin');
        $notifications = \Mockery::mock(NotificationPublisher::class);
        $notifications->shouldReceive('publish')->times(5)->andReturn(true);
        app()->instance(NotificationPublisher::class, $notifications);

        $now = CarbonImmutable::now('UTC');
        $request = $this->request($requestingHr, 'POST', '/api/v1/login-geofence-exemptions', [
            'employee_id' => $employee->getKey(), 'reason' => 'Temporary approved offsite work',
            'valid_from_utc' => $now->addMinutes(1)->toIso8601String(),
            'valid_to_utc' => $now->addHours(2)->toIso8601String(),
        ]);
        $created = app(LoginGeofenceExemptionController::class)->store($request, app(OrganizationAudit::class), $notifications);
        $payload = json_decode($created->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame('pending', $payload['status']);
        $this->assertNull($payload['decided_by_user_id']);

        $approved = app(LoginGeofenceExemptionController::class)->approve(
            $this->request($reviewer, 'POST', '/api/v1/admin/login-geofence-exemptions/'.$payload['id'].'/approve', ['reason' => 'Reviewed by HR and Admin']),
            (int) $payload['id'], app(OrganizationAudit::class), $notifications,
        );
        $this->assertSame('approved', json_decode($approved->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['status']);

        $revoked = app(LoginGeofenceExemptionController::class)->revoke(
            $this->request($reviewer, 'POST', '/api/v1/admin/login-geofence-exemptions/'.$payload['id'].'/revoke', ['reason' => 'The temporary assignment has ended']),
            (int) $payload['id'], app(OrganizationAudit::class), $notifications,
        );
        $this->assertSame('revoked', json_decode($revoked->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['status']);
        $this->assertSame(['requested', 'approved', 'revoked'], DB::table('login_geofence_exemption_audit')->orderBy('id')->pluck('action')->all());
        $this->assertSame(3, DB::table('audit_logs')->count());
        $this->assertSame(1, Employee::query()->whereKey($employee->getKey())->count());
    }

    public function test_beneficiary_reviewer_cannot_approve_their_own_exemption(): void
    {
        // Regression: decide() only blocked requested_by == actor. An
        // Admin could file a request FOR an HR beneficiary, and that
        // beneficiary (also a reviewer) could then approve their own
        // exemption. The beneficiary must be blocked too.
        [$beneficiary, $beneficiaryEmployee] = $this->identity('beneficiary-hr@example.test', 'HR');
        [$requester] = $this->identity('filing-admin@example.test', 'Admin');
        [$otherReviewer] = $this->identity('other-admin@example.test', 'Admin');
        $notifications = \Mockery::mock(NotificationPublisher::class);
        $notifications->shouldReceive('publish')->andReturn(true);
        app()->instance(NotificationPublisher::class, $notifications);

        $now = CarbonImmutable::now('UTC');
        $id = DB::table('login_geofence_exemptions')->insertGetId([
            'employee_id' => $beneficiaryEmployee->getKey(), 'requested_by_user_id' => $requester->getKey(),
            'reason' => 'Filed by Admin for the HR beneficiary', 'valid_from_utc' => $now->addMinutes(1),
            'valid_to_utc' => $now->addHours(2), 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            app(LoginGeofenceExemptionController::class)->approve(
                $this->request($beneficiary, 'POST', '/api/v1/admin/login-geofence-exemptions/'.$id.'/approve', []),
                (int) $id, app(OrganizationAudit::class), $notifications,
            );
            $this->fail('The beneficiary must not approve their own exemption.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame('pending', DB::table('login_geofence_exemptions')->where('id', $id)->value('status'));
        $this->assertSame(
            'beneficiary_self_approval',
            DB::table('login_geofence_exemption_audit')->where('exemption_id', $id)->where('action', 'denied')->value('reason'),
        );

        // A different reviewer can still approve it.
        $approved = app(LoginGeofenceExemptionController::class)->approve(
            $this->request($otherReviewer, 'POST', '/api/v1/admin/login-geofence-exemptions/'.$id.'/approve', []),
            (int) $id, app(OrganizationAudit::class), $notifications,
        );
        $this->assertSame('approved', json_decode($approved->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['status']);
        $this->assertSame((int) $otherReviewer->getKey(), (int) DB::table('login_geofence_exemptions')->where('id', $id)->value('decided_by_user_id'));
    }

    public function test_only_approved_and_unexpired_exemptions_satisfy_location_decision(): void
    {
        [, $employee] = $this->identity('expiry-worker@example.test', 'Employee');
        [$reviewer] = $this->identity('expiry-admin@example.test', 'Admin');
        $base = CarbonImmutable::now('UTC');
        $id = DB::table('login_geofence_exemptions')->insertGetId([
            'employee_id' => $employee->getKey(), 'requested_by_user_id' => $reviewer->getKey(),
            'reason' => 'Approved temporary offsite assignment', 'valid_from_utc' => $base->subHours(2),
            'valid_to_utc' => $base->addHours(2), 'status' => 'pending', 'created_at' => $base, 'updated_at' => $base,
        ]);
        $method = new \ReflectionMethod(LoginLocationDecisionService::class, 'hasActiveHrExemption');
        $method->setAccessible(true);
        $service = app(LoginLocationDecisionService::class);
        $this->assertFalse($method->invoke($service, (int) $employee->getKey(), $base));
        DB::table('login_geofence_exemptions')->where('id', $id)->update(['status' => 'approved']);
        $this->assertTrue($method->invoke($service, (int) $employee->getKey(), $base));
        $this->assertFalse($method->invoke($service, (int) $employee->getKey(), $base->addHours(3)));
    }

    public function test_audit_table_rejects_updates_and_deletes_and_rollback_refuses_to_remove_audit(): void
    {
        DB::table('login_geofence_exemption_audit')->insert([
            'action' => 'probe', 'occurred_at_utc' => CarbonImmutable::now('UTC'),
        ]);
        try {
            DB::table('login_geofence_exemption_audit')->where('action', 'probe')->update(['action' => 'tampered']);
            $this->fail('The audit table should reject updates.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame('probe', DB::table('login_geofence_exemption_audit')->value('action'));
        }
        try {
            DB::table('login_geofence_exemption_audit')->where('action', 'probe')->delete();
            $this->fail('The audit table should reject deletes.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame(1, DB::table('login_geofence_exemption_audit')->count());
        }

        $this->expectException(\RuntimeException::class);
        $migration = require base_path('database/migrations/2026_12_09_230000_create_login_geofence_exemptions.php');
        $migration->down();
    }

    public function test_empty_exemption_schema_migration_can_be_reversed(): void
    {
        $migration = require base_path('database/migrations/2026_12_09_230000_create_login_geofence_exemptions.php');
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasTable('login_geofence_exemptions'));
        $this->assertFalse(Schema::hasTable('login_geofence_exemption_audit'));
    }

    private function request(User $actor, string $method, string $uri, array $data): Request
    {
        $request = Request::create($uri, $method, $data);
        $request->setUserResolver(static fn (): User => $actor);
        return $request;
    }

    /** @return array{User, Employee} */
    private function identity(string $email, string $roleName): array
    {
        $user = User::factory()->create(['email' => $email, 'account_status' => 'active', 'must_change_password' => false]);
        $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user->assignRole($role);
        $id = DB::table('employees')->insertGetId([
            'user_id' => $user->getKey(), 'employee_number' => strtoupper(substr(sha1($email), 0, 12)),
            'full_name' => $user->name, 'official_email' => $email, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return [$user, Employee::query()->findOrFail($id)];
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('email')->unique(); $table->timestamp('email_verified_at')->nullable();
            $table->string('password'); $table->string('account_status')->default('active'); $table->boolean('must_change_password')->default(false);
            $table->string('remember_token')->nullable(); $table->timestamp('deleted_at')->nullable(); $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void { $table->id(); $table->string('name'); $table->string('guard_name'); $table->timestamps(); });
        Schema::create('model_has_roles', function (Blueprint $table): void { $table->unsignedBigInteger('role_id'); $table->string('model_type'); $table->unsignedBigInteger('model_id'); });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable(); $table->string('employee_number')->unique();
            $table->string('full_name'); $table->string('official_email'); $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable(); $table->timestamp('employment_ended_at')->nullable(); $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('actor_user_id')->nullable(); $table->string('actor_role')->nullable();
            $table->string('action'); $table->string('entity_type'); $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable(); $table->text('after_state')->nullable(); $table->string('ip_address', 45)->nullable();
            $table->dateTime('occurred_at_utc', 6);
        });
    }
}
