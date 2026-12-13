<?php

namespace Tests\Feature;

use Tests\TestCase;

class DesktopApiSecurityTest extends TestCase
{
    public function test_device_operations_and_activity_ingestion_require_authentication(): void
    {
        $this->getJson('/api/v1/desktop/me')->assertUnauthorized();
        $this->getJson('https://localhost/api/v1/desktop/me')->assertUnauthorized();
        $this->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'system_active',
            'client_time_utc' => now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
        ])->assertUnauthorized();
        $this->postJson('https://localhost/api/v1/desktop/activity-batches', [])->assertUnauthorized();
        $this->postJson('https://localhost/api/v1/desktop/device/revoke')->assertUnauthorized();
    }

    public function test_browser_enrollment_code_cannot_be_consumed_without_valid_input(): void
    {
        $this->postJson('/api/v1/desktop/enrollments/consume', ['pairing_code' => 'not-a-valid-code'])->assertStatus(426);
        $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', ['pairing_code' => 'not-a-valid-code'])
            ->assertUnprocessable();
    }
}
