<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeExitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmployeeExitController extends Controller
{
    public function index(Request $request, string $employee, EmployeeExitService $exits): JsonResponse
    {
        return response()->json(['data' => $exits->index($this->actor($request), (int) $employee)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, EmployeeExitService $exits): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'exit_type' => ['required', Rule::in(['resignation', 'termination', 'retirement', 'contract_end', 'other'])],
            'notice_given_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'last_working_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:notice_given_on'],
            'reason' => ['required', 'string', 'min:10', 'max:5000'], 'status' => ['prohibited'],
        ]);

        return response()->json(['data' => $exits->start($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function complete(Request $request, string $exit, EmployeeExitService $exits): JsonResponse
    {
        $data = $request->validate(['confirmation_reason' => ['required', 'string', 'min:20', 'max:2000']]);

        return response()->json(['data' => $exits->complete($this->actor($request), (int) $exit, $data['confirmation_reason'])])
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
