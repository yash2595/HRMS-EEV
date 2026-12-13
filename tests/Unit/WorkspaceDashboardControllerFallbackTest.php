<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\WorkspaceDashboardController;
use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use App\Services\Employees\WorkspaceDashboardService;
use Illuminate\Http\Request;
use Tests\TestCase;
use RuntimeException;

class WorkspaceDashboardControllerFallbackTest extends TestCase
{
    public function test_metrics_exception_degrades_to_one_unavailable_widget_and_preserves_page_contract(): void
    {
        $actor = new User;
        $actor->setAttribute('id', 41);
        $request = Request::create('/api/v1/dashboard', 'GET');
        $request->setUserResolver(static fn (): User => $actor);

        $workspaces = \Mockery::mock(WorkspaceContext::class);
        $workspaces->shouldReceive('activeWorkspace')->once()->with($request, $actor)
            ->andReturn(['name' => 'Employee']);
        $dashboards = \Mockery::mock(WorkspaceDashboardService::class);
        $dashboards->shouldReceive('forWorkspace')->once()->andThrow(new RuntimeException('synthetic widget failure'));

        $response = (new WorkspaceDashboardController)($request, $workspaces, $dashboards);
        $payload = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Employee', $payload['data']['workspace']);
        $this->assertSame('unavailable', $payload['data']['sections']['workspace_overview']['availability']);
        $this->assertSame('metrics_temporarily_unavailable', $payload['data']['sections']['workspace_overview']['reason']);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }
}
