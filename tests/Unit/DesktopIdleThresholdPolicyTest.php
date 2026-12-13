<?php

namespace Tests\Unit;

use App\Http\Requests\DesktopHeartbeatRequest;
use App\Http\Requests\SyncDesktopActivityRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class DesktopIdleThresholdPolicyTest extends TestCase
{
    public function test_pre_session_heartbeat_accepts_a_null_browser_session_id(): void
    {
        $validator = Validator::make([
            'activity_state' => 'unknown',
            'client_time_utc' => '2026-12-10T10:00:00.000000Z',
            'system_access_session_id' => null,
        ], (new DesktopHeartbeatRequest)->rules());

        $this->assertFalse($validator->fails(), $validator->errors()->toJson());
    }

    public function test_heartbeat_rejects_a_client_supplied_idle_threshold(): void
    {
        $validator = Validator::make([
            'activity_state' => 'system_active',
            'client_time_utc' => '2026-12-10T10:00:00.000000Z',
            'system_access_session_id' => 1,
            'idle_threshold_seconds' => 60,
        ], (new DesktopHeartbeatRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has('idle_threshold_seconds'));
    }

    public function test_activity_sync_rejects_threshold_overrides_at_batch_and_interval_level(): void
    {
        $base = [
            'attendance_session_id' => 1,
            'offline_lease' => [
                'lease_id' => '11111111-1111-4111-8111-111111111111',
                'device_id' => 1,
                'employee_id' => 1,
                'system_access_session_id' => 1,
                'attendance_session_id' => 1,
                'attendance_day_id' => 1,
                'work_mode_interval_id' => 1,
                'issued_at_utc' => '2026-12-10T10:00:00.000000Z',
                'expires_at_utc' => '2026-12-10T10:05:00.000000Z',
                'signature' => str_repeat('a', 64),
            ],
            'intervals' => [[
                'client_event_uuid' => '22222222-2222-4222-8222-222222222222',
                'activity_state' => 'system_active',
                'started_at_utc' => '2026-12-10T10:00:00.000000Z',
                'ended_at_utc' => '2026-12-10T10:00:02.000000Z',
            ]],
        ];

        $batchOverride = $base;
        $batchOverride['idle_threshold_seconds'] = 60;
        $batchValidator = Validator::make($batchOverride, (new SyncDesktopActivityRequest)->rules());
        $this->assertTrue($batchValidator->fails());
        $this->assertTrue($batchValidator->errors()->has('idle_threshold_seconds'));

        $intervalOverride = $base;
        $intervalOverride['intervals'][0]['idle_threshold_seconds'] = 60;
        $intervalValidator = Validator::make($intervalOverride, (new SyncDesktopActivityRequest)->rules());
        $this->assertTrue($intervalValidator->fails());
        $this->assertTrue($intervalValidator->errors()->has('intervals.0.idle_threshold_seconds'));
    }

    public function test_idle_threshold_is_not_rendered_as_an_editable_companion_setting(): void
    {
        $html = file_get_contents(base_path('desktop/src/index.html'));

        $this->assertIsString($html);
        $this->assertStringContainsString('id="idle-threshold-value"', $html);
        $this->assertStringNotContainsString('id="idle-threshold"', $html);
        $this->assertStringContainsString('HRMS sets the inactivity threshold', $html);
    }
}
