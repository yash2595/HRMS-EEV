<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Employees\OnboardingPayrollBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OnboardingPayrollBankController extends Controller
{
    public function show(Request $request, OnboardingPayrollBankService $service): JsonResponse
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, OnboardingPayrollBankService $service): JsonResponse
    {
        return response()->json(['data' => $service->save($request->user(), $request->all())])
            ->header('Cache-Control', 'no-store');
    }

    public function reviewDetails(Request $request, Employee $employee, OnboardingPayrollBankService $service): JsonResponse
    {
        return response()->json(['data' => $service->reviewDetails($request->user(), (int) $employee->id)])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function review(Request $request, Employee $employee, OnboardingPayrollBankService $service): JsonResponse
    {
        return response()->json(['data' => $service->review($request->user(), (int) $employee->id, $request->all())])
            ->header('Cache-Control', 'no-store');
    }
}
