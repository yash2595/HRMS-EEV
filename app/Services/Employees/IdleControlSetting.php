<?php

namespace App\Services\Employees;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Admin idle controls (Dec 2026, audit #26), stored in the existing
 * system_settings table — the same pattern as OfficeHoursSetting, no new
 * tables:
 *
 * - `attendance.idle_threshold_seconds`: org-wide idle threshold in seconds.
 *   Default 300 (config `desktop.idle_threshold_seconds`). When configured
 *   it is what DesktopDeviceService returns as `idle_threshold_seconds` in
 *   the desktop heartbeat/status config response, so a freshly connecting
 *   desktop picks it up. The desktop classifier itself still applies the
 *   threshold locally; the server never re-classifies activity by threshold.
 * - `attendance.idle_adjustment.{employee_id}.{YYYY-MM-DD}`: a manual
 *   idle-seconds correction for one employee-day, set by an Admin with a
 *   mandatory audit reason. WorkModeSummaryCalculator applies it to the
 *   effective idle total (and therefore to productive / verified-productive
 *   seconds) and surfaces it as `idle_adjustment_seconds`.
 *
 * What is deliberately NOT here: the exception-approval flow itself.
 * Idle exceptions live in IdleExceptionService (Dec 2026, PDF §8):
 * an employee raises an idle exception with a reason, a TL/Admin approves
 * or rejects with a reason, and approval writes an
 * `idle_session_exclusions` row that WorkModeService feeds to the summary
 * calculator. Admins can also apply a correction directly with an audit
 * reason via the manual adjustment above, or approve an idle window
 * directly via IdleExceptionService::createDirectExclusion.
 */
class IdleControlSetting
{
    public const THRESHOLD_KEY = 'attendance.idle_threshold_seconds';

    public const DEFAULT_THRESHOLD_SECONDS = 300;

    public const MIN_THRESHOLD_SECONDS = 60;

    public const MAX_THRESHOLD_SECONDS = 3600;

    public const MAX_ADJUSTMENT_SECONDS = 43200;

    /** Effective idle threshold: stored admin value, else the config default. */
    public function effectiveThresholdSeconds(): int
    {
        $stored = $this->getThreshold();

        return $stored ?? (int) config('desktop.idle_threshold_seconds', self::DEFAULT_THRESHOLD_SECONDS);
    }

    /** @return int|null Null when no admin threshold is stored. */
    public function getThreshold(): ?int
    {
        if (! Schema::hasTable('system_settings')) {
            return null;
        }

        $raw = DB::table('system_settings')->where('setting_key', self::THRESHOLD_KEY)->value('setting_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || ! isset($decoded['seconds']) || ! is_int($decoded['seconds'])) {
            return null;
        }

        return $decoded['seconds'];
    }

    /** @return array{seconds: int, updated_at_utc: ?string, configured: bool} */
    public function threshold(): array
    {
        $row = Schema::hasTable('system_settings')
            ? DB::table('system_settings')->where('setting_key', self::THRESHOLD_KEY)->first(['setting_value', 'updated_at'])
            : null;
        $stored = $this->getThreshold();

        return [
            'seconds' => $stored ?? (int) config('desktop.idle_threshold_seconds', self::DEFAULT_THRESHOLD_SECONDS),
            'configured' => $stored !== null,
            'default_seconds' => self::DEFAULT_THRESHOLD_SECONDS,
            'updated_at_utc' => $row?->updated_at === null ? null : CarbonImmutable::parse($row->updated_at)->utc()->toIso8601String(),
        ];
    }

    /** @return array{seconds: int, updated_at_utc: string} */
    public function configureThreshold(User $actor, int $seconds, string $reason, OrganizationAudit $audit): array
    {
        if ($seconds < self::MIN_THRESHOLD_SECONDS || $seconds > self::MAX_THRESHOLD_SECONDS) {
            throw ValidationException::withMessages(['idle_threshold_seconds' => 'Idle threshold must be between 60 and 3600 seconds.']);
        }
        if (mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An audit reason between 3 and 1000 characters is required.']);
        }

        return DB::transaction(function () use ($actor, $seconds, $reason, $audit): array {
            $row = DB::table('system_settings')->where('setting_key', self::THRESHOLD_KEY)->lockForUpdate()->first();
            $before = $row?->setting_value === null ? null : json_decode($row->setting_value, true);
            $now = CarbonImmutable::now('UTC');
            $value = ['seconds' => $seconds];
            $values = ['category' => 'attendance', 'setting_value' => json_encode($value, JSON_THROW_ON_ERROR),
                'external_secret_reference' => null, 'description' => 'Admin-configured idle threshold (seconds of no input before time counts as idle).',
                'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
            if ($row === null) {
                DB::table('system_settings')->insert($values + ['setting_key' => self::THRESHOLD_KEY, 'created_at' => $now]);
            } else {
                DB::table('system_settings')->where('id', $row->id)->update($values);
            }
            $audit->record($actor, 'attendance.idle_threshold.configured', 'system_setting', $row?->id,
                ['idle_threshold_seconds' => $before, 'reason' => trim($reason)], ['idle_threshold_seconds' => $value]);

            return ['seconds' => $seconds, 'updated_at_utc' => $now->toIso8601String()];
        }, 3);
    }

    public static function adjustmentKey(int $employeeId, string $workDate): string
    {
        return "attendance.idle_adjustment.{$employeeId}.{$workDate}";
    }

    /**
     * Manual idle correction for one employee-day, in seconds (positive adds
     * idle, negative removes idle). 0 / no row means "no correction".
     *
     * @return array{seconds: int, reason: string|null, set_by_user_id: int|null, updated_at_utc: string|null}
     */
    public function getAdjustment(int $employeeId, string $workDate): array
    {
        $empty = ['seconds' => 0, 'reason' => null, 'set_by_user_id' => null, 'updated_at_utc' => null];
        if (! Schema::hasTable('system_settings')) {
            return $empty;
        }
        $raw = DB::table('system_settings')->where('setting_key', self::adjustmentKey($employeeId, $workDate))->value('setting_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || ! isset($decoded['seconds']) || ! is_int($decoded['seconds'])) {
            return $empty;
        }

        return [
            'seconds' => $decoded['seconds'],
            'reason' => is_string($decoded['reason'] ?? null) ? $decoded['reason'] : null,
            'set_by_user_id' => is_int($decoded['set_by_user_id'] ?? null) ? $decoded['set_by_user_id'] : null,
            'updated_at_utc' => is_string($decoded['updated_at_utc'] ?? null) ? $decoded['updated_at_utc'] : null,
        ];
    }

    /** @return array<int, int> employee-day keyed idle-adjustment seconds, for the given dates. */
    public function getAdjustmentsForDays(int $employeeId, array $workDates): array
    {
        $result = [];
        foreach ($workDates as $date) {
            $result[$date] = $this->getAdjustment($employeeId, $date)['seconds'];
        }

        return $result;
    }

    /** @return array{employee_id: int, work_date: string, seconds: int, reason: string, updated_at_utc: string} */
    public function setAdjustment(User $actor, int $employeeId, string $workDate, int $seconds, string $reason, OrganizationAudit $audit): array
    {
        if ($seconds < -self::MAX_ADJUSTMENT_SECONDS || $seconds > self::MAX_ADJUSTMENT_SECONDS) {
            throw ValidationException::withMessages(['idle_adjustment_seconds' => 'Idle adjustment must be between -43200 and 43200 seconds.']);
        }
        if (mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An audit reason between 3 and 1000 characters is required.']);
        }

        return DB::transaction(function () use ($actor, $employeeId, $workDate, $seconds, $reason, $audit): array {
            $key = self::adjustmentKey($employeeId, $workDate);
            $row = DB::table('system_settings')->where('setting_key', $key)->lockForUpdate()->first();
            $before = $row?->setting_value === null ? null : json_decode($row->setting_value, true);
            $now = CarbonImmutable::now('UTC');
            $value = ['seconds' => $seconds, 'reason' => trim($reason), 'set_by_user_id' => (int) $actor->getKey(),
                'updated_at_utc' => $now->toIso8601String()];
            $values = ['category' => 'attendance', 'setting_value' => json_encode($value, JSON_THROW_ON_ERROR),
                'external_secret_reference' => null, 'description' => 'Admin manual idle correction for one employee-day.',
                'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
            if ($row === null) {
                DB::table('system_settings')->insert($values + ['setting_key' => $key, 'created_at' => $now]);
            } else {
                DB::table('system_settings')->where('id', $row->id)->update($values);
            }
            $audit->record($actor, 'attendance.idle_adjustment.set', 'system_setting', $row?->id,
                ['idle_adjustment' => $before, 'reason' => trim($reason)],
                ['idle_adjustment' => $value, 'employee_id' => $employeeId, 'work_date' => $workDate]);

            return ['employee_id' => $employeeId, 'work_date' => $workDate, 'seconds' => $seconds,
                'reason' => trim($reason), 'updated_at_utc' => $now->toIso8601String()];
        }, 3);
    }
}
