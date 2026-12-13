<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\WorkspaceContext;
use App\Services\Employees\WorkspaceDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class WorkspaceDashboardController extends Controller
{
    public function __invoke(Request $request, WorkspaceContext $workspaces, WorkspaceDashboardService $dashboards): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $workspace = $workspaces->activeWorkspace($request, $actor);
        abort_unless(is_array($workspace) && isset($workspace['name']), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $today = CarbonImmutable::now((string) config('app.business_timezone', 'Asia/Kolkata'))->toDateString();
        $to = $filters['to'] ?? $today;
        $from = $filters['from'] ?? CarbonImmutable::parse($to)->subDays(6)->toDateString();
        abort_if($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 30, 422);

        try {
            $data = $dashboards->forWorkspace($actor, $workspace['name'], $from, $to);
        } catch (HttpExceptionInterface|AuthorizationException|ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            Log::error('workspace_dashboard.widget_failed', [
                'actor_user_id' => (int) $actor->getKey(),
                'workspace' => $workspace['name'],
                'from' => $from,
                'to' => $to,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            $data = [
                'workspace' => $workspace['name'],
                'range' => ['from' => $from, 'to' => $to, 'basis' => 'attendance_work_date'],
                'generated_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
                'sections' => [
                    'workspace_overview' => [
                        'availability' => 'unavailable',
                        'reason' => 'metrics_temporarily_unavailable',
                    ],
                ],
            ];
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
