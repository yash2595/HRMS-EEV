<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWorkspaceContext
{
    public function __construct(private readonly WorkspaceContext $workspaceContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $workspace = $this->workspaceContext->initialize($request, $user);
        $canReselect = $request->routeIs(
            'api.v1.me.workspaces',
            'api.v1.me.workspace.active',
            'api.v1.me.workspace.switch',
        );
        $isSharedAccountRoute = $request->routeIs('api.v1.me', 'api.v1.me.mfa.*');

        if ($workspace === null && ! $canReselect && ! $isSharedAccountRoute) {
            $invalidated = $this->workspaceContext->hasInvalidatedWorkspace($request, $user);

            return response()->json([
                'code' => $invalidated ? 'workspace_invalidated' : 'workspace_unavailable',
                'message' => $invalidated
                    ? 'Your active workspace is no longer assigned. Select an available workspace to continue.'
                    : 'An assigned workspace is required to continue.',
            ], $invalidated ? 409 : 403);
        }

        return $next($request);
    }
}
