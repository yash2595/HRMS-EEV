<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Services\Employees\OnboardingAddressService;
use Illuminate\Http\Request;

class OnboardingAddressController extends Controller
{
    public function show(Request $request, OnboardingAddressService $service)
    {
        return response()->json(['data' => $service->show($request->user())])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, OnboardingAddressService $service)
    {
        return response()->json(['data' => $service->save($request->user(), $request->all())])->header('Cache-Control', 'no-store');
    }
}
