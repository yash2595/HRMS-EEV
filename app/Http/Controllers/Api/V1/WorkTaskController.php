<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WorkTasks\WorkTaskDeclineNotAllowed;
use App\Services\WorkTasks\WorkTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Anyone-to-anyone work tasks + deadline extension (2026-12-14).
 * Contract documented in WorkTaskService; all authorization is
 * hierarchy-driven there (no permission gate: anyone can assign).
 */
class WorkTaskController extends Controller
{
    public function __construct(private readonly WorkTaskService $tasks) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:10000'],
            'assignee_employee_id' => ['required', 'integer', 'min:1'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'priority' => ['required', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'project_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $task = $this->tasks->create($this->actor($request), $data);

        return response()->json(['data' => $this->tasks->present($task)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['sometimes', Rule::in(['mine', 'assigned_by_me', 'team'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        // data keeps its previous shape (plain list); meta is additive.
        return response()->json($this->tasks->list(
            $this->actor($request),
            $data['scope'] ?? 'mine',
            (int) ($data['per_page'] ?? 100),
            (int) ($data['page'] ?? 1),
        ));
    }

    public function show(Request $request, string $task): JsonResponse
    {
        return response()->json(['data' => $this->tasks->detail($this->actor($request), (int) $task)]);
    }

    public function update(Request $request, string $task): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['not_started', 'in_progress', 'done'])],
            'progress_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
        ]);

        return response()->json(['data' => $this->tasks->updateProgress($this->actor($request), (int) $task, $data)]);
    }

    public function updateDetails(Request $request, string $task): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:190'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'due_date' => ['sometimes', 'date_format:Y-m-d'],
            'priority' => ['sometimes', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'assignee_employee_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $this->tasks->updateDetails($this->actor($request), (int) $task, $data)]);
    }

    public function destroy(Request $request, string $task): JsonResponse
    {
        $this->tasks->delete($this->actor($request), (int) $task);

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function decline(Request $request, string $task): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        try {
            $result = $this->tasks->decline($this->actor($request), (int) $task, $data['reason']);
        } catch (WorkTaskDeclineNotAllowed $exception) {
            return response()->json([
                'code' => WorkTaskDeclineNotAllowed::ERROR_CODE,
                'message' => $exception->getMessage(),
            ], 403);
        }

        return response()->json(['data' => $result]);
    }

    public function addComment(Request $request, string $task): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:10000'],
        ]);

        return response()->json(
            ['data' => $this->tasks->addComment($this->actor($request), (int) $task, $data['body'])], 201);
    }

    public function requestExtension(Request $request, string $task): JsonResponse
    {
        $data = $this->validateExtension($request);

        return response()->json(
            ['data' => $this->tasks->requestExtension($this->actor($request), (int) $task, $data)], 201);
    }

    public function forwardExtension(Request $request, string $extension): JsonResponse
    {
        $data = $request->validate([
            'support' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->tasks->forwardExtension(
            $this->actor($request), (int) $extension, (bool) $data['support'], $data['note'] ?? null)]);
    }

    public function approveExtension(Request $request, string $extension): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->tasks->decideExtension(
            $this->actor($request), (int) $extension, true, $data['reason'] ?? null)]);
    }

    public function rejectExtension(Request $request, string $extension): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->tasks->decideExtension(
            $this->actor($request), (int) $extension, false, $data['reason'] ?? null)]);
    }

    public function extensionInbox(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['sometimes', Rule::in(['pending_for_me'])],
        ]);

        return response()->json(['data' => $this->tasks->pendingExtensionsForMe($this->actor($request))]);
    }

    public function forDate(Request $request, string $date): JsonResponse
    {
        return response()->json(['data' => $this->tasks->tasksForDate($this->actor($request), $date)]);
    }

    public function requestProjectExtension(Request $request, string $project): JsonResponse
    {
        $data = $this->validateExtension($request);

        return response()->json(
            ['data' => $this->tasks->requestProjectExtension($this->actor($request), (int) $project, $data)], 201);
    }

    public function projectExtensionHistory(Request $request, string $project): JsonResponse
    {
        return response()->json(
            ['data' => $this->tasks->projectExtensionHistory($this->actor($request), (int) $project)]);
    }

    public function requestProjectTaskExtension(Request $request, string $project, string $task): JsonResponse
    {
        $data = $this->validateExtension($request);

        return response()->json(['data' => $this->tasks->requestProjectTaskExtension(
            $this->actor($request), (int) $project, (int) $task, $data)], 201);
    }

    /** @return array{reason: string, progress_percent: int, proposed_due_date: string} */
    private function validateExtension(Request $request): array
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'progress_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'proposed_due_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $data['progress_percent'] = (int) $data['progress_percent'];

        return $data;
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
