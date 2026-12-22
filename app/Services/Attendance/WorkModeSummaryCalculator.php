<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

class WorkModeSummaryCalculator
{
    /**
     * Routine checkpoint split reasons (the continuity list in
     * retroactiveIdleRanges WITHOUT 'classification_changed'): an active
     * interval ending exactly at an idle start with one of these was
     * split by the desktop's own checkpointing, and the idle interval
     * that follows it starts at the last input (desktop split /
     * unsynced flip), not at a threshold crossing. The old engine
     * always ends the interval directly before an idle start with
     * 'classification_changed' (or no reason), so a checkpoint reason
     * there cannot be threshold-crossing data.
     */
    private const BACKDATED_SPLIT_REASONS = [
        'authorization_renewal_checkpoint',
        'authorization_renewed',
        'heartbeat_checkpoint',
        'network_checkpoint',
        'segment_limit',
        'synchronization_checkpoint',
    ];

    /**
     * Retroactive idle (Dec 2026): an interval that the desktop reclassified
     * from system_active to system_idle arrives here as system_idle with a
     * fresh (latest) policy decision. When that decision is countable it is
     * summed into system_idle_seconds exactly like an interval that was
     * idle from the start — no special-casing is needed, because readers
     * pass the latest attendance_policy_decisions row per interval as
     * policy_countable. When the decision is countable=false (no assigned
     * shift, unverifiable location, boundary crossed — the policy engine's
     * call, not this calculator's), the time is NOT counted as idle or
     * active; it falls through to unknown_or_unverified_seconds, and the
     * reason is visible on that decision row's count_reason. The countable
     * gate itself is owned by AttendancePolicyEngine and is not changed
     * here.
     *
     * Backdated-shape guard (Dec 2026, spec-gaps §1 FLAG): the remote
     * backfill (52e98d0) projects the threshold window before an idle
     * start as idle. That is correct when the idle start is a threshold
     * CROSSING (old desktop / skipped sync: only a sliver of idle was
     * recorded). It double-counts when the idle start is the LAST INPUT
     * (current desktop already backdated the episode there: the window
     * before the start was genuinely active). Interval fields alone
     * cannot always tell the two apart, so the guard uses three
     * independent signals, any one of which exempts an idle interval
     * from the COUNTED backfill (see isBackdatedIdleShape): (1) the
     * persisted `reclassified_from_active` flag the sync service sets
     * when the desktop re-sends an interval under `reclassifications`;
     * (2) a stored idle interval already spanning a full threshold
     * from its start — the desktop recorded the whole episode from
     * there, so projecting another threshold window double-counts;
     * (3) a contiguous active sibling ending exactly at the idle start
     * with a routine checkpoint reason (desktop split / unsynced flip).
     * The guard applies to the counted buckets and, on countable
     * segments, to the observed buckets too, so the portal's
     * device-activity panel agrees with the counted totals. On
     * segments the policy does not count, observed_* keeps the legacy
     * backfill projection verbatim (remote 9aad133 pins those totals,
     * and the segment lands in policy_unverified_seconds either way).
     * The seconds the guard keeps as active are reported as
     * `backfill_guarded_seconds`. Residual ambiguity, documented not
     * hidden: an unflagged idle interval SHORTER than the threshold
     * whose start is a last input (fresh idle with no flipped slices,
     * e.g. the desktop's retroactive walk found nothing to flip) is
     * still backfilled — the error is bounded by the open interval's
     * age at detection (~30s, segment_limit 240s < threshold 300s);
     * and an old-desktop first idle slice spanning a full threshold
     * without any heartbeat checkpoint split (desktop crash/freeze
     * during the episode) loses its 300s backfill.
     *
     * Productive Hours (spec §3, audit #12): the spec formula
     * Login − Idle − Break = Productive Hours is produced as a NAMED metric
     * here, two ways so both readings are honoured:
     * - `productive_hours_seconds` = gross − idle − break (the spec formula
     *   literally; `productive_hours` is the same value as HH:MM).
     * - `verified_productive_seconds` = gross − idle − break − unknown
     *   (strict: unverified seconds are NOT counted as productive).
     * Both use the EFFECTIVE idle total (see $idleAdjustmentSeconds).
     *
     * System lock (audit #8): the desktop STOPS tracking while the screen
     * is locked / the machine is suspended, so no interval covers the locked
     * span itself. What the server does store is the stop reason
     * (`client_end_reason` = `screen_locked` / `system_suspend`) on the last
     * interval before the lock. `system_lock_seconds` is therefore estimated
     * from the gap between a lock-ended interval and the next interval (or
     * the enclosing session end when the session ends while locked). It is
     * informational only — it is a subset of unknown_or_unverified_seconds,
     * not added to or subtracted from any bucket. A lock with no resuming
     * interval and no session end in range contributes 0.
     *
     * Manual idle adjustment (audit #26): $idleAdjustmentSeconds is an
     * Admin correction for the day. It moves seconds between idle and
     * unknown (an admin reclassifies unverified time as idle, or idle time
     * back to unverified) so the books still reconcile exactly:
     * gross = active + effective_idle + offline + non_system + effective_
     * unknown + break. The applied adjustment is clamped to what exists
     * (cannot remove more idle than measured, cannot add more idle than the
     * unknown bucket holds) and is returned as `idle_adjustment_seconds`.
     *
     * Approved idle exclusions (Dec 2026, PDF §8): $approvedIdleExclusionRanges
     * are UTC windows an approver has excluded from idle (see
     * IdleExceptionService). They are applied AFTER the manual adjustment,
     * against the calculator's own COUNTED idle segments — including the
     * retroactive-backfill segments that survive the backdated-shape
     * guard — so an excluded episode is removed from counted idle
     * exactly as this summary reports it. (For reclassified-shaped
     * desktop data the guard already keeps the backdated window as
     * active, so there are no backfill-projected seconds to exclude
     * there; see probe-backfill.php and WorkModeSummaryBackfillFixTest.
     * Before the guard, the exclusion composed with the backfill and
     * removed the projected seconds too.) Excluded seconds are NEVER
     * silently counted as active: they land in their own
     * `approved_excluded_idle_seconds` bucket, `system_idle_seconds` is
     * the counted idle after exclusion, and `gross_idle_seconds` =
     * counted idle + excluded idle, so the report reconciles:
     * gross = active + counted_idle + excluded_idle + offline + non_system
     * + effective_unknown + break. Productive Hours and productivity
     * percent use counted idle only, so approved-excluded idle does not
     * deduct from productivity. Exclusion windows must not overlap each
     * other (IdleExceptionService enforces this); the per-window breakdown
     * assumes that.
     *
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $breaks
     * @param  list<array{mode: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $modes
     * @param  list<array{activity_state: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string, client_end_reason?: string|null, reclassified_from_active?: bool}>  $activity
     * @param  int  $idleThresholdSeconds  No-input seconds before time counts as idle; drives the
     *                                     retroactive idle backfill (remote fix 52e98d0: threshold
     *                                     window projected across telemetry checkpoints). An
     *                                     idle interval that is backdated-shaped (see
     *                                     isBackdatedIdleShape) does NOT get the window
     *                                     projected for the counted buckets.
     * @param  int  $idleAdjustmentSeconds  Admin manual idle correction for the day (local audit #26).
     * @param  list<array{id?: int|string|null, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $approvedIdleExclusionRanges
     * @return array<string, mixed>
     */
    public function calculateActivity(
        array $sessions,
        array $breaks,
        array $modes,
        array $activity,
        ?string $scheduleStartUtc,
        ?string $scheduleEndUtc,
        int $approvedOvertimeMinutes,
        int $idleThresholdSeconds = 300,
        int $idleAdjustmentSeconds = 0,
        array $approvedIdleExclusionRanges = [],
    ): array
    {
        if ($approvedOvertimeMinutes < 0 || $idleThresholdSeconds < 1 || ($scheduleStartUtc === null) !== ($scheduleEndUtc === null)) {
            throw new InvalidArgumentException('Activity summary inputs are invalid.');
        }

        $convert = static function (array $rows, ?string $stateKey = null, ?string $endReasonKey = null, ?string $flagKey = null): array {
            $ranges = [];
            foreach ($rows as $row) {
                $start = CarbonImmutable::parse($row['started_at_utc'])->utc()->getPreciseTimestamp(6);
                $end = CarbonImmutable::parse($row['ended_at_utc'])->utc()->getPreciseTimestamp(6);
                if ($end <= $start) {
                    throw new InvalidArgumentException('An activity interval has invalid boundaries.');
                }
                $range = [
                    $start,
                    $end,
                    $stateKey === null ? null : (string) ($row[$stateKey] ?? 'unknown'),
                    $endReasonKey === null ? null : (string) ($row[$endReasonKey] ?? ''),
                ];
                if ($flagKey !== null) {
                    $range[] = (bool) ($row[$flagKey] ?? false);
                }
                $ranges[] = $range;
            }

            return $ranges;
        };

        $work = $convert($sessions);
        $rest = $convert($breaks);
        $workModes = $convert($modes, 'mode');
        $computer = $convert($activity, 'activity_state');
        $connectivity = $convert($activity, 'connection_state');
        $policyReasonRanges = $convert(array_map(static function (array $row): array {
            $countable = ($row['policy_countable'] ?? false) === true;
            $reason = trim((string) ($row['policy_count_reason'] ?? ''));

            return [...$row, 'policy_reason' => $countable ? 'POLICY_COUNTABLE' : ($reason === '' ? 'POLICY_DECISION_MISSING' : $reason)];
        }, $activity), 'policy_reason');
        $countableActivity = $convert(array_values(array_filter(
            $activity,
            static fn (array $row): bool => ($row['policy_countable'] ?? false) === true,
        )), 'policy_countable');
        $schedule = $scheduleStartUtc === null ? [] : $convert([['started_at_utc' => $scheduleStartUtc, 'ended_at_utc' => $scheduleEndUtc]]);

        // The companion starts reporting idle only after the configured no-input
        // threshold. Preserve the immutable source intervals, but project the
        // preceding threshold window as observed idle once an idle transition is
        // confirmed. Never infer across a session/mode/break, connectivity gap,
        // or ambiguous activity overlap.
        $connectedActive = $convert(array_values(array_filter($activity, static fn (array $row): bool =>
            ($row['activity_state'] ?? null) === 'system_active' && ($row['connection_state'] ?? null) === 'connected')), null, 'client_end_reason');
        $connectedIdle = $convert(array_values(array_filter($activity, static fn (array $row): bool =>
            ($row['activity_state'] ?? null) === 'system_idle' && ($row['connection_state'] ?? null) === 'connected')), null, 'client_end_reason', 'reclassified_from_active');
        $retroactiveIdle = $this->retroactiveIdleRanges(
            $connectedActive,
            $connectedIdle,
            $computer,
            $connectivity,
            $work,
            $rest,
            $workModes,
            $idleThresholdSeconds,
        );
        // Two projections of the same backfill: 'observed' is the legacy
        // remote projection (used for observed_*); 'counted' excludes the
        // backdated-shaped intervals (used for the counted active/idle
        // buckets). Counted is a subset of observed.
        $retroactiveIdleObserved = $retroactiveIdle['observed'];
        $retroactiveIdleCounted = $retroactiveIdle['counted'];
        $boundaries = [];
        foreach ([$work, $rest, $workModes, $computer, $connectivity, $countableActivity, $policyReasonRanges, $schedule, $retroactiveIdleObserved, $retroactiveIdleCounted] as $ranges) {
            foreach ($ranges as [$start, $end]) {
                $boundaries[$start] = true;
                $boundaries[$end] = true;
            }
        }
        $points = array_keys($boundaries);
        sort($points, SORT_NUMERIC);
        $covers = static function (array $ranges, int $start, int $end): bool {
            foreach ($ranges as [$from, $to]) {
                if ($from <= $start && $to >= $end) {
                    return true;
                }
            }

            return false;
        };
        $states = static function (array $ranges, int $start, int $end): array {
            $found = [];
            foreach ($ranges as [$from, $to, $state]) {
                if ($from <= $start && $to >= $end) {
                    $found[$state] = true;
                }
            }

            return array_keys($found);
        };

        $gross = $net = $breakSeconds = $system = $nonSystem = $active = $idle = $offline = $regular = 0;
        $observedActive = $observedIdle = $observedOffline = $policyUnverified = 0;
        $guardedBackfill = 0;
        $policyExclusionReasons = [];
        $idleSegments = [];
        for ($index = 1; $index < count($points); $index++) {
            $start = (int) $points[$index - 1];
            $end = (int) $points[$index];
            if (! $covers($work, $start, $end)) {
                continue;
            }
            $duration = $end - $start;
            $gross += $duration;
            if ($covers($rest, $start, $end)) {
                $breakSeconds += $duration;

                continue;
            }
            $net += $duration;
            if ($schedule !== [] && $covers($schedule, $start, $end)) {
                $regular += $duration;
            }
            $mode = $states($workModes, $start, $end);
            if ($mode === ['NON_SYSTEM_WORK']) {
                $nonSystem += $duration;
            } elseif ($mode === ['SYSTEM_WORK']) {
                $connection = $states($connectivity, $start, $end);
                $isIdleBackfill = $covers($retroactiveIdleObserved, $start, $end);
                $isIdleBackfillCounted = $covers($retroactiveIdleCounted, $start, $end);
                if ($connection === ['offline']) {
                    $observedOffline += $duration;
                    if ($covers($countableActivity, $start, $end)) {
                        $system += $duration;
                        $offline += $duration;
                    } else {
                        $policyUnverified += $duration;
                        $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                    }
                } elseif ($connection === ['connected'] || ($connection === [] && $isIdleBackfill)) {
                    $telemetry = $states($computer, $start, $end);
                    if ($telemetry === ['system_active'] || ($telemetry === [] && $isIdleBackfill)) {
                        $isCountableSegment = $covers($countableActivity, $start, $end);
                        // Observed keeps the legacy backfill projection on
                        // segments the policy does not count (remote
                        // 9aad133 pins those totals, and the segment lands
                        // in policy_unverified_seconds either way). On
                        // countable segments the backdated-shape guard
                        // applies to observed as well, so the portal's
                        // device-activity panel agrees with the counted
                        // buckets.
                        $isIdleBackfillObserved = $isIdleBackfill && ! ($isCountableSegment && ! $isIdleBackfillCounted);
                        if ($isIdleBackfillObserved) {
                            $observedIdle += $duration;
                        } else {
                            $observedActive += $duration;
                        }
                        if ($isCountableSegment) {
                            $system += $duration;
                            if ($isIdleBackfillCounted) {
                                $idle += $duration;
                                $idleSegments[] = [$start, $end];
                            } else {
                                if ($isIdleBackfill) {
                                    $guardedBackfill += $duration;
                                }
                                $active += $duration;
                            }
                        } else {
                            $policyUnverified += $duration;
                            $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                        }
                    } elseif ($telemetry === ['system_idle']) {
                        $observedIdle += $duration;
                        if ($covers($countableActivity, $start, $end)) {
                            $system += $duration;
                            $idle += $duration;
                            $idleSegments[] = [$start, $end];
                        } else {
                            $policyUnverified += $duration;
                            $this->addPolicyExclusionReason($policyExclusionReasons, $states($policyReasonRanges, $start, $end), $duration);
                        }
                    }
                }
            }
        }

        $seconds = static fn (int $microseconds): int => intdiv($microseconds, 1_000_000);
        $policyExclusionReasons = array_map($seconds, $policyExclusionReasons);

        // C9 (2026-12-16 hardening): the partition buckets
        // (break + active + idle + offline + non-system + unknown =
        // gross) are converted from microseconds by largest-remainder
        // allocation, so the reported whole seconds ALWAYS sum exactly
        // to gross_recorded_seconds. Flooring each bucket independently
        // could lose/gain a second against gross with sub-second
        // boundaries, breaking the exact-seconds reconciliation.
        $unknownMicros = max(0, $net - $nonSystem - $active - $idle - $offline);
        [$breakSec, $activeSec, $idleSec, $offlineSec, $nonSystemSec, $unknownSec] =
            self::allocateSeconds([$breakSeconds, $active, $idle, $offline, $nonSystem, $unknownMicros]);
        $grossSec = $breakSec + $activeSec + $idleSec + $offlineSec + $nonSystemSec + $unknownSec;
        $netSec = $grossSec - $breakSec;
        // Observed partition reconciles against net minus non-system.
        $observedUnclassifiedMicros = max(0, $net - $nonSystem - $observedActive - $observedIdle - $observedOffline);
        [$observedActiveSec, $observedIdleSec, $observedOfflineSec, $observedUnclassifiedSec] =
            self::allocateSeconds(
                [$observedActive, $observedIdle, $observedOffline, $observedUnclassifiedMicros],
                max(0, $netSec - $nonSystemSec),
            );

        // Manual idle adjustment (audit #26): move seconds between idle and
        // unknown, clamped to what each bucket holds, so gross still
        // reconciles exactly. Positive = admin says unverified time was idle.
        $appliedAdjustment = max(-$idleSec, min($idleAdjustmentSeconds, $unknownSec));
        $effectiveIdleSec = $idleSec + $appliedAdjustment;
        $effectiveUnknownSec = $unknownSec - $appliedAdjustment;

        // Approved idle exclusions (PDF §8): remove the approved windows'
        // overlap with this summary's own counted-idle segments (including
        // backfill-projected segments) from counted idle, clamped to the
        // effective idle total. Excluded seconds move to their own bucket —
        // they are not active, not unknown, and never silently re-added.
        $exclusionWindows = $this->mergedExclusionWindows($approvedIdleExclusionRanges);
        $excludedSec = min($this->overlapSeconds($idleSegments, $exclusionWindows), $effectiveIdleSec);
        $countedIdleSec = $effectiveIdleSec - $excludedSec;
        $exclusionBreakdown = $this->exclusionBreakdown($idleSegments, $approvedIdleExclusionRanges, $excludedSec);

        // System lock (audit #8): gap after a lock-ended interval until the
        // next interval starts (or the enclosing session ends). Informational
        // only — a subset of unknown, never added to a bucket.
        $lockSec = $this->systemLockSeconds($sessions, $activity);

        // Productive Hours (spec §3): Login − Idle − Break, on the COUNTED
        // idle total (approved-excluded idle does not deduct); the strict
        // verified figure also removes unknown.
        $productiveSec = max(0, $grossSec - $countedIdleSec - $breakSec);
        $verifiedProductiveSec = max(0, $grossSec - $countedIdleSec - $breakSec - $effectiveUnknownSec);
        $productiveMinutes = intdiv($productiveSec, 60);
        $productivityPercent = ($activeSec + $countedIdleSec) > 0
            ? (int) round($activeSec / ($activeSec + $countedIdleSec) * 100)
            : null;

        return [
            'gross_recorded_seconds' => $grossSec,
            'net_recorded_seconds' => $netSec,
            'break_seconds' => $breakSec,
            // QA D3 (2026-12-17): post-adjustment idle (counted + excluded
            // = gross idle after the admin adjustment), so system_work
            // always equals active + counted + excluded + offline. The
            // duplicate gross/net/break/system_work keys that used to sit
            // here are removed (PHP silently kept the second copy).
            'system_work_seconds' => $activeSec + $countedIdleSec + $excludedSec + $offlineSec,
            'system_active_seconds' => $activeSec,
            // Counted idle: raw idle after the admin manual adjustment (local
            // audit #26) AND after approved idle exclusions (PDF §8). With
            // no adjustment and no exclusions this equals the remote raw figure.
            'system_idle_seconds' => $countedIdleSec,
            'system_idle_seconds_before_adjustment' => $idleSec,
            'idle_adjustment_seconds' => $appliedAdjustment,
            // Approved-excluded idle is its own bucket: never active, never
            // unknown. gross_idle_seconds = counted idle + excluded idle.
            'approved_excluded_idle_seconds' => $excludedSec,
            'gross_idle_seconds' => $countedIdleSec + $excludedSec,
            'idle_exclusion_breakdown' => $exclusionBreakdown,
            'productivity_percent' => $productivityPercent,
            'system_lock_seconds' => $lockSec,
            'offline_seconds' => $offlineSec,
            // Observed (pre-policy-gate) telemetry totals (remote fix 9aad133).
            'observed_system_active_seconds' => $observedActiveSec,
            'observed_system_idle_seconds' => $observedIdleSec,
            'observed_offline_seconds' => $observedOfflineSec,
            'observed_unclassified_seconds' => $observedUnclassifiedSec,
            // Seconds of the legacy backfill projection that the
            // backdated-shape guard kept as (counted) active instead of
            // idle — the double-count this fix prevents, per day.
            'backfill_guarded_seconds' => $seconds($guardedBackfill),
            'policy_unverified_seconds' => $seconds($policyUnverified),
            'policy_exclusion_reasons' => $policyExclusionReasons,
            'declared_non_system_seconds' => $nonSystemSec,
            'unknown_or_unverified_seconds' => $effectiveUnknownSec,
            'productive_hours_seconds' => $productiveSec,
            'productive_hours' => sprintf('%02d:%02d', intdiv($productiveMinutes, 60), $productiveMinutes % 60),
            'verified_productive_seconds' => $verifiedProductiveSec,
            'regular_work_seconds' => $schedule === [] ? null : $seconds($regular),
            'recorded_outside_schedule_seconds' => $schedule === [] ? null : $seconds($net - $regular),
            'approved_overtime_seconds' => $approvedOvertimeMinutes * 60,
        ];
    }

    /**
     * Largest-remainder conversion of microsecond buckets to whole
     * seconds summing exactly to $targetSeconds (default: floor of
     * the summed microseconds). Remainder seconds go to the buckets
     * with the largest fractional parts, ties broken by bucket order.
     *
     * @param  list<int>  $microBuckets
     * @return list<int>
     */
    private static function allocateSeconds(array $microBuckets, ?int $targetSeconds = null): array
    {
        $floors = array_map(static fn (int $micros): int => intdiv(max(0, $micros), 1_000_000), $microBuckets);
        $target = $targetSeconds ?? intdiv(array_sum(array_map(static fn (int $m): int => max(0, $m), $microBuckets)), 1_000_000);
        $remainder = $target - array_sum($floors);
        if ($remainder <= 0) {
            return array_values($floors);
        }
        $order = array_keys($microBuckets);
        usort($order, static function (int $a, int $b) use ($microBuckets): int {
            $fractionA = max(0, $microBuckets[$a]) % 1_000_000;
            $fractionB = max(0, $microBuckets[$b]) % 1_000_000;

            return $fractionB <=> $fractionA ?: $a <=> $b;
        });
        foreach ($order as $index) {
            if ($remainder <= 0) {
                break;
            }
            $floors[$index]++;
            $remainder--;
        }

        return array_values($floors);
    }

    /** @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $connectedActive
     *  @param list<array{0: int, 1: int, 2: string|null, 3: string|null, 4?: bool}> $connectedIdle
     *  @param list<array{0: int, 1: int, 2: string|null}> $computer
     *  @param list<array{0: int, 1: int, 2: string|null}> $connectivity
     *  @param list<array{0: int, 1: int}> $sessions
     *  @param list<array{0: int, 1: int}> $breaks
     *  @param list<array{0: int, 1: int, 2: string|null}> $modes
     *  @return array{observed: list<array{0: int, 1: int}>, counted: list<array{0: int, 1: int}>}
     */
    private function retroactiveIdleRanges(
        array $connectedActive,
        array $connectedIdle,
        array $computer,
        array $connectivity,
        array $sessions,
        array $breaks,
        array $modes,
        int $idleThresholdSeconds,
    ): array {
        $thresholdMicros = $idleThresholdSeconds * 1_000_000;
        $continuityGapMicros = 6_000_000;
        $checkpointReasons = [
            'authorization_renewal_checkpoint',
            'authorization_renewed',
            'classification_changed',
            'heartbeat_checkpoint',
            'network_checkpoint',
            'segment_limit',
            'synchronization_checkpoint',
        ];
        $ranges = [];
        $countedRanges = [];
        foreach ($connectedIdle as [$idleStart, $idleEnd, , , $idleFlag]) {
            $candidateStart = $idleStart - $thresholdMicros;
            $hasActivityBarrier = false;
            foreach ($computer as [$from, $to, $state]) {
                if ($state !== 'system_active' && $from < $idleStart && $to > $candidateStart) {
                    $hasActivityBarrier = true;
                    break;
                }
            }
            if (! $hasActivityBarrier) {
                foreach ($connectivity as [$from, $to, $state]) {
                    if ($state !== 'connected' && $from < $idleStart && $to > $candidateStart) {
                        $hasActivityBarrier = true;
                        break;
                    }
                }
            }
            if (! $this->containedByRange($candidateStart, $idleStart, $sessions)
                || ! $this->containedByMode($candidateStart, $idleStart, $modes, 'SYSTEM_WORK')
                || $this->overlapsAnyRange($candidateStart, $idleStart, $breaks)
                || $hasActivityBarrier
                || ! $this->continuouslyCoveredBy($candidateStart, $idleStart, $connectedActive, $continuityGapMicros, $checkpointReasons)) {
                continue;
            }
            $ranges[] = [$candidateStart, $idleStart];
            if (! $this->isBackdatedIdleShape($idleStart, $idleEnd, $idleFlag ?? false, $connectedActive, $thresholdMicros)) {
                $countedRanges[] = [$candidateStart, $idleStart];
            }
        }

        return ['observed' => $ranges, 'counted' => $countedRanges];
    }

    /**
     * Backdated-shape guard (Dec 2026, spec-gaps §1 FLAG): does this idle
     * interval start at the LAST INPUT (current desktop backdated it
     * there) rather than at a threshold CROSSING? Any one signal
     * exempts it from the COUNTED backfill:
     *
     * (1) Persisted flag — the interval arrived under the sync
     *     `reclassifications` key (server flipped it from active to
     *     idle) and the sync service recorded `reclassified_from_active`.
     *     Certain: the desktop reclassified it from its last input.
     * (2) Stored duration — the interval already spans a full threshold
     *     from its start, so the desktop recorded the whole episode
     *     from there. A threshold-crossing slice is a short sliver
     *     (remote tests: 1s; real old desktop: one heartbeat slice,
     *     ~15–35s) because heartbeat checkpoints slice the episode.
     * (3) Split sibling — a connected active interval ends exactly at
     *     this idle start with a routine checkpoint reason, so the
     *     desktop split an active interval at the last input (or
     *     flipped an unsynced slice from there). The old engine always
     *     ends the interval directly before an idle start with
     *     'classification_changed' (or no reason), never a checkpoint
     *     reason, so this cannot be threshold-crossing data.
     *
     * Deliberately NOT a signal: `client_end_reason` =
     * 'classification_changed' on the preceding active interval — the
     * old engine ends its pre-idle interval that way too (remote
     * checkpoint test pins backfill ON for exactly that shape).
     *
     * @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $connectedActive
     */
    private function isBackdatedIdleShape(
        int $idleStart,
        int $idleEnd,
        bool $reclassifiedFlag,
        array $connectedActive,
        int $thresholdMicros,
    ): bool {
        if ($reclassifiedFlag) {
            return true;
        }
        if ($idleEnd - $idleStart >= $thresholdMicros) {
            return true;
        }
        foreach ($connectedActive as [, $to, , $endReason]) {
            // Timestamps arrive as floats from getPreciseTimestamp(6);
            // $idleStart was coerced to int by the parameter type, so
            // compare as ints (float === int is always false in PHP).
            if ((int) $to === $idleStart && in_array($endReason, self::BACKDATED_SPLIT_REASONS, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function containedByRange(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from <= $start && $to >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int, 2: string|null}> $ranges */
    private function containedByMode(int $start, int $end, array $ranges, string $mode): bool
    {
        foreach ($ranges as [$from, $to, $state]) {
            if ($state === $mode && $from <= $start && $to >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function overlapsAnyRange(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from < $end && $to > $start) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: int, 2: string|null, 3: string|null}> $ranges
     *  @param list<string> $checkpointReasons
     */
    private function continuouslyCoveredBy(int $start, int $end, array $ranges, int $continuityGapMicros, array $checkpointReasons): bool
    {
        $clipped = [];
        foreach ($ranges as [$from, $to, , $endReason]) {
            if ($from < $end && $to > $start) {
                $clipped[] = [max($from, $start), min($to, $end), $endReason];
            }
        }
        usort($clipped, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $coveredUntil = $start;
        $previousEndReason = null;
        foreach ($clipped as [$from, $to, $endReason]) {
            if ($from > $coveredUntil) {
                $gap = $from - $coveredUntil;
                if ($gap > $continuityGapMicros || ! in_array($previousEndReason, $checkpointReasons, true)) {
                    return false;
                }
            }
            $coveredUntil = max($coveredUntil, $to);
            $previousEndReason = $endReason;
            if ($coveredUntil >= $end) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, int> $totals
     *  @param list<string> $reasons
     */
    private function addPolicyExclusionReason(array &$totals, array $reasons, int $duration): void
    {
        $reasons = array_values(array_filter($reasons, static fn (string $reason): bool => $reason !== 'POLICY_COUNTABLE'));
        $reason = $reasons[0] ?? 'POLICY_DECISION_MISSING';
        $totals[$reason] = ($totals[$reason] ?? 0) + $duration;
    }

    /**
     * Approved idle-exclusion windows, parsed to microsecond ranges and
     * merged so overlapping windows never double-count a second. A window
     * with an invalid boundary is a caller bug, not silent data loss.
     *
     * @param  list<array{id?: int|string|null, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    private function mergedExclusionWindows(array $ranges): array
    {
        $parsed = [];
        foreach ($ranges as $range) {
            $start = CarbonImmutable::parse($range['started_at_utc'])->utc()->getPreciseTimestamp(6);
            $end = CarbonImmutable::parse($range['ended_at_utc'])->utc()->getPreciseTimestamp(6);
            if ($end <= $start) {
                throw new InvalidArgumentException('An approved idle-exclusion window has invalid boundaries.');
            }
            $parsed[] = [$start, $end];
        }
        usort($parsed, static fn (array $left, array $right): int => $left[0] <=> $right[0] ?: $left[1] <=> $right[1]);
        $merged = [];
        foreach ($parsed as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /** @param list<array{0: int, 1: int}> $segments
     *  @param list<array{0: int, 1: int}> $windows
     */
    private function overlapSeconds(array $segments, array $windows): int
    {
        $micros = 0;
        foreach ($segments as [$start, $end]) {
            foreach ($windows as [$from, $to]) {
                $overlapStart = max($start, $from);
                $overlapEnd = min($end, $to);
                if ($overlapEnd > $overlapStart) {
                    $micros += $overlapEnd - $overlapStart;
                }
            }
        }

        return intdiv($micros, 1_000_000);
    }

    /**
     * Per-window applied seconds, in window-start order, capped in total at
     * the applied exclusion so the breakdown always sums exactly to
     * `approved_excluded_idle_seconds`. Assumes the windows do not overlap
     * each other (enforced by IdleExceptionService); overlapping windows
     * would still sum correctly because of the running cap, but the split
     * between them would be order-dependent.
     *
     * @param  list<array{0: int, 1: int}>  $segments
     * @param  list<array{id?: int|string|null, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $ranges
     * @return list<array{id: int|string|null, seconds: int}>
     */
    private function exclusionBreakdown(array $segments, array $ranges, int $totalExcludedSeconds): array
    {
        $parsed = [];
        foreach ($ranges as $range) {
            $parsed[] = [
                'id' => $range['id'] ?? null,
                'start' => CarbonImmutable::parse($range['started_at_utc'])->utc()->getPreciseTimestamp(6),
                'end' => CarbonImmutable::parse($range['ended_at_utc'])->utc()->getPreciseTimestamp(6),
            ];
        }
        usort($parsed, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);
        $breakdown = [];
        $remaining = $totalExcludedSeconds;
        foreach ($parsed as $window) {
            if ($remaining <= 0) {
                break;
            }
            $seconds = min($this->overlapSeconds($segments, [[$window['start'], $window['end']]]), $remaining);
            if ($seconds > 0) {
                $breakdown[] = ['id' => $window['id'], 'seconds' => $seconds];
                $remaining -= $seconds;
            }
        }

        return $breakdown;
    }

    /**
     * Estimate locked time from stored stop reasons. The desktop stops
     * tracking on screen lock / suspend, so the locked span has no interval;
     * the last interval before it carries client_end_reason `screen_locked`
     * or `system_suspend`. The lock is the gap from that interval's end to
     * the next interval's start (same session set), or to the enclosing
     * session end when the session ends while locked.
     *
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $sessions
     * @param  list<array{activity_state: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string, client_end_reason?: string|null}>  $activity
     */
    private function systemLockSeconds(array $sessions, array $activity): int
    {
        $intervals = [];
        foreach ($activity as $row) {
            $start = CarbonImmutable::parse($row['started_at_utc'])->utc()->getTimestamp();
            $end = CarbonImmutable::parse($row['ended_at_utc'])->utc()->getTimestamp();
            if ($end > $start) {
                $intervals[] = [$start, $end, (string) ($row['client_end_reason'] ?? '')];
            }
        }
        if ($intervals === []) {
            return 0;
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $sessionEnds = [];
        foreach ($sessions as $session) {
            $sessionEnds[] = CarbonImmutable::parse($session['ended_at_utc'])->utc()->getTimestamp();
        }
        sort($sessionEnds);

        $lock = 0;
        $count = count($intervals);
        foreach ($intervals as $index => [$start, $end, $endReason]) {
            if (! in_array($endReason, ['screen_locked', 'system_suspend'], true)) {
                continue;
            }
            $nextStart = $index + 1 < $count ? $intervals[$index + 1][0] : null;
            $bound = $nextStart;
            if ($bound === null) {
                foreach ($sessionEnds as $sessionEnd) {
                    if ($sessionEnd >= $end) {
                        $bound = $sessionEnd;
                        break;
                    }
                }
            }
            if ($bound !== null && $bound > $end) {
                $lock += $bound - $end;
            }
        }

        return $lock;
    }

    /**
     * Legacy classification path (sessions/breaks/modes only — NO desktop
     * activity input, so idle is unknown here). `verified_productivity_seconds`
     * is therefore intentionally null in THIS method: it cannot be computed
     * without idle/unknown, and inventing it would be wrong. The live path
     * is calculateActivity(), which returns `verified_productive_seconds`
     * (strict: gross − idle − break − unknown) and the named spec metric
     * `productive_hours_seconds` (gross − idle − break). Callers that have
     * activity data must read those fields from the `activity` block, not
     * from this legacy `classification` block.
     *
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $sessions
     * @param  list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $breaks
     * @param  list<array{mode: string, started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}>  $intervals
     * @return array{recorded_work_seconds: int, break_seconds: int, system_work_seconds: int, declared_non_system_seconds: int, unclassified_seconds: int, computer_idle_excluded_seconds: int, verified_productivity_seconds: null}
     */
    public function calculate(array $sessions, array $breaks, array $intervals): array
    {
        $work = $this->ranges($sessions);
        $rest = $this->ranges($breaks);
        $modes = $this->ranges($intervals);
        foreach ([...$rest, ...$modes] as [$start, $end]) {
            if (! $this->containedBy($start, $end, $work)) {
                throw new InvalidArgumentException('An interval falls outside a completed attendance session.');
            }
        }
        foreach ($modes as [$start, $end]) {
            foreach ($rest as [$breakStart, $breakEnd]) {
                if ($start < $breakEnd && $breakStart < $end) {
                    throw new InvalidArgumentException('Work-mode time overlaps a break.');
                }
            }
        }
        $recorded = $this->seconds($work) - $this->seconds($rest);
        $system = 0;
        $declared = 0;
        foreach ($intervals as $interval) {
            $duration = CarbonImmutable::parse($interval['ended_at_utc'])->utc()->getTimestamp()
                - CarbonImmutable::parse($interval['started_at_utc'])->utc()->getTimestamp();
            if ($interval['mode'] === 'SYSTEM_WORK') {
                $system += $duration;
            } elseif ($interval['mode'] === 'NON_SYSTEM_WORK') {
                $declared += $duration;
            } else {
                throw new InvalidArgumentException('Unsupported work-mode classification.');
            }
        }
        if ($system + $declared > $recorded) {
            throw new InvalidArgumentException('Classified work exceeds recorded attendance time.');
        }

        return [
            'recorded_work_seconds' => $recorded,
            'break_seconds' => $this->seconds($rest),
            'system_work_seconds' => $system,
            'declared_non_system_seconds' => $declared,
            'unclassified_seconds' => $recorded - $system - $declared,
            'computer_idle_excluded_seconds' => $declared,
            'verified_productivity_seconds' => null,
        ];
    }

    /** @param list<array{started_at_utc: DateTimeInterface|string, ended_at_utc: DateTimeInterface|string}> $rows
     * @return list<array{0: int, 1: int}>
     */
    private function ranges(array $rows): array
    {
        $ranges = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row['started_at_utc'])->utc()->getTimestamp();
            $end = CarbonImmutable::parse($row['ended_at_utc'])->utc()->getTimestamp();
            if ($end <= $start) {
                throw new InvalidArgumentException('An interval has invalid boundaries.');
            }
            $ranges[] = [$start, $end];
        }
        usort($ranges, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $previousEnd = null;
        foreach ($ranges as [$start, $end]) {
            if ($previousEnd !== null && $start < $previousEnd) {
                throw new InvalidArgumentException('Overlapping intervals cannot be counted twice.');
            }
            $previousEnd = $end;
        }

        return $ranges;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function seconds(array $ranges): int
    {
        return array_sum(array_map(static fn (array $range): int => $range[1] - $range[0], $ranges));
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private function containedBy(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$outerStart, $outerEnd]) {
            if ($start >= $outerStart && $end <= $outerEnd) {
                return true;
            }
        }

        return false;
    }
}
