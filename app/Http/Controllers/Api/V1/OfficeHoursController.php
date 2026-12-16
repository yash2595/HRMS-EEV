<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\OfficeHoursSetting;
use App\Services\Shifts\WorkScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\HolidayCalendar;

/**
 * Read-only office-hours view for any signed-in user (login gate + overtime
 * flag). Office hours are also every employee's one common shift; when
 * Admin never configured them the 09:00-18:00 Asia/Kolkata default applies.
 */
class OfficeHoursController extends Controller
{
    public function show(Request $request, OfficeHoursSetting $officeHours): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $configured = $officeHours->get();
        $setting = $officeHours->effective();
        $now = CarbonImmutable::now('UTC');

        $isAfterHours = $officeHours->isAfterHours($now, $setting)
            || $this->isHolidayOrWeeklyOff($actor, $now, $setting['timezone']);

        return response()->json(['data' => [
            'configured' => $configured !== null,
            'start' => $setting['start'],
            'end' => $setting['end'],
            'timezone' => $setting['timezone'],
            'is_after_hours' => $isAfterHours,
            'source' => $configured !== null ? 'office_hours_setting' : 'default_window',
            'server_now_utc' => $now->toIso8601String(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** Holidays and weekly-off days are after-hours all day (overtime). */
    private function isHolidayOrWeeklyOff(User $actor, CarbonImmutable $now, string $timezone): bool
    {
        try {
            $workDate = $now->setTimezone($timezone)->toDateString();
            $employee = Employee::query()->where('user_id', $actor->getKey())
                ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')
                ->first();
            // C3: public/company only, scoped to the actor's office
            // (any office only when the actor has no employee record).
            $isHoliday = $employee !== null
                ? HolidayCalendar::isHolidayForOffice($workDate, $employee->office_id === null ? null : (int) $employee->office_id)
                : HolidayCalendar::isHolidayAnyOffice($workDate);
            if ($isHoliday) {
                return true;
            }
            if ($employee !== null) {
                $resolved = app(WorkScheduleResolver::class)->resolve($employee, $workDate);

                return ($resolved['is_weekly_off'] ?? false) === true;
            }
        } catch (\Throwable) {
            // Never 500 the flag; the plain office-hours window still applies.
        }

        return false;
    }
}
