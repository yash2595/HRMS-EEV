<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ai\HrmsAiAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AiAssistantController extends Controller
{
    public function capabilities(Request $request, HrmsAiAssistantService $assistant): JsonResponse
    {
        return response()->json(['data' => $assistant->capabilities($this->actor($request))]);
    }

    public function assist(Request $request, HrmsAiAssistantService $assistant): JsonResponse
    {
        $allowed = ['feature', 'question', 'work_date', 'document_id', 'meeting_id', 'project_id', 'from', 'to'];
        if (array_diff(array_keys($request->all()), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'The assistant accepts only the declared feature fields.']);
        }

        $data = $request->validate([
            'feature' => ['required', 'string', Rule::in([
                'tcr_draft', 'policy_question', 'document_extract', 'meeting_assist',
                'task_assignment_suggestions', 'finance_insights',
            ])],
            'question' => ['required_if:feature,policy_question', 'nullable', 'string', 'min:3', 'max:1200'],
            'work_date' => ['required_if:feature,tcr_draft', 'nullable', 'date_format:Y-m-d'],
            'document_id' => ['required_if:feature,document_extract', 'nullable', 'integer', 'min:1'],
            'meeting_id' => ['required_if:feature,meeting_assist', 'nullable', 'integer', 'min:1'],
            'project_id' => ['required_if:feature,finance_insights', 'nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to', 'before_or_equal:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);

        return response()->json(['data' => $assistant->assist($this->actor($request), $data)]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
