<?php

namespace App\Services\Shifts;

use App\Support\RequestMemo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the stored common-shift records aligned with Admin office hours.
 *
 * Yash's rule (2026-12-14): nobody assigns shifts. Every employee has ONE
 * common shift and that shift equals the office hours. WorkScheduleResolver
 * derives the common shift from office hours at resolution time; this sync
 * additionally materializes a real published Shift row for those hours and
 * points the published is_default weekly schedule's working days at it, so
 * attendance_days.shift_id stored for future days carries the true common
 * timings (historical attendance rows keep their original shift_id).
 *
 * Weekly-off day entries are never touched: office hours define the shift
 * times, the schedule's day pattern defines which days are off.
 */
class CommonShiftSync
{
    /**
     * @param  array{start: string, end: string, timezone: string}  $officeHours
     */
    public function sync(array $officeHours): void
    {
        if (! RequestMemo::hasTable('shifts')
            || ! RequestMemo::hasTable('weekly_work_schedules')
            || ! RequestMemo::hasTable('weekly_work_schedule_days')
            || ! RequestMemo::hasColumn('shifts', 'code')
            || ! RequestMemo::hasColumn('shifts', 'status')
            || ! RequestMemo::hasColumn('weekly_work_schedules', 'status')
            || ! RequestMemo::hasColumn('weekly_work_schedule_days', 'is_weekly_off')) {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        $schedule = $this->commonScheduleRow();
        $template = $this->templateShift($schedule);
        $shiftId = $this->materializeShift($officeHours, $template, $now);

        if ($schedule === null) {
            $schedule = $this->createCommonSchedule($officeHours, $shiftId, $now);
        } elseif ($this->materiallyChanged($schedule, $officeHours, $shiftId)) {
            // C10: office hours changed — create a NEW VERSION of the
            // common schedule instead of mutating the existing one in
            // place, so past dates keep resolving against the schedule
            // that was in force then (date-aware resolver). The old
            // version stays published but loses is_default.
            $this->createCommonSchedule($officeHours, $shiftId, $now, $schedule);
        } else {
            $updates = ['timezone' => $officeHours['timezone'], 'updated_at' => $now];
            // The common shift applies to everyone; a team/department scope
            // on the default schedule would contradict that.
            if (RequestMemo::hasColumn('weekly_work_schedules', 'department_id')) {
                $updates['department_id'] = null;
            }
            if (RequestMemo::hasColumn('weekly_work_schedules', 'team_id')) {
                $updates['team_id'] = null;
            }
            if (RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
                // Exactly one common/default schedule may exist. Clear
                // every other row even when the chosen schedule is
                // already default: legacy/seeded data can carry two
                // is_default rows, and sync must repair that instead of
                // preserving the duplicate forever (re-audit 2026-12-16,
                // scratch eev_workforce had 2 defaults).
                DB::table('weekly_work_schedules')
                    ->where('id', '!=', $schedule->id)
                    ->where('is_default', true)
                    ->update(['is_default' => false, 'updated_at' => $now]);
                $updates['is_default'] = true;
            }
            DB::table('weekly_work_schedules')->where('id', $schedule->id)->update($updates);
            $this->syncScheduleDays((int) $schedule->id, $shiftId, $now);
        }
    }

    private function commonScheduleRow(): ?object
    {
        // C10: only the published default or a published COMMON-WEEK
        // schedule is the common schedule. Previously, with no default,
        // the OLDEST published schedule was hijacked — converting an
        // unrelated team schedule into the common one (scope nulled,
        // days repointed). No candidate now means: create COMMON-WEEK.
        $query = DB::table('weekly_work_schedules')->where('status', 'published');
        if (RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            $default = (clone $query)->where('is_default', true)->orderBy('created_at')->orderBy('id')->first();
            if ($default !== null) {
                return $default;
            }
        }
        if (RequestMemo::hasColumn('weekly_work_schedules', 'code')) {
            return $query->where('code', 'COMMON-WEEK')
                ->orderByDesc('created_at')->orderByDesc('id')->first();
        }

        return null;
    }

    /**
     * True when syncing would change the schedule's timezone or any
     * working day's shift — the trigger for a new schedule version.
     *
     * @param array{start: string, end: string, timezone: string} $officeHours
     */
    private function materiallyChanged(object $schedule, array $officeHours, int $shiftId): bool
    {
        if (($schedule->timezone ?? null) !== $officeHours['timezone']) {
            return true;
        }
        $days = DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $schedule->id)->get();
        if ($days->count() < 7) {
            return false; // incomplete pattern is repaired in place
        }
        foreach ($days as $day) {
            if (! $day->is_weekly_off && (int) $day->shift_id !== $shiftId) {
                return true;
            }
        }

        return false;
    }

    /** Break/grace template: current common working-day shift, else handbook defaults. */
    private function templateShift(?object $schedule): object
    {
        if ($schedule !== null) {
            $shift = DB::table('weekly_work_schedule_days')
                ->join('shifts', 'shifts.id', '=', 'weekly_work_schedule_days.shift_id')
                ->where('weekly_work_schedule_days.weekly_work_schedule_id', $schedule->id)
                ->where('weekly_work_schedule_days.is_weekly_off', false)
                ->orderBy('weekly_work_schedule_days.day_of_week')
                ->select('shifts.*')
                ->first();
            if ($shift !== null) {
                return $shift;
            }
        }

        return (object) [
            'break_duration_minutes' => 45,
            'arrival_grace_minutes' => 10,
            'departure_grace_minutes' => 0,
        ];
    }

    /** @param array{start: string, end: string, timezone: string} $officeHours */
    private function materializeShift(array $officeHours, object $template, CarbonImmutable $now): int
    {
        $existing = DB::table('shifts')
            ->where('status', 'published')
            ->whereIn('start_time', [$officeHours['start'], $officeHours['start'].':00'])
            ->whereIn('end_time', [$officeHours['end'], $officeHours['end'].':00'])
            ->orderByRaw("CASE WHEN code LIKE 'COMMON-%' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
        if ($existing !== null) {
            // C10: reuse a same-times shift only when it IS a common
            // shift or its break/grace match the template — otherwise
            // the common shift would silently inherit another shift's
            // break/grace (paid-minutes) rules.
            $isCommon = str_starts_with((string) ($existing->code ?? ''), 'COMMON-');
            $matchesTemplate = (int) ($existing->break_duration_minutes ?? -1) === (int) ($template->break_duration_minutes ?? 45)
                && (int) ($existing->arrival_grace_minutes ?? -1) === (int) ($template->arrival_grace_minutes ?? 10)
                && (int) ($existing->departure_grace_minutes ?? -1) === (int) ($template->departure_grace_minutes ?? 0);
            if ($isCommon || $matchesTemplate) {
                return (int) $existing->id;
            }
        }

        $duration = $this->minutes($officeHours['end']) - $this->minutes($officeHours['start']);
        $break = min((int) ($template->break_duration_minutes ?? 45), max(0, $duration - 1));
        $code = 'COMMON-'.str_replace(':', '', $officeHours['start']).'-'.str_replace(':', '', $officeHours['end']);
        $version = (int) DB::table('shifts')->where('code', $code)->max('version') + 1;

        return (int) DB::table('shifts')->insertGetId([
            'code' => $code,
            'version' => $version,
            'name' => 'Common shift ('.$officeHours['start'].'–'.$officeHours['end'].')',
            'start_time' => $officeHours['start'].':00',
            'end_time' => $officeHours['end'].':00',
            'break_duration_minutes' => $break,
            'arrival_grace_minutes' => (int) ($template->arrival_grace_minutes ?? 10),
            'departure_grace_minutes' => (int) ($template->departure_grace_minutes ?? 0),
            'status' => 'published',
            'published_at' => $now,
            'archived_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Create the common schedule (or a new version of $sourceSchedule,
     * copying its weekly-off pattern) and make it the sole default.
     *
     * @param array{start: string, end: string, timezone: string} $officeHours
     */
    private function createCommonSchedule(array $officeHours, int $shiftId, CarbonImmutable $now, ?object $sourceSchedule = null): object
    {
        $code = $sourceSchedule !== null && ($sourceSchedule->code ?? '') !== ''
            ? (string) $sourceSchedule->code
            : 'COMMON-WEEK';
        $version = (int) DB::table('weekly_work_schedules')->where('code', $code)->max('version') + 1;
        $row = [
            'code' => $code,
            'version' => $version,
            'name' => $sourceSchedule->name ?? 'Common shift (office hours)',
            'timezone' => $officeHours['timezone'],
            'status' => 'published',
            'published_at' => $now,
            'archived_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (RequestMemo::hasColumn('weekly_work_schedules', 'department_id')) {
            $row['department_id'] = null;
        }
        if (RequestMemo::hasColumn('weekly_work_schedules', 'team_id')) {
            $row['team_id'] = null;
        }
        if (RequestMemo::hasColumn('weekly_work_schedules', 'is_default')) {
            DB::table('weekly_work_schedules')->update(['is_default' => false, 'updated_at' => $now]);
            $row['is_default'] = true;
        }
        $scheduleId = (int) DB::table('weekly_work_schedules')->insertGetId($row);
        $this->syncScheduleDays($scheduleId, $shiftId, $now, $sourceSchedule);

        return DB::table('weekly_work_schedules')->where('id', $scheduleId)->first();
    }

    private function syncScheduleDays(int $scheduleId, int $shiftId, CarbonImmutable $now, ?object $sourceSchedule = null): void
    {
        $days = DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $scheduleId)
            ->get()
            ->keyBy('day_of_week');
        // New version: inherit the source schedule's weekly-off pattern.
        $sourceOffDays = $sourceSchedule === null ? null : DB::table('weekly_work_schedule_days')
            ->where('weekly_work_schedule_id', $sourceSchedule->id)
            ->pluck('is_weekly_off', 'day_of_week');

        for ($dayOfWeek = 0; $dayOfWeek <= 6; $dayOfWeek++) {
            $day = $days->get($dayOfWeek);
            if ($day === null) {
                // Repair an incomplete pattern with the handbook default:
                // Sunday off, Monday–Saturday working. A new version
                // inherits the source pattern instead.
                $isOff = $sourceOffDays !== null && $sourceOffDays->has($dayOfWeek)
                    ? (bool) $sourceOffDays->get($dayOfWeek)
                    : $dayOfWeek === 0;
                DB::table('weekly_work_schedule_days')->insert([
                    'weekly_work_schedule_id' => $scheduleId,
                    'day_of_week' => $dayOfWeek,
                    'is_weekly_off' => $isOff,
                    'shift_id' => $isOff ? null : $shiftId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                continue;
            }
            if ($day->is_weekly_off) {
                if ($day->shift_id !== null) {
                    DB::table('weekly_work_schedule_days')->where('id', $day->id)
                        ->update(['shift_id' => null, 'updated_at' => $now]);
                }
            } elseif ((int) $day->shift_id !== $shiftId) {
                DB::table('weekly_work_schedule_days')->where('id', $day->id)
                    ->update(['shift_id' => $shiftId, 'updated_at' => $now]);
            }
        }

        // The common shift is a single office-hours interval; split-shift
        // extras on the common schedule would create divergent timings.
        if (RequestMemo::hasTable('weekly_work_schedule_day_shifts')) {
            DB::table('weekly_work_schedule_day_shifts')
                ->whereIn('weekly_work_schedule_day_id', DB::table('weekly_work_schedule_days')
                    ->where('weekly_work_schedule_id', $scheduleId)->select('id'))
                ->delete();
        }
    }

    private function minutes(string $time): int
    {
        [$hours, $mins] = explode(':', $time);

        return ((int) $hours) * 60 + (int) $mins;
    }
}
