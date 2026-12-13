<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use App\Services\Employees\SystemAccessSessionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\LoginResponse;

class AuthenticationLoginResponse implements LoginResponse
{
    public function toResponse($request): JsonResponse
    {
        $user = $request->user('web');

        $desktopCompanion = null;
        if ($user instanceof User) {
            if ($user->two_factor_confirmed_at !== null) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $mode = $request->session()->pull('auth.login_mode_pending');
            $request->session()->forget('auth.login_location_captured_at');
            $location = $request->session()->pull('auth.login_location_payload');
            $setupUserId = (int) $request->session()->pull('auth.initial_organization_setup_pending', 0);
            $initialSetup = $setupUserId === (int) $user->getKey()
                && app(InitialOrganizationSetupService::class)->mayStart($user);
            if (! in_array($mode, ['location', 'wfh_exempt', 'off_hours', 'shift_not_configured', 'role_exempt', 'on_duty_exempt', 'leave_exempt', 'hr_exempt'], true)) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }
            if ($setupUserId !== 0 && ! $initialSetup) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            $exempt = $mode === 'wfh_exempt';
            try {
                DB::transaction(function () use ($user, $request, $location, $exempt, $initialSetup, $mode): void {
                    app(SystemAccessSessionService::class)->recordLogin($user, $request, $initialSetup || $mode !== 'location' ? null : (is_array($location) ? $location : null));
                    $action = $initialSetup ? 'auth.initial_organization_setup' : match ($mode) {
                        'wfh_exempt' => 'auth.wfh_exemption_used',
                        'off_hours' => 'auth.location_not_required_off_hours',
                        'shift_not_configured' => 'auth.login_shift_not_configured',
                        'role_exempt' => 'auth.non_office_role_location_exemption_used',
                        'on_duty_exempt' => 'auth.official_duty_location_exemption_used',
                        'leave_exempt' => 'auth.approved_leave_location_exemption_used',
                        'hr_exempt' => 'auth.hr_location_exemption_used',
                        default => 'auth.location_login',
                    };
                    app(AuthenticationSecurityAudit::class)->record($user, $action);
                }, 3);
            } catch (\Throwable) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Authentication is temporarily unavailable.'], 503);
            }

            if ($exempt) {
                $request->session()->put('auth.wfh_exempt', $user->id);
            } else {
                $request->session()->forget('auth.wfh_exempt');
            }
            if ($initialSetup) {
                app(InitialOrganizationSetupService::class)->markPending($request, $user);
            } else {
                app(InitialOrganizationSetupService::class)->clear($request);
            }
            $request->session()->forget(['auth.field_duty_id', 'auth.field_duty_pending']);

            User::query()
                ->whereKey($user->getKey())
                ->where('account_status', 'active')
                ->update(['last_login_at' => CarbonImmutable::now('UTC')]);

            if (! $initialSetup) {
                try {
                    $desktopCompanion = app(DesktopSessionHandoffService::class)->issueForAuthenticatedSession($user, $request);
                } catch (\Throwable) {
                    // Desktop discovery is optional and must never change a successful login response.
                }
            }
        }

        $response = ['message' => 'Authenticated.'];
        if ($desktopCompanion !== null) {
            $response['desktop_companion'] = $desktopCompanion;
        }
        // H5 grace mode: the user's role requires MFA but none is
        // enrolled. Login succeeded; the frontend must direct the user to
        // enrol from the Security page.
        if ($request->session()->pull('auth.mfa_required_missing', false)) {
            $response['mfa_required'] = true;
            $response['mfa_enrol_url'] = '/security';
        }

        return response()->json($response)->header('Cache-Control', 'no-store, private');
    }
}
