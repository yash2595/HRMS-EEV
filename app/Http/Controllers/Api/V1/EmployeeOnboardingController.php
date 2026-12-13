<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Employees\EmployeeOnboardingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\TransientToken;

class EmployeeOnboardingController extends Controller
{
    public function show(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $record = $onboarding->record($request->user());

        return response()->json(['data' => [
            'stage' => $onboarding->stage($request->user()),
            'review_notes' => $record?->review_notes,
        ]])->header('Cache-Control', 'no-store');
    }

    public function password(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed'],
        ]);
        $onboarding->resetPassword($request->user(), $data['current_password'], $data['password']);
        $currentAccessToken = $request->user()->currentAccessToken();
        $updatedUser = $request->user()->fresh();
        if ($currentAccessToken instanceof TransientToken) {
            $updatedUser->withAccessToken($currentAccessToken);
        }
        Auth::guard('web')->setUser($updatedUser);
        Auth::setUser($updatedUser);
        $request->setUserResolver(static fn (?string $guard = null) => $updatedUser);
        if ($request->hasSession()) {
            $request->session()->put([
                'password_hash_web' => $updatedUser->getAuthPassword(),
                'password_hash_sanctum' => $updatedUser->getAuthPassword(),
            ]);
        }

        return response()->json(['message' => 'Password updated.'])->header('Cache-Control', 'no-store');
    }

    public function profile(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $onboarding->profileSubmitted($request->user());

        return $this->show($request, $onboarding);
    }

    public function submit(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $onboarding->submit($request->user());

        return $this->show($request, $onboarding);
    }

    public function review(Request $request, int $employee, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'correction_required', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:2000', 'required_unless:decision,approved'],
        ]);
        $onboarding->review($request->user(), $employee, $data['decision'], $data['notes'] ?? null);

        return response()->json(['message' => 'Onboarding reviewed.']);
    }

    public function reviewDetails(Request $request, int $employee, EmployeeOnboardingService $onboarding): JsonResponse
    {
        return response()->json(['data' => $onboarding->reviewDetails($request->user(), $employee)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function reviewQueue(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $onboarding->reviewQueue($request->user(), (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'no-store');
    }
}
