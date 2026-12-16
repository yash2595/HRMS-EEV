<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The ONE holiday definition for attendance/login/leave decisions
 * (C2/C3, 2026-12-16 deep hardening).
 *
 * Decision (documented, per the login rule): only `public` and
 * `company` holidays are non-working days. An `optional` holiday is a
 * working day everywhere — login geofence, clock-in, office-hours
 * flag, overtime whole-day logic, leave day counting, missing
 * attendance and alerts all agree. Optional holidays still appear in
 * calendar/holiday listings (display), they just never exempt.
 *
 * Scope: a holiday with no office is global. The stored generated
 * column `scope_office_id` is COALESCE(office_id, 0), so global rows
 * have scope 0, never NULL (C2: querying whereNull(scope_office_id)
 * never matched a global holiday). This helper queries `office_id`
 * directly (null = global) and falls back to `scope_office_id = 0`
 * on partial schemas that only carry the generated column.
 */
class HolidayCalendar
{
    /** @var list<string> */
    public const NON_WORKING_TYPES = ['public', 'company'];

    /** Active, non-working-type holiday applying to the given office (null office = global only). */
    public static function isHolidayForOffice(string $date, ?int $officeId): bool
    {
        if (! RequestMemo::hasTable('holidays')) {
            return false;
        }
        $query = self::baseQuery()->where('holiday_date', $date);
        self::applyOfficeScope($query, $officeId);

        return $query->exists();
    }

    /** Active, non-working-type holiday for any office (aggregate reports/alerts). */
    public static function isHolidayAnyOffice(string $date): bool
    {
        if (! RequestMemo::hasTable('holidays')) {
            return false;
        }

        return self::baseQuery()->where('holiday_date', $date)->exists();
    }

    /**
     * Non-working holiday dates in a range, any office, as a flipped
     * set for isset() lookups.
     *
     * @return array<string, int>
     */
    public static function holidayDateSetBetween(string $from, string $to): array
    {
        if (! RequestMemo::hasTable('holidays')) {
            return [];
        }

        return self::baseQuery()
            ->whereBetween('holiday_date', [$from, $to])
            ->pluck('holiday_date')
            ->map(fn ($date): string => substr((string) $date, 0, 10))
            ->flip()->all();
    }

    /** Constrain an existing holidays query to active non-working types. */
    public static function applyNonWorkingType(Builder $query): Builder
    {
        if (RequestMemo::hasColumn('holidays', 'holiday_type')) {
            $query->whereIn('holiday_type', self::NON_WORKING_TYPES);
        }

        return $query;
    }

    private static function baseQuery(): Builder
    {
        $query = DB::table('holidays')->where('status', 'active');
        self::applyNonWorkingType($query);

        return $query;
    }

    private static function applyOfficeScope(Builder $query, ?int $officeId): void
    {
        if (RequestMemo::hasColumn('holidays', 'office_id')) {
            $query->where(fn (Builder $scope) => $scope->whereNull('office_id')
                ->when($officeId !== null, fn (Builder $scoped) => $scoped->orWhere('office_id', $officeId)));
        } elseif (RequestMemo::hasColumn('holidays', 'scope_office_id')) {
            // Generated column: 0 = global, never NULL.
            $query->where(fn (Builder $scope) => $scope->where('scope_office_id', 0)
                ->when($officeId !== null, fn (Builder $scoped) => $scoped->orWhere('scope_office_id', $officeId)));
        }
        // Neither column (partial legacy schema): every row is global.
    }
}
