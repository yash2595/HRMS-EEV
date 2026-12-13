<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\NoticeManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class NoticeController extends Controller
{
    public function index(Request $request, NoticeManagementService $notices): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json($notices->visible($this->actor($request), (int) ($data['per_page'] ?? 30)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function manageIndex(Request $request, NoticeManagementService $notices): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'scheduled', 'published', 'expired', 'withdrawn'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($notices->manageIndex($this->actor($request), $data['status'] ?? null,
            (int) ($data['per_page'] ?? 30)))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, NoticeManagementService $notices): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:190'],
            'body' => ['required', 'string', 'min:10', 'max:10000'],
            'audience_type' => ['required', Rule::in(['all', 'department', 'team', 'selected_employees'])],
            'department_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'team_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'employee_ids' => ['sometimes', 'array', 'max:100'],
            'employee_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'status' => ['prohibited'], 'created_by_user_id' => ['prohibited'],
        ]);

        return response()->json(['data' => $notices->create($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function publish(Request $request, string $notice, NoticeManagementService $notices): JsonResponse
    {
        $data = $request->validate([
            'publish_at_utc' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:s\Z'],
            'expires_at_utc' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i:s\Z'],
        ]);

        return response()->json(['data' => $notices->publish($this->actor($request), (int) $notice, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function withdraw(Request $request, string $notice, NoticeManagementService $notices): JsonResponse
    {
        return response()->json(['data' => $notices->withdraw($this->actor($request), (int) $notice)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function markRead(Request $request, string $notice, NoticeManagementService $notices): Response
    {
        $notices->markRead($this->actor($request), (int) $notice);

        return response('', 204)->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
