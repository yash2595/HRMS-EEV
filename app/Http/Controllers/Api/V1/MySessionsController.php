<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Employees\MfaSessionVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * "My sessions & devices" (Group 5, Dec 2026): the signed-in user sees
 * their active web sessions, API tokens and paired desktop devices, and
 * can revoke any of them. Revocation is real server-side invalidation:
 * - web session: the system access session is closed (status=revoked)
 *   AND its exact `sessions` row is deleted, so the browser cookie stops
 *   authenticating on the next request;
 * - API token: the Sanctum personal_access_tokens row is deleted, so the
 *   next call with it gets 401;
 * - desktop device: the existing DesktopDeviceService revoke (token
 *   expiry + status=revoked) via POST /api/v1/desktop/devices/{id}/revoke.
 */
class MySessionsController extends Controller
{
    public function index(Request $request, DesktopDeviceService $devices): JsonResponse
    {
        $user = $request->user();
        // MFA-enrolled cookie users: canAuthenticate() is false by design
        // (it means "no MFA step outstanding"), so a verified MFA web
        // session must also pass — otherwise every MFA user 401s here
        // despite being fully signed in. Bearer-only MFA users (no MFA
        // session proof) still fail closed.
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $employee = Employee::query()->where('user_id', $user->getKey())->first();
        $currentFingerprint = $request->hasSession()
            ? hash('sha256', $request->session()->getId())
            : null;

        $webSessions = [];
        if ($employee !== null) {
            $webSessions = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->orderByDesc('logged_in_at_utc')
                ->limit(20)
                ->get()
                ->map(static fn ($row): array => [
                    'id' => (int) $row->id,
                    'type' => 'web',
                    'status' => $row->status,
                    'logged_in_at_utc' => $row->logged_in_at_utc,
                    'logged_out_at_utc' => $row->logged_out_at_utc,
                    'closure_reason' => $row->closure_reason ?? null,
                    'ip_address' => $row->ip_address,
                    'browser_information' => $row->browser_information,
                    'device_information' => $row->device_information,
                    'is_current' => $currentFingerprint !== null && hash_equals((string) $row->session_fingerprint, $currentFingerprint),
                ])->all();
        }

        $currentToken = $request->user()->currentAccessToken();
        $apiTokens = $user->tokens()->orderByDesc('created_at')->limit(20)->get()
            ->map(static function (PersonalAccessToken $token) use ($currentToken): array {
                // Cookie sessions authenticate with a TransientToken,
                // which has no id: only a real API token can be "the
                // current token". (Calling getKey() on a TransientToken
                // 500d this endpoint for every browser session — the
                // token list is only reachable by Bearer before this fix.)
                $isCurrent = $currentToken instanceof PersonalAccessToken
                    && (int) $currentToken->getKey() === (int) $token->getKey();

                return [
                    'id' => (int) $token->getKey(),
                    'type' => 'api_token',
                    'name' => $token->name,
                    'abilities' => $token->abilities,
                    'created_at' => $token->created_at?->toIso8601String(),
                    'last_used_at' => $token->last_used_at?->toIso8601String(),
                    'expires_at' => $token->expires_at?->toIso8601String(),
                    'is_current' => $isCurrent,
                ];
            })->all();

        $desktopDevices = [];
        try {
            $desktopDevices = $devices->ownDevices($user);
        } catch (\Throwable) {
            // Devices are optional on this page: a user without the
            // desktop permission (or without an employee record) still
            // sees their web sessions and API tokens.
            $desktopDevices = [];
        }

        return response()->json(['data' => [
            'web_sessions' => $webSessions,
            'api_tokens' => $apiTokens,
            'desktop_devices' => $desktopDevices,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function revokeWebSession(Request $request, int $session): JsonResponse
    {
        $user = $request->user();
        // MFA cookie-session pattern: see index().
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $employee = Employee::query()->where('user_id', $user->getKey())->first();
        abort_if($employee === null, 404);

        $now = CarbonImmutable::now('UTC');
        $revoked = DB::transaction(function () use ($request, $employee, $session, $now): bool {
            $row = DB::table('system_access_sessions')
                ->where('id', $session)
                ->where('employee_id', $employee->getKey())
                ->lockForUpdate()
                ->first();
            if ($row === null || $row->status === 'revoked') {
                return false;
            }

            $currentFingerprint = $request->hasSession()
                ? hash('sha256', $request->session()->getId())
                : null;
            if ($currentFingerprint !== null && hash_equals((string) $row->session_fingerprint, $currentFingerprint)) {
                // Terminating the session you are using is sign-out, not
                // revocation — use POST /logout for that.
                abort(422, 'This is your current session. Sign out to end it instead.');
            }

            DB::table('system_access_sessions')->where('id', $row->id)->update([
                'status' => 'revoked',
                'logged_out_at_utc' => $row->logged_out_at_utc ?? $now,
                'closure_reason' => 'revoked_by_user',
                'updated_at' => $now,
            ]);

            if (is_string($row->web_session_id) && $row->web_session_id !== '') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))
                    ->where('id', $row->web_session_id)
                    ->delete();
            }

            return true;
        }, 3);

        abort_if(! $revoked, 404);

        return response()->json(['message' => 'Session revoked.'])->header('Cache-Control', 'no-store, private');
    }

    public function revokeApiToken(Request $request, int $token): JsonResponse
    {
        $user = $request->user();
        // MFA cookie-session pattern: see index().
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $candidate = $user->tokens()->whereKey($token)->first();
        abort_if($candidate === null, 404);

        $candidate->delete();

        return response()->json(['message' => 'API token revoked.'])->header('Cache-Control', 'no-store, private');
    }

    /**
     * "Log out everywhere" (M6 — Worker C; the per-session revoke above is
     * Group 5, this revoke-all is the missing piece). Ends every OTHER
     * session for the user and leaves the current one alone:
     * - every other active system_access_session is closed (revoked) and
     *   its exact `sessions` row deleted, so those browser cookies stop
     *   authenticating;
     * - every other Sanctum token is deleted;
     * - desktop handoff bindings for the revoked access sessions are
     *   cleared (same call logout/revoke use), best-effort so a cache
     *   failure can never turn "log out everywhere" into a 500.
     * The current session/token are never touched: terminating the session
     * you are using is sign-out, not revocation (use POST /logout).
     */
    public function revokeAllSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        // MFA cookie-session pattern: see index().
        abort_unless($user instanceof User
            && ($user->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($user)), 401);

        $employee = Employee::query()->where('user_id', $user->getKey())->first();
        $now = CarbonImmutable::now('UTC');

        $currentFingerprint = $request->hasSession()
            ? hash('sha256', $request->session()->getId())
            : null;
        // Cookie sessions authenticate with a TransientToken, which has
        // no id — only a real API token is excluded from revocation.
        // (Calling getKey() on a TransientToken 500d this endpoint for
        // browser sessions.)
        $currentAccessToken = $request->user()->currentAccessToken();
        $currentTokenId = $currentAccessToken instanceof PersonalAccessToken
            ? (int) $currentAccessToken->getKey()
            : null;

        $revokedSessions = 0;
        $revokedTokens = 0;

        if ($employee !== null) {
            $otherSessions = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->get();

            foreach ($otherSessions as $row) {
                if ($currentFingerprint !== null && hash_equals((string) $row->session_fingerprint, $currentFingerprint)) {
                    continue;
                }

                DB::transaction(function () use ($employee, $row, $now): void {
                    DB::table('system_access_sessions')->where('id', $row->id)->update([
                        'status' => 'revoked',
                        'logged_out_at_utc' => $row->logged_out_at_utc ?? $now,
                        'closure_reason' => 'revoked_by_user',
                        'updated_at' => $now,
                    ]);

                    if (is_string($row->web_session_id) && $row->web_session_id !== '') {
                        DB::connection(config('session.connection'))
                            ->table(config('session.table', 'sessions'))
                            ->where('id', $row->web_session_id)
                            ->delete();
                    }
                }, 3);

                try {
                    app(\App\Services\Desktop\DesktopSessionHandoffService::class)
                        ->clearBindingsForAccessSession((int) $employee->getKey(), (int) $row->id);
                } catch (\Throwable) {
                    // Best-effort: the session is already revoked above.
                }

                $revokedSessions++;
            }
        }

        $otherTokens = $user->tokens()->when($currentTokenId !== null, fn ($query) => $query->whereKeyNot($currentTokenId))->get();
        $revokedTokens = $otherTokens->count();
        foreach ($otherTokens as $token) {
            $token->delete();
        }

        return response()->json(['message' => 'All other sessions signed out.', 'data' => [
            'revoked_web_sessions' => $revokedSessions,
            'revoked_api_tokens' => $revokedTokens,
        ]])->header('Cache-Control', 'no-store, private');
    }
}
