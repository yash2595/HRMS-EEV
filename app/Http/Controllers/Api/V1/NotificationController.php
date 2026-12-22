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
        // Lazy task-deadline reminders (no scheduler on Render free):
        // evaluate the signed-in assignee's due/overdue tasks on inbox
        // load, deduped per task per day inside WorkTaskService.
        $actor = $request->user();
        if ($actor instanceof User) {
            app(\App\Services\WorkTasks\WorkTaskService::class)->evaluateDeadlineRemindersFor($actor);
        }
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

        return response()->json(['data' => $this->withPlainMessage($page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    /**
     * Title/body live inside the `data` JSON column. Expose them at the
     * top level too (and decode `data`) so every client shows the real
     * plain message instead of a bare "Notification" placeholder.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    private function withPlainMessage(array $items): array
    {
        return array_map(static function ($item) {
            $row = is_object($item) ? get_object_vars($item) : (array) $item;
            $payload = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : ($row['data'] ?? null);
            if (is_array($payload)) {
                $row['data'] = $payload;
                $row['title'] = $payload['title'] ?? null;
                $row['body'] = $payload['body'] ?? null;
                $row['message'] = $payload['body'] ?? null;
                $row['event_key'] = $payload['event_key'] ?? null;
            }

            return $row;
        }, $items);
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
            'delivery_status' => ['sometimes', Rule::in(['pending', 'delivered', 'failed', 'suppressed'])],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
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
        if (isset($filters['delivery_status'])) {
            $query->where('delivery_status', $filters['delivery_status']);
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

        return response()->json(['data' => $this->withPlainMessage($page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    /**
     * Manual Admin retry for a failed/suppressed notification email
     * (automatic retries stop after 3 attempts; suppressed rows —
     * e.g. mail was unconfigured — are never picked up on their own).
     * Resets the attempt budget and re-queues delivery; the job
     * re-checks recipient/rule/relevance and suppresses again with a
     * visible error code if it still cannot send. Only workflow
     * notification emails are retryable here — invitation and
     * password-recovery mail have their own reissue/re-request paths
     * (see adminMailFailures) because they carry single-use tokens.
     */
    public function retryEmail(Request $request, string $id, AdminConfigurationService $configuration): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $configuration->assertAccess($actor);
        abort_unless((bool) preg_match('/^[0-9a-fA-F-]{36}$/D', $id), 404);

        $result = DB::transaction(function () use ($id): ?array {
            $row = DB::table('notifications')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || ($row->channel ?? null) !== 'email') {
                return null;
            }
            if (! in_array($row->delivery_status, ['failed', 'suppressed'], true)) {
                return ['conflict' => (string) $row->delivery_status];
            }
            DB::table('notifications')->where('id', $id)->update([
                'delivery_status' => 'pending',
                'attempt_count' => 0,
                'last_error_code' => null,
                'next_attempt_at_utc' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            return ['queued' => true];
        }, 3);

        abort_if($result === null, 404);
        if (isset($result['conflict'])) {
            return response()->json([
                'code' => 'notification_not_retryable',
                'message' => 'Only failed or suppressed notification emails can be retried.',
                'data' => ['id' => $id, 'delivery_status' => $result['conflict']],
            ], 409);
        }

        \App\Jobs\DeliverNotificationEmail::dispatch($id);

        return response()->json([
            'message' => 'Notification email re-queued for delivery.',
            'data' => ['id' => $id, 'delivery_status' => 'pending'],
        ], 202);
    }

    /**
     * Unified Admin mail-failure list: every mail the system failed
     * to deliver, across notification email, employee invitations
     * and password recovery, newest first, each with its retry path.
     * Password-recovery failures carry no token/link and cannot be
     * re-sent by Admin (single-use secret) — the retry path is the
     * user requesting a fresh link; Admin visibility is the point.
     */
    public function adminMailFailures(Request $request, AdminConfigurationService $configuration): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $configuration->assertAccess($actor);
        $filters = $request->validate([
            'type' => ['sometimes', Rule::in(['notification_email', 'invitation', 'password_recovery', 'first_login_otp'])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($filters['limit'] ?? 50);
        $type = $filters['type'] ?? null;
        $items = [];
        $counts = ['notification_email' => 0, 'invitation' => 0, 'password_recovery' => 0, 'first_login_otp' => 0];

        if (($type === null || $type === 'notification_email')
            && \App\Support\RequestMemo::hasTable('notifications')) {
            $base = DB::table('notifications')->where('channel', 'email')
                ->whereIn('delivery_status', ['failed', 'suppressed']);
            $counts['notification_email'] = (clone $base)->count();
            foreach ($base->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
                ->get(['id', 'notifiable_id', 'category', 'data', 'delivery_status', 'last_error_code', 'attempt_count', 'next_attempt_at_utc', 'created_at']) as $row) {
                $data = json_decode((string) $row->data, true);
                $items[] = [
                    'type' => 'notification_email',
                    'id' => (string) $row->id,
                    'recipient_user_id' => $row->notifiable_id !== null ? (int) $row->notifiable_id : null,
                    'event_key' => is_array($data) ? ($data['event_key'] ?? null) : null,
                    'category' => $row->category,
                    'delivery_status' => $row->delivery_status,
                    'last_error_code' => $row->last_error_code,
                    'attempt_count' => (int) $row->attempt_count,
                    'next_attempt_at_utc' => $row->next_attempt_at_utc,
                    'occurred_at_utc' => $row->created_at,
                    'retry' => ['method' => 'POST', 'url' => '/api/v1/admin/notifications/'.$row->id.'/retry-email'],
                ];
            }
        }

        if (($type === null || $type === 'invitation')
            && \App\Support\RequestMemo::hasColumn('employee_invitations', 'delivery_status')) {
            $base = DB::table('employee_invitations')
                ->whereIn('delivery_status', ['failed', 'not_configured']);
            $counts['invitation'] = (clone $base)->count();
            foreach ($base->orderByDesc('delivery_attempted_at_utc')->orderByDesc('id')->limit($limit)
                ->get(['id', 'employee_id', 'recipient_email', 'status', 'delivery_status', 'delivery_error_code', 'delivery_attempt_count', 'delivery_attempted_at_utc', 'expires_at']) as $row) {
                $items[] = [
                    'type' => 'invitation',
                    'id' => (int) $row->id,
                    'employee_id' => (int) $row->employee_id,
                    'recipient_email' => $row->recipient_email,
                    'invitation_status' => $row->status,
                    'delivery_status' => $row->delivery_status,
                    'last_error_code' => $row->delivery_error_code,
                    'attempt_count' => (int) $row->delivery_attempt_count,
                    'occurred_at_utc' => $row->delivery_attempted_at_utc,
                    'expires_at' => $row->expires_at,
                    'retry' => $row->status === 'pending'
                        ? ['method' => 'POST', 'url' => '/api/v1/employee-invitations/'.$row->id.'/reissue']
                        : null,
                ];
            }
        }

        if (($type === null || $type === 'password_recovery' || $type === 'first_login_otp')
            && \App\Support\RequestMemo::hasTable('audit_logs')) {
            $actions = [
                'auth.password_recovery_delivery_failed' => 'password_recovery',
                'auth.first_login_otp_delivery_failed' => 'first_login_otp',
            ];
            foreach ($actions as $action => $itemType) {
                if ($type !== null && $type !== $itemType) {
                    continue;
                }
                $base = DB::table('audit_logs')->where('action', $action);
                $counts[$itemType] = (clone $base)->count();
                foreach ($base->orderByDesc('occurred_at_utc')->orderByDesc('id')->limit($limit)
                    ->get(['id', 'actor_user_id', 'entity_type', 'entity_id', 'reason', 'occurred_at_utc']) as $row) {
                    $items[] = [
                        'type' => $itemType,
                        'id' => (int) $row->id,
                        'recipient_user_id' => $row->entity_type === 'user' && $row->entity_id !== null ? (int) $row->entity_id : null,
                        'invitation_id' => $row->entity_type === 'employee_invitation' && $row->entity_id !== null ? (int) $row->entity_id : null,
                        'delivery_status' => 'failed',
                        'last_error_code' => $row->reason,
                        'occurred_at_utc' => $row->occurred_at_utc,
                        'retry' => $itemType === 'password_recovery'
                            ? ['method' => 'POST', 'url' => '/forgot-password', 'note' => 'User requests a fresh recovery link; Admin cannot re-send a single-use token.']
                            : ['method' => 'POST', 'url' => '/api/v1/invitations/otp/request', 'note' => 'Employee requests a fresh OTP, or Admin reissues the invitation for manual codes.'],
                    ];
                }
            }
        }

        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['occurred_at_utc'] ?? ''), (string) ($a['occurred_at_utc'] ?? '')));
        $items = array_slice($items, 0, $limit);

        return response()->json([
            'data' => $items,
            'meta' => ['counts' => $counts, 'total' => array_sum($counts), 'limit' => $limit],
        ]);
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

        // Attendance-exception alerts are HR-review work only. Old rows
        // sent to employees (no required_permission) are unwanted spam —
        // keep them out of the personal inbox; HR rows carry the
        // reconciliation permission and still show to reviewers.
        $query->where(static function ($notifications): void {
            $notifications->where('category', '<>', 'attendance_exception')
                ->orWhereNotNull('data->required_permission');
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
