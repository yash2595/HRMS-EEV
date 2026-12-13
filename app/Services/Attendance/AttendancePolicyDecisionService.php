<?php

namespace App\Services\Attendance;

use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolves trusted configuration, runs the pure policy and appends its audit decision. */
class AttendancePolicyDecisionService
{
    public function __construct(private readonly AttendancePolicyEngine $engine) {}

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function evaluateAndRecord(
        array $input,
        int $employeeId,
        string $source,
        ?int $attendanceSessionId = null,
        ?int $desktopActivityIntervalId = null,
    ): array {
        if (! in_array($source, ['login', 'session', 'activity_interval'], true)
            || $employeeId < 1
            || ($source === 'login' && ($attendanceSessionId !== null || $desktopActivityIntervalId !== null))
            || ($source === 'session' && ($attendanceSessionId === null || $desktopActivityIntervalId !== null))
            || ($source === 'activity_interval' && $desktopActivityIntervalId === null)) {
            throw new InvalidArgumentException('The attendance policy decision identity is invalid.');
        }

        // Configuration is loaded by the server only; no request field can set policy.
        $input['policy_config'] = app(PolicySettings::class)->policyConfig();
        $decision = $this->engine->evaluate($input);
        $evaluatedAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        DB::table('attendance_policy_decisions')->insert([
            'employee_id' => $employeeId,
            'attendance_session_id' => $attendanceSessionId,
            'desktop_activity_interval_id' => $desktopActivityIntervalId,
            'decision_source' => $source,
            'allowed' => $decision['allowed'],
            'window_type' => $decision['window_type'],
            'location_status' => $decision['location_status'],
            'countable' => $decision['countable'],
            'count_reason' => $decision['count_reason'],
            'approval_ref' => $decision['approval_ref'],
            'required_action' => $decision['required_action'],
            'flags' => json_encode($decision['flags'], JSON_THROW_ON_ERROR),
            'policy_version' => $decision['policy_version'],
            'overtime_status' => $decision['overtime_status'],
            'overtime_auto_approved_minutes' => $decision['overtime_auto_approved_minutes'],
            'overtime_pending_minutes' => $decision['overtime_pending_minutes'],
            'evaluated_at_utc' => $evaluatedAt,
            'created_at' => $evaluatedAt,
        ]);

        return $decision;
    }
}
