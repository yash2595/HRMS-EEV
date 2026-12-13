<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SwitchWorkspaceRequest;
use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function index(Request $request, WorkspaceContext $workspaceContext): JsonResponse
    {
        $workspaces = $workspaceContext->workspacesFor($request->user());

        return response()->json([
            'data' => [
                'workspaces' => $workspaces,
                'active_workspace' => $workspaceContext->activeWorkspace($request, $request->user(), $workspaces),
            ],
        ]);
    }

    public function active(Request $request, WorkspaceContext $workspaceContext): JsonResponse
    {
        $workspaces = $workspaceContext->workspacesFor($request->user());

        return response()->json([
            'data' => [
                'active_workspace' => $workspaceContext->activeWorkspace($request, $request->user(), $workspaces),
            ],
        ]);
    }

    public function update(SwitchWorkspaceRequest $request, WorkspaceContext $workspaceContext): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspace = $workspaceContext->switch($request, $user, (int) $request->validated('workspace_id'));

        return response()->json(['data' => ['active_workspace' => $workspace]]);
    }
}
