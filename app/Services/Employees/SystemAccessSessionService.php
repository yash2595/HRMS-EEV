<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Support\BrowserIdentity;
use App\Support\RequestMemo;
use App\Models\LoginActivity;
use App\Models\User;
use App\Services\Attendance\WorkModeService;
use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SystemAccessSessionService
{
    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string}|null $location */
    public function recordLogin(User $user, Request $request, ?array $location): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $fingerprint = hash('sha256', $request->session()->getId());
        $webSessionId = $request->session()->getId();
        // Stable per-browser identity hash (desktop locality binding):
        // survives re-login in the same browser, differs on another
        // machine. Hash only; null when the cookie is absent.
        $browserFingerprintHash = BrowserIdentity::hashFromRequest($request);
        $now = CarbonImmutable::now('UTC');
        $result = DB::transaction(function () use ($user, $fingerprint, $webSessionId, $browserFingerprintHash, $now): array {
            $employee = Employee::query()
                ->where('user_id', $user->getKey())
                ->where('status', 'active')
                ->whereNull('archived_at')
                ->whereNull('employment_ended_at')
                ->lockForUpdate()
                ->first();

            if ($employee === null) {
                return ['id' => null, 'employee_id' => null, 'previous_session_ids' => []];
            }

            $existing = DB::table('system_access_sessions')
                ->where('session_fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->employee_id !== (int) $employee->getKey() || $existing->status !== 'active') {
                    throw new RuntimeException('The authenticated system session cannot be safely recorded.');
                }
            }

            $previousSessions = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNull('logged_out_at_utc')
                ->where('session_fingerprint', '!=', $fingerprint)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            $previousSessionIds = [];
            foreach ($previousSessions as $previousSession) {
                $previousSessionIds[] = (int) $previousSession->id;
                DB::table('system_access_sessions')->where('id', $previousSession->id)
                    ->where('status', 'active')->whereNull('logged_out_at_utc')
                    ->update([
                        'logged_out_at_utc' => $now,
                        'status' => 'closed',
                        'closure_reason' => 'Replaced by a newer sign-in; only one active employee login is allowed.',
                        'updated_at' => $now,
                    ]);

                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    (int) $employee->getKey(), $now, 'access_session_ended', null,
                    accessSessionId: (int) $previousSession->id,
                );
            }

            if ($existing !== null && $browserFingerprintHash !== null
                && RequestMemo::hasColumn('system_access_sessions', 'browser_fingerprint_hash')) {
                DB::table('system_access_sessions')->where('id', $existing->id)
                    ->update(['browser_fingerprint_hash' => $browserFingerprintHash]);
            }

            $accessSessionId = $existing !== null
                ? (int) $existing->id
                : (int) DB::table('system_access_sessions')->insertGetId([
                    'employee_id' => $employee->getKey(),
                    'session_fingerprint' => $fingerprint,
                    ...(RequestMemo::hasColumn('system_access_sessions', 'browser_fingerprint_hash')
                        ? ['browser_fingerprint_hash' => $browserFingerprintHash]
                        : []),
                    // Raw web session id (sessions table key) so "revoke
                    // this session" can delete exactly that browser row.
                    'web_session_id' => $webSessionId,
                    'logged_in_at_utc' => $now,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            return [
                'id' => $accessSessionId,
                'employee_id' => (int) $employee->getKey(),
                'previous_session_ids' => $previousSessionIds,
            ];
        }, 3);

        $accessSessionId = $result['id'];
        if ($accessSessionId === null) {
            return;
        }

        if ($result['previous_session_ids'] !== []) {
            app(\App\Services\Desktop\DesktopSessionHandoffService::class)
                ->revokeEmployeeHandoffs((int) $result['employee_id'], $result['previous_session_ids']);
        }

        $employee = Employee::query()->findOrFail(DB::table('system_access_sessions')->where('id', $accessSessionId)->value('employee_id'));

        if ($location !== null) {
            app(OfficeGeofenceService::class)->verify($employee, $location, $now);
        }
        // The previous session was already closed by the transaction above,
        // so its replacement logout is recorded before the new login row.
        foreach ($result['previous_session_ids'] as $previousSessionId) {
            $this->recordLoginActivity($user, $employee, (int) $previousSessionId, 'logout', $request, null,
                'replaced_by_new_login', $now);
        }
        $this->recordLocation($employee, $accessSessionId, 'login', $location, $now,
            $location === null ? 'not_provided' : 'verified');
        $this->recordLoginActivity($user, $employee, $accessSessionId, 'login', $request, $location,
            $location === null ? 'not_provided' : 'verified', $now);
        $schedule = app(\App\Services\Attendance\AttendanceScheduleContextResolver::class)->forInstant($employee, $now);
        DB::afterCommit(fn () => app(\App\Services\Attendance\AttendanceReconciliationService::class)->refreshFromSource(
            $user, (int) $employee->getKey(), (string) $schedule['work_date']));
    }

    /**
     * Close every active system access session for the user (password
     * reset / MFA change). Deleting rows from the Laravel `sessions`
     * table does nothing under SESSION_DRIVER=file, so revocation must
     * bite here: EnsureAccountIsEligible and the desktop binding both
     * key off system_access_sessions. Desktop handoff bindings for the
     * closed sessions are cleared too. Returns closed session ids.
     *
     * @return list<int>
     */
    public function closeAllForUser(User $user, string $reason, ?int $exceptAccessSessionId = null): array
    {
        $employee = Employee::query()->where('user_id', $user->getKey())->first(['id']);
        if ($employee === null) {
            return [];
        }
        $now = CarbonImmutable::now('UTC');
        $sessionIds = DB::table('system_access_sessions')
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->when($exceptAccessSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptAccessSessionId))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        if ($sessionIds === []) {
            return [];
        }
        DB::table('system_access_sessions')
            ->whereIn('id', $sessionIds)
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->update([
                'logged_out_at_utc' => $now,
                'status' => 'closed',
                ...(RequestMemo::hasColumn('system_access_sessions', 'closure_reason')
                    ? ['closure_reason' => mb_substr($reason, 0, 255)]
                    : []),
                'updated_at' => $now,
            ]);
        try {
            app(\App\Services\Desktop\DesktopSessionHandoffService::class)
                ->revokeEmployeeHandoffs((int) $employee->getKey(), $sessionIds);
        } catch (\Throwable) {
            // Sessions are closed regardless; binding TTL is the backstop.
        }

        return $sessionIds;
    }

    public function recordLogout(User $user, Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $fingerprint = hash('sha256', $request->session()->getId());
        $now = CarbonImmutable::now('UTC');
        $accessSessionId = DB::transaction(function () use ($user, $fingerprint, $now): ?int {
            $employee = Employee::query()->where('user_id', $user->getKey())->lockForUpdate()->first();
            if ($employee === null) {
                return null;
            }

            $accessSession = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->where('session_fingerprint', $fingerprint)
                ->lockForUpdate()
                ->first();

            if ($accessSession === null || $accessSession->logged_out_at_utc !== null) {
                return null;
            }

            DB::table('system_access_sessions')
                ->where('id', $accessSession->id)
                ->whereNull('logged_out_at_utc')
                ->update([
                    'logged_out_at_utc' => $now,
                    'status' => 'closed',
                    'updated_at' => $now,
                ]);

            try {
                app(EmployeeTaskTimeTrackingService::class)
                    ->closeEmployeeWithinTransaction(
                        (int) $employee->getKey(), $now, 'access_session_ended', null,
                        accessSessionId: (int) $accessSession->id,
                    );
            } catch (\Throwable) {
                // Secure logout must finish even if optional task-time evidence cannot be closed here.
            }

            $hasAnotherActiveSession = DB::table('system_access_sessions')
                ->where('employee_id', $employee->getKey())
                ->where('status', 'active')
                ->whereNull('logged_out_at_utc')
                ->where('id', '!=', $accessSession->id)
                ->exists();

            if (! $hasAnotherActiveSession) {
                try {
                    app(WorkModeService::class)->closeForUser($user, 'logout');
                } catch (\Throwable) {
                    // Logout evidence stays independent of work-mode storage.
                }
            }

            return (int) $accessSession->id;
        }, 3);

        if ($accessSessionId !== null) {
            $employeeId = DB::table('system_access_sessions')->where('id', $accessSessionId)->value('employee_id');
            $employee = Employee::query()->findOrFail($employeeId);
            try {
                app(AuthenticationSecurityAudit::class)->record($user, 'auth.session_logout');
            } catch (\Throwable) {
                // Security audit storage must not block logout.
            }

            // M2 (Worker C): logging out must immediately clear the
            // desktop handoff bindings for this access session — otherwise
            // the paired desktop keeps heartbeating/syncing on a dead
            // browser session until the binding TTL expires.
            try {
                app(\App\Services\Desktop\DesktopSessionHandoffService::class)
                    ->clearBindingsForAccessSession((int) $employee->getKey(), (int) $accessSessionId);
            } catch (\Throwable) {
                // Logout still completes; the binding TTL remains as a
                // backstop.
            }

            $location = $request->input('location');
            $status = 'not_provided';
            if ($location !== null) {
                $error = app(LoginLocationPolicy::class)->error($location, $now);
                if ($error !== null) {
                    $status = $error === 'inaccurate' ? 'inaccurate' : 'unavailable';
                    $location = null;
                } else {
                    try {
                        app(OfficeGeofenceService::class)->verify($employee, $location, $now);
                        $status = 'verified';
                    } catch (ValidationException) {
                        $status = 'outside_geofence';
                        $location = null;
                    }
                }
            }
            $this->recordLocation($employee, $accessSessionId, 'logout', $location, $now, $status);
            $this->recordLoginActivity($user, $employee, $accessSessionId, 'logout', $request, $location, $status, $now);
            $schedule = app(\App\Services\Attendance\AttendanceScheduleContextResolver::class)->forInstant($employee, $now);
            DB::afterCommit(fn () => app(\App\Services\Attendance\AttendanceReconciliationService::class)->refreshFromSource(
                $user, (int) $employee->getKey(), (string) $schedule['work_date']));

            return $this->sessionReference((int) $employee->getKey(), $accessSessionId);
        }

        return null;
    }

    public function activeSessionIdForEmployee(int $employeeId, Request $request): ?int
    {
        if (! $request->hasSession()) {
            return null;
        }

        $fingerprint = hash('sha256', $request->session()->getId());

        $id = DB::table('system_access_sessions')
            ->where('employee_id', $employeeId)
            ->where('session_fingerprint', $fingerprint)
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return array{system_access_session_id: int, session_ref: string, server_now_utc: string}|null */
    public function touchActiveSession(User $user, Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $employee = Employee::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereNull('employment_ended_at')
            ->first(['id']);
        if ($employee === null) {
            return null;
        }

        $sessionId = $this->activeSessionIdForEmployee((int) $employee->getKey(), $request);
        if ($sessionId === null) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');
        $browserFingerprintHash = BrowserIdentity::hashFromRequest($request);
        DB::table('system_access_sessions')
            ->where('id', $sessionId)
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->update([
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
                // Backfill the browser identity for sessions created
                // before the locality cookie existed.
                ...($browserFingerprintHash !== null
                    && RequestMemo::hasColumn('system_access_sessions', 'browser_fingerprint_hash')
                    ? ['browser_fingerprint_hash' => $browserFingerprintHash]
                    : []),
            ]);

        $stillActive = DB::table('system_access_sessions')
            ->where('id', $sessionId)
            ->where('employee_id', $employee->getKey())
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->exists();
        if (! $stillActive) {
            return null;
        }

        return [
            'system_access_session_id' => $sessionId,
            'session_ref' => $this->sessionReference((int) $employee->getKey(), $sessionId),
            'server_now_utc' => $now->format('Y-m-d\\TH:i:s.u\\Z'),
        ];
    }

    public function sessionReference(int $employeeId, int $accessSessionId): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded === false || $decoded === '') {
                throw new RuntimeException('The application signing key is invalid.');
            }
            $key = $decoded;
        }
        if ($key === '') {
            throw new RuntimeException('The application signing key is unavailable.');
        }

        return hash_hmac('sha256', "eev-desktop-session-ref-v1\\n{$employeeId}\\n{$accessSessionId}", $key);
    }

    /**
     * Dedicated login-activity audit row. Login/logout evidence must never
     * break the login/logout itself, so any failure here is swallowed.
     *
     * @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string}|null $location
     */
    private function recordLoginActivity(User $user, Employee $employee, ?int $accessSessionId, string $event, Request $request, ?array $location, string $locationResult, CarbonImmutable $occurredAt): void
    {
        try {
            $userAgent = $request->userAgent();
            LoginActivity::query()->create([
                'user_id' => $user->getKey(),
                'employee_id' => $employee->getKey(),
                'system_access_session_id' => $accessSessionId,
                'event' => $event,
                'ip_address' => $request->ip(),
                'user_agent' => $userAgent,
                'client_type' => $userAgent === null ? 'unknown'
                    : (str_contains($userAgent, 'Electron') || str_contains($userAgent, 'EEVWorkforce') ? 'desktop' : 'web'),
                'location_result' => $locationResult,
                'latitude' => $location['latitude'] ?? null,
                'longitude' => $location['longitude'] ?? null,
                'accuracy_meters' => $location['accuracy_meters'] ?? null,
                'occurred_at_utc' => $occurredAt,
            ]);
        } catch (\Throwable) {
            // Login-activity storage must not block login/logout.
        }
    }

    /** @param array{latitude: float, longitude: float, accuracy_meters: float, captured_at: string}|null $location */
    private function recordLocation(Employee $employee, int $accessSessionId, string $event, ?array $location, CarbonImmutable $receivedAt, string $status): void
    {
        $hasLocation = $location !== null;
        DB::table('attendance_location_records')->insert([
            'employee_id' => $employee->getKey(),
            'system_access_session_id' => $accessSessionId,
            'attendance_session_id' => null,
            'approved_work_location_id' => null,
            'event_type' => $event,
            'latitude' => $hasLocation ? $location['latitude'] : null,
            'longitude' => $hasLocation ? $location['longitude'] : null,
            'accuracy_meters' => $hasLocation ? $location['accuracy_meters'] : null,
            'captured_at_utc' => $hasLocation ? CarbonImmutable::parse($location['captured_at'])->utc() : $receivedAt,
            'verification_status' => $status,
            'created_at' => $receivedAt,
            'updated_at' => $receivedAt,
        ]);
    }
}
