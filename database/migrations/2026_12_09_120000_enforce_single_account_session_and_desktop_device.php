<?php

use App\Services\Projects\EmployeeTaskTimeTrackingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $now = CarbonImmutable::now('UTC');
        $this->closeOlderActiveBrowserSessions($now);

        Schema::table('system_access_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN status = 'active' AND logged_out_at_utc IS NULL THEN employee_id ELSE NULL END",
            );
            $table->unique('active_employee_id', 'system_access_one_active_per_employee_unique');
        });

        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->string('revocation_reason', 64)->nullable()->after('revoked_by_user_id');
        });
        DB::statement('ALTER TABLE desktop_devices DROP CHECK desktop_device_lifecycle_check');
        $this->keepOneDesktopPerEmployeeAndPhysicalDevice($now);

        DB::statement(<<<'SQL'
            ALTER TABLE desktop_devices
            ADD CONSTRAINT desktop_device_lifecycle_check CHECK (
                (status = 'pending' AND enrollment_token_hash IS NOT NULL AND enrollment_expires_at_utc IS NOT NULL
                    AND enrolled_at_utc IS NULL AND access_token_id IS NULL AND credential_expires_at_utc IS NULL
                    AND revoked_at_utc IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL)
                OR (status = 'active' AND enrollment_token_hash IS NULL AND enrollment_expires_at_utc IS NULL
                    AND enrolled_at_utc IS NOT NULL AND access_token_id IS NOT NULL AND credential_expires_at_utc IS NOT NULL
                    AND revoked_at_utc IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL)
                OR (status = 'revoked' AND enrollment_token_hash IS NULL AND enrollment_expires_at_utc IS NULL
                    AND revoked_at_utc IS NOT NULL
                    AND (revoked_by_user_id IS NOT NULL OR revocation_reason IN ('single_device_policy_rollout', 'expired_enrollment'))
                    AND ((access_token_id IS NULL AND credential_expires_at_utc IS NULL)
                        OR (access_token_id IS NOT NULL AND credential_expires_at_utc IS NOT NULL)))
            )
            SQL);

        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->dropUnique('desktop_device_employee_client_unique');
            $table->unsignedBigInteger('active_employee_id')->nullable()->storedAs(
                "CASE WHEN status IN ('pending', 'active') THEN employee_id ELSE NULL END",
            );
            $table->unique('active_employee_id', 'desktop_device_one_active_per_employee_unique');
            $table->unique('active_client_device_uuid', 'desktop_device_one_account_per_physical_unique');
        });
    }

    public function down(): void
    {
        Schema::table('desktop_devices', function (Blueprint $table): void {
            $table->dropUnique('desktop_device_one_active_per_employee_unique');
            $table->dropUnique('desktop_device_one_account_per_physical_unique');
            $table->dropColumn('active_employee_id');
            $table->unique(['employee_id', 'active_client_device_uuid'], 'desktop_device_employee_client_unique');
        });

        Schema::table('system_access_sessions', function (Blueprint $table): void {
            $table->dropUnique('system_access_one_active_per_employee_unique');
            $table->dropColumn('active_employee_id');
        });
    }

    private function closeOlderActiveBrowserSessions(CarbonImmutable $now): void
    {
        $keptEmployeeIds = [];
        $sessions = DB::table('system_access_sessions')
            ->where('status', 'active')
            ->whereNull('logged_out_at_utc')
            ->orderBy('employee_id')
            ->orderByDesc('logged_in_at_utc')
            ->orderByDesc('id')
            ->get(['id', 'employee_id']);

        foreach ($sessions as $session) {
            $employeeId = (int) $session->employee_id;
            if (! isset($keptEmployeeIds[$employeeId])) {
                $keptEmployeeIds[$employeeId] = true;

                continue;
            }

            DB::transaction(function () use ($session, $employeeId, $now): void {
                DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    $employeeId,
                    $now,
                    'access_session_ended',
                    accessSessionId: (int) $session->id,
                );
                DB::table('system_access_sessions')->where('id', $session->id)
                    ->where('status', 'active')->whereNull('logged_out_at_utc')
                    ->update([
                        'logged_out_at_utc' => $now->format('Y-m-d H:i:s.u'),
                        'status' => 'closed',
                        'closure_reason' => 'Closed during rollout of the one-active-login policy.',
                        'updated_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);
            }, 3);
        }
    }

    private function keepOneDesktopPerEmployeeAndPhysicalDevice(CarbonImmutable $now): void
    {
        $keptEmployeeIds = [];
        $keptPhysicalIds = [];
        $devices = DB::table('desktop_devices')
            ->whereIn('status', ['active', 'pending'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByRaw('COALESCE(last_heartbeat_at_utc, enrolled_at_utc, created_at) DESC')
            ->orderByDesc('id')
            ->get(['id', 'employee_id', 'client_device_uuid', 'status', 'access_token_id']);

        foreach ($devices as $device) {
            $employeeId = (int) $device->employee_id;
            $physicalId = strtolower((string) $device->client_device_uuid);
            if (! isset($keptEmployeeIds[$employeeId]) && ! isset($keptPhysicalIds[$physicalId])) {
                $keptEmployeeIds[$employeeId] = true;
                $keptPhysicalIds[$physicalId] = true;

                continue;
            }

            DB::transaction(function () use ($device, $employeeId, $now): void {
                DB::table('employees')->where('id', $employeeId)->lockForUpdate()->first();
                app(EmployeeTaskTimeTrackingService::class)->closeEmployeeWithinTransaction(
                    $employeeId,
                    $now,
                    'device_revoked',
                    deviceId: (int) $device->id,
                );
                if ($device->access_token_id !== null) {
                    DB::table('personal_access_tokens')->where('id', $device->access_token_id)
                        ->update(['expires_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u')]);
                }
                DB::table('desktop_devices')->where('id', $device->id)->update([
                    'status' => 'revoked',
                    'enrollment_token_hash' => null,
                    'enrollment_expires_at_utc' => null,
                    'revoked_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'revoked_by_user_id' => null,
                    'revocation_reason' => 'single_device_policy_rollout',
                    'offline_lease_id' => null,
                    'offline_lease_from_utc' => null,
                    'offline_lease_until_utc' => null,
                    'offline_attendance_session_id' => null,
                    'offline_attendance_day_id' => null,
                    'offline_work_mode_interval_id' => null,
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
            }, 3);
        }
    }
};
