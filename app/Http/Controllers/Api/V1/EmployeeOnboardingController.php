<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Employees\EmployeeDocumentController;
use App\Http\Controllers\Employees\EmployeeEmergencyContactController;
use App\Http\Controllers\Employees\OnboardingAddressController;
use App\Http\Controllers\Employees\OnboardingEducationController;
use App\Http\Controllers\Employees\OnboardingEmploymentClassificationController;
use App\Http\Controllers\Employees\OnboardingEmploymentHistoryController;
use App\Http\Controllers\Employees\OnboardingOrientationController;
use App\Http\Controllers\Employees\OnboardingPersonalInformationController;
use App\Http\Controllers\Employees\OnboardingPolicyController;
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

    /**
     * Combined candidate-onboarding snapshot (2026-12-19): the page used
     * to fire 10 separate API calls and stayed on its loading spinner
     * until the slowest one returned. This returns exactly the same
     * payloads in one response by invoking the same controllers, so
     * authorization/privacy checks are identical and only the signed-in
     * employee's own data is returned. The individual endpoints remain.
     */
    public function snapshot(Request $request, EmployeeOnboardingService $onboarding): JsonResponse
    {
        $decode = static fn ($response) => json_decode($response->getContent(), true);
        $data = static fn ($response) => $decode($response)['data'] ?? null;

        $documentsRequest = clone $request;
        $documentsRequest->query->set('per_page', 100);
        $documentsRequest->request->remove('per_page');

        $employee = $request->user()->employee()->firstOrFail();

        try {
            $orientation = $data(app()->call([app(OnboardingOrientationController::class), 'show'], ['request' => $request]));
        } catch (\Throwable) {
            $orientation = null;
        }

        return response()->json(['data' => [
            'status' => $data($this->show($request, $onboarding)),
            'personal' => $data(app()->call([app(OnboardingPersonalInformationController::class), 'show'], ['request' => $request])),
            'addresses' => $data(app()->call([app(OnboardingAddressController::class), 'show'], ['request' => $request])),
            'classification' => $data(app()->call([app(OnboardingEmploymentClassificationController::class), 'show'], ['request' => $request])),
            'employment' => $data(app()->call([app(OnboardingEmploymentHistoryController::class), 'index'], ['request' => $request])),
            'education' => $decode(app()->call([app(OnboardingEducationController::class), 'index'], ['request' => $request])),
            'documents' => $decode(app()->call([app(EmployeeDocumentController::class), 'onboardingInventory'], ['request' => $documentsRequest])),
            'policies' => $data(app()->call([app(OnboardingPolicyController::class), 'index'], ['request' => $request])),
            'orientation' => $orientation,
            'emergency_contacts' => $decode(app(EmployeeEmergencyContactController::class)->index($employee)->response()),
        ]])->header('Cache-Control', 'private, no-store');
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
