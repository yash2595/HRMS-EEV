<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoginActivityController extends Controller
{
    /**
     * Admin/HR view of every login/logout event. Same gate as the admin
     * login/logout attendance view (attendance.history.view.all).
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('attendance.history.view.all'), 403);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'event' => ['sometimes', 'string', 'in:login,logout'],
            'location_result' => ['sometimes', 'string', 'in:verified,not_provided,outside_geofence,inaccurate,unavailable,replaced_by_new_login'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->query($filters)
            ->paginate((int) ($filters['per_page'] ?? 25))
            ->appends($request->query());

        return response()->json(['data' => $this->present($page->items()), 'meta' => $this->meta($page)]);
    }

    /** The signed-in user's own login/logout events. */
    public function own(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        $filters = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'event' => ['sometimes', 'string', 'in:login,logout'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $filters['user_id'] = (int) $actor->getKey();

        $page = $this->query($filters)
            ->paginate((int) ($filters['per_page'] ?? 25))
            ->appends($request->query());

        return response()->json(['data' => $this->present($page->items()), 'meta' => $this->meta($page)]);
    }

    /** @param array<string, mixed> $filters */
    private function query(array $filters): Builder
    {
        $query = LoginActivity::query()
            ->with(['user:id,name,email', 'employee:id,user_id,employee_number'])
            ->orderByDesc('occurred_at_utc')
            ->orderByDesc('id');

        if (isset($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }
        if (isset($filters['event'])) {
            $query->where('event', $filters['event']);
        }
        if (isset($filters['location_result'])) {
            $query->where('location_result', $filters['location_result']);
        }
        if (isset($filters['from'])) {
            $query->where('occurred_at_utc', '>=', $filters['from'].' 00:00:00');
        }
        if (isset($filters['to'])) {
            $query->where('occurred_at_utc', '<=', $filters['to'].' 23:59:59');
        }

        return $query;
    }

    /** @param list<LoginActivity> $rows */
    private function present(array $rows): array
    {
        return array_map(static fn (LoginActivity $row): array => [
            'id' => (int) $row->getKey(),
            'user_id' => (int) $row->user_id,
            'user_name' => $row->user?->name,
            'user_email' => $row->user?->email,
            'employee_id' => $row->employee_id === null ? null : (int) $row->employee_id,
            'employee_number' => $row->employee?->employee_number,
            'system_access_session_id' => $row->system_access_session_id === null ? null : (int) $row->system_access_session_id,
            'event' => $row->event,
            'ip_address' => $row->ip_address,
            'client_type' => $row->client_type,
            'location_result' => $row->location_result,
            'latitude' => $row->latitude === null ? null : (float) $row->latitude,
            'longitude' => $row->longitude === null ? null : (float) $row->longitude,
            'accuracy_meters' => $row->accuracy_meters === null ? null : (float) $row->accuracy_meters,
            'occurred_at_utc' => $row->occurred_at_utc?->toIso8601String(),
        ], $rows);
    }

    /** @param \Illuminate\Contracts\Pagination\LengthAwarePaginator $page */
    private function meta($page): array
    {
        return [
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
