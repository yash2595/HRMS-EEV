<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\Employees\LoginLocationDecisionService;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LoginRequirementsController
{
    public function __invoke(Request $request, LoginLocationDecisionService $decisions): JsonResponse
    {
        $data = $request->validate([
            'requirements_token' => ['required', 'string', 'min:40', 'max:100'],
        ]);
        $pending = $request->session()->pull('auth.login_requirements_pending');

        if (! is_array($pending)
            || ! is_string($pending['token_digest'] ?? null)
            || ! hash_equals($pending['token_digest'], hash('sha256', $data['requirements_token']))
            || ! hash_equals((string) ($pending['ip'] ?? ''), (string) ($request->ip() ?? ''))
            || ! is_string($pending['expires_at'] ?? null)
            || CarbonImmutable::parse($pending['expires_at'], 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            return response()->json(['message' => 'The sign-in location check expired. Start signing in again.'], 419)
                ->header('Cache-Control', 'no-store, private');
        }

        $user = User::query()->with('employee')->whereKey($pending['user_id'] ?? null)->first();
        if (! $user instanceof User || ! $user->canCompleteAuthentication()) {
            return response()->json(['message' => 'The sign-in location check expired. Start signing in again.'], 419)
                ->header('Cache-Control', 'no-store, private');
        }

        $decision = $decisions->decide($user, $request, CarbonImmutable::now('UTC'), null,
            (bool) ($pending['initial_setup'] ?? false));

        return response()->json([
            'data' => [
                'location_required' => (bool) $decision['location_required'],
                'reason_code' => $decision['reason_code'],
                'window_state' => $decision['window_state'],
                'message' => $decision['message'],
                'server_now_utc' => $decision['server_now_utc'],
                'max_accuracy_meters' => $decision['location_required']
                    ? app(PolicySettings::class)->loginLocationMaxAccuracyMeters()
                    : null,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public static function issueFor(Request $request, User $user, bool $initialSetup = false): string
    {
        $token = Str::random(64);
        $request->session()->put('auth.login_requirements_pending', [
            'user_id' => $user->getKey(),
            'token_digest' => hash('sha256', $token),
            'ip' => (string) ($request->ip() ?? ''),
            'expires_at' => CarbonImmutable::now('UTC')->addMinutes(2)->toIso8601String(),
            'initial_setup' => $initialSetup,
        ]);

        return $token;
    }
}
