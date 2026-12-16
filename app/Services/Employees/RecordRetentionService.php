<?php

namespace App\Services\Employees;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled cleanup of ephemeral/operational rows (records:prune,
 * daily off-peak). Retention windows live in config/retention.php and
 * are deliberately conservative: nothing that could be needed for an
 * audit or payroll dispute is pruned here (attendance, TCR, leave,
 * overtime, payroll and audit_logs are never touched — they have no
 * approved deletion rule).
 *
 * Pruned, and only when provably expired/old:
 * - sessions idle beyond max(session lifetime, retention days)
 * - password_reset_tokens older than the retention window
 *   (null created_at rows are kept: age unprovable)
 * - failed_jobs older than the retention window
 * - job_batches FINISHED longer ago than the retention window
 *   (unfinished batches are never pruned)
 * - notifications that are read AND delivered AND read longer ago
 *   than the retention window (unread/pending/failed/suppressed
 *   rows are never pruned — inbox and Admin mail-failure retry
 *   depend on them)
 * - orientation playback events via
 *   OnboardingOrientationService::pruneOldEvents() (its own config)
 *
 * Deletes run in bounded chunks so a large backlog never holds one
 * long lock. Missing tables (pre-migration) are skipped, not errors.
 */
class RecordRetentionService
{
    private const CHUNK = 1000;

    public function __construct(private readonly OnboardingOrientationService $orientation) {}

    /**
     * @return array<string, int> rows pruned (or, with $dryRun, rows
     *                            that would be pruned) per table
     */
    public function prune(bool $dryRun = false): array
    {
        $now = CarbonImmutable::now('UTC');
        $counts = [
            'sessions' => $this->pruneSessions($now, $dryRun),
            'password_reset_tokens' => $this->pruneByTimestamp(
                'password_reset_tokens', 'email', 'created_at',
                $now->subDays($this->days('password_reset_tokens_days', 7)), $dryRun),
            'failed_jobs' => $this->pruneByTimestamp(
                'failed_jobs', 'id', 'failed_at',
                $now->subDays($this->days('failed_jobs_days', 90)), $dryRun),
            'job_batches' => $this->pruneJobBatches($now, $dryRun),
            'notifications' => $this->pruneReadNotifications($now, $dryRun),
            'orientation_playback_events' => $this->pruneOrientationEvents($now, $dryRun),
            // Database cache driver never GCs expired rows itself;
            // live audit 2026-12-16 found 298/301 cache rows expired.
            'cache' => $this->pruneExpiredCacheRows('cache', $now, $dryRun),
            'cache_locks' => $this->pruneExpiredCacheRows('cache_locks', $now, $dryRun),
        ];

        Log::info('records.prune'.($dryRun ? '_dry_run' : ''), $counts);

        return $counts;
    }

    private function days(string $key, int $default): int
    {
        $configured = (int) config('retention.'.$key, $default);

        // A blank/zero/negative env value must never widen cleanup.
        return $configured >= 1 ? $configured : $default;
    }

    private function pruneSessions(CarbonImmutable $now, bool $dryRun): int
    {
        if (! Schema::hasTable('sessions')) {
            return 0;
        }
        // Expired means idle past the configured lifetime; the
        // retention floor keeps a week of slack beyond that so a
        // just-expired session is never deleted from under a user
        // whose lifetime was raised after the row was written.
        $lifetimeSeconds = max(60, (int) config('session.lifetime', 480)) * 60;
        $retentionSeconds = $this->days('sessions_idle_days', 7) * 86400;
        $cutoff = $now->timestamp - max($lifetimeSeconds, $retentionSeconds);

        return $this->deleteChunked(
            'sessions', fn (): Builder => DB::table('sessions')->where('last_activity', '<', $cutoff),
            'id', $dryRun);
    }

    private function pruneByTimestamp(string $table, string $key, string $column, CarbonImmutable $cutoff, bool $dryRun): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        return $this->deleteChunked(
            $table, fn (): Builder => DB::table($table)->whereNotNull($column)->where($column, '<', $cutoff),
            $key, $dryRun);
    }

    private function pruneJobBatches(CarbonImmutable $now, bool $dryRun): int
    {
        if (! Schema::hasTable('job_batches')) {
            return 0;
        }
        $cutoff = $now->subDays($this->days('job_batches_days', 90))->timestamp;

        return $this->deleteChunked(
            'job_batches', fn (): Builder => DB::table('job_batches')
                ->whereNotNull('finished_at')->where('finished_at', '<', $cutoff),
            'id', $dryRun);
    }

    private function pruneReadNotifications(CarbonImmutable $now, bool $dryRun): int
    {
        if (! Schema::hasTable('notifications')
            || ! Schema::hasColumn('notifications', 'read_at')
            || ! Schema::hasColumn('notifications', 'delivery_status')) {
            return 0;
        }
        $cutoff = $now->subDays($this->days('read_notifications_days', 365));

        return $this->deleteChunked(
            'notifications', fn (): Builder => DB::table('notifications')
                ->whereNotNull('read_at')->where('read_at', '<', $cutoff)
                ->where('delivery_status', 'delivered'),
            'id', $dryRun);
    }

    private function pruneOrientationEvents(CarbonImmutable $now, bool $dryRun): int
    {
        if (! Schema::hasTable('orientation_playback_events')) {
            return 0;
        }
        if (! $dryRun) {
            return $this->orientation->pruneOldEvents();
        }
        // Dry run mirrors pruneOldEvents()' own cutoff without deleting.
        $days = max(1, (int) config('onboarding.orientation_playback_events_retention_days', 90));

        return DB::table('orientation_playback_events')
            ->where('created_at', '<', $now->subDays($days))->count();
    }

    private function pruneExpiredCacheRows(string $table, CarbonImmutable $now, bool $dryRun): int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'expiration')) {
            return 0;
        }

        // expiration is a unix timestamp; only rows already expired by
        // a full day are removed, so a live lock/entry is never touched.
        return $this->deleteChunked(
            $table,
            fn (): Builder => DB::table($table)->where('expiration', '<', $now->subDay()->timestamp),
            'key',
            $dryRun);
    }

    /** @param callable(): Builder $query */
    private function deleteChunked(string $table, callable $query, string $key, bool $dryRun): int
    {
        if ($dryRun) {
            return $query()->count();
        }
        $deleted = 0;
        do {
            $keys = $query()->limit(self::CHUNK)->pluck($key);
            if ($keys->isEmpty()) {
                break;
            }
            $deleted += DB::table($table)->whereIn($key, $keys)->delete();
        } while ($keys->count() === self::CHUNK);

        return $deleted;
    }
}
