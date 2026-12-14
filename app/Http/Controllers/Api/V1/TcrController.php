<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Attendance\TcrDraftService;
use App\Services\Attendance\TcrWorkflowService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TcrController extends Controller
{
    public function show(Request $request, string $workDate, TcrDraftService $drafts): JsonResponse
    {
        validator(['work_date' => $workDate], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();

        return response()->json(['data' => $drafts->show($this->actor($request), $workDate)]);
    }

    public function save(Request $request, string $workDate, TcrDraftService $drafts): JsonResponse
    {
        validator(['work_date' => $workDate], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();
        $data = $request->validate([
            'entries' => ['required', 'array', 'max:50'],
            'entries.*' => ['required', 'array:project_id,project_task_id,work_task_id,work_description,work_completed,start_time,hours,minutes,additional_allocation,remarks'],
            'entries.*.project_id' => ['nullable', 'integer', 'min:1'],
            'entries.*.project_task_id' => ['nullable', 'integer', 'min:1'],
            'entries.*.work_task_id' => ['nullable', 'integer', 'min:1'],
            'entries.*.work_description' => ['required', 'string', 'max:1000'],
            'entries.*.work_completed' => ['nullable', 'string', 'max:10000'],
            'entries.*.start_time' => ['nullable', 'date_format:H:i'],
            'entries.*.hours' => ['required', 'integer', 'min:0', 'max:24'],
            'entries.*.minutes' => ['required', 'integer', 'min:0', 'max:59'],
            'entries.*.additional_allocation' => ['nullable', 'string', 'max:190'],
            'entries.*.remarks' => ['nullable', 'string', 'max:5000'],
            'entries.*.id' => ['prohibited'], 'entries.*.entry_number' => ['prohibited'],
            'entries.*.allocator_user_id' => ['prohibited'], 'employee_id' => ['prohibited'],
            'work_timezone' => ['prohibited'], 'status' => ['prohibited'], 'version' => ['prohibited'],
        ]);

        return response()->json(['data' => $drafts->save($this->actor($request), $workDate, $data['entries'])]);
    }

    public function prepare(Request $request, string $workDate, TcrDraftService $drafts): JsonResponse
    {
        validator(['work_date' => $workDate], ['work_date' => ['required', 'date_format:Y-m-d']])->validate();

        return response()->json(['data' => $drafts->prepareFromEvidence($this->actor($request), $workDate)]);
    }

    public function history(Request $request, TcrDraftService $drafts): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to']), absolute: true) > 366) {
            abort(422, 'History date range cannot exceed 366 days.');
        }

        return response()->json($drafts->history($this->actor($request), $data['from'], $data['to'], (int) ($data['per_page'] ?? 30)));
    }

    public function submit(Request $request, string $report, TcrWorkflowService $workflow): JsonResponse
    {
        return response()->json(['data' => $workflow->submit($this->actor($request), (int) $report)]);
    }

    public function revise(Request $request, string $report, TcrWorkflowService $workflow): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'entries' => ['prohibited'], 'employee_id' => ['prohibited'], 'work_date' => ['prohibited'],
            'status' => ['prohibited'], 'version' => ['prohibited'],
        ]);

        return response()->json(['data' => $workflow->revise($this->actor($request), (int) $report, $data['reason'])], 201);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
