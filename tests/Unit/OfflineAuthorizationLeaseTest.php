<?php

namespace Tests\Unit;

use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Desktop\DesktopActivitySyncService;
use App\Services\Desktop\OfflineAuthorizationLease;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OfflineAuthorizationLeaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    public function test_server_lease_signature_is_valid_and_tampering_is_rejected(): void
    {
        $signer = new OfflineAuthorizationLease;
        $lease = $signer->issue([
            'device_id' => 3,
            'employee_id' => 11,
            'system_access_session_id' => 13,
            'attendance_session_id' => 17,
            'attendance_day_id' => 19,
            'work_mode_interval_id' => 23,
            'issued_at_utc' => '2026-12-02T10:00:00.000000Z',
            'expires_at_utc' => '2026-12-02T10:05:00.000000Z',
        ]);

        self::assertTrue($signer->verify($lease));
        $lease['attendance_session_id'] = 99;
        self::assertFalse($signer->verify($lease));
    }

    public function test_invalid_lease_is_rejected_before_any_database_work(): void
    {
        $service = new DesktopActivitySyncService(new OfflineAuthorizationLease);

        try {
            $service->sync(new User, new DesktopDevice, [
                'attendance_session_id' => 1,
                'offline_lease' => ['lease_id' => 'forged', 'signature' => str_repeat('0', 64)],
                'intervals' => [],
            ], 1);
            self::fail('A forged authorization lease must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('offline_lease', $exception->errors());
        }
    }
}
