<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingPersonalInformation;
use Illuminate\Http\Request;

class OnboardingPersonalInformationController extends Controller
{
    public function show(Request $request, OnboardingPersonalInformation $service)
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, OnboardingPersonalInformation $service)
    {
        return response()->json(['data' => $service->update($request->user(), $request->all())])->header('Cache-Control', 'no-store');
    }
}
