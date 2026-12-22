<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Support\FastPagination;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin/HR visibility into rejected desktop sync intervals. Read-only:
 * there is no requeue — a rejected interval is refused evidence and
 * corrections go through the attendance-correction flow.
 */
class DesktopSyncRejectionController
{
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $filters = $request->validate([
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'error_code' => ['sometimes', 'string', 'max:64'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = DB::table('desktop_sync_rejections')
            ->leftJoin('employees', 'employees.id', '=', 'desktop_sync_rejections.employee_id')
            ->orderByDesc('desktop_sync_rejections.id');
        if (isset($filters['employee_id'])) {
            $query->where('desktop_sync_rejections.employee_id', (int) $filters['employee_id']);
        }
        if (isset($filters['error_code'])) {
            $query->where('desktop_sync_rejections.error_code', $filters['error_code']);
        }
        $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if (isset($filters['from'])) {
            $query->where('desktop_sync_rejections.created_at', '>=',
                CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc()->format('Y-m-d H:i:s.u'));
        }
        if (isset($filters['to'])) {
            $query->where('desktop_sync_rejections.created_at', '<',
                CarbonImmutable::parse($filters['to'], $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u'));
        }

        $page = FastPagination::paginate($query, (int) ($filters['per_page'] ?? 50), [
            'desktop_sync_rejections.id',
            'desktop_sync_rejections.employee_id',
            'employees.employee_number',
            'desktop_sync_rejections.desktop_device_id',
            'desktop_sync_rejections.client_event_uuid',
            'desktop_sync_rejections.error_code',
            'desktop_sync_rejections.message',
            'desktop_sync_rejections.interval_started_at_utc',
            'desktop_sync_rejections.interval_ended_at_utc',
            'desktop_sync_rejections.created_at',
        ]);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
