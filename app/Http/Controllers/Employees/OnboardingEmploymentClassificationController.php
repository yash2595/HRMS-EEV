<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingEmploymentClassificationService;
use Illuminate\Http\Request;

class OnboardingEmploymentClassificationController extends Controller
{
    public function show(Request $request, OnboardingEmploymentClassificationService $service)
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, OnboardingEmploymentClassificationService $service)
    {
        return response()->json(['data' => $service->update($request->user(), $request->all())])->header('Cache-Control', 'no-store');
    }
}
