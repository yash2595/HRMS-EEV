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
 * This window IS the common shift (2026-12-14 rule): every employee has one
 * common shift equal to the office hours and nobody assigns shifts. When no
 * setting is stored the default 09:00-18:00 Asia/Kolkata window applies, so
 * the login gate, clock-in and schedule resolution always agree.
 *
 * Weekly off (C1, 2026-12-16 hardening): the common shift works
 * Monday-Saturday; SUNDAY is the only weekly off (CommonShiftSync /
 * handbook). Saturday inside office hours is a normal working day:
 * geofence applies and the time is not overtime. (Previously this
 * used Carbon isWeekend(), so Saturday bypassed the geofence and was
 * flagged overtime while schedule/leave treated it as working.)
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
        // Per-request memo (round-2 load sweep): office hours are read on
        // every schedule resolution, login gate and clock-in check — the
        // admin live dashboard resolved them once per employee (200
        // identical system_settings round trips per poll). configure()
        // forgets the memo, so a same-request write is never served stale.
        return RequestMemo::remember('office.hours', function (): ?array {
            if (! RequestMemo::hasTable('system_settings')) {
                return null;
            }

            $raw = DB::table('system_settings')->where('setting_key', self::KEY)->value('setting_value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                return null;
            }

            return $this->parse($decoded);
        });
    }

    /**
     * Office hours always in effect: the stored Admin setting, or the
     * 09:00-18:00 Asia/Kolkata default when Admin never configured one.
     * This is also every employee's common shift.
     *
     * @return array{start: string, end: string, timezone: string}
     */
    public function effective(): array
    {
        return $this->get() ?? [
            'start' => self::DEFAULT_START,
            'end' => self::DEFAULT_END,
            'timezone' => self::DEFAULT_TIMEZONE,
        ];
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
        if ($local->dayOfWeek === CarbonImmutable::SUNDAY) {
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
            // The common shift equals office hours: materialize the matching
            // shift row and point the common schedule at it in the same
            // transaction, so future attendance days store the true timings.
            app(\App\Services\Shifts\CommonShiftSync::class)->sync($parsed);
            // Same-request readers must see the new window / common shift.
            RequestMemo::forget('office.hours');
            RequestMemo::forget('shifts.common_schedule');
            // Materialized-shift identity is keyed by start/end, so the
            // new window simply resolves under a fresh key.

            return $parsed + ['updated_at_utc' => $now->toIso8601String()];
        }, 3);
    }

    private function minutes(string $time): int
    {
        [$hours, $mins] = explode(':', $time);

        return ((int) $hours) * 60 + (int) $mins;
    }
}
