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
use Illuminate\Support\Facades\DB;
use App\Support\RequestMemo;

/** Read-only office-hours view for any signed-in user (login gate + overtime flag). */
class OfficeHoursController extends Controller
{
    public function show(Request $request, OfficeHoursSetting $officeHours): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $setting = $officeHours->get();
        $now = CarbonImmutable::now('UTC');

        if ($setting !== null) {
            $isAfterHours = $officeHours->isAfterHours($now, $setting);
            $source = 'office_hours_setting';
        } else {
            // Fresh install (no office.hours row — the live portal's state):
            // the overtime flag must still work, or the portal never sends
            // the logout overtime report. Fall back to the employee's
            // resolved schedule for today (explicit assignment or the
            // common/default shift), then to the default 09:00-18:00 window.
            [$isAfterHours, $source] = $this->scheduleAfterHours($actor, $now, $officeHours);
        }

        return response()->json(['data' => [
            'configured' => $setting !== null,
            'start' => $setting['start'] ?? OfficeHoursSetting::DEFAULT_START,
            'end' => $setting['end'] ?? OfficeHoursSetting::DEFAULT_END,
            'timezone' => $setting['timezone'] ?? OfficeHoursSetting::DEFAULT_TIMEZONE,
            'is_after_hours' => $isAfterHours,
            'source' => $source,
            'server_now_utc' => $now->toIso8601String(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{0: bool, 1: string} */
    private function scheduleAfterHours(User $actor, CarbonImmutable $now, OfficeHoursSetting $officeHours): array
    {
        try {
            $employee = Employee::query()->where('user_id', $actor->getKey())
                ->where('status', 'active')->whereNull('archived_at')->whereNull('employment_ended_at')
                ->first();
            if ($employee !== null) {
                $timezone = (string) config('app.business_timezone', 'Asia/Kolkata');
                $workDate = $now->setTimezone($timezone)->toDateString();
                $resolved = app(WorkScheduleResolver::class)->resolve($employee, $workDate);
                if ($resolved !== null) {
                    if (($resolved['is_weekly_off'] ?? false) === true) {
                        return [true, 'employee_schedule'];
                    }
                    $start = $resolved['start_at_utc'] ?? null;
                    $end = $resolved['end_at_utc'] ?? null;
                    if (is_string($start) && is_string($end)) {
                        $grace = (int) ($resolved['shift']['arrival_grace_minutes'] ?? 0);
                        $inside = $now->greaterThanOrEqualTo(CarbonImmutable::parse($start)->utc()->subMinutes($grace))
                            && $now->lessThan(CarbonImmutable::parse($end)->utc());

                        return [! $inside, 'employee_schedule'];
                    }
                }
                if (RequestMemo::hasTable('holidays')
                    && DB::table('holidays')->where('holiday_date', $workDate)->where('status', 'active')->exists()) {
                    return [true, 'employee_schedule'];
                }
            }
        } catch (\Throwable) {
            // Fall through to the default window; never 500 the flag.
        }

        return [$officeHours->isAfterHours($now, [
            'start' => OfficeHoursSetting::DEFAULT_START,
            'end' => OfficeHoursSetting::DEFAULT_END,
            'timezone' => OfficeHoursSetting::DEFAULT_TIMEZONE,
        ]), 'default_window'];
    }
}
