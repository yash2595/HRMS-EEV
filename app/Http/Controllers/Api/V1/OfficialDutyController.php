<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\OfficialDutyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficialDutyController extends Controller
{
    public function index(Request $request, OfficialDutyService $service): JsonResponse
    {
        return response()->json($service->own($this->actor($request), $request->integer('per_page', 20)));
    }

    public function review(Request $request, OfficialDutyService $service): JsonResponse
    {
        return response()->json($service->review($this->actor($request), $request->integer('per_page', 20)));
    }

    public function store(Request $request, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate($this->requestRules());

        return response()->json($service->submit($this->actor($request), $data), 201);
    }

    public function assign(Request $request, int $employee, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate($this->requestRules());

        return response()->json($service->submit($this->actor($request), $data, $employee), 201);
    }

    public function decide(Request $request, int $duty, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000'],
            'field_access_approved' => ['sometimes', 'boolean'],
        ]);

        return response()->json($service->decide($this->actor($request), $duty,
            $data['decision'], $data['reason'] ?? null, (bool) ($data['field_access_approved'] ?? false)));
    }

    public function cancel(Request $request, int $duty, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return response()->json($service->cancel($this->actor($request), $duty, $data['reason'] ?? null));
    }

    public function revoke(Request $request, int $duty, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return response()->json($service->revoke($this->actor($request), $duty, $data['reason']));
    }

    public function correct(Request $request, int $duty, OfficialDutyService $service): JsonResponse
    {
        $data = $request->validate($this->requestRules() + [
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return response()->json($service->correct($this->actor($request), $duty, $data, $data['reason']));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    private function requestRules(): array
    {
        return [
            'employee_id' => ['prohibited'], 'requested_by_user_id' => ['prohibited'],
            'status' => ['prohibited'], 'field_access_approved' => ['prohibited'],
            'duty_date' => ['required', 'date_format:Y-m-d'],
            'period_type' => ['required', 'in:full_day,partial_day'],
            'work_timezone' => ['required', 'timezone:all', 'max:64'],
            'purpose' => ['required', 'string', 'max:4000'],
            'work_description' => ['nullable', 'string', 'max:4000'],
            'supporting_document_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'intervals' => ['required', 'array', 'min:1', 'max:12'],
            'intervals.*.starts_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'intervals.*.ends_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'intervals.*.visit_location' => ['required', 'string', 'max:255'],
            'intervals.*.work_description' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
