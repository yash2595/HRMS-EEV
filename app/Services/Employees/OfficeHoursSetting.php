<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Single Admin-managed office-hours window (e.g. 09:00-18:00, Asia/Kolkata),
 * stored in the existing system_settings table (key `office.hours`).
 *
 * The login gate (LoginLocationDecisionService) uses this window when it is
 * present; when it is absent the per-shift window keeps working exactly as
 * before. Weekends are always outside office hours.
 */
class OfficeHoursSetting
{
    public const KEY = 'office.hours';

    public const DEFAULT_START = '09:00';

    public const DEFAULT_END = '18:00';

    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    /** @return array{start: string, end: string, timezone: string}|null Null when no setting is stored. */
    public function get(): ?array
    {
        if (! RequestMemo::hasTable('system_settings')) {
            return null;
        }

        $raw = DB::table('system_settings')->where('setting_key', self::KEY)->value('setting_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return null;
        }

        $parsed = $this->parse($decoded);

        return $parsed;
    }

    /** @param array<string, mixed> $value @return array{start: string, end: string, timezone: string}|null */
    public function parse(array $value): ?array
    {
        $start = $value['start'] ?? null;
        $end = $value['end'] ?? null;
        $timezone = $value['timezone'] ?? self::DEFAULT_TIMEZONE;
        if (! is_string($start) || ! is_string($end) || ! is_string($timezone)) {
            return null;
        }
        if (! preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $start)
            || ! preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $end)
            || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return null;
        }
        if ($this->minutes($start) >= $this->minutes($end)) {
            return null;
        }

        return ['start' => $start, 'end' => $end, 'timezone' => $timezone];
    }

    /** @param array{start: string, end: string, timezone: string} $setting */
    public function isInsideOfficeHours(CarbonImmutable $at, array $setting): bool
    {
        $local = $at->setTimezone($setting['timezone']);
        if ($local->isWeekend()) {
            return false;
        }
        $minutes = ((int) $local->format('H')) * 60 + (int) $local->format('i');

        return $minutes >= $this->minutes($setting['start']) && $minutes < $this->minutes($setting['end']);
    }

    /** @param array{start: string, end: string, timezone: string} $setting */
    public function isAfterHours(CarbonImmutable $at, array $setting): bool
    {
        return ! $this->isInsideOfficeHours($at, $setting);
    }

    /**
     * @return array{start: string, end: string, timezone: string, updated_at_utc: ?string}
     */
    public function configure(User $actor, string $start, string $end, string $timezone, string $reason, OrganizationAudit $audit): array
    {
        $parsed = $this->parse(['start' => $start, 'end' => $end, 'timezone' => $timezone]);
        if ($parsed === null) {
            throw ValidationException::withMessages(['office_hours' => 'Office hours need a valid start/end time (HH:MM, end after start) and timezone.']);
        }
        if (mb_strlen(trim($reason)) < 3 || mb_strlen(trim($reason)) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An audit reason between 3 and 1000 characters is required.']);
        }

        return DB::transaction(function () use ($actor, $parsed, $reason, $audit): array {
            $row = DB::table('system_settings')->where('setting_key', self::KEY)->lockForUpdate()->first();
            $before = $row?->setting_value === null ? null : json_decode($row->setting_value, true);
            $now = CarbonImmutable::now('UTC');
            $values = ['category' => 'office', 'setting_value' => json_encode($parsed, JSON_THROW_ON_ERROR),
                'external_secret_reference' => null, 'description' => 'Organization-wide office hours used by the login geofence and after-hours overtime.',
                'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
            if ($row === null) {
                DB::table('system_settings')->insert($values + ['setting_key' => self::KEY, 'created_at' => $now]);
            } else {
                DB::table('system_settings')->where('id', $row->id)->update($values);
            }
            $audit->record($actor, 'office.hours.configured', 'system_setting', $row?->id,
                ['office_hours' => $before, 'reason' => trim($reason)], ['office_hours' => $parsed]);

            return $parsed + ['updated_at_utc' => $now->toIso8601String()];
        }, 3);
    }

    private function minutes(string $time): int
    {
        [$hours, $mins] = explode(':', $time);

        return ((int) $hours) * 60 + (int) $mins;
    }
}
