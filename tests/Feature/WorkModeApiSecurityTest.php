<?php

namespace Tests\Feature;

use Tests\TestCase;

class WorkModeApiSecurityTest extends TestCase
{
    public function test_all_work_mode_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/attendance/work-sessions/1/work-mode')->assertUnauthorized();
        $this->postJson('/api/v1/attendance/work-sessions/1/work-mode', ['mode' => 'SYSTEM_WORK'])->assertUnauthorized();
        $this->getJson('/api/v1/attendance/me/work-modes')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/employees/1/work-modes')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/me/days/2026-12-02/work-mode-summary')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/employees/1/days/2026-12-02/work-mode-summary')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/me/activity-report?from=2026-12-01&to=2026-12-02')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/employees/1/activity-report?from=2026-12-01&to=2026-12-02')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/employees/1/activity-export?from=2026-12-01&to=2026-12-02')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/me/days/2026-12-02/work-summary')->assertUnauthorized();
        $this->postJson('/api/v1/attendance/me/days/2026-12-02/work-summary', [])->assertUnauthorized();
        $this->getJson('/api/v1/attendance/employees/1/days/2026-12-02/work-summary')->assertUnauthorized();
        $this->getJson('/api/v1/attendance/me/work-sessions/1/work-summary')->assertUnauthorized();
        $this->putJson('/api/v1/attendance/me/work-sessions/1/work-summary', [])->assertUnauthorized();
        $this->postJson('/api/v1/attendance/me/work-sessions/1/work-summary/submit', [])->assertUnauthorized();
    }
}
