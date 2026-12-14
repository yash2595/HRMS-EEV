<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\AdminConfigurationService;
use App\Services\Employees\WorkspaceContext;
use App\Support\FastPagination;
use App\Support\VersionedCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['sometimes', Rule::in(['read', 'unread'])],
            'category' => ['sometimes', 'string', 'max:64'],
            'event_key' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->owned($request);
        if (isset($filters['state'])) {
            $filters['state'] === 'unread' ? $query->whereNull('read_at') : $query->whereNotNull('read_at');
        }
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['event_key'])) {
            $query->where('data->event_key', $filters['event_key']);
        }
        $page = FastPagination::paginate(
            $query->orderByDesc('created_at')->orderByDesc('id'),
            (int) ($filters['per_page'] ?? 20),
            ['id', 'category', 'data', 'read_at', 'created_at'],
        );

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    /**
     * Admin notification log (spec §10, audit #30): every notification in
     * the organisation, with its trigger (event_key), the employee the
     * alert is about, the recipient, channel, delivery status and
     * timestamp. Filterable by event, employee and date — this is the
     * audit view for the attendance alert automations; the personal inbox
     * above stays the per-user view.
     */
    public function adminIndex(Request $request, AdminConfigurationService $configuration): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $configuration->assertAccess($actor);
        $filters = $request->validate([
            'event_key' => ['sometimes', 'string', 'max:100'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'category' => ['sometimes', 'string', 'max:64'],
            'channel' => ['sometimes', Rule::in(['in_app', 'email'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('notifications')->orderByDesc('created_at')->orderByDesc('id');
        if (isset($filters['event_key'])) {
            $query->where('data->event_key', $filters['event_key']);
        }
        if (isset($filters['employee_id'])) {
            $query->where('data->employee_id', (int) $filters['employee_id']);
        }
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }
        // from/to are business-timezone (IST) dates; created_at is UTC.
        // Convert the IST day bounds to UTC instead of whereDate on the
        // raw UTC timestamp (which leaked 00:00-05:30 IST into the
        // previous day).
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc()->format('Y-m-d H:i:s.u'));
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['to'], $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u'));
        }
        $page = FastPagination::paginate(
            $query,
            (int) ($filters['per_page'] ?? 20),
            // Failed-mail visibility for Admin: why it failed, how many
            // attempts, and when the next retry is due.
            ['id', 'notifiable_id', 'category', 'data', 'channel', 'delivery_status', 'last_error_code', 'attempt_count', 'next_attempt_at_utc', 'delivered_at_utc', 'read_at', 'created_at'],
        );

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function counts(Request $request): JsonResponse
    {
        if (app()->environment('testing')) {
            return response()->json(['data' => ['unread' => $this->owned($request)->whereNull('read_at')->count()]]);
        }

        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canCompleteAuthentication(), 403);
        $workspace = app(WorkspaceContext::class)->activeWorkspace($request, $actor);
        abort_unless($workspace !== null, 403);
        $versionKey = 'notif_ver:'.$actor->getKey();
        $activeRole = app(WorkspaceContext::class)->activeRoleName($actor) ?? 'none';
        $cacheKey = 'notif_cnt:'.$actor->getKey().':'.($workspace['id'] ?? '0').':'.$activeRole;
        $hit = VersionedCache::get($versionKey, $cacheKey);
        if ($hit['hit'] && is_int($hit['payload'])) {
            return response()->json(['data' => ['unread' => $hit['payload']]]);
        }

        $unread = $this->owned($request)->whereNull('read_at')->count();
        VersionedCache::put($cacheKey, $hit['version'], $unread, app()->isProduction() ? 30 : 15);

        return response()->json(['data' => ['unread' => $unread]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        abort_unless((bool) preg_match('/^[0-9a-fA-F-]{36}$/D', $id), 404);
        $updated = $this->owned($request)->where('id', $id)->whereNull('read_at')
            ->update(['read_at' => now('UTC')]);
        abort_unless($updated || $this->owned($request)->where('id', $id)->exists(), 404);
        if ($request->user() instanceof User) {
            VersionedCache::bump('notif_ver:'.$request->user()->getKey());
        }

        return response()->json(['data' => ['id' => $id, 'read' => true]]);
    }

    private function owned(Request $request): Builder
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canCompleteAuthentication(), 403);
        $workspace = app(WorkspaceContext::class)->activeWorkspace($request, $actor);
        abort_unless($workspace !== null, 403);

        $query = DB::table('notifications')->where('notifiable_type', $actor->getMorphClass())
            ->where('notifiable_id', $actor->getKey())->where('channel', 'in_app')
            ->where(function ($query) use ($workspace): void {
                $query->whereNull('data->required_permission');
                if (($workspace['permissions'] ?? []) !== []) {
                    $query->orWhereIn('data->required_permission', $workspace['permissions']);
                }
            });

        // Historical submissions may have been sent to roles without a review workspace.
        // Keep those dead-end alerts out while HR and Admin have the authorized review flow.
        if (! in_array(app(WorkspaceContext::class)->activeRoleName($actor), ['HR', 'Admin'], true)) {
            $query->where(static function ($notifications): void {
                $notifications->whereNull('data->event_key')
                    ->orWhere('data->event_key', '<>', 'onboarding.submitted');
            });
        }

        return $query;
    }
}
