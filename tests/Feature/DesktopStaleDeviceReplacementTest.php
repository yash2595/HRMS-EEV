<?php

namespace Tests\Feature;

use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Desktop\DesktopDeviceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Feature\Concerns\BuildsLoginTestSchema;
use Tests\TestCase;

/**
 * Stale-device auto-replace in E2V desktop pairing (DesktopDeviceService::createEnrollment).
 *
 * Runs on the isolated in-memory SQLite connection: the full migrate:fresh
 * does not run on SQLite (MySQL-only ALTER TABLE ... ADD CONSTRAINT), so
 * this file builds the tables it needs via BuildsLoginTestSchema plus a
 * full desktop_devices table mirroring the real migrations
 * (2026_12_02_081915 + 2026_12_09_120000), minus the MySQL CHECK
 * constraints and the FKs to attendance tables that are not built here.
 * The service maintains the lifecycle invariant the CHECKs enforce.
 */
class DesktopStaleDeviceReplacementTest extends TestCase
{
    use BuildsLoginTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);

        $this->runMigration('database/migrations/0001_01_01_000000_create_users_table.php');
        $sanctumMigrations = glob(base_path('database/migrations/*_create_personal_access_tokens_table.php')) ?: [];
        $this->assertCount(1, $sanctumMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $sanctumMigrations[0]));
        $permissionMigrations = glob(base_path('database/migrations/*_create_permission_tables.php')) ?: [];
        $this->assertCount(1, $permissionMigrations);
        $this->runMigration(str_replace(base_path().DIRECTORY_SEPARATOR, '', $permissionMigrations[0]));
        $this->createOrganizationTables();
        // OrganizationAudit::record also writes actor_role / ip_address
        // (added by later migrations); the trait's minimal audit_logs lacks them.
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->string('actor_role')->nullable();
            $table->string('ip_address', 45)->nullable();
        });
        $this->createLoginScheduleTables();
        $this->createAttendanceAccessTables();
        $this->createFullDesktopDevicesTable();
    }

    public function test_stale_active_desktop_is_auto_revoked_when_pairing_a_replacement(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subMinutes(30)->format('Y-m-d H:i:s.u'),
        ]);

        $replacement = app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Replacement E2V desktop',
            'platform' => 'windows',
            'app_version' => 'test-2',
        ]);

        $this->assertNotSame($deviceId, (int) $replacement['device_id']);
        $this->assertNotEmpty($replacement['pairing_code']);
        $old = DesktopDevice::query()->findOrFail($deviceId);
        $this->assertSame('revoked', $old->status);
        $this->assertSame('stale_device_replaced', $old->revocation_reason);
        $this->assertNotNull($old->revoked_at_utc);
        $this->assertSame((int) $user->getKey(), (int) $old->revoked_by_user_id);
        $this->assertNull($old->enrollment_token_hash);
        $this->assertNull($old->enrollment_expires_at_utc);
        $this->assertDatabaseHas('audit_logs', [
            'actor_user_id' => $user->id,
            'action' => 'desktop.device.stale_revoked',
            'entity_type' => 'desktop_device',
            'entity_id' => $deviceId,
        ]);
    }

    public function test_fresh_active_desktop_still_blocks_a_replacement_pairing(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
        ]);

        try {
            app(DesktopDeviceService::class)->createEnrollment($user, [
                'client_device_uuid' => (string) Str::uuid(),
                'device_name' => 'Second E2V desktop',
                'platform' => 'windows',
                'app_version' => 'test-2',
            ]);
            $this->fail('A fresh active desktop must still block a replacement pairing.');
        } catch (ConflictHttpException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('active', DesktopDevice::query()->findOrFail($deviceId)->status);
    }

    public function test_first_desktop_pairing_still_succeeds_without_an_existing_device(): void
    {
        $user = $this->eligibleUser();

        $enrollment = app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'First E2V desktop',
            'platform' => 'windows',
            'app_version' => 'test-1',
        ]);

        $this->assertNotEmpty($enrollment['pairing_code']);
        $this->assertSame('pending', DesktopDevice::query()->findOrFail($enrollment['device_id'])->status);
    }

    public function test_active_desktop_that_never_heartbeated_is_treated_as_stale(): void
    {
        [$user, $deviceId] = $this->activeDesktop();
        $this->assertNull(DesktopDevice::query()->findOrFail($deviceId)->last_heartbeat_at_utc);

        $replacement = app(DesktopDeviceService::class)->createEnrollment($user, [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Replacement E2V desktop',
            'platform' => 'windows',
            'app_version' => 'test-2',
        ]);

        $this->assertNotSame($deviceId, (int) $replacement['device_id']);
        $old = DesktopDevice::query()->findOrFail($deviceId);
        $this->assertSame('revoked', $old->status);
        $this->assertSame('stale_device_replaced', $old->revocation_reason);
    }

    /** @return array{0: User, 1: int} */
    private function activeDesktop(): array
    {
        $user = $this->eligibleUser();
        $deviceUuid = (string) Str::uuid();
        $devices = app(DesktopDeviceService::class);
        $enrollment = $devices->createEnrollment($user, [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'E2V Workforce Windows Desktop',
            'platform' => 'windows',
            'app_version' => 'test-1',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);

        return [$user, (int) $credential['device_id']];
    }

    private function eligibleUser(): User
    {
        [$user] = $this->createActiveEmployee('stale-device-'.Str::lower(Str::random(8)).'@example.test');
        $role = Role::firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $permission = Permission::firstOrCreate(['name' => 'desktop.devices.manage-own', 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->selectWorkspaceForTest($user->fresh(), 'Employee');

        return $user->fresh();
    }

    private function createFullDesktopDevicesTable(): void
    {
        Schema::drop('desktop_devices');
        Schema::create('desktop_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('registered_by_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_device_uuid');
            $table->string('device_name', 120);
            $table->enum('platform', ['windows', 'macos', 'linux']);
            $table->string('app_version', 32)->nullable();
            $table->enum('status', ['pending', 'active', 'revoked'])->default('pending');
            $table->char('enrollment_token_hash', 64)->nullable()->unique('desktop_device_enrollment_hash_unique');
            $table->dateTime('enrollment_expires_at_utc', 6)->nullable();
            $table->dateTime('enrolled_at_utc', 6)->nullable();
            $table->foreignId('access_token_id')->nullable()->unique('desktop_device_access_token_unique')
                ->constrained('personal_access_tokens')->restrictOnDelete();
            $table->dateTime('credential_expires_at_utc', 6)->nullable();
            $table->dateTime('credential_rotated_at_utc', 6)->nullable();
            $table->dateTime('revoked_at_utc', 6)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('revocation_reason', 64)->nullable();
            $table->dateTime('last_heartbeat_at_utc', 6)->nullable();
            $table->enum('last_activity_state', ['system_active', 'system_idle', 'unknown'])->default('unknown');
            $table->enum('last_work_state', ['system_work', 'non_system_work', 'break', 'unknown'])->default('unknown');
            $table->uuid('offline_lease_id')->nullable()->unique('desktop_device_offline_lease_unique');
            $table->dateTime('offline_lease_from_utc', 6)->nullable();
            $table->dateTime('offline_lease_until_utc', 6)->nullable();
            $table->unsignedBigInteger('offline_attendance_session_id')->nullable();
            $table->unsignedBigInteger('offline_attendance_day_id')->nullable();
            $table->unsignedBigInteger('offline_work_mode_interval_id')->nullable();
            $table->char('active_client_device_uuid', 36)->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN client_device_uuid ELSE NULL END",
            );
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN employee_id ELSE NULL END",
            );
            $table->timestamps(6);

            $table->unique(['id', 'employee_id'], 'desktop_device_employee_identity_unique');
            $table->unique('active_employee_id', 'desktop_device_one_active_per_employee_unique');
            $table->unique('active_client_device_uuid', 'desktop_device_one_account_per_physical_unique');
            $table->index(['employee_id', 'status', 'last_heartbeat_at_utc'], 'desktop_device_employee_presence_index');
            $table->index(['status', 'enrollment_expires_at_utc'], 'desktop_device_enrollment_expiry_index');
        });
    }
}
