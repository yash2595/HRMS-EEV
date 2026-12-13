<?php

namespace Tests\Feature;

use Tests\TestCase;

class OvertimeApiSecurityTest extends TestCase
{
    public function test_all_overtime_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/overtime/me/requests')->assertUnauthorized();
        $this->getJson('/api/v1/overtime/requests/review-queue')->assertUnauthorized();
        $this->postJson('/api/v1/overtime/requests', [])->assertUnauthorized();
        $this->postJson('/api/v1/overtime/requests/1/decision', [])->assertUnauthorized();
        $this->postJson('/api/v1/overtime/requests/1/cancel')->assertUnauthorized();
    }

    public function test_central_approval_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/approvals')->assertUnauthorized();
        $this->getJson('/api/v1/approvals/counts')->assertUnauthorized();
        $this->getJson('/api/v1/approvals/wfh/1')->assertUnauthorized();
        $this->postJson('/api/v1/approvals/wfh/1/decision', [])->assertUnauthorized();
    }
}
