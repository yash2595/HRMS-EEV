<?php

namespace App\Services\Employees;

use Carbon\CarbonInterface;

class OrientationSegmentValidator
{
    /**
     * Sort and merge overlapping or 1-second-adjacent [start, end] watched ranges.
     *
     * @param  array<int, array{0: int|float, 1: int|float}>  $segments
     * @return array<int, array{0: int, 1: int}>
     */
    public function mergeSegments(array $segments, ?int $durationSeconds = null): array
    {
        $normalized = [];
        foreach ($segments as $seg) {
            if (! is_array($seg) || count($seg) < 2) {
                continue;
            }
            $start = max(0, (int) floor((float) $seg[0]));
            $end = max(0, (int) ceil((float) $seg[1]));
            if ($durationSeconds !== null && $durationSeconds > 0) {
                $start = min($start, $durationSeconds);
                $end = min($end, $durationSeconds);
            }
            if ($end > $start) {
                $normalized[] = [$start, $end];
            }
        }

        if ($normalized === []) {
            return [];
        }

        usort($normalized, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        $merged = [$normalized[0]];
        for ($i = 1, $count = count($normalized); $i < $count; $i++) {
            $lastIndex = count($merged) - 1;
            [$curStart, $curEnd] = $normalized[$i];
            if ($curStart <= $merged[$lastIndex][1] + 1) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $curEnd);
            } else {
                $merged[] = [$curStart, $curEnd];
            }
        }

        return $merged;
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $segments
     */
    public function coveredSeconds(array $segments, int $durationSeconds): int
    {
        if ($durationSeconds <= 0) {
            return 0;
        }
        $merged = $this->mergeSegments($segments, $durationSeconds);
        $total = 0;
        foreach ($merged as [$start, $end]) {
            $total += ($end - $start);
        }

        return min($durationSeconds, $total);
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $segments
     * @return array<int, array{0: int, 1: int}>
     */
    public function remainingRanges(array $segments, int $durationSeconds): array
    {
        if ($durationSeconds <= 0) {
            return [];
        }
        $merged = $this->mergeSegments($segments, $durationSeconds);
        $remaining = [];
        $cursor = 0;
        foreach ($merged as [$start, $end]) {
            if ($start > $cursor) {
                $remaining[] = [$cursor, $start];
            }
            $cursor = max($cursor, $end);
        }
        if ($cursor < $durationSeconds) {
            $remaining[] = [$cursor, $durationSeconds];
        }

        return $remaining;
    }

    /**
     * Pure heartbeat evaluator: validates playback rate, contiguity, visibility, mute, stall,
     * and offline/heartbeat-gap plausibility before crediting a new media range.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $heartbeat
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function processHeartbeat(array $state, array $heartbeat, CarbonInterface $serverNow, array $config): array
    {
        $duration = max(1, (int) ($config['duration_seconds'] ?? 1));
        $maxRate = max(1.0, (float) ($config['max_playback_rate'] ?? 1.5));
        $minRate = max(0.25, (float) ($config['min_playback_rate'] ?? 0.75));
        $gapLimit = max(10, (int) ($config['heartbeat_gap_seconds'] ?? 30));
        $hiddenLimit = max(1, (int) ($config['hidden_pause_seconds'] ?? 10));
        $mutedLimit = max(1, (int) ($config['muted_credit_limit_seconds'] ?? 60));
        $tolerance = max(1.0, (float) ($config['tolerance'] ?? 1.15));
        $slack = max(0, (int) ($config['slack_seconds'] ?? 2));

        $segments = $this->mergeSegments(is_array($state['segments'] ?? null) ? $state['segments'] : [], $duration);
        $lastPos = max(0, min($duration, (int) ($state['last_position'] ?? 0)));
        $verifiedUpTo = max(0, min($duration, (int) ($state['verified_up_to'] ?? 0)));
        $totalWall = max(0, (int) ($state['total_wall_seconds'] ?? 0));
        $mutedSeconds = max(0, (int) ($state['muted_seconds'] ?? 0));
        $hiddenSeconds = max(0, (int) ($state['hidden_seconds'] ?? 0));
        $maxRateUsed = (float) ($state['max_rate_used'] ?? 1.0);
        $flags = is_array($state['flags'] ?? null) ? array_values(array_unique($state['flags'])) : [];

        $lastAt = $state['last_heartbeat_at'] ?? null;
        $wallDelta = $lastAt instanceof CarbonInterface ? max(0, (int) $lastAt->diffInSeconds($serverNow, true)) : 0;

        $mediaPos = max(0, min($duration, (int) round((float) ($heartbeat['media_position'] ?? 0))));
        $rawRate = (float) ($heartbeat['playback_rate'] ?? 1.0);
        $playState = (string) ($heartbeat['state'] ?? 'playing');
        $visible = (bool) ($heartbeat['visible'] ?? true);
        $muted = (bool) ($heartbeat['muted'] ?? false);
        $captionsOnly = (bool) ($heartbeat['captions_only'] ?? false);
        $bufferedStall = (bool) ($heartbeat['buffered_stall'] ?? false);

        $action = 'CONTINUE';
        $credited = 0;

        if ($rawRate > $maxRate + 0.01) {
            $flags[] = 'RATE_TAMPER';
            $action = 'REWIND_TO';
        }
        $effectiveRate = max($minRate, min($maxRate, $rawRate));
        if ($playState === 'playing') {
            $maxRateUsed = max($maxRateUsed, $effectiveRate);
        }

        if ($wallDelta > $gapLimit) {
            $flags[] = 'HEARTBEAT_GAP';
            $effectiveWall = 0;
        } else {
            $effectiveWall = $wallDelta;
        }

        if (! $visible && $playState === 'playing') {
            $hiddenSeconds += $effectiveWall;
            if ($hiddenSeconds > $hiddenLimit) {
                $flags[] = 'HIDDEN_TAB';
                $action = 'PAUSE';
            }
        } else {
            $hiddenSeconds = 0;
        }

        if ($muted && ! $captionsOnly && $playState === 'playing') {
            $mutedSeconds += $effectiveWall;
        } else {
            $mutedSeconds = 0;
        }

        $integrityBlocked = $bufferedStall
            || $playState !== 'playing'
            || (! $visible && $hiddenSeconds > $hiddenLimit)
            || ($muted && ! $captionsOnly && $mutedSeconds > $mutedLimit);

        $maxCreditable = (int) floor($effectiveWall * $effectiveRate * $tolerance) + $slack;
        $mediaDelta = $mediaPos - $lastPos;

        if ($mediaPos > $verifiedUpTo && $mediaDelta > $maxCreditable) {
            // Forward jump / forged heartbeat / console seek beyond allowed boundary
            $flags[] = 'SEEK_JUMP_ATTEMPT';
            $action = 'REWIND_TO';
            if (! $integrityBlocked && $effectiveWall > 0 && $rawRate > $maxRate + 0.01) {
                // Credit at most plausible rate from lastPos when rate was tampered
                $cappedAdvance = min($duration - $lastPos, (int) floor($effectiveWall * $maxRate * $tolerance) + $slack);
                if ($cappedAdvance > 0) {
                    $segments = $this->mergeSegments([...$segments, [$lastPos, $lastPos + $cappedAdvance]], $duration);
                    $credited = $cappedAdvance;
                    $totalWall += $effectiveWall;
                }
            }
            $nextPos = $verifiedUpTo;
        } elseif (! $integrityBlocked && $mediaDelta > 0) {
            $credited = min($mediaDelta, $maxCreditable);
            if ($credited > 0) {
                $segEnd = min($duration, $lastPos + $credited);
                $segments = $this->mergeSegments([...$segments, [$lastPos, $segEnd]], $duration);
                $totalWall += $effectiveWall;
                $nextPos = $segEnd;
            } else {
                $nextPos = $lastPos;
            }
        } else {
            // Backward seek or paused/stalled/muted/hidden: update position only within verified boundary
            $nextPos = $mediaPos <= $verifiedUpTo ? $mediaPos : $verifiedUpTo;
            if (! $integrityBlocked && $playState === 'playing' && $effectiveWall > 0) {
                $totalWall += $effectiveWall;
            }
        }

        $newVerifiedUpTo = 0;
        foreach ($segments as [$s, $e]) {
            $newVerifiedUpTo = max($newVerifiedUpTo, $e);
        }
        $newVerifiedUpTo = max($verifiedUpTo, min($duration, $newVerifiedUpTo));

        return [
            'segments' => $segments,
            'last_position' => $nextPos,
            'verified_up_to' => $newVerifiedUpTo,
            'allowed_max_position' => $newVerifiedUpTo,
            'credited_seconds' => $credited,
            'total_wall_seconds' => $totalWall,
            'muted_seconds' => $mutedSeconds,
            'hidden_seconds' => $hiddenSeconds,
            'max_rate_used' => round($maxRateUsed, 2),
            'flags' => array_values(array_unique($flags)),
            'action' => $action,
        ];
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $segments
     * @param  array<string, mixed>  $config
     * @return array{completed: bool, coverage_pct: float, covered_seconds: int, remaining_ranges: array<int, array{0: int, 1: int}>, tail_covered: bool, wall_floor_met: bool}
     */
    public function evaluateCompletion(array $segments, int $durationSeconds, int $totalWallSeconds, array $config): array
    {
        if ($durationSeconds <= 0) {
            return [
                'completed' => false, 'coverage_pct' => 0.0, 'covered_seconds' => 0,
                'remaining_ranges' => [], 'tail_covered' => false, 'wall_floor_met' => false,
            ];
        }

        $merged = $this->mergeSegments($segments, $durationSeconds);
        $covered = $this->coveredSeconds($merged, $durationSeconds);
        $coveragePct = round(($covered / $durationSeconds) * 100, 2);
        $remaining = $this->remainingRanges($merged, $durationSeconds);

        $thresholdPct = (float) ($config['completion_coverage_pct'] ?? 98.0);
        $tailSeconds = min($durationSeconds, max(1, (int) ($config['end_tail_seconds'] ?? 30)));
        $tailStart = max(0, $durationSeconds - $tailSeconds);

        $tailCovered = false;
        foreach ($merged as [$start, $end]) {
            if ($start <= $tailStart && $end >= $durationSeconds) {
                $tailCovered = true;
                break;
            }
        }

        $maxRate = max(1.0, (float) ($config['max_playback_rate'] ?? 1.5));
        $wallFloor = (int) floor(($durationSeconds / $maxRate) * 0.95);
        $wallFloorMet = $totalWallSeconds >= $wallFloor;

        return [
            'completed' => $coveragePct >= $thresholdPct && $tailCovered && $wallFloorMet,
            'coverage_pct' => $coveragePct,
            'covered_seconds' => $covered,
            'remaining_ranges' => $remaining,
            'tail_covered' => $tailCovered,
            'wall_floor_met' => $wallFloorMet,
        ];
    }
}
