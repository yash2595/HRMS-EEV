<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class DailyTcrEvidenceCalculator
{
    public function __construct(
        private readonly TaskTimeCalculator $time,
        private readonly WorkModeSummaryCalculator $activity,
    ) {}

    /** @param array<string, mixed> $evidence
     * @return array<string, mixed>
     */
    public function calculate(array $evidence, CarbonImmutable $asOfUtc): array
    {
        $workDate = (string) ($evidence['work_date'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
        if ($date === false || $date->format('Y-m-d') !== $workDate) {
            throw new InvalidArgumentException('A valid work date is required.');
        }
        if (! is_string($evidence['work_timezone'] ?? null) || $evidence['work_timezone'] === '') {
            throw new InvalidArgumentException('An IANA work timezone is required.');
        }
        $timezone = new DateTimeZone($evidence['work_timezone']);
        $asOfUtc = $asOfUtc->utc();
        $sessions = $this->ordered($evidence['sessions'] ?? []);
        $breaks = $this->ordered($evidence['breaks'] ?? []);
        $modes = $this->ordered($evidence['modes'] ?? []);
        $desktop = $this->ordered($evidence['desktop'] ?? []);
        $duty = $this->ordered($evidence['official_duty'] ?? []);
        $taskIntervals = $this->ordered($evidence['task_time_intervals'] ?? []);
        $summaries = $this->ordered($evidence['session_summaries'] ?? []);
        $meetingEvidence = $this->ordered($evidence['meeting_evidence'] ?? []);
        $overtime = $this->ordered($evidence['overtime'] ?? []);
        $punches = $this->ordered($evidence['biometric_punches'] ?? []);
        $wfh = $this->ordered($evidence['wfh_requests'] ?? []);
        $corrections = $this->ordered($evidence['corrections'] ?? []);
        $discrepancies = [];
        $attendanceRanges = $this->ranges($sessions, 'check_in_at_utc', 'check_out_at_utc', $asOfUtc);
        $breakRanges = $this->ranges($breaks, 'started_at_utc', 'ended_at_utc', $asOfUtc);
        $modeRanges = $this->ranges($modes, 'started_at_utc', 'ended_at_utc', $asOfUtc);
        $desktopRanges = $this->ranges($desktop, 'started_at_utc', 'ended_at_utc', $asOfUtc);
        $dutyRanges = $this->ranges($duty, 'starts_at_utc', 'ends_at_utc', $asOfUtc);
        $taskRanges = $this->ranges($taskIntervals, 'started_at_utc', 'ended_at_utc', $asOfUtc);
        $attendanceUnion = $this->time->union($attendanceRanges);
        foreach ([$breakRanges, $modeRanges, $desktopRanges] as $category) {
            foreach ($category as $range) {
                if (! $this->contained($range, $attendanceUnion)) {
                    throw new InvalidArgumentException('Attendance evidence falls outside recorded sessions.');
                }
            }
        }
        $coverage = $this->time->union([...$attendanceRanges, ...$dutyRanges]);
        $breakUnion = $this->time->union($breakRanges);
        $candidate = $this->time->durations($coverage, $breakUnion, [])['eligible_seconds'];
        $dutySeconds = $this->time->durations($dutyRanges, [], [])['eligible_seconds'];
        $taskDurations = null;
        if ($taskRanges !== []) {
            try {
                $taskDurations = $this->time->durations($coverage, $breakUnion, $taskRanges);
            } catch (InvalidArgumentException) {
                $discrepancies[] = 'task_time_unreconciled';
            }
        }
        $approvedMinutes = 0;
        $requestedMinutes = 0;
        foreach ($overtime as $request) {
            $requestedMinutes += (int) $request['requested_minutes'];
            if (in_array($request['status'], ['approved', 'reported', 'closed'], true)) {
                $approvedMinutes += (int) ($request['approved_minutes'] ?? 0);
            }
        }
        $activity = $this->activity->calculateActivity(
            $this->activityRows($sessions, 'check_in_at_utc', 'check_out_at_utc', $asOfUtc),
            $this->activityRows($breaks, 'started_at_utc', 'ended_at_utc', $asOfUtc),
            $this->activityRows($modes, 'started_at_utc', 'ended_at_utc', $asOfUtc, 'mode'),
            $this->activityRows($desktop, 'started_at_utc', 'ended_at_utc', $asOfUtc, 'activity_state', 'connectivity_state'),
            $evidence['schedule_start_at_utc'] ?? null,
            $evidence['schedule_end_at_utc'] ?? null,
            0,
            max(1, (int) ($evidence['idle_threshold_seconds'] ?? 300)),
        );
        $declaredRegular = $declaredAfterHours = 0;
        foreach ($summaries as $summary) {
            $declaredRegular += (int) $summary['regular_minutes'] * 60;
            $declaredAfterHours += (int) $summary['after_hours_minutes'] * 60;
        }
        if ($sessions === [] && $duty === []) {
            $discrepancies[] = 'work_evidence_missing';
        }
        if (count($summaries) < count($sessions) || count(array_filter($summaries, static fn (array $row): bool => $row['status'] !== 'submitted')) > 0) {
            $discrepancies[] = 'session_summary_pending';
        }
        if (count(array_filter($sessions, static fn (array $row): bool => $row['check_out_at_utc'] === null)) > 0) {
            $discrepancies[] = 'attendance_session_open';
        }
        if ($activity['unknown_or_unverified_seconds'] > 0) {
            $discrepancies[] = 'activity_unverified';
        }
        if ($declaredRegular + $declaredAfterHours > $candidate) {
            $discrepancies[] = 'declared_duration_exceeds_covered_time';
        }
        foreach ($dutyRanges as [$start, $end]) {
            foreach ($attendanceUnion as [$sessionStart, $sessionEnd]) {
                if ($this->time->overlaps($start, $end, $sessionStart, $sessionEnd)) {
                    $discrepancies[] = 'duty_and_attendance_overlap';
                    break 2;
                }
            }
        }
        $calendarSeconds = [];
        foreach ($coverage as [$start, $end]) {
            foreach ($this->time->splitByLocalDate($start, $end, $timezone) as $localDate => $seconds) {
                $calendarSeconds[$localDate] = ($calendarSeconds[$localDate] ?? 0) + $seconds;
            }
        }
        ksort($calendarSeconds);
        $dailySummary = $evidence['daily_summary'] ?? null;
        if ($dailySummary !== null && $dailySummary['status'] !== 'submitted') {
            $discrepancies[] = 'daily_summary_pending';
        }
        $tcr = $evidence['tcr'] ?? ['status' => 'missing', 'report_id' => null, 'approved_minutes' => null];
        if (! is_array($tcr)) {
            throw new InvalidArgumentException('TCR evidence must be a structured record.');
        }
        $approvedTcrMinutes = $tcr['approved_minutes'] ?? null;
        if ($approvedTcrMinutes !== null && (! is_int($approvedTcrMinutes) || $approvedTcrMinutes < 0)) {
            throw new InvalidArgumentException('Approved TCR minutes must be a non-negative integer or null.');
        }
        foreach ($evidence['exceptions'] ?? [] as $exception) {
            $discrepancies[] = 'attendance_exception:'.$exception['exception_code'];
        }
        if (count(array_filter($corrections, static fn (array $row): bool => in_array($row['status'], ['pending', 'submitted'], true))) > 0) {
            $discrepancies[] = 'attendance_correction_pending';
        }
        $discrepancies = array_values(array_unique($discrepancies));
        sort($discrepancies);
        $references = [
            'attendance_day_id' => $evidence['attendance_day_id'] ?? null,
            'attendance_session_ids' => array_column($sessions, 'id'),
            'biometric_punch_ids' => array_values(array_unique(array_filter([
                ...array_column($sessions, 'check_in_punch_id'),
                ...array_column($sessions, 'check_out_punch_id'),
                ...array_column($punches, 'id'),
            ]))),
            'break_ids' => array_column($breaks, 'id'),
            'work_mode_interval_ids' => array_column($modes, 'id'),
            'desktop_activity_interval_ids' => array_column($desktop, 'id'),
            'official_duty_interval_ids' => array_column($duty, 'id'),
            'task_time_interval_ids' => array_column($taskIntervals, 'id'),
            'meeting_participant_ids' => array_column($meetingEvidence, 'participant_id'),
            'wfh_request_ids' => array_column($wfh, 'id'),
            'overtime_request_ids' => array_column($overtime, 'id'),
            'attendance_correction_request_ids' => array_column($corrections, 'id'),
            'session_summary_ids' => array_column($summaries, 'id'),
            'daily_summary_id' => $dailySummary['id'] ?? null,
        ];
        $result = [
            'employee_id' => (int) $evidence['employee_id'],
            'work_date' => $workDate,
            'work_timezone' => $timezone->getName(),
            'as_of_utc' => $asOfUtc->format('Y-m-d H:i:s.u'),
            'attendance_day_status' => $evidence['attendance_day_status'] ?? null,
            'recorded_attendance_seconds' => $activity['net_recorded_seconds'],
            'recorded_duty_seconds' => $dutySeconds,
            'candidate_covered_seconds' => $candidate,
            'eligible_work_seconds' => $taskDurations['eligible_seconds'] ?? null,
            'task_allocated_seconds' => $taskDurations['allocated_seconds'] ?? null,
            'unallocated_seconds' => $taskDurations['unallocated_seconds'] ?? null,
            'pending_allocation_seconds' => $taskDurations === null ? $candidate : $taskDurations['unallocated_seconds'],
            'approved_tcr_seconds' => $approvedTcrMinutes === null ? null : $approvedTcrMinutes * 60,
            'task_time_intervals' => $taskIntervals,
            'declared_session_regular_seconds' => $declaredRegular,
            'declared_session_after_hours_seconds' => $declaredAfterHours,
            'declared_daily_regular_seconds' => $dailySummary === null ? null : (int) $dailySummary['regular_minutes'] * 60,
            'declared_daily_after_hours_seconds' => $dailySummary === null ? null : (int) $dailySummary['after_hours_minutes'] * 60,
            'requested_overtime_seconds' => $requestedMinutes * 60,
            'approved_overtime_seconds' => $approvedMinutes * 60,
            'activity' => $activity,
            'disconnected_seconds' => null,
            'local_calendar_coverage_seconds' => $calendarSeconds,
            'session_summaries' => $summaries,
            'meeting_evidence' => $meetingEvidence,
            'daily_summary' => $dailySummary,
            'official_duty' => $duty,
            'biometric_punches' => $punches,
            'wfh_requests' => $wfh,
            'corrections' => $corrections,
            'references' => $references,
            'discrepancies' => $discrepancies,
            'tcr' => $tcr,
        ];
        $result['evidence_fingerprint'] = hash('sha256', json_encode([
            $result, $sessions, $breaks, $modes, $desktop, $overtime, $meetingEvidence,
        ], JSON_THROW_ON_ERROR));

        return $result;
    }

    /** @param list<array<string, mixed>> $rows */
    private function ordered(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array{DateTimeImmutable, DateTimeImmutable}>
     */
    private function ranges(array $rows, string $startKey, string $endKey, CarbonImmutable $asOfUtc): array
    {
        $ranges = [];
        foreach ($rows as $row) {
            if (($row[$startKey] ?? null) === null) {
                throw new InvalidArgumentException('An evidence interval has no start.');
            }
            $start = CarbonImmutable::parse($row[$startKey], 'UTC')->utc();
            $end = ($row[$endKey] ?? null) === null ? $asOfUtc : CarbonImmutable::parse($row[$endKey], 'UTC')->utc();
            if ($end <= $start) {
                throw new InvalidArgumentException('An evidence interval has invalid boundaries.');
            }
            if ($start >= $asOfUtc) {
                continue;
            }
            $ranges[] = [$start, $end < $asOfUtc ? $end : $asOfUtc];
        }

        return $ranges;
    }

    /** @param list<array{DateTimeImmutable, DateTimeImmutable}> $outers
     * @param  array{DateTimeImmutable, DateTimeImmutable}  $range
     */
    private function contained(array $range, array $outers): bool
    {
        foreach ($outers as [$start, $end]) {
            if ($range[0] >= $start && $range[1] <= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function activityRows(array $rows, string $startKey, string $endKey, CarbonImmutable $asOfUtc, ?string $state = null, ?string $connection = null): array
    {
        $result = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row[$startKey], 'UTC')->utc();
            if ($start >= $asOfUtc) {
                continue;
            }
            $end = ($row[$endKey] ?? null) === null ? $asOfUtc : CarbonImmutable::parse($row[$endKey], 'UTC')->utc();
            $result[] = array_filter([
                'started_at_utc' => $start->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => ($end < $asOfUtc ? $end : $asOfUtc)->format('Y-m-d H:i:s.u'),
                'mode' => $state === 'mode' ? $row['mode'] : null,
                'activity_state' => $state === 'activity_state' ? $row['activity_state'] : null,
                'connection_state' => $connection === 'connectivity_state' ? $row['connectivity_state'] : null,
                // Lock stop reason, for the system_lock_seconds estimate in
                // calculateActivity (audit #8). Readers that do not select
                // the column simply omit it and lock stays 0.
                'client_end_reason' => $state === 'activity_state' ? ($row['client_end_reason'] ?? null) : null,
                // Backdated-shape guard (Dec 2026, spec-gaps §1 FLAG):
                // reclassified intervals skip the retroactive backfill.
                'reclassified_from_active' => $state === 'activity_state' ? (bool) ($row['reclassified_from_active'] ?? false) : null,
                // Policy countability: readers that ran a policy-decision lookup
                // always set this key (false when no decision exists), so a
                // MISSING key means the row predates policy decisions entirely
                // (legacy caller / pre-decision interval) and must still count
                // instead of silently zeroing system_active_seconds. A present
                // key keeps its explicit value, including false.
                'policy_countable' => $state === 'activity_state'
                    ? (array_key_exists('policy_countable', $row) ? (bool) $row['policy_countable'] : true)
                    : null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $result;
    }
}
