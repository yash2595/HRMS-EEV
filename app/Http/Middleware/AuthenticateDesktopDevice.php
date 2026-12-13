<?php

namespace App\Http\Middleware;

use App\Models\DesktopDevice;
use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDesktopDevice
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        if (! $user instanceof User || ! $token instanceof PersonalAccessToken
            || $token->abilities !== ['desktop:companion']) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $device = DesktopDevice::query()
            ->with(['employee.user'])
            ->where('access_token_id', $token->getKey())
            ->where('status', 'active')
            ->first();

        if (
            $device === null
            || $token->name !== 'desktop-device-'.$device->getKey()
            || $device->employee === null
            || (int) $device->employee->user_id !== (int) $user->getKey()
            || $device->employee->status !== 'active'
            || $device->employee->archived_at !== null
            || $device->employee->employment_ended_at !== null
            || ! $user->canCompleteAuthentication()
            || ! $this->hasEligibleOnboardingAndJoiningDate($user)
            || $device->credential_expires_at_utc === null
            || $device->credential_expires_at_utc->lessThanOrEqualTo(CarbonImmutable::now('UTC'))
            || ($token->expires_at !== null && $token->expires_at->lessThanOrEqualTo(CarbonImmutable::now('UTC')))
        ) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->attributes->set('desktop.device', $device);
        $workspaceRoleId = app(DesktopSessionHandoffService::class)
            ->activeWorkspaceRoleIdForDevice($device, $user, CarbonImmutable::now('UTC'));
        if ($workspaceRoleId !== null) {
            $request->attributes->set('workspace.user_id', (int) $user->getKey());
            $request->attributes->set('workspace.role_id', $workspaceRoleId);
            $request->attributes->set('workspace.invalidated', false);
        }

        return $next($request);
    }

    private function hasEligibleOnboardingAndJoiningDate(User $user): bool
    {
        try {
            return app(DesktopSessionHandoffService::class)
                ->isEligibleForDesktopAccess($user, CarbonImmutable::now('UTC'));
        } catch (\Throwable) {
            return false;
        }
    }
}
