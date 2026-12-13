<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\EmployeeImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeImportController extends Controller
{
    public function preview(Request $request, EmployeeImportService $imports): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,xlsx'],
            'status' => ['prohibited'], 'employee_id' => ['prohibited'],
        ]);

        return response()->json($imports->preview($this->actor($request), $data['file']), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirm(Request $request, string $batch, EmployeeImportService $imports): JsonResponse
    {
        $request->validate(['employee_ids' => ['prohibited'], 'status' => ['prohibited']]);

        return response()->json($imports->confirm($this->actor($request), (int) $batch))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $batch, EmployeeImportService $imports): JsonResponse
    {
        return response()->json($imports->show($this->actor($request), (int) $batch))
            ->header('Cache-Control', 'private, no-store');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
