<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DecideEmployeeWfhRequest;
use App\Http\Requests\Api\V1\StoreEmployeeWfhRequest;
use App\Http\Resources\Api\V1\EmployeeWfhRequestResource;
use App\Models\User;
use App\Services\Employees\EmployeeWfhRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeWfhRequestController extends Controller
{
    public function index(Request $request, EmployeeWfhRequestService $requests): AnonymousResourceCollection
    {
        return EmployeeWfhRequestResource::collection($requests->ownRequests($this->user($request), $request->integer('per_page', 20)));
    }

    public function reportingIndex(Request $request, EmployeeWfhRequestService $requests): AnonymousResourceCollection
    {
        return EmployeeWfhRequestResource::collection($requests->reportingRequests($this->user($request), $request->integer('per_page', 20)));
    }

    public function store(StoreEmployeeWfhRequest $request, EmployeeWfhRequestService $requests): JsonResponse
    {
        $record = $requests->submit($this->user($request), $request->validated());

        return (new EmployeeWfhRequestResource($record))->response()->setStatusCode(201);
    }

    public function approve(DecideEmployeeWfhRequest $request, int $wfhRequest, EmployeeWfhRequestService $requests): EmployeeWfhRequestResource
    {
        return new EmployeeWfhRequestResource($requests->approve($this->user($request), $wfhRequest, $request->validated('reason')));
    }

    public function reject(DecideEmployeeWfhRequest $request, int $wfhRequest, EmployeeWfhRequestService $requests): EmployeeWfhRequestResource
    {
        return new EmployeeWfhRequestResource($requests->reject($this->user($request), $wfhRequest, (string) $request->validated('reason')));
    }

    public function cancel(Request $request, int $wfhRequest, EmployeeWfhRequestService $requests): EmployeeWfhRequestResource
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return new EmployeeWfhRequestResource($requests->cancel($this->user($request), $wfhRequest, $data['reason'] ?? null));
    }

    public function revoke(Request $request, int $wfhRequest, EmployeeWfhRequestService $requests): EmployeeWfhRequestResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return new EmployeeWfhRequestResource($requests->revoke($this->user($request), $wfhRequest, $data['reason']));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
