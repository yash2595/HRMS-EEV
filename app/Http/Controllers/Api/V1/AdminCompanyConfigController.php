<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\CompanyConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminCompanyConfigController extends Controller
{
    public function companyProfiles(Request $request, CompanyConfigService $config): JsonResponse
    {
        return response()->json(['data' => $config->companyProfiles($this->actor($request))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function storeCompanyProfile(Request $request, CompanyConfigService $config): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/'],
            ...$this->companyProfileRules(required: true),
        ]);

        return response()->json(['data' => $config->createCompanyProfile($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateCompanyProfile(Request $request, string $profile, CompanyConfigService $config): JsonResponse
    {
        $data = $request->validate($this->companyProfileRules(required: false));

        return response()->json(['data' => $config->updateCompanyProfile($this->actor($request), (int) $profile, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function incentiveRules(Request $request, CompanyConfigService $config): JsonResponse
    {
        return response()->json(['data' => $config->incentiveRules($this->actor($request))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function storeIncentiveRule(Request $request, CompanyConfigService $config): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:160'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'eligibility_and_calculation_rules' => ['required', 'array'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'retired'])],
        ]);

        return response()->json(['data' => $config->createIncentiveRule($this->actor($request), $data)], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateIncentiveRule(Request $request, string $rule, CompanyConfigService $config): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'eligibility_and_calculation_rules' => ['sometimes', 'array'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'retired'])],
        ]);

        return response()->json(['data' => $config->updateIncentiveRule($this->actor($request), (int) $rule, $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function policyValues(Request $request, CompanyConfigService $config): JsonResponse
    {
        return response()->json(['data' => $config->policyValues($this->actor($request))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updatePolicyValues(Request $request, CompanyConfigService $config): JsonResponse
    {
        $data = $request->validate([
            'probation_period_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
            'location_notice_text' => ['sometimes', 'string', 'min:20', 'max:5000'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        return response()->json(['data' => $config->updatePolicyValues($this->actor($request), $data)])
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function companyProfileRules(bool $required): array
    {
        $sometimes = $required ? [] : ['sometimes'];

        return [
            'legal_name' => [...($required ? ['required'] : ['sometimes']), 'string', 'max:190'],
            'display_name' => [...$sometimes, 'nullable', 'string', 'max:190'],
            'registration_number' => [...$sometimes, 'nullable', 'string', 'max:80'],
            'support_email' => [...$sometimes, 'nullable', 'email', 'max:254'],
            'support_phone' => [...$sometimes, 'nullable', 'string', 'max:32'],
            'address' => [...$sometimes, 'nullable', 'string', 'max:255'],
            'business_timezone' => [...$sometimes, 'nullable', 'string', 'timezone'],
            'default_currency' => [...$sometimes, 'nullable', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'status' => [...$sometimes, Rule::in(['active', 'inactive'])],
        ];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
