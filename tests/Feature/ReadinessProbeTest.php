<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReadinessProbeTest extends TestCase
{
    public function test_ready_returns_200_when_database_answers(): void
    {
        $this->getJson('/ready')
            ->assertOk()
            ->assertExactJson(['status' => 'ready']);
    }

    public function test_ready_returns_503_without_internals_when_database_is_down(): void
    {
        config(['database.connections.broken' => [
            'driver' => 'sqlite',
            'database' => '/nonexistent-dir-eev/ready.sqlite',
            'prefix' => '',
        ]]);
        config(['database.default' => 'broken']);
        DB::purge('broken');

        $response = $this->getJson('/ready');

        $response->assertStatus(503)
            ->assertExactJson(['status' => 'not_ready']);
        $this->assertStringNotContainsString('nonexistent', $response->getContent());
    }

    public function test_up_remains_liveness_only(): void
    {
        // /up proves PHP booted; readiness is /ready's job (S2).
        $this->get('/up')->assertOk();
    }
}
