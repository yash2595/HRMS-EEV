<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthenticatedUserResource;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): AuthenticatedUserResource
    {
        $user = $request->user();
        // Lazy missing-TCR-report reminder (2026-12-14): no scheduler on
        // Render free, so evaluate on login/dashboard load like idle
        // alerts. Deduped per day; never fails this request.
        if ($user instanceof \App\Models\User) {
            // Har /me call par evaluate mat karo (2026-12-21 audit):
            // per-user 5-minute throttle, reminder waise bhi din me ek baar hai.
            try {
                if (\Illuminate\Support\Facades\Cache::add('tcr.missing_reminder.'.$user->getKey(), 1, 300)) {
                    app(\App\Services\Attendance\TcrMonthlyService::class)
                        ->evaluateMissingReportReminder($user);
                }
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('tcr_missing_reminder_failed', [
                    'exception_class' => $exception::class,
                ]);
            }
            // Lazy attendance warnings (absent / missing clock-in /
            // missing clock-out / missing-TCR escalation): same
            // no-scheduler pattern, deduped by occurrence key and
            // throttled to one evaluation per 5 minutes across portal
            // loads. Never fails this request.
            try {
                if (\Illuminate\Support\Facades\Cache::add('attendance.warnings.lazy_evaluation', 1, 300)) {
                    app(\App\Services\Employees\AttendanceAlertService::class)
                        ->evaluateAttendanceWarnings();
                }
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('attendance.warnings_lazy_evaluation_failed', [
                    'exception_class' => $exception::class,
                ]);
            }
        }
        $user->loadMissing(['employee.designation.department']);

        return AuthenticatedUserResource::make($user);
    }
}
