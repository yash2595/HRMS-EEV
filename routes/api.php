<?php

use App\Http\Controllers\Api\V1\AdminCompanyConfigController;
use App\Http\Controllers\Api\V1\AdminConfigurationController;
use App\Http\Controllers\Api\V1\AiAssistantController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\AdminAttendanceController;
use App\Http\Controllers\Api\V1\AttendanceCorrectionController;
use App\Http\Controllers\Api\V1\AttendanceDiscrepancyController;
use App\Http\Controllers\Api\V1\AttendanceQueryController;
use App\Http\Controllers\Api\V1\AttendanceReconciliationController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AdminDashboardLiveController;
use App\Http\Controllers\Api\V1\AttendanceSessionController;
use App\Http\Controllers\Api\V1\DesktopClockInExemptionController;
use App\Http\Controllers\Api\V1\ActivityTimelineController;
use App\Http\Controllers\Api\V1\AttendanceWorkSummaryController;
use App\Http\Controllers\Api\V1\BiometricDeviceIngestionController;
use App\Http\Controllers\Api\V1\BiometricManagementController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\CentralApprovalController;
use App\Http\Controllers\Api\V1\ColleagueSearchController;
use App\Http\Controllers\Api\V1\CompensationController;
use App\Http\Controllers\Api\V1\DesktopActivityController;
use App\Http\Controllers\Api\V1\DesktopDeviceController;
use App\Http\Controllers\Api\V1\DesktopPresenceController;
use App\Http\Controllers\Api\V1\DesktopSessionLifecycleController;
use App\Http\Controllers\Api\V1\DesktopSyncRejectionController;
use App\Http\Controllers\Api\V1\DesktopTodaySummaryController;
use App\Http\Controllers\Api\V1\EmployeeDirectoryController;
use App\Http\Controllers\Api\V1\EmployeeDriveSyncController;
use App\Http\Controllers\Api\V1\EmployeeExitController;
use App\Http\Controllers\Api\V1\EmployeeImportController;
use App\Http\Controllers\Api\V1\EmployeeInvitationActivationController;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Http\Controllers\Api\V1\EmployeeLifecycleController;
use App\Http\Controllers\Api\V1\EmployeeOfficeAssignmentController;
use App\Http\Controllers\Api\V1\EmployeeOnboardingController;
use App\Http\Controllers\Api\V1\EmployeeProvisioningController;
use App\Http\Controllers\Api\V1\EmployeeWfhRequestController;
use App\Http\Controllers\Api\V1\FirstLoginOtpController;
use App\Http\Controllers\Api\V1\HolidayManagementController;
use App\Http\Controllers\Api\V1\IdleExceptionController;
use App\Http\Controllers\Api\V1\JwtTokenController;
use App\Http\Controllers\Api\V1\LeaveManagementController;
use App\Http\Controllers\Api\V1\LocationNoticeController;
use App\Http\Controllers\Api\V1\LiveUpdatesController;
use App\Http\Controllers\Api\V1\LoginActivityController;
use App\Http\Controllers\Api\V1\LoginGeofenceExemptionController;
use App\Http\Controllers\Api\V1\LegacyAttendanceSessionController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MeetingController;
use App\Http\Controllers\Api\V1\MfaController;
use App\Http\Controllers\Api\V1\MfaEnrolmentController;
use App\Http\Controllers\Api\V1\MonthlyAnalyticsController;
use App\Http\Controllers\Api\V1\MySessionsController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\ProductivityComparisonController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OfficialDutyController;
use App\Http\Controllers\Api\V1\OfficeHoursController;
use App\Http\Controllers\Api\V1\OrganizationCatalogController;
use App\Http\Controllers\Api\V1\OrganizationStructureController;
use App\Http\Controllers\Api\V1\OvertimeRequestController;
use App\Http\Controllers\Api\V1\PerformanceManagementController;
use App\Http\Controllers\Api\V1\PerformanceRecordController;
use App\Http\Controllers\Api\V1\ProjectCatalogController;
use App\Http\Controllers\Api\V1\ProjectDashboardController;
use App\Http\Controllers\Api\V1\ProjectFinanceController;
use App\Http\Controllers\Api\V1\ProjectMembershipController;
use App\Http\Controllers\Api\V1\ProjectWorkController;
use App\Http\Controllers\Api\V1\SalaryDocumentController;
use App\Http\Controllers\Api\V1\ShiftScheduleController;
use App\Http\Controllers\Api\V1\TaskTimeController;
use App\Http\Controllers\Api\V1\TcrController;
use App\Http\Controllers\Api\V1\TcrMonthlyController;
use App\Http\Controllers\Api\V1\WorkModeController;
use App\Http\Controllers\Api\V1\WorkflowEfficiencyController;
use App\Http\Controllers\Api\V1\WorkTaskController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Controllers\Api\V1\WorkspaceDashboardController;
use App\Http\Controllers\Employees\EmployeeDocumentController;
use App\Http\Controllers\Employees\OnboardingAddressController;
use App\Http\Controllers\Employees\OnboardingEducationController;
use App\Http\Controllers\Employees\OnboardingEmploymentClassificationController;
use App\Http\Controllers\Employees\OnboardingEmploymentHistoryController;
use App\Http\Controllers\Employees\OnboardingOrientationController;
use App\Http\Controllers\Employees\OnboardingPayrollBankController;
use App\Http\Controllers\Employees\OnboardingPersonalInformationController;
use App\Http\Controllers\Employees\OnboardingPolicyController;
use App\Http\Middleware\AuthenticateDesktopDevice;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\RequireDesktopTls;
use Illuminate\Support\Facades\Route;

Route::post('/v1/invitations/activate', [EmployeeInvitationActivationController::class, 'store'])
    ->middleware('throttle:10,1,api.v1.invitations.activate')
    ->name('api.v1.invitations.activate');

// Logged-out MFA enrolment (H5 — Worker J, Dec 2026): under hard MFA
// enforcement an unenrolled Admin/HR user is refused at login with 403
// + an enrolment_token, and enrols here (start -> confirm) without an
// authenticated session. Without this flow enforcement would lock them
// out. The token is session-bound, IP-bound, 10-minute TTL, and the
// password is re-checked at start.
Route::post('/v1/auth/mfa/enrolment/start', [MfaEnrolmentController::class, 'start'])
    ->middleware('throttle:mfa-enrolment')
    ->name('api.v1.auth.mfa.enrolment.start');
Route::post('/v1/auth/mfa/enrolment/confirm', [MfaEnrolmentController::class, 'confirm'])
    ->middleware('throttle:mfa-enrolment')
    ->name('api.v1.auth.mfa.enrolment.confirm');

// Activation-page config: is the email OTP step currently required?
// (Switchable, default OFF — Yash 2026-12-14.)
Route::get('/v1/invitations/activation-config', [FirstLoginOtpController::class, 'config'])
    ->middleware('throttle:30,1,api.v1.invitations.activation-config')
    ->name('api.v1.invitations.activation-config');

// First-time login OTP (Group 5, Dec 2026): request the 6-digit email
// code that invitation activation requires when the OTP step is enabled.
Route::post('/v1/invitations/otp/request', [FirstLoginOtpController::class, 'request'])
    ->middleware('throttle:5,60,api.v1.invitations.otp.request')
    ->name('api.v1.invitations.otp.request');

// Additive JWT API-token path (Group 5, Dec 2026). Sanctum stays the
// login/session auth; these routes only issue/verify/revoke JWTs for
// already-authenticated API clients. They deliberately do NOT use
// `account.eligible`: that middleware only accepts TransientToken
// (cookie-session) auth and rejects real Sanctum API tokens by design —
// and these endpoints exist precisely for API-token clients. Eligibility
// (canAuthenticate) is checked in the controller instead.
Route::post('/v1/auth/jwt/token', [JwtTokenController::class, 'issue'])
    ->middleware(['auth:sanctum', 'throttle:10,1,api.v1.auth.jwt.token'])
    ->name('api.v1.auth.jwt.token');
Route::post('/v1/auth/jwt/revoke', [JwtTokenController::class, 'revoke'])
    ->middleware(['auth:sanctum', 'throttle:10,1,api.v1.auth.jwt.revoke'])
    ->name('api.v1.auth.jwt.revoke');
Route::get('/v1/auth/jwt/me', [JwtTokenController::class, 'me'])
    ->middleware('auth.jwt')
    ->name('api.v1.auth.jwt.me');

// My sessions & devices (Group 5, Dec 2026): list active web sessions,
// API tokens and paired desktop devices; revoke any. Same reason as
// above for staying outside the `account.eligible` group: the point is
// to manage API tokens with an API token. Eligibility is enforced in
// the controller; a user can only ever see or revoke their own items.
Route::get('/v1/me/sessions', [MySessionsController::class, 'index'])
    ->middleware(['auth:sanctum', 'throttle:30,1,api.v1.me.sessions.index'])->name('api.v1.me.sessions.index');
Route::post('/v1/me/sessions/{session}/revoke', [MySessionsController::class, 'revokeWebSession'])
    ->whereNumber('session')->middleware(['auth:sanctum', 'throttle:10,1,api.v1.me.sessions.revoke'])->name('api.v1.me.sessions.revoke');
Route::post('/v1/me/sessions/revoke-all', [MySessionsController::class, 'revokeAllSessions'])
    ->middleware(['auth:sanctum', 'throttle:5,1,api.v1.me.sessions.revoke-all'])->name('api.v1.me.sessions.revoke-all');
Route::post('/v1/me/api-tokens/{token}/revoke', [MySessionsController::class, 'revokeApiToken'])
    ->whereNumber('token')->middleware(['auth:sanctum', 'throttle:10,1,api.v1.me.api-tokens.revoke'])->name('api.v1.me.api-tokens.revoke');

Route::post('/v1/device-ingestion/biometric/batches', [BiometricDeviceIngestionController::class, 'store'])
    ->middleware('biometric.device')
    ->name('api.v1.device-ingestion.biometric.batches.store');

Route::post('/v1/desktop/enrollments/consume', [DesktopDeviceController::class, 'consume'])
    ->middleware([RequireDesktopTls::class, 'throttle:6,1,api.v1.desktop.enrollments.consume'])
    ->name('api.v1.desktop.enrollments.consume');

Route::prefix('v1/desktop')
    ->middleware([RequireDesktopTls::class, 'auth:sanctum', AuthenticateDesktopDevice::class])
    ->group(function (): void {
        Route::get('/me', [DesktopDeviceController::class, 'status'])->name('api.v1.desktop.me');
        Route::post('/session-handoffs/consume', [DesktopSessionLifecycleController::class, 'consume'])->middleware('throttle:30,1,api.v1.desktop.session-handoffs.consume')->name('api.v1.desktop.session-handoffs.consume');
        Route::post('/heartbeat', [DesktopDeviceController::class, 'heartbeat'])->middleware('throttle:90,1,api.v1.desktop.heartbeat')->name('api.v1.desktop.heartbeat');
        Route::get('/today-summary', [DesktopTodaySummaryController::class, 'show'])->middleware('throttle:60,1,api.v1.desktop.today-summary')->name('api.v1.desktop.today-summary');
        Route::post('/activity-batches', [DesktopActivityController::class, 'sync'])->middleware('throttle:30,1,api.v1.desktop.activity-batches.sync')->name('api.v1.desktop.activity-batches.sync');
        Route::post('/device/credentials/rotate', [DesktopDeviceController::class, 'rotate'])->middleware('throttle:5,1,api.v1.desktop.device.credentials.rotate')->name('api.v1.desktop.device.credentials.rotate');
        Route::post('/device/revoke', [DesktopDeviceController::class, 'revokeCurrent'])->middleware('throttle:5,1,api.v1.desktop.device.revoke')->name('api.v1.desktop.device.revoke');
        Route::get('/task-time/current', [TaskTimeController::class, 'current'])->name('api.v1.desktop.task-time.current');
        Route::get('/task-time/days/{date}', [TaskTimeController::class, 'day'])->where('date', '\\d{4}-\\d{2}-\\d{2}')->name('api.v1.desktop.task-time.day');
        Route::post('/projects/{project}/tasks/{task}/task-time/start', [TaskTimeController::class, 'start'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.desktop.task-time.start')->name('api.v1.desktop.task-time.start');
        Route::post('/projects/{project}/tasks/{task}/task-time/resume', [TaskTimeController::class, 'resume'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.desktop.task-time.resume')->name('api.v1.desktop.task-time.resume');
        Route::post('/projects/{project}/tasks/{task}/task-time/pause', [TaskTimeController::class, 'pause'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.desktop.task-time.pause')->name('api.v1.desktop.task-time.pause');
        Route::post('/projects/{project}/tasks/{task}/task-time/stop', [TaskTimeController::class, 'stop'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.desktop.task-time.stop')->name('api.v1.desktop.task-time.stop');
        Route::post('/projects/{project}/tasks/{task}/task-time/switch', [TaskTimeController::class, 'switch'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.desktop.task-time.switch')->name('api.v1.desktop.task-time.switch');
    });

Route::prefix('v1/desktop')
    ->middleware(['auth:sanctum', 'account.eligible'])
    ->group(function (): void {
        Route::get('/status', [DesktopSessionLifecycleController::class, 'status'])->middleware(['workspace.context', 'throttle:120,1,api.v1.desktop.status'])->name('api.v1.desktop.status');
        Route::post('/session-handoffs', [DesktopSessionLifecycleController::class, 'issue'])->middleware(['workspace.context', 'throttle:10,1,api.v1.desktop.session-handoffs.issue'])->name('api.v1.desktop.session-handoffs.issue');
        Route::post('/session-pulse', [DesktopSessionLifecycleController::class, 'pulse'])->middleware('throttle:120,1,api.v1.desktop.session-pulse')->name('api.v1.desktop.session-pulse');
    });

Route::prefix('v1')
    ->middleware(['auth:sanctum', 'account.eligible', 'workspace.context'])
    ->group(function (): void {
        Route::get('/ai/capabilities', [AiAssistantController::class, 'capabilities'])
            ->name('api.v1.ai.capabilities');
        Route::post('/ai/assist', [AiAssistantController::class, 'assist'])
            ->middleware('throttle:5,1,api.v1.ai.assist')->name('api.v1.ai.assist');

        Route::get('/me/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'own'])
            ->middleware('throttle:30,1,api.v1.me.login-geofence-exemptions.index')->name('api.v1.me.login-geofence-exemptions.index');
        Route::post('/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.login-geofence-exemptions.store')->name('api.v1.login-geofence-exemptions.store');
        Route::get('/admin/login-geofence-exemptions', [LoginGeofenceExemptionController::class, 'index'])
            ->middleware(['role:Admin|HR', 'throttle:30,1,api.v1.admin.login-geofence-exemptions.index'])->name('api.v1.admin.login-geofence-exemptions.index');
        Route::get('/admin/login-geofence-exemptions/audit', [LoginGeofenceExemptionController::class, 'auditLog'])
            ->middleware(['role:Admin|HR', 'throttle:30,1,api.v1.admin.login-geofence-exemptions.audit'])->name('api.v1.admin.login-geofence-exemptions.audit');
        Route::get('/attendance/admin/legacy-unpaired-sessions', [LegacyAttendanceSessionController::class, 'index'])
            ->middleware(['permission:attendance.history.view.all', 'throttle:30,1,api.v1.attendance.admin.legacy-unpaired-sessions'])->name('api.v1.attendance.admin.legacy-unpaired-sessions');
        Route::get('/me/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'own'])
            ->middleware('throttle:30,1,api.v1.me.desktop-clock-in-exemptions.index')->name('api.v1.me.desktop-clock-in-exemptions.index');
        Route::post('/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.desktop-clock-in-exemptions.store')->name('api.v1.desktop-clock-in-exemptions.store');
        Route::get('/admin/desktop-sync-rejections', [DesktopSyncRejectionController::class, 'index'])
            ->middleware(['role:Admin|HR', 'throttle:30,1,api.v1.admin.desktop-sync-rejections.index'])->name('api.v1.admin.desktop-sync-rejections.index');
        Route::get('/admin/desktop-clock-in-exemptions', [DesktopClockInExemptionController::class, 'index'])
            ->middleware(['role:Admin|HR', 'throttle:30,1,api.v1.admin.desktop-clock-in-exemptions.index'])->name('api.v1.admin.desktop-clock-in-exemptions.index');
        Route::get('/admin/desktop-clock-in-exemptions/audit', [DesktopClockInExemptionController::class, 'auditLog'])
            ->middleware(['role:Admin|HR', 'throttle:30,1,api.v1.admin.desktop-clock-in-exemptions.audit'])->name('api.v1.admin.desktop-clock-in-exemptions.audit');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/approve', [DesktopClockInExemptionController::class, 'approve'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.desktop-clock-in-exemptions.approve'])->name('api.v1.admin.desktop-clock-in-exemptions.approve');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/reject', [DesktopClockInExemptionController::class, 'reject'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.desktop-clock-in-exemptions.reject'])->name('api.v1.admin.desktop-clock-in-exemptions.reject');
        Route::post('/admin/desktop-clock-in-exemptions/{exemption}/revoke', [DesktopClockInExemptionController::class, 'revoke'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.desktop-clock-in-exemptions.revoke'])->name('api.v1.admin.desktop-clock-in-exemptions.revoke');
        Route::post('/admin/login-geofence-exemptions/{exemption}/approve', [LoginGeofenceExemptionController::class, 'approve'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.login-geofence-exemptions.approve'])->name('api.v1.admin.login-geofence-exemptions.approve');
        Route::post('/admin/login-geofence-exemptions/{exemption}/reject', [LoginGeofenceExemptionController::class, 'reject'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.login-geofence-exemptions.reject'])->name('api.v1.admin.login-geofence-exemptions.reject');
        Route::post('/admin/login-geofence-exemptions/{exemption}/revoke', [LoginGeofenceExemptionController::class, 'revoke'])
            ->whereNumber('exemption')->middleware(['role:Admin|HR', 'throttle:10,1,api.v1.admin.login-geofence-exemptions.revoke'])->name('api.v1.admin.login-geofence-exemptions.revoke');

        Route::get('/admin/system-settings', [AdminConfigurationController::class, 'settings'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.system-settings.index');
        // --- BEGIN Dec 2026 office-hours setting (geofence/overtime worker) ---
        Route::patch('/admin/office-hours', [AdminConfigurationController::class, 'updateOfficeHours'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.office-hours.update'])->name('api.v1.admin.office-hours.update');
        // --- END Dec 2026 office-hours setting ---
        // --- BEGIN Dec 2026 tracking/idle/productivity: admin idle controls ---
        Route::patch('/admin/idle-threshold', [AdminConfigurationController::class, 'updateIdleThreshold'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.idle-threshold.update'])->name('api.v1.admin.idle-threshold.update');
        Route::get('/admin/attendance/employees/{employee}/days/{date}/idle-adjustment', [AdminConfigurationController::class, 'getIdleAdjustment'])
            ->whereNumber('employee')->middleware('permission:system.configuration.manage')->name('api.v1.admin.idle-adjustment.show');
        Route::put('/admin/attendance/employees/{employee}/days/{date}/idle-adjustment', [AdminConfigurationController::class, 'setIdleAdjustment'])
            ->whereNumber('employee')->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.idle-adjustment.update'])->name('api.v1.admin.idle-adjustment.update');
        // --- BEGIN Dec 2026 idle exceptions + approved exclusions (PDF §8, group 2) ---
        Route::post('/admin/attendance/idle-exclusions', [IdleExceptionController::class, 'storeExclusion'])
            ->middleware('throttle:10,1,api.v1.admin.idle-exclusions.store')->name('api.v1.admin.idle-exclusions.store');
        Route::post('/admin/attendance/idle-exclusions/{exclusion}/revoke', [IdleExceptionController::class, 'revokeExclusion'])
            ->whereNumber('exclusion')->middleware('throttle:10,1,api.v1.admin.idle-exclusions.revoke')->name('api.v1.admin.idle-exclusions.revoke');
        // --- END Dec 2026 idle exceptions + approved exclusions ---
        // --- END Dec 2026 admin idle controls ---
        // --- BEGIN Dec 2026 admin policy settings (audit #24 + #26) ---
        Route::get('/admin/company-profiles', [AdminCompanyConfigController::class, 'companyProfiles'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.company-profiles.index');
        Route::post('/admin/company-profiles', [AdminCompanyConfigController::class, 'storeCompanyProfile'])
            ->middleware(['permission:system.configuration.manage', 'throttle:20,1,api.v1.admin.company-profiles.store'])->name('api.v1.admin.company-profiles.store');
        Route::patch('/admin/company-profiles/{profile}', [AdminCompanyConfigController::class, 'updateCompanyProfile'])
            ->whereNumber('profile')->middleware(['permission:system.configuration.manage', 'throttle:20,1,api.v1.admin.company-profiles.update'])->name('api.v1.admin.company-profiles.update');
        Route::get('/admin/incentive-rules', [AdminCompanyConfigController::class, 'incentiveRules'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.incentive-rules.index');
        Route::post('/admin/incentive-rules', [AdminCompanyConfigController::class, 'storeIncentiveRule'])
            ->middleware(['permission:system.configuration.manage', 'throttle:20,1,api.v1.admin.incentive-rules.store'])->name('api.v1.admin.incentive-rules.store');
        Route::patch('/admin/incentive-rules/{rule}', [AdminCompanyConfigController::class, 'updateIncentiveRule'])
            ->whereNumber('rule')->middleware(['permission:system.configuration.manage', 'throttle:20,1,api.v1.admin.incentive-rules.update'])->name('api.v1.admin.incentive-rules.update');
        Route::get('/admin/company-config/policy', [AdminCompanyConfigController::class, 'policyValues'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.company-config.policy.show');
        Route::patch('/admin/company-config/policy', [AdminCompanyConfigController::class, 'updatePolicyValues'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.company-config.policy.update'])->name('api.v1.admin.company-config.policy.update');
        Route::get('/admin/policy-settings', [AdminConfigurationController::class, 'policySettings'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.policy-settings.index');
        Route::patch('/admin/policy-settings', [AdminConfigurationController::class, 'updatePolicySettings'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.policy-settings.update'])->name('api.v1.admin.policy-settings.update');
        Route::post('/admin/policy-documents', [AdminConfigurationController::class, 'uploadPolicyDocument'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.policy-documents.store'])->name('api.v1.admin.policy-documents.store');
        Route::get('/admin/policy-documents/{document}', [AdminConfigurationController::class, 'downloadPolicyDocument'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.policy-documents.show');
        Route::delete('/admin/policy-documents/{document}', [AdminConfigurationController::class, 'deletePolicyDocument'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.policy-documents.destroy'])->name('api.v1.admin.policy-documents.destroy');
        // --- END Dec 2026 admin policy settings ---
        Route::get('/admin/notification-rules', [AdminConfigurationController::class, 'rules'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.notification-rules.index');
        // --- BEGIN Dec 2026 admin notification log (spec §10, audit #30) ---
        Route::get('/admin/notifications', [NotificationController::class, 'adminIndex'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.notifications.index');
        // Mail-failure visibility (2026-12-14 sweep round 2): unified
        // failed-mail list + manual retry for notification email.
        Route::get('/admin/mail-delivery-failures', [NotificationController::class, 'adminMailFailures'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.mail-delivery-failures.index');
        Route::post('/admin/notifications/{id}/retry-email', [NotificationController::class, 'retryEmail'])
            ->where('id', '[0-9a-fA-F-]{36}')
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.notifications.retry-email'])
            ->name('api.v1.admin.notifications.retry-email');
        // --- END Dec 2026 admin notification log ---
        Route::get('/admin/notification-rules/{event}/history', [AdminConfigurationController::class, 'history'])
            ->where('event', '[a-z_]+\.[a-z_]+')->middleware('permission:system.configuration.manage')->name('api.v1.admin.notification-rules.history');
        Route::put('/admin/notification-rules/{event}', [AdminConfigurationController::class, 'update'])
            ->where('event', '[a-z_]+\.[a-z_]+')->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.notification-rules.update'])
            ->name('api.v1.admin.notification-rules.update');
        Route::get('/admin/automations', [AdminConfigurationController::class, 'automations'])
            ->middleware('permission:system.configuration.manage')->name('api.v1.admin.automations.index');
        Route::get('/admin/automations/executions', [AdminConfigurationController::class, 'automationExecutions'])
            ->middleware(['permission:system.configuration.manage', 'throttle:30,1,api.v1.admin.automations.executions'])->name('api.v1.admin.automations.executions');
        Route::put('/admin/automations/{type}', [AdminConfigurationController::class, 'updateAutomation'])
            ->where('type', '[a-z_]+')->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.automations.update'])->name('api.v1.admin.automations.update');
        Route::post('/admin/automations/executions/{execution}/retry', [AdminConfigurationController::class, 'retryAutomation'])
            ->whereNumber('execution')->middleware(['permission:system.configuration.manage', 'throttle:5,1,api.v1.admin.automations.retry'])->name('api.v1.admin.automations.retry');
        // Master Drive sync (2026-12-16): ADMIN ONLY. No HR/Manager/TL/
        // Employee visibility of master link/mail, folder links or status.
        Route::get('/admin/drive-sync', [EmployeeDriveSyncController::class, 'adminOverview'])
            ->middleware(['permission:system.configuration.manage', 'throttle:30,1,api.v1.admin.drive-sync.overview'])->name('api.v1.admin.drive-sync.overview');
        Route::get('/admin/drive-sync/settings', [EmployeeDriveSyncController::class, 'settings'])
            ->middleware(['permission:system.configuration.manage', 'throttle:30,1,api.v1.admin.drive-sync.settings'])->name('api.v1.admin.drive-sync.settings');
        Route::put('/admin/drive-sync/settings', [EmployeeDriveSyncController::class, 'updateSettings'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.settings.update'])->name('api.v1.admin.drive-sync.settings.update');
        Route::post('/admin/drive-sync/test-connection', [EmployeeDriveSyncController::class, 'testConnection'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.test'])->name('api.v1.admin.drive-sync.test');
        Route::get('/admin/drive-sync/oauth/connect-url', [EmployeeDriveSyncController::class, 'oauthConnectUrl'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.oauth.connect'])->name('api.v1.admin.drive-sync.oauth.connect');
        Route::get('/admin/drive-sync/oauth/callback', [EmployeeDriveSyncController::class, 'oauthCallback'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.oauth.callback'])->name('api.v1.admin.drive-sync.oauth.callback');
        Route::post('/admin/drive-sync/oauth/disconnect', [EmployeeDriveSyncController::class, 'oauthDisconnect'])
            ->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.oauth.disconnect'])->name('api.v1.admin.drive-sync.oauth.disconnect');
        Route::get('/admin/drive-sync/employees/{employee}', [EmployeeDriveSyncController::class, 'show'])
            ->whereNumber('employee')->middleware(['permission:system.configuration.manage', 'throttle:30,1,api.v1.admin.drive-sync.employee'])->name('api.v1.admin.drive-sync.employee');
        Route::post('/admin/drive-sync/employees/{employee}/provision', [EmployeeDriveSyncController::class, 'provision'])
            ->whereNumber('employee')->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.provision'])->name('api.v1.admin.drive-sync.provision');
        Route::post('/admin/drive-sync/employees/{employee}/retry', [EmployeeDriveSyncController::class, 'retry'])
            ->whereNumber('employee')->middleware(['permission:system.configuration.manage', 'throttle:10,1,api.v1.admin.drive-sync.retry'])->name('api.v1.admin.drive-sync.retry');
        Route::post('/employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employee-documents.store')->name('api.v1.employee-documents.store');
        Route::get('/onboarding/document-review-queue', [EmployeeDocumentController::class, 'reviewQueue'])
            ->middleware('throttle:30,1,api.v1.employee-documents.review-queue')->name('api.v1.employee-documents.review-queue');
        Route::get('/onboarding/documents', [EmployeeDocumentController::class, 'onboardingInventory'])
            ->middleware('throttle:30,1,api.v1.onboarding.documents.index')->name('api.v1.onboarding.documents.index');
        Route::get('/employees/{employee}/documents/{document}/download', [EmployeeDocumentController::class, 'download'])
            ->whereNumber(['employee', 'document'])->middleware('throttle:30,1,api.v1.employee-documents.download')->name('api.v1.employee-documents.download');
        Route::put('/employees/{employee}/documents/{document}/review', [EmployeeDocumentController::class, 'review'])
            ->whereNumber(['employee', 'document'])->middleware('throttle:20,1,api.v1.employee-documents.review')->name('api.v1.employee-documents.review');
        Route::get('/onboarding/personal-information', [OnboardingPersonalInformationController::class, 'show'])->name('api.v1.onboarding.personal.show');
        Route::patch('/onboarding/personal-information', [OnboardingPersonalInformationController::class, 'update'])->middleware('throttle:30,1,api.v1.onboarding.personal.update')->name('api.v1.onboarding.personal.update');
        Route::get('/onboarding/addresses-and-contacts', [OnboardingAddressController::class, 'show'])->name('api.v1.onboarding.addresses.show');
        Route::patch('/onboarding/addresses-and-contacts', [OnboardingAddressController::class, 'update'])->middleware('throttle:30,1,api.v1.onboarding.addresses.update')->name('api.v1.onboarding.addresses.update');
        Route::get('/onboarding/education-records', [OnboardingEducationController::class, 'index'])->name('api.v1.onboarding.education.index');
        Route::post('/onboarding/education-records/{record}/validate', [OnboardingEducationController::class, 'validateRecord'])->whereNumber('record')->middleware('throttle:30,1,api.v1.onboarding.education.validate')->name('api.v1.onboarding.education.validate');
        Route::post('/onboarding/education-records', [OnboardingEducationController::class, 'store'])->middleware('throttle:30,1,api.v1.onboarding.education.store')->name('api.v1.onboarding.education.store');
        Route::patch('/onboarding/education-records/{record}', [OnboardingEducationController::class, 'update'])->whereNumber('record')->middleware('throttle:30,1,api.v1.onboarding.education.update')->name('api.v1.onboarding.education.update');
        Route::get('/onboarding/employment-classification', [OnboardingEmploymentClassificationController::class, 'show'])->name('api.v1.onboarding.employment-classification.show');
        Route::patch('/onboarding/employment-classification', [OnboardingEmploymentClassificationController::class, 'update'])->middleware('throttle:30,1,api.v1.onboarding.employment-classification.update')->name('api.v1.onboarding.employment-classification.update');
        Route::get('/onboarding/employment-history', [OnboardingEmploymentHistoryController::class, 'index'])->name('api.v1.onboarding.employment-history.index');
        Route::get('/onboarding/employment-history/{record}/documents', [EmployeeDocumentController::class, 'employmentIndex'])
            ->whereNumber('record')->middleware('throttle:30,1,api.v1.onboarding.employment-history.documents')->name('api.v1.onboarding.employment-history.documents');
        Route::put('/onboarding/employment-history/{record}/documents/{document}/assignment', [EmployeeDocumentController::class, 'assignEmployment'])
            ->whereNumber(['record', 'document'])->middleware('throttle:10,1,api.v1.onboarding.employment-history.documents.assign')->name('api.v1.onboarding.employment-history.documents.assign');
        Route::get('/onboarding/employment-history/{record}/document-requirements', [EmployeeDocumentController::class, 'employmentRequirements'])
            ->whereNumber('record')->middleware('throttle:30,1,api.v1.onboarding.employment-history.document-requirements')->name('api.v1.onboarding.employment-history.document-requirements');
        Route::post('/onboarding/employment-history/{record}/document-requirements/{requirement}/exception', [EmployeeDocumentController::class, 'requestRequirementException'])
            ->whereNumber('record')->where('requirement', '[a-z_]+')->middleware('throttle:10,1,api.v1.onboarding.employment-history.document-requirements.exception')->name('api.v1.onboarding.employment-history.document-requirements.exception');
        Route::get('/employees/{employee}/onboarding/employment-history/{record}/document-requirements', [EmployeeDocumentController::class, 'hrEmploymentRequirements'])
            ->whereNumber(['employee', 'record'])->middleware('throttle:30,1,api.v1.employees.onboarding.employment-history.document-requirements')->name('api.v1.employees.onboarding.employment-history.document-requirements');
        Route::put('/employees/{employee}/onboarding/employment-history/{record}/document-requirements/{requirement}', [EmployeeDocumentController::class, 'manageEmploymentRequirement'])
            ->whereNumber(['employee', 'record'])->where('requirement', '[a-z_]+')->middleware('throttle:20,1,api.v1.employees.onboarding.employment-history.document-requirements.update')->name('api.v1.employees.onboarding.employment-history.document-requirements.update');
        Route::post('/onboarding/employment-history', [OnboardingEmploymentHistoryController::class, 'store'])->middleware('throttle:30,1,api.v1.onboarding.employment-history.store')->name('api.v1.onboarding.employment-history.store');
        Route::put('/onboarding/employment-history/order', [OnboardingEmploymentHistoryController::class, 'reorder'])->middleware('throttle:30,1,api.v1.onboarding.employment-history.order')->name('api.v1.onboarding.employment-history.order');
        Route::put('/onboarding/employment-history/latest-employer', [OnboardingEmploymentHistoryController::class, 'confirmLatest'])->middleware('throttle:20,1,api.v1.onboarding.employment-history.confirm-latest')->name('api.v1.onboarding.employment-history.confirm-latest');
        Route::patch('/onboarding/employment-history/{record}', [OnboardingEmploymentHistoryController::class, 'update'])->whereNumber('record')->middleware('throttle:30,1,api.v1.onboarding.employment-history.update')->name('api.v1.onboarding.employment-history.update');
        Route::delete('/onboarding/employment-history/{record}', [OnboardingEmploymentHistoryController::class, 'destroy'])->whereNumber('record')->middleware('throttle:20,1,api.v1.onboarding.employment-history.destroy')->name('api.v1.onboarding.employment-history.destroy');
        Route::get('/me', MeController::class)->name('api.v1.me');
        Route::get('/me/location-notice', [LocationNoticeController::class, 'show'])->name('api.v1.me.location-notice.show');
        Route::post('/me/location-notice/accept', [LocationNoticeController::class, 'accept'])
            ->middleware('throttle:20,1,api.v1.me.location-notice.accept')->name('api.v1.me.location-notice.accept');
        Route::get('/onboarding', [EmployeeOnboardingController::class, 'show'])->name('api.v1.onboarding.show');
        Route::post('/onboarding/password', [EmployeeOnboardingController::class, 'password'])->middleware('throttle:10,1,api.v1.onboarding.password.update')->name('api.v1.onboarding.password.update');
        Route::post('/onboarding/profile-submit', [EmployeeOnboardingController::class, 'profile'])->middleware('throttle:10,1,api.v1.onboarding.profile')->name('api.v1.onboarding.profile');
        Route::post('/onboarding/submit', [EmployeeOnboardingController::class, 'submit'])->middleware('throttle:10,1,api.v1.onboarding.submit')->name('api.v1.onboarding.submit');
        Route::get('/employees/{employee}/onboarding/review-details', [EmployeeOnboardingController::class, 'reviewDetails'])
            ->whereNumber('employee')->middleware('throttle:20,1,api.v1.onboarding.review-details')->name('api.v1.onboarding.review-details');
        Route::post('/employees/{employee}/onboarding/review', [EmployeeOnboardingController::class, 'review'])->whereNumber('employee')->middleware('throttle:10,1,api.v1.onboarding.review')->name('api.v1.onboarding.review');
        Route::get('/onboarding/review-queue', [EmployeeOnboardingController::class, 'reviewQueue'])
            ->middleware('throttle:30,1,api.v1.onboarding.review-queue')->name('api.v1.onboarding.review-queue');

        Route::get('/onboarding/policies', [OnboardingPolicyController::class, 'index'])->name('api.v1.onboarding.policies.index');
        Route::get('/onboarding/policies/manage', [OnboardingPolicyController::class, 'manage'])
            ->middleware('throttle:30,1,api.v1.onboarding.policies.manage')->name('api.v1.onboarding.policies.manage');
        Route::get('/onboarding/policies/manage/{policy}/content', [OnboardingPolicyController::class, 'manageContent'])
            ->whereNumber('policy')->middleware('throttle:20,1,api.v1.onboarding.policies.manage-content')->name('api.v1.onboarding.policies.manage-content');
        Route::get('/onboarding/policies/{policy}/content', [OnboardingPolicyController::class, 'content'])
            ->whereNumber('policy')->middleware('throttle:20,1,api.v1.onboarding.policies.content')->name('api.v1.onboarding.policies.content');
        Route::post('/onboarding/policies/{policy}/read', [OnboardingPolicyController::class, 'read'])
            ->whereNumber('policy')->middleware('throttle:20,1,api.v1.onboarding.policies.read')->name('api.v1.onboarding.policies.read');
        Route::post('/onboarding/policies/{policy}/accept', [OnboardingPolicyController::class, 'accept'])
            ->whereNumber('policy')->middleware('throttle:10,1,api.v1.onboarding.policies.accept')->name('api.v1.onboarding.policies.accept');
        Route::post('/onboarding/policies', [OnboardingPolicyController::class, 'upload'])
            ->middleware('throttle:10,1,api.v1.onboarding.policies.upload')->name('api.v1.onboarding.policies.upload');
        Route::patch('/onboarding/policies/{policy}', [OnboardingPolicyController::class, 'update'])
            ->whereNumber('policy')->middleware('throttle:10,1,api.v1.onboarding.policies.update')->name('api.v1.onboarding.policies.update');
        Route::post('/onboarding/policies/{policy}/update', [OnboardingPolicyController::class, 'update'])
            ->whereNumber('policy')->middleware('throttle:10,1,api.v1.onboarding.policies.update.post')->name('api.v1.onboarding.policies.update.post');
        Route::post('/onboarding/policies/{policy}/publish', [OnboardingPolicyController::class, 'publish'])
            ->whereNumber('policy')->middleware('throttle:10,1,api.v1.onboarding.policies.publish')->name('api.v1.onboarding.policies.publish');

        Route::get('/onboarding/orientation/manage', [OnboardingOrientationController::class, 'manage'])->name('api.v1.onboarding.orientation.manage');
        Route::post('/onboarding/orientation/manage', [OnboardingOrientationController::class, 'upload'])
            ->middleware('throttle:10,1,api.v1.onboarding.orientation.manage.upload')->name('api.v1.onboarding.orientation.manage.upload');
        Route::post('/onboarding/orientation/manage/{config}/update', [OnboardingOrientationController::class, 'update'])
            ->whereNumber('config')->middleware('throttle:10,1,api.v1.onboarding.orientation.manage.update')->name('api.v1.onboarding.orientation.manage.update');
        Route::get('/onboarding/orientation/manage/{config}/content', [OnboardingOrientationController::class, 'manageContent'])
            ->whereNumber('config')->middleware('throttle:20,1,api.v1.onboarding.orientation.manage.content')->name('api.v1.onboarding.orientation.manage.content');
        Route::get('/onboarding/orientation', [OnboardingOrientationController::class, 'show'])->name('api.v1.onboarding.orientation.show');
        Route::post('/onboarding/orientation/voice-config', [OnboardingOrientationController::class, 'updateVoiceConfig'])
            ->middleware('throttle:10,1,api.v1.onboarding.orientation.voice-config')->name('api.v1.onboarding.orientation.voice-config');
        Route::post('/onboarding/orientation/employees/{employee}/greeting-audio', [OnboardingOrientationController::class, 'uploadGreetingAudio'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.onboarding.orientation.greeting-audio.upload')->name('api.v1.onboarding.orientation.greeting-audio.upload');
        Route::get('/onboarding/orientation/greeting-audio', [OnboardingOrientationController::class, 'greetingAudio'])
            ->middleware('throttle:20,1,api.v1.onboarding.orientation.greeting-audio')->name('api.v1.onboarding.orientation.greeting-audio');
        Route::post('/onboarding/orientation/acknowledge', [OnboardingOrientationController::class, 'acknowledge'])
            ->middleware('throttle:10,1,api.v1.onboarding.orientation.acknowledge')->name('api.v1.onboarding.orientation.acknowledge');
        Route::get('/onboarding/orientation/content', [OnboardingOrientationController::class, 'content'])
            ->middleware('throttle:10,1,api.v1.onboarding.orientation.content')->name('api.v1.onboarding.orientation.content');
        Route::post('/onboarding/orientation/progress', [OnboardingOrientationController::class, 'progress'])
            ->middleware('throttle:90,1,api.v1.onboarding.orientation.progress')->name('api.v1.onboarding.orientation.progress');
        Route::post('/onboarding/orientation/sessions', [OnboardingOrientationController::class, 'startSession'])
            ->middleware('throttle:30,1,api.v1.onboarding.orientation.sessions')->name('api.v1.onboarding.orientation.sessions');
        Route::post('/onboarding/orientation/heartbeat', [OnboardingOrientationController::class, 'heartbeat'])
            ->middleware('throttle:120,1,api.v1.onboarding.orientation.heartbeat')->name('api.v1.onboarding.orientation.heartbeat');
        Route::get('/onboarding/orientation/captions/{lang}', [OnboardingOrientationController::class, 'captions'])
            ->where('lang', 'en|hi')->name('api.v1.onboarding.orientation.captions');
        Route::post('/onboarding/orientation/employees/{employee}/override', [OnboardingOrientationController::class, 'override'])
            ->whereNumber('employee')->middleware('throttle:20,1,api.v1.onboarding.orientation.override')->name('api.v1.onboarding.orientation.override');
        Route::get('/onboarding/orientation/compliance', [OnboardingOrientationController::class, 'compliance'])
            ->name('api.v1.onboarding.orientation.compliance');

        Route::get('/onboarding/payroll-bank-details', [OnboardingPayrollBankController::class, 'show'])
            ->name('api.v1.onboarding.payroll-bank-details.show');
        Route::put('/onboarding/payroll-bank-details', [OnboardingPayrollBankController::class, 'save'])
            ->middleware('throttle:10,1,api.v1.onboarding.payroll-bank-details.save')->name('api.v1.onboarding.payroll-bank-details.save');
        Route::get('/employees/{employee}/onboarding/payroll-bank-details/review', [OnboardingPayrollBankController::class, 'reviewDetails'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employees.onboarding.payroll-bank-details.review-details')->name('api.v1.employees.onboarding.payroll-bank-details.review-details');
        Route::put('/employees/{employee}/onboarding/payroll-bank-details/review', [OnboardingPayrollBankController::class, 'review'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employees.onboarding.payroll-bank-details.review')->name('api.v1.employees.onboarding.payroll-bank-details.review');

        Route::post('/employees', [EmployeeProvisioningController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.employees.store')->name('api.v1.employees.store');

        Route::get('/employees/archived', [EmployeeLifecycleController::class, 'index'])
            ->middleware('permission:employees.lifecycle.manage')->name('api.v1.employees.archived.index');
        Route::get('/employees/archived/{employee}', [EmployeeLifecycleController::class, 'show'])
            ->whereNumber('employee')->middleware('permission:employees.lifecycle.manage')->name('api.v1.employees.archived.show');
        Route::post('/employees/{employee}/archive', [EmployeeLifecycleController::class, 'archive'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1,api.v1.employees.archive'])->name('api.v1.employees.archive');
        Route::post('/employees/archived/{employee}/restore', [EmployeeLifecycleController::class, 'restore'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1,api.v1.employees.archived.restore'])->name('api.v1.employees.archived.restore');
        Route::post('/employees/{employee}/reactivate', [EmployeeLifecycleController::class, 'reactivate'])
            ->whereNumber('employee')->middleware(['permission:employees.lifecycle.manage', 'throttle:5,1,api.v1.employees.reactivate'])->name('api.v1.employees.reactivate');

        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.v1.notifications.index');
        Route::get('/notifications/counts', [NotificationController::class, 'counts'])->name('api.v1.notifications.counts');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])
            ->middleware('throttle:60,1,api.v1.notifications.read')->name('api.v1.notifications.read');

        Route::get('/official-duty-requests', [OfficialDutyController::class, 'index'])
            ->middleware('permission:official-duty.requests.manage-own')->name('api.v1.official-duty.index');
        Route::post('/official-duty-requests', [OfficialDutyController::class, 'store'])
            ->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1,api.v1.official-duty.store'])->name('api.v1.official-duty.store');
        Route::post('/employees/{employee}/official-duty-requests', [OfficialDutyController::class, 'assign'])
            ->whereNumber('employee')->middleware(['permission:official-duty.requests.assign', 'throttle:10,1,api.v1.official-duty.assign'])->name('api.v1.official-duty.assign');
        Route::get('/reporting/official-duty-requests', [OfficialDutyController::class, 'review'])
            ->middleware('permission:official-duty.requests.decide|official-duty.requests.decide.all')->name('api.v1.official-duty.review');
        Route::post('/official-duty-requests/{duty}/decision', [OfficialDutyController::class, 'decide'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide|official-duty.requests.decide.all', 'throttle:20,1,api.v1.official-duty.decide'])->name('api.v1.official-duty.decide');
        Route::post('/official-duty-requests/{duty}/cancel', [OfficialDutyController::class, 'cancel'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.manage-own', 'throttle:10,1,api.v1.official-duty.cancel'])->name('api.v1.official-duty.cancel');
        Route::post('/official-duty-requests/{duty}/revoke', [OfficialDutyController::class, 'revoke'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide|official-duty.requests.decide.all', 'throttle:20,1,api.v1.official-duty.revoke'])->name('api.v1.official-duty.revoke');
        Route::patch('/official-duty-requests/{duty}', [OfficialDutyController::class, 'correct'])
            ->whereNumber('duty')->middleware(['permission:official-duty.requests.decide|official-duty.requests.decide.all', 'throttle:10,1,api.v1.official-duty.correct'])->name('api.v1.official-duty.correct');

        Route::get('/approvals', [CentralApprovalController::class, 'index'])->name('api.v1.approvals.index');
        Route::get('/approvals/counts', [CentralApprovalController::class, 'counts'])->name('api.v1.approvals.counts');
        Route::get('/approvals/{category}/{id}', [CentralApprovalController::class, 'show'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'tcr', 'incentive', 'leave', 'finance_expense', 'finance_invoice', 'finance_revenue', 'document_verification', 'performance_review', 'salary_adjustment'])->whereNumber('id')->name('api.v1.approvals.show');
        Route::post('/approvals/{category}/{id}/decision', [CentralApprovalController::class, 'decide'])
            ->whereIn('category', ['wfh', 'official_duty', 'overtime', 'attendance_correction', 'tcr', 'incentive', 'leave', 'finance_expense', 'finance_invoice', 'finance_revenue', 'document_verification', 'performance_review', 'salary_adjustment'])->whereNumber('id')
            ->middleware('throttle:20,1,api.v1.approvals.decide')->name('api.v1.approvals.decide');

        Route::get('/finance/reports', [ProjectFinanceController::class, 'organizationReport'])
            ->middleware('permission:finance.organization.view')->name('api.v1.finance.reports.index');
        Route::patch('/finance/policy/monthly-cost-basis-hours', [ProjectFinanceController::class, 'configureCostBasis'])
            ->middleware(['permission:finance.policy.manage', 'throttle:10,1,api.v1.finance.policy.cost-basis.update'])->name('api.v1.finance.policy.cost-basis.update');
        Route::get('/finance/expense-categories', [ProjectFinanceController::class, 'expenseCategories'])
            ->middleware('permission:finance.project.view')->name('api.v1.finance.expense-categories.index');
        Route::patch('/finance/expense-categories/{category}/allocation-method', [ProjectFinanceController::class, 'updateExpenseAllocationMethod'])
            ->whereNumber('category')->middleware(['permission:finance.policy.manage', 'throttle:10,1,api.v1.finance.expense-categories.allocation-method.update'])->name('api.v1.finance.expense-categories.allocation-method.update');
        Route::post('/finance/expenses', [ProjectFinanceController::class, 'submitExpense'])
            ->middleware(['permission:finance.expenses.submit', 'throttle:20,1,api.v1.finance.expenses.store'])->name('api.v1.finance.expenses.store');
        Route::post('/finance/expenses/{expense}/documents', [ProjectFinanceController::class, 'uploadExpenseDocument'])
            ->whereNumber('expense')->middleware(['permission:finance.expenses.submit', 'throttle:10,1,api.v1.finance.expenses.documents.store'])->name('api.v1.finance.expenses.documents.store');
        Route::get('/finance/expenses/{expense}/documents/{document}', [ProjectFinanceController::class, 'downloadExpenseDocument'])
            ->whereNumber('expense')->whereNumber('document')->middleware('permission:finance.project.view')->name('api.v1.finance.expenses.documents.show');
        Route::post('/finance/expenses/{expense}/allocations', [ProjectFinanceController::class, 'allocateExpense'])
            ->whereNumber('expense')->middleware(['permission:finance.expense-allocations.manage', 'throttle:20,1,api.v1.finance.expenses.allocations.store'])->name('api.v1.finance.expenses.allocations.store');

        Route::get('/finance/vendors', [ProjectFinanceController::class, 'vendors'])
            ->middleware('permission:finance.project.view')->name('api.v1.finance.vendors.index');
        Route::post('/finance/vendors', [ProjectFinanceController::class, 'createVendor'])
            ->middleware(['permission:finance.expenses.submit', 'throttle:20,1,api.v1.finance.vendors.store'])->name('api.v1.finance.vendors.store');
        Route::patch('/finance/expenses/{expense}/payment', [ProjectFinanceController::class, 'recordVendorPayment'])
            ->whereNumber('expense')->middleware('throttle:20,1,api.v1.finance.expenses.payment.update')->name('api.v1.finance.expenses.payment.update');
        Route::post('/finance/periods/lock', [ProjectFinanceController::class, 'lockPeriod'])
            ->middleware(['permission:finance.policy.manage', 'throttle:10,1,api.v1.finance.periods.lock'])->name('api.v1.finance.periods.lock');

        Route::get('/projects/{project}/finance', [ProjectFinanceController::class, 'report'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.show');
        Route::get('/projects/{project}/finance/details', [ProjectFinanceController::class, 'details'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.details');
        Route::get('/projects/{project}/finance/export', [ProjectFinanceController::class, 'export'])
            ->whereNumber('project')->middleware('permission:finance.project.view')->name('api.v1.projects.finance.export');
        Route::patch('/projects/{project}/finance/budget', [ProjectFinanceController::class, 'updateBudget'])
            ->whereNumber('project')->middleware(['permission:finance.revenue.manage', 'throttle:10,1,api.v1.projects.finance.budget.update'])->name('api.v1.projects.finance.budget.update');
        Route::post('/projects/{project}/finance/revenue-records', [ProjectFinanceController::class, 'submitRevenue'])
            ->whereNumber('project')->middleware(['permission:finance.revenue.manage', 'throttle:20,1,api.v1.projects.finance.revenue.store'])->name('api.v1.projects.finance.revenue.store');
        Route::post('/projects/{project}/finance/revenue-records/{record}/reversal', [ProjectFinanceController::class, 'reverseRevenue'])
            ->whereNumber('project')->whereNumber('record')->middleware(['permission:finance.revenue.manage', 'throttle:10,1,api.v1.projects.finance.revenue.reverse'])->name('api.v1.projects.finance.revenue.reverse');
        Route::post('/projects/{project}/finance/invoices', [ProjectFinanceController::class, 'submitInvoice'])
            ->whereNumber('project')->middleware(['permission:finance.invoices.manage', 'throttle:20,1,api.v1.projects.finance.invoices.store'])->name('api.v1.projects.finance.invoices.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments', [ProjectFinanceController::class, 'recordPayment'])
            ->whereNumber('project')->whereNumber('invoice')->middleware(['permission:finance.revenue.manage', 'throttle:30,1,api.v1.projects.finance.invoice-payments.store'])->name('api.v1.projects.finance.invoice-payments.store');
        Route::post('/projects/{project}/finance/invoices/{invoice}/payments/{payment}/reversal', [ProjectFinanceController::class, 'reversePayment'])
            ->whereNumber('project')->whereNumber('invoice')->whereNumber('payment')->middleware(['permission:finance.revenue.manage', 'throttle:10,1,api.v1.projects.finance.invoice-payments.reverse'])->name('api.v1.projects.finance.invoice-payments.reverse');
        Route::post('/projects/{project}/finance/employee-cost-allocations', [ProjectFinanceController::class, 'allocateEmployeeCosts'])
            ->whereNumber('project')->middleware(['permission:finance.employee-costs.manage', 'throttle:10,1,api.v1.projects.finance.employee-costs.allocate'])->name('api.v1.projects.finance.employee-costs.allocate');

        Route::get('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.office-assignments.index');
        Route::post('/employees/{employee}/office-assignments', [EmployeeOfficeAssignmentController::class, 'store'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employees.office-assignments.store')->name('api.v1.employees.office-assignments.store');
        Route::post('/employees/{employee}/office-assignments/{assignment}/cancel', [EmployeeOfficeAssignmentController::class, 'cancel'])
            ->whereNumber('employee')->whereNumber('assignment')->middleware('throttle:10,1,api.v1.employees.office-assignments.cancel')->name('api.v1.employees.office-assignments.cancel');

        Route::post('/desktop/enrollments', [DesktopDeviceController::class, 'enroll'])
            ->middleware([RequireDesktopTls::class, 'throttle:5,1,api.v1.desktop.enrollments.store'])->name('api.v1.desktop.enrollments.store');
        // --- BEGIN Dec 2026 desktop auto-pair on portal login (geofence/overtime worker) ---
        // No auto-pair endpoint existed yet (desktop worker had not added one at
        // the time of this change); this reuses DesktopDeviceService::createEnrollment.
        Route::post('/desktop/enrollments/auto-pair', [DesktopDeviceController::class, 'autoPair'])
            ->middleware([RequireDesktopTls::class, 'throttle:5,1,api.v1.desktop.enrollments.auto-pair'])->name('api.v1.desktop.enrollments.auto-pair');
        // --- END Dec 2026 desktop auto-pair on portal login ---
        Route::get('/desktop/devices', [DesktopDeviceController::class, 'index'])
            ->middleware(RequireDesktopTls::class)->name('api.v1.desktop.devices.index');
        Route::post('/desktop/devices/{device}/revoke', [DesktopDeviceController::class, 'revoke'])
            ->whereNumber('device')->middleware([RequireDesktopTls::class, 'throttle:10,1,api.v1.desktop.devices.revoke'])->name('api.v1.desktop.devices.revoke');
        Route::get('/desktop/presence', [DesktopPresenceController::class, 'index'])
            ->middleware([RequireDesktopTls::class, 'throttle:30,1,api.v1.desktop.presence.index'])->name('api.v1.desktop.presence.index');

        Route::post('/attendance/work-sessions', [AttendanceSessionController::class, 'start'])
            ->middleware('throttle:10,1,api.v1.attendance.sessions.start')->name('api.v1.attendance.sessions.start');
        Route::post('/attendance/work-sessions/{session}/end', [AttendanceSessionController::class, 'end'])
            ->whereNumber('session')->middleware('throttle:10,1,api.v1.attendance.sessions.end')->name('api.v1.attendance.sessions.end');
        Route::post('/attendance/work-sessions/{session}/breaks', [AttendanceSessionController::class, 'startBreak'])
            ->whereNumber('session')->middleware('throttle:10,1,api.v1.attendance.breaks.start')->name('api.v1.attendance.breaks.start');
        Route::post('/attendance/work-sessions/{session}/breaks/{break}/end', [AttendanceSessionController::class, 'endBreak'])
            ->whereNumber('session')->whereNumber('break')->middleware('throttle:10,1,api.v1.attendance.breaks.end')->name('api.v1.attendance.breaks.end');

        Route::get('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'current'])
            ->whereNumber('session')->name('api.v1.attendance.work-mode.current');
        Route::post('/attendance/work-sessions/{session}/work-mode', [WorkModeController::class, 'switch'])
            ->whereNumber('session')->middleware('throttle:20,1,api.v1.attendance.work-mode.switch')->name('api.v1.attendance.work-mode.switch');
        Route::get('/attendance/me/work-modes', [WorkModeController::class, 'ownHistory'])
            ->name('api.v1.attendance.me.work-modes');
        Route::get('/attendance/employees/{employee}/work-modes', [WorkModeController::class, 'employeeHistory'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-modes');
        Route::get('/attendance/me/days/{date}/work-mode-summary', [WorkModeController::class, 'ownSummary'])
            ->name('api.v1.attendance.me.work-mode-summary');
        Route::get('/attendance/employees/{employee}/days/{date}/work-mode-summary', [WorkModeController::class, 'employeeSummary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-mode-summary');
        // --- BEGIN Dec 2026 spec-gaps G1: weekly productivity score (#13b) ---
        Route::get('/attendance/me/weekly-score', [WorkModeController::class, 'ownWeeklyScore'])
            ->name('api.v1.attendance.me.weekly-score');
        Route::get('/attendance/employees/{employee}/weekly-score', [WorkModeController::class, 'employeeWeeklyScore'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.weekly-score');
        // --- END Dec 2026 spec-gaps G1: weekly productivity score ---
        // --- BEGIN Dec 2026 idle exceptions + approved exclusions (PDF §8, group 2) ---
        Route::post('/attendance/idle-exceptions', [IdleExceptionController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.attendance.idle-exceptions.store')->name('api.v1.attendance.idle-exceptions.store');
        Route::get('/attendance/me/idle-exceptions', [IdleExceptionController::class, 'own'])
            ->name('api.v1.attendance.me.idle-exceptions');
        Route::get('/attendance/idle-exceptions/review-queue', [IdleExceptionController::class, 'reviewQueue'])
            ->name('api.v1.attendance.idle-exceptions.review-queue');
        Route::post('/attendance/idle-exceptions/{exception}/decision', [IdleExceptionController::class, 'decide'])
            ->whereNumber('exception')->middleware('throttle:20,1,api.v1.attendance.idle-exceptions.decide')->name('api.v1.attendance.idle-exceptions.decide');
        Route::get('/attendance/employees/{employee}/days/{date}/idle-exclusions', [IdleExceptionController::class, 'dayExclusions'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.idle-exclusions');
        // --- END Dec 2026 idle exceptions + approved exclusions ---
        Route::get('/attendance/me/activity-report', [WorkModeController::class, 'ownActivityReport'])
            ->name('api.v1.attendance.me.activity-report');
        Route::get('/attendance/employees/{employee}/activity-report', [WorkModeController::class, 'employeeActivityReport'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.activity-report');
        Route::get('/attendance/employees/{employee}/activity-export', [WorkModeController::class, 'employeeActivityExport'])
            ->whereNumber('employee')->middleware('throttle:5,1,api.v1.attendance.employees.activity-export')->name('api.v1.attendance.employees.activity-export');
        Route::get('/attendance/system-work/blocked-attempts', [WorkModeController::class, 'blockedAttempts'])
            ->name('api.v1.attendance.system-work.blocked-attempts');
        Route::get('/attendance/system-work/heartbeat-loss-closures', [WorkModeController::class, 'heartbeatLossClosures'])
            ->name('api.v1.attendance.system-work.heartbeat-loss-closures');
        Route::get('/attendance/system-work/invalid-checkins', [WorkModeController::class, 'invalidSystemWorkCheckins'])
            ->name('api.v1.attendance.system-work.invalid-checkins');
        Route::get('/attendance/admin/records', [AdminAttendanceController::class, 'records'])
            ->middleware('permission:attendance.history.view.all')->name('api.v1.attendance.admin.records');
        Route::get('/attendance/admin/reconciliation', [AdminAttendanceController::class, 'reconciliation'])
            ->middleware('permission:attendance.history.view.all')->name('api.v1.attendance.admin.reconciliation');
        Route::get('/attendance/admin/login-logout', [AdminAttendanceController::class, 'loginLogout'])
            ->middleware('permission:attendance.history.view.all')->name('api.v1.attendance.admin.login-logout');
        // Dedicated login-activity audit table (Group 7): every login/logout
        // event with user, IP, device/client and location result.
        Route::get('/admin/login-activity', [LoginActivityController::class, 'index'])
            ->middleware('permission:attendance.history.view.all')->name('api.v1.admin.login-activity.index');
        Route::get('/me/login-activity', [LoginActivityController::class, 'own'])
            ->name('api.v1.me.login-activity.index');
        Route::get('/attendance/admin/exceptions', [AdminAttendanceController::class, 'exceptionsAndTcr'])
            ->middleware('permission:attendance.history.view.all|attendance.discrepancies.view.all')->name('api.v1.attendance.admin.exceptions');
        // Dedicated missing login/logout/TCR report — hierarchy-scoped in
        // the service (Admin/HR org, Manager subtree, TL team), so no
        // view.all middleware here.
        Route::get('/attendance/missing-report', [AdminAttendanceController::class, 'missingReport'])
            ->middleware('throttle:30,1,api.v1.attendance.missing-report')->name('api.v1.attendance.missing-report');
        Route::get('/attendance/admin/overrides', [AdminAttendanceController::class, 'overrides'])
            ->middleware('permission:attendance.history.view.all')->name('api.v1.attendance.admin.overrides');
        Route::post('/attendance/admin/days/{day}/override', [AdminAttendanceController::class, 'overrideFinalStatus'])
            ->whereNumber('day')->middleware(['permission:attendance.override|attendance.history.view.all', 'throttle:20,1,api.v1.attendance.admin.days.override'])->name('api.v1.attendance.admin.days.override');
        Route::post('/attendance/admin/exceptions/{exception}/resolve', [AdminAttendanceController::class, 'resolveException'])
            ->whereNumber('exception')->middleware(['permission:attendance.exceptions.resolve|attendance.history.view.all', 'throttle:20,1,api.v1.attendance.admin.exceptions.resolve'])->name('api.v1.attendance.admin.exceptions.resolve');
        Route::get('/attendance/admin/employees/{employee}/profile', [AdminAttendanceController::class, 'employeeProfile'])
            ->whereNumber('employee')->middleware('permission:attendance.history.view.all')->name('api.v1.attendance.admin.employees.profile');
        Route::get('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'own'])
            ->name('api.v1.attendance.me.work-summary');
        Route::get('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'ownSession'])
            ->whereNumber('session')->name('api.v1.attendance.me.session-work-summary');
        Route::put('/attendance/me/work-sessions/{session}/work-summary', [AttendanceWorkSummaryController::class, 'saveSession'])
            ->whereNumber('session')->middleware('throttle:20,1,api.v1.attendance.me.session-work-summary.save')->name('api.v1.attendance.me.session-work-summary.save');
        Route::post('/attendance/me/work-sessions/{session}/work-summary/submit', [AttendanceWorkSummaryController::class, 'submitSession'])
            ->whereNumber('session')->middleware('throttle:10,1,api.v1.attendance.me.session-work-summary.submit')->name('api.v1.attendance.me.session-work-summary.submit');
        Route::post('/attendance/me/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'submit'])
            ->middleware('throttle:10,1,api.v1.attendance.me.work-summary.submit')->name('api.v1.attendance.me.work-summary.submit');
        Route::get('/attendance/me/task-time/current', [TaskTimeController::class, 'current'])
            ->name('api.v1.attendance.me.task-time.current');
        Route::post('/attendance/me/task-time/pause-on-tab-close', [TaskTimeController::class, 'pauseOnTabClose'])
            ->middleware('throttle:20,1,api.v1.attendance.me.task-time.pause-on-tab-close')->name('api.v1.attendance.me.task-time.pause-on-tab-close');
        Route::get('/attendance/me/task-time/days/{date}', [TaskTimeController::class, 'day'])
            ->where('date', '\\d{4}-\\d{2}-\\d{2}')->name('api.v1.attendance.me.task-time.day');
        Route::post('/projects/{project}/tasks/{task}/task-time/start', [TaskTimeController::class, 'start'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.task-time.start')->name('api.v1.projects.tasks.task-time.start');
        Route::post('/projects/{project}/tasks/{task}/task-time/resume', [TaskTimeController::class, 'resume'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.task-time.resume')->name('api.v1.projects.tasks.task-time.resume');
        Route::post('/projects/{project}/tasks/{task}/task-time/pause', [TaskTimeController::class, 'pause'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.task-time.pause')->name('api.v1.projects.tasks.task-time.pause');
        Route::post('/projects/{project}/tasks/{task}/task-time/stop', [TaskTimeController::class, 'stop'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.task-time.stop')->name('api.v1.projects.tasks.task-time.stop');
        Route::post('/projects/{project}/tasks/{task}/task-time/switch', [TaskTimeController::class, 'switch'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.task-time.switch')->name('api.v1.projects.tasks.task-time.switch');
        Route::get('/attendance/employees/{employee}/days/{date}/work-summary', [AttendanceWorkSummaryController::class, 'employee'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.work-summary');

        Route::get('/attendance/me/days', [AttendanceQueryController::class, 'ownHistory'])->name('api.v1.attendance.me.days');
        Route::get('/attendance/me/summary', [AttendanceQueryController::class, 'ownSummary'])->name('api.v1.attendance.me.summary');
        Route::get('/attendance/discrepancies', [AttendanceDiscrepancyController::class, 'index'])
            ->name('api.v1.attendance.discrepancies.index');
        Route::get('/attendance/reconciliations', [AttendanceReconciliationController::class, 'index'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliations.index');
        Route::get('/attendance/reconciliation-rules', [AttendanceReconciliationController::class, 'rules'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliation-rules.index');
        Route::get('/attendance/reconciliation-rules/history', [AttendanceReconciliationController::class, 'ruleHistory'])
            ->middleware('permission:attendance.reconciliation.review')
            ->name('api.v1.attendance.reconciliation-rules.history');
        Route::put('/attendance/reconciliation-rules', [AttendanceReconciliationController::class, 'publishRules'])
            ->middleware(['permission:attendance.reconciliation.rules.manage', 'throttle:10,1,api.v1.attendance.reconciliation-rules.publish'])->name('api.v1.attendance.reconciliation-rules.publish');
        Route::post('/attendance/reconciliations/{reconciliation}/decision', [AttendanceReconciliationController::class, 'decide'])
            ->whereNumber('reconciliation')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1,api.v1.attendance.reconciliations.decision'])->name('api.v1.attendance.reconciliations.decision');
        Route::post('/attendance/reconciliations/{reconciliation}/unlock', [AttendanceReconciliationController::class, 'unlock'])
            ->whereNumber('reconciliation')->middleware(['permission:attendance.reconciliation.unlock', 'throttle:10,1,api.v1.attendance.reconciliations.unlock'])->name('api.v1.attendance.reconciliations.unlock');
        Route::post('/attendance/discrepancies/{exception}/acknowledge', [AttendanceReconciliationController::class, 'acknowledge'])
            ->whereNumber('exception')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1,api.v1.attendance.discrepancies.acknowledge'])->name('api.v1.attendance.discrepancies.acknowledge');
        Route::post('/attendance/discrepancies/{exception}/resolve', [AttendanceReconciliationController::class, 'resolve'])
            ->whereNumber('exception')->middleware(['permission:attendance.reconciliation.review', 'throttle:20,1,api.v1.attendance.discrepancies.resolve'])->name('api.v1.attendance.discrepancies.resolve');
        Route::get('/attendance/employees/{employee}/days', [AttendanceQueryController::class, 'history'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.days');
        Route::get('/attendance/employees/{employee}/summary', [AttendanceQueryController::class, 'summary'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.summary');
        Route::get('/attendance/employees/{employee}/location-events', [AttendanceQueryController::class, 'locationEvents'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.location-events');
        Route::get('/attendance/employees/{employee}/export', [AttendanceQueryController::class, 'export'])
            ->whereNumber('employee')->middleware('throttle:5,1,api.v1.attendance.employees.export')->name('api.v1.attendance.employees.export');

        Route::get('/attendance/me/corrections', [AttendanceCorrectionController::class, 'index'])
            ->name('api.v1.attendance.corrections.own');
        Route::post('/attendance/corrections', [AttendanceCorrectionController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.attendance.corrections.store')->name('api.v1.attendance.corrections.store');
        Route::get('/attendance/corrections/review-queue', [AttendanceCorrectionController::class, 'reviewQueue'])
            ->name('api.v1.attendance.corrections.review-queue');
        Route::post('/attendance/corrections/{correction}/decision', [AttendanceCorrectionController::class, 'decide'])
            ->whereNumber('correction')->middleware('throttle:20,1,api.v1.attendance.corrections.decide')->name('api.v1.attendance.corrections.decide');
        Route::post('/attendance/days/{day}/reconcile', [AttendanceReconciliationController::class, 'store'])
            ->whereNumber('day')->middleware('throttle:10,1,api.v1.attendance.days.reconcile')->name('api.v1.attendance.days.reconcile');

        Route::get('/overtime/me/requests', [OvertimeRequestController::class, 'own'])->name('api.v1.overtime.me.requests');
        Route::post('/overtime/requests', [OvertimeRequestController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.overtime.requests.store')->name('api.v1.overtime.requests.store');
        Route::get('/overtime/requests/review-queue', [OvertimeRequestController::class, 'reviewQueue'])
            ->name('api.v1.overtime.requests.review-queue');
        Route::post('/overtime/requests/{overtimeRequest}/decision', [OvertimeRequestController::class, 'decide'])
            ->whereNumber('overtimeRequest')->middleware('throttle:20,1,api.v1.overtime.requests.decide')->name('api.v1.overtime.requests.decide');
        Route::post('/overtime/requests/{overtimeRequest}/cancel', [OvertimeRequestController::class, 'cancel'])
            ->whereNumber('overtimeRequest')->middleware('throttle:10,1,api.v1.overtime.requests.cancel')->name('api.v1.overtime.requests.cancel');
        // --- BEGIN Dec 2026 after-hours overtime logout report (geofence/overtime worker) ---
        Route::post('/overtime/requests/logout-report', [OvertimeRequestController::class, 'storeLogoutReport'])
            ->middleware('throttle:10,1,api.v1.overtime.requests.logout-report.store')->name('api.v1.overtime.requests.logout-report.store');
        Route::get('/office-hours', [OfficeHoursController::class, 'show'])
            ->name('api.v1.office-hours.show');
        // --- END Dec 2026 after-hours overtime logout report ---
        // --- BEGIN Dec 2026 tracking/idle/productivity: monthly analytics + live SSE ---
        Route::get('/analytics/monthly', [MonthlyAnalyticsController::class, 'show'])
            ->name('api.v1.analytics.monthly');
        // --- BEGIN Dec 2026 spec-gaps G1: team/department comparison ---
        Route::get('/analytics/teams', [ProductivityComparisonController::class, 'teams'])
            ->name('api.v1.analytics.teams');
        Route::get('/analytics/departments', [ProductivityComparisonController::class, 'departments'])
            ->name('api.v1.analytics.departments');
        // --- END Dec 2026 spec-gaps G1: team/department comparison ---
        // --- BEGIN Dec 2026 spec-gaps Group 4: admin dashboards (PDF §4/§5) ---
        // NOTE (integration): G4 also registered /analytics/teams + /analytics/departments
        // on MonthlyAnalyticsController, but G1 already owns those paths with
        // role-scoped comparison rows. Single registration kept here; the
        // ProductivityComparisonController response now also carries the
        // `teams` / `departments` keys G4's panels and tests read, so both
        // groups' frontends and tests pass against the same endpoint.
        Route::get('/analytics/range', [MonthlyAnalyticsController::class, 'range'])
            ->name('api.v1.analytics.range');
        // --- BEGIN spec-compliance worker 3: workflow efficiency + activity timeline ---
        Route::get('/analytics/workflow-efficiency', [WorkflowEfficiencyController::class, 'show'])
            ->name('api.v1.analytics.workflow-efficiency');
        Route::get('/analytics/workflow-efficiency/export', [WorkflowEfficiencyController::class, 'export'])
            ->middleware('throttle:5,1,api.v1.analytics.workflow-efficiency.export')
            ->name('api.v1.analytics.workflow-efficiency.export');
        Route::get('/attendance/me/activity-timeline', [ActivityTimelineController::class, 'own'])
            ->name('api.v1.attendance.me.activity-timeline');
        Route::get('/attendance/employees/{employee}/activity-timeline', [ActivityTimelineController::class, 'employee'])
            ->whereNumber('employee')->name('api.v1.attendance.employees.activity-timeline');
        // --- END spec-compliance worker 3 ---
        Route::get('/admin-dashboard/live', AdminDashboardLiveController::class)
            ->middleware('permission:organization.dashboard.view')->name('api.v1.admin-dashboard.live');
        // --- END Dec 2026 spec-gaps Group 4 ---
        Route::get('/live/updates', [LiveUpdatesController::class, 'stream'])
            ->middleware('throttle:10,1,api.v1.live.updates')->name('api.v1.live.updates');
        // WebSocket push channel (Group 6): mint a short-lived Sanctum token
        // for the WS handshake. 503 while the channel is disabled — the
        // WebSocket is opt-in and SSE stays the default transport.
        Route::post('/live/websocket-token', [LiveUpdatesController::class, 'websocketToken'])
            ->middleware('throttle:10,1,api.v1.live.websocket-token')->name('api.v1.live.websocket-token');
        // --- END Dec 2026 monthly analytics + live SSE ---

        Route::get('/me/workspaces', [WorkspaceController::class, 'index'])->name('api.v1.me.workspaces');
        Route::get('/dashboard', WorkspaceDashboardController::class)->name('api.v1.dashboard.show');
        Route::get('/admin-dashboard', AdminDashboardController::class)
            ->middleware('permission:organization.dashboard.view')->name('api.v1.admin-dashboard.show');
        Route::get('/admin-dashboard/export', [AdminDashboardController::class, 'export'])
            ->middleware(['permission:organization.dashboard.view', 'permission:finance.organization.view', 'throttle:5,1,api.v1.admin-dashboard.export'])
            ->name('api.v1.admin-dashboard.export');
        Route::get('/me/workspace', [WorkspaceController::class, 'active'])->name('api.v1.me.workspace.active');
        Route::put('/me/workspace', [WorkspaceController::class, 'update'])
            ->middleware('throttle:10,1,api.v1.me.workspace.switch')->block(10, 10)->name('api.v1.me.workspace.switch');

        Route::get('/biometric/devices', [BiometricManagementController::class, 'indexDevices'])->name('api.v1.biometric.devices.index');
        Route::post('/biometric/devices', [BiometricManagementController::class, 'storeDevice'])
            ->middleware('throttle:20,1,api.v1.biometric.devices.store')->name('api.v1.biometric.devices.store');
        Route::get('/biometric/devices/{device}', [BiometricManagementController::class, 'showDevice'])
            ->whereNumber('device')->name('api.v1.biometric.devices.show');
        Route::get('/biometric/devices/{device}/history', [BiometricManagementController::class, 'deviceHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.history');
        Route::patch('/biometric/devices/{device}', [BiometricManagementController::class, 'updateDevice'])
            ->whereNumber('device')->middleware('throttle:30,1,api.v1.biometric.devices.update')->name('api.v1.biometric.devices.update');
        Route::post('/biometric/devices/{device}/archive', [BiometricManagementController::class, 'archiveDevice'])
            ->whereNumber('device')->middleware('throttle:10,1,api.v1.biometric.devices.archive')->name('api.v1.biometric.devices.archive');
        Route::post('/biometric/devices/{device}/credentials/rotate', [BiometricManagementController::class, 'rotateCredential'])
            ->whereNumber('device')->middleware('throttle:5,1,api.v1.biometric.devices.credentials.rotate')->name('api.v1.biometric.devices.credentials.rotate');
        Route::delete('/biometric/devices/{device}/credentials', [BiometricManagementController::class, 'revokeCredentials'])
            ->whereNumber('device')->middleware('throttle:5,1,api.v1.biometric.devices.credentials.revoke')->name('api.v1.biometric.devices.credentials.revoke');
        Route::post('/biometric/devices/{device}/adms-secret', [BiometricManagementController::class, 'issueAdmsSecret'])
            ->whereNumber('device')->middleware('throttle:5,1,api.v1.biometric.devices.adms-secret.issue')->name('api.v1.biometric.devices.adms-secret.issue');

        Route::get('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'mappingHistory'])
            ->whereNumber('device')->name('api.v1.biometric.devices.mappings.index');
        Route::post('/biometric/devices/{device}/employee-mappings', [BiometricManagementController::class, 'assignMapping'])
            ->whereNumber('device')->middleware('throttle:20,1,api.v1.biometric.devices.mappings.store')->name('api.v1.biometric.devices.mappings.store');
        Route::post('/biometric/employee-mappings/{mapping}/cancel', [BiometricManagementController::class, 'cancelMapping'])
            ->whereNumber('mapping')->middleware('throttle:20,1,api.v1.biometric.mappings.cancel')->name('api.v1.biometric.mappings.cancel');
        Route::post('/biometric/devices/{device}/attendance-imports/preview', [BiometricManagementController::class, 'previewImport'])
            ->whereNumber('device')->middleware('throttle:10,1,api.v1.biometric.imports.preview')->name('api.v1.biometric.imports.preview');
        Route::post('/biometric/devices/{device}/attendance-imports/confirm', [BiometricManagementController::class, 'confirmImport'])
            ->whereNumber('device')->middleware('throttle:10,1,api.v1.biometric.imports.confirm')->name('api.v1.biometric.imports.confirm');
        Route::get('/biometric/devices/{device}/ingestion-batches', [BiometricManagementController::class, 'indexBatches'])
            ->whereNumber('device')->name('api.v1.biometric.batches.index');
        Route::get('/biometric/ingestion-batches/{batch}', [BiometricManagementController::class, 'showBatch'])
            ->whereNumber('batch')->name('api.v1.biometric.batches.show');

        Route::prefix('/me/mfa')->name('api.v1.me.mfa.')->middleware('throttle:mfa-sensitive')->group(function (): void {
            Route::get('/', [MfaController::class, 'status'])->name('status');
            Route::post('/enrollment', [MfaController::class, 'enroll'])->name('enroll');
            Route::post('/enrollment/confirm', [MfaController::class, 'confirm'])->name('confirm');
            Route::post('/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
            Route::delete('/', [MfaController::class, 'disable'])->name('disable');
        });

        Route::get('/employee-invitations', [EmployeeInvitationController::class, 'index'])
            ->name('api.v1.employee-invitations.index');
        Route::post('/employee-invitations', [EmployeeInvitationController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.employee-invitations.store')->name('api.v1.employee-invitations.store');
        Route::post('/employee-invitations/{invitation}/cancel', [EmployeeInvitationController::class, 'cancel'])
            ->middleware('throttle:10,1,api.v1.employee-invitations.cancel')->whereNumber('invitation')->name('api.v1.employee-invitations.cancel');
        Route::post('/employee-invitations/{invitation}/reissue', [EmployeeInvitationController::class, 'reissue'])
            ->middleware('throttle:10,1,api.v1.employee-invitations.reissue')->whereNumber('invitation')->name('api.v1.employee-invitations.reissue');

        Route::get('/shifts', [ShiftScheduleController::class, 'indexShifts'])->name('api.v1.shifts.index');
        Route::post('/shifts', [ShiftScheduleController::class, 'storeShift'])->middleware('throttle:30,1,api.v1.shifts.store')->name('api.v1.shifts.store');
        Route::get('/shifts/{shift}', [ShiftScheduleController::class, 'showShift'])->whereNumber('shift')->name('api.v1.shifts.show');
        Route::patch('/shifts/{shift}', [ShiftScheduleController::class, 'updateShift'])->whereNumber('shift')->middleware('throttle:30,1,api.v1.shifts.update')->name('api.v1.shifts.update');
        Route::post('/shifts/{shift}/publish', [ShiftScheduleController::class, 'publishShift'])->whereNumber('shift')->middleware('throttle:20,1,api.v1.shifts.publish')->name('api.v1.shifts.publish');
        Route::post('/shifts/{shift}/archive', [ShiftScheduleController::class, 'archiveShift'])->whereNumber('shift')->middleware('throttle:20,1,api.v1.shifts.archive')->name('api.v1.shifts.archive');

        Route::get('/work-schedules', [ShiftScheduleController::class, 'indexSchedules'])->name('api.v1.work-schedules.index');
        Route::post('/work-schedules', [ShiftScheduleController::class, 'storeSchedule'])->middleware('throttle:30,1,api.v1.work-schedules.store')->name('api.v1.work-schedules.store');
        Route::get('/work-schedules/{schedule}', [ShiftScheduleController::class, 'showSchedule'])->whereNumber('schedule')->name('api.v1.work-schedules.show');
        Route::patch('/work-schedules/{schedule}', [ShiftScheduleController::class, 'updateSchedule'])->whereNumber('schedule')->middleware('throttle:30,1,api.v1.work-schedules.update')->name('api.v1.work-schedules.update');
        Route::put('/work-schedules/{schedule}/days/{dayOfWeek}', [ShiftScheduleController::class, 'setScheduleDay'])->whereNumber('schedule')->whereNumber('dayOfWeek')->middleware('throttle:30,1,api.v1.work-schedules.days.update')->name('api.v1.work-schedules.days.update');
        Route::post('/work-schedules/{schedule}/publish', [ShiftScheduleController::class, 'publishSchedule'])->whereNumber('schedule')->middleware('throttle:20,1,api.v1.work-schedules.publish')->name('api.v1.work-schedules.publish');
        Route::post('/work-schedules/{schedule}/archive', [ShiftScheduleController::class, 'archiveSchedule'])->whereNumber('schedule')->middleware('throttle:20,1,api.v1.work-schedules.archive')->name('api.v1.work-schedules.archive');

        Route::post('/shift-assignments/bulk', [ShiftScheduleController::class, 'storeBulkAssignments'])->middleware('throttle:10,1,api.v1.shift-assignments.bulk')->name('api.v1.shift-assignments.bulk');
        Route::get('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'assignmentHistory'])->whereNumber('employee')->name('api.v1.employees.shift-assignments.index');
        Route::post('/employees/{employee}/shift-assignments', [ShiftScheduleController::class, 'storeAssignment'])->whereNumber('employee')->middleware('throttle:20,1,api.v1.employees.shift-assignments.store')->name('api.v1.employees.shift-assignments.store');
        Route::get('/employees/{employee}/resolved-schedule', [ShiftScheduleController::class, 'resolveEmployeeSchedule'])->whereNumber('employee')->name('api.v1.employees.resolved-schedule');
        Route::post('/shift-assignments/{assignment}/cancel', [ShiftScheduleController::class, 'cancelAssignment'])->whereNumber('assignment')->middleware('throttle:20,1,api.v1.shift-assignments.cancel')->name('api.v1.shift-assignments.cancel');
        Route::post('/shift-assignments/{assignment}/replace', [ShiftScheduleController::class, 'replaceAssignment'])->whereNumber('assignment')->middleware('throttle:20,1,api.v1.shift-assignments.replace')->name('api.v1.shift-assignments.replace');

        Route::get('/wfh-requests', [EmployeeWfhRequestController::class, 'index'])
            ->middleware('permission:wfh.requests.manage-own')->name('api.v1.wfh-requests.index');
        Route::post('/wfh-requests', [EmployeeWfhRequestController::class, 'store'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1,api.v1.wfh-requests.store'])->name('api.v1.wfh-requests.store');
        Route::get('/reporting/wfh-requests', [EmployeeWfhRequestController::class, 'reportingIndex'])
            ->middleware('permission:wfh.requests.decide|wfh.requests.decide.all')->name('api.v1.wfh-requests.reporting-index');
        Route::post('/wfh-requests/{wfhRequest}/approve', [EmployeeWfhRequestController::class, 'approve'])
            ->middleware(['permission:wfh.requests.decide|wfh.requests.decide.all', 'throttle:20,1,api.v1.wfh-requests.approve'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.approve');
        Route::post('/wfh-requests/{wfhRequest}/reject', [EmployeeWfhRequestController::class, 'reject'])
            ->middleware(['permission:wfh.requests.decide|wfh.requests.decide.all', 'throttle:20,1,api.v1.wfh-requests.reject'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.reject');
        Route::post('/wfh-requests/{wfhRequest}/cancel', [EmployeeWfhRequestController::class, 'cancel'])
            ->middleware(['permission:wfh.requests.manage-own', 'throttle:10,1,api.v1.wfh-requests.cancel'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.cancel');
        Route::post('/wfh-requests/{wfhRequest}/revoke', [EmployeeWfhRequestController::class, 'revoke'])
            ->middleware(['permission:wfh.requests.decide|wfh.requests.decide.all', 'throttle:20,1,api.v1.wfh-requests.revoke'])->whereNumber('wfhRequest')->name('api.v1.wfh-requests.revoke');

        Route::get('/tcr/daily/{workDate}', [TcrController::class, 'show'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('api.v1.tcr.daily.show');
        Route::put('/tcr/daily/{workDate}', [TcrController::class, 'save'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->middleware('throttle:30,1,api.v1.tcr.daily.save')->name('api.v1.tcr.daily.save');
        Route::post('/tcr/daily/{workDate}/prepare', [TcrController::class, 'prepare'])
            ->where('workDate', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->middleware('throttle:10,1,api.v1.tcr.daily.prepare')->name('api.v1.tcr.daily.prepare');
        Route::get('/tcr/history', [TcrController::class, 'history'])->name('api.v1.tcr.history');
        Route::post('/tcr/reports/{report}/submit', [TcrController::class, 'submit'])
            ->whereNumber('report')->middleware('throttle:10,1,api.v1.tcr.reports.submit')->name('api.v1.tcr.reports.submit');
        Route::post('/tcr/reports/{report}/revisions', [TcrController::class, 'revise'])
            ->whereNumber('report')->middleware('throttle:10,1,api.v1.tcr.reports.revisions.store')->name('api.v1.tcr.reports.revisions.store');

        // === TCR monthly flow (worker A, 2026-12-14) — one block ===
        Route::get('/tcr/monthly/review', [TcrMonthlyController::class, 'reviewIndex'])
            ->name('api.v1.tcr.monthly.review.index');
        Route::get('/tcr/monthly/review/{employeeId}/{month}', [TcrMonthlyController::class, 'reviewShow'])
            ->whereNumber('employeeId')->where('month', '[0-9]{4}-[0-9]{2}')
            ->name('api.v1.tcr.monthly.review.show');
        Route::get('/tcr/monthly/{month}', [TcrMonthlyController::class, 'show'])
            ->where('month', '[0-9]{4}-[0-9]{2}')->name('api.v1.tcr.monthly.show');
        Route::post('/tcr/monthly/{month}/submit', [TcrMonthlyController::class, 'submit'])
            ->where('month', '[0-9]{4}-[0-9]{2}')
            ->middleware('throttle:10,1,api.v1.tcr.monthly.submit')->name('api.v1.tcr.monthly.submit');
        Route::get('/tcr/monthly/{month}/export', [TcrMonthlyController::class, 'export'])
            ->where('month', '[0-9]{4}-[0-9]{2}')
            ->middleware('throttle:20,1,api.v1.tcr.monthly.export')->name('api.v1.tcr.monthly.export');
        Route::post('/tcr/monthly/{month}/correction-requests', [TcrMonthlyController::class, 'storeCorrection'])
            ->where('month', '[0-9]{4}-[0-9]{2}')
            ->middleware('throttle:10,1,api.v1.tcr.monthly.corrections.store')->name('api.v1.tcr.monthly.corrections.store');
        Route::get('/tcr/monthly/{month}/correction-requests', [TcrMonthlyController::class, 'correctionIndex'])
            ->where('month', '[0-9]{4}-[0-9]{2}')->name('api.v1.tcr.monthly.corrections.index');
        // Reviewer queue (gap-fix 2026-12-14): pending corrections the
        // actor can decide. Literal segment; {month} above is regex-
        // constrained to yyyy-mm so this can never be captured as a month.
        Route::get('/tcr/monthly/correction-requests', [TcrMonthlyController::class, 'pendingCorrections'])
            ->middleware('throttle:60,1,api.v1.tcr.monthly.corrections.pending')
            ->name('api.v1.tcr.monthly.corrections.pending');
        Route::post('/tcr/monthly/correction-requests/{id}/approve', [TcrMonthlyController::class, 'approveCorrection'])
            ->whereNumber('id')->middleware('throttle:20,1,api.v1.tcr.monthly.corrections.approve')
            ->name('api.v1.tcr.monthly.corrections.approve');
        Route::post('/tcr/monthly/correction-requests/{id}/reject', [TcrMonthlyController::class, 'rejectCorrection'])
            ->whereNumber('id')->middleware('throttle:20,1,api.v1.tcr.monthly.corrections.reject')
            ->name('api.v1.tcr.monthly.corrections.reject');
        // === end TCR monthly flow ===

        Route::get('/leave/types', [LeaveManagementController::class, 'types'])->name('api.v1.leave.types.index');
        Route::get('/leave/applications', [LeaveManagementController::class, 'applications'])->name('api.v1.leave.applications.index');
        Route::post('/leave/applications', [LeaveManagementController::class, 'apply'])
            ->middleware('throttle:10,1,api.v1.leave.applications.store')->name('api.v1.leave.applications.store');
        Route::get('/leave/applications/{application}', [LeaveManagementController::class, 'showApplication'])
            ->whereNumber('application')->name('api.v1.leave.applications.show');
        Route::patch('/leave/applications/{application}', [LeaveManagementController::class, 'updateApplication'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.update')->name('api.v1.leave.applications.update');
        Route::post('/leave/applications/{application}/cancel', [LeaveManagementController::class, 'cancelApplication'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.cancel')->name('api.v1.leave.applications.cancel');
        Route::post('/leave/applications/{application}/clarification-response', [LeaveManagementController::class, 'respondToClarification'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.respond')->name('api.v1.leave.applications.respond');
        Route::post('/leave/applications/{application}/approve', [LeaveManagementController::class, 'approveApplication'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.approve')->name('api.v1.leave.applications.approve');
        Route::post('/leave/applications/{application}/reject', [LeaveManagementController::class, 'rejectApplication'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.reject')->name('api.v1.leave.applications.reject');
        Route::post('/leave/applications/{application}/request-modification', [LeaveManagementController::class, 'requestModification'])
            ->whereNumber('application')->middleware('throttle:10,1,api.v1.leave.applications.request-modification')->name('api.v1.leave.applications.request-modification');
        Route::post('/leave/types', [LeaveManagementController::class, 'storeType'])
            ->middleware('throttle:20,1,api.v1.leave.types.store')->name('api.v1.leave.types.store');
        Route::get('/leave/policies', [LeaveManagementController::class, 'policies'])->name('api.v1.leave.policies.index');
        Route::post('/leave/policies', [LeaveManagementController::class, 'storePolicy'])
            ->middleware('throttle:10,1,api.v1.leave.policies.store')->name('api.v1.leave.policies.store');
        Route::post('/leave/policies/{policy}/activate', [LeaveManagementController::class, 'activatePolicy'])
            ->whereNumber('policy')->middleware('throttle:10,1,api.v1.leave.policies.activate')->name('api.v1.leave.policies.activate');
        Route::post('/leave/policies/import', [LeaveManagementController::class, 'importPolicy'])
            ->middleware('throttle:10,1,api.v1.leave.policies.import')->name('api.v1.leave.policies.import');
        Route::get('/leave/balances', [LeaveManagementController::class, 'balances'])->name('api.v1.leave.balances.index');
        Route::post('/leave/balances/opening-adjustments', [LeaveManagementController::class, 'adjustOpeningBalance'])
            ->middleware('throttle:10,1,api.v1.leave.balances.opening-adjustments')->name('api.v1.leave.balances.opening-adjustments');

        Route::get('/meetings', [MeetingController::class, 'index'])->name('api.v1.meetings.index');
        Route::post('/meetings', [MeetingController::class, 'store'])
            ->middleware('throttle:20,1,api.v1.meetings.store')->name('api.v1.meetings.store');
        Route::get('/meetings/{meeting}', [MeetingController::class, 'show'])
            ->whereNumber('meeting')->name('api.v1.meetings.show');
        Route::patch('/meetings/{meeting}', [MeetingController::class, 'update'])
            ->whereNumber('meeting')->middleware('throttle:20,1,api.v1.meetings.update')->name('api.v1.meetings.update');
        Route::post('/meetings/{meeting}/cancel', [MeetingController::class, 'cancel'])
            ->whereNumber('meeting')->middleware('throttle:10,1,api.v1.meetings.cancel')->name('api.v1.meetings.cancel');

        Route::get('/calendar', [CalendarController::class, 'index'])->name('api.v1.calendar.index');
        Route::post('/calendar/custom-events', [CalendarController::class, 'storeCustomEvent'])
            ->middleware('throttle:10,1,api.v1.calendar.custom-events.store')->name('api.v1.calendar.custom-events.store');

        Route::get('/performance/kpi-templates', [PerformanceManagementController::class, 'templates'])->name('api.v1.performance.kpi-templates.index');
        Route::post('/performance/kpi-templates', [PerformanceManagementController::class, 'storeTemplate'])
            ->middleware('throttle:10,1,api.v1.performance.kpi-templates.store')->name('api.v1.performance.kpi-templates.store');
        Route::post('/performance/kpi-templates/{template}/activate', [PerformanceManagementController::class, 'activateTemplate'])
            ->whereNumber('template')->middleware('throttle:10,1,api.v1.performance.kpi-templates.activate')->name('api.v1.performance.kpi-templates.activate');
        Route::get('/performance/cycles', [PerformanceManagementController::class, 'cycles'])->name('api.v1.performance.cycles.index');
        Route::post('/performance/cycles', [PerformanceManagementController::class, 'storeCycle'])
            ->middleware('throttle:10,1,api.v1.performance.cycles.store')->name('api.v1.performance.cycles.store');
        Route::post('/performance/cycles/{cycle}/open', [PerformanceManagementController::class, 'openCycle'])
            ->whereNumber('cycle')->middleware('throttle:10,1,api.v1.performance.cycles.open')->name('api.v1.performance.cycles.open');
        Route::get('/performance/cycles/{cycle}/kpis', [PerformanceManagementController::class, 'records'])
            ->whereNumber('cycle')->name('api.v1.performance.cycles.kpis.index');
        Route::post('/performance/kpis', [PerformanceManagementController::class, 'assignKpi'])
            ->middleware('throttle:20,1,api.v1.performance.kpis.store')->name('api.v1.performance.kpis.store');
        Route::put('/performance/kpis/{record}/actual', [PerformanceManagementController::class, 'submitActual'])
            ->whereNumber('record')->middleware('throttle:20,1,api.v1.performance.kpis.actual.update')->name('api.v1.performance.kpis.actual.update');
        Route::post('/performance/cycles/{cycle}/submit', [PerformanceManagementController::class, 'submitCycle'])
            ->whereNumber('cycle')->middleware('throttle:10,1,api.v1.performance.cycles.submit')->name('api.v1.performance.cycles.submit');
        Route::post('/performance/kpis/{record}/review', [PerformanceManagementController::class, 'reviewKpi'])
            ->whereNumber('record')->middleware('throttle:10,1,api.v1.performance.kpis.review')->name('api.v1.performance.kpis.review');

        Route::get('/performance/records', [PerformanceRecordController::class, 'index'])->name('api.v1.performance.records.index');
        Route::post('/performance/records', [PerformanceRecordController::class, 'issue'])
            ->middleware('throttle:10,1,api.v1.performance.records.store')->name('api.v1.performance.records.store');
        Route::post('/performance/records/{record}/acknowledge', [PerformanceRecordController::class, 'acknowledge'])
            ->whereNumber('record')->middleware('throttle:10,1,api.v1.performance.records.acknowledge')->name('api.v1.performance.records.acknowledge');
        Route::post('/performance/records/{record}/transition', [PerformanceRecordController::class, 'transition'])
            ->whereNumber('record')->middleware('throttle:10,1,api.v1.performance.records.transition')->name('api.v1.performance.records.transition');

        Route::get('/salary/history', [CompensationController::class, 'salaryHistory'])->name('api.v1.salary.history');
        Route::post('/salary/records', [CompensationController::class, 'createSalaryDraft'])
            ->middleware('throttle:10,1,api.v1.salary.records.store')->name('api.v1.salary.records.store');
        Route::post('/salary/records/{record}/activate', [CompensationController::class, 'activateSalary'])
            ->whereNumber('record')->middleware('throttle:10,1,api.v1.salary.records.activate')->name('api.v1.salary.records.activate');
        Route::get('/incentives/mine', [CompensationController::class, 'ownIncentives'])->name('api.v1.incentives.mine');
        Route::post('/incentives', [CompensationController::class, 'requestIncentive'])
            ->middleware('throttle:10,1,api.v1.incentives.store')->name('api.v1.incentives.store');

        Route::get('/employees/{employee}/salary-documents', [SalaryDocumentController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.salary-documents.index');
        Route::post('/employees/{employee}/salary-slips', [SalaryDocumentController::class, 'uploadSlip'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employees.salary-slips.store')->name('api.v1.employees.salary-slips.store');
        Route::post('/employees/{employee}/form16-documents', [SalaryDocumentController::class, 'uploadForm16'])
            ->whereNumber('employee')->middleware('throttle:10,1,api.v1.employees.form16-documents.store')->name('api.v1.employees.form16-documents.store');
        Route::get('/employees/{employee}/salary-documents/{kind}/{document}/download', [SalaryDocumentController::class, 'download'])
            ->whereNumber(['employee', 'document'])->name('api.v1.employees.salary-documents.download');

        Route::get('/assets', [AssetController::class, 'index'])->name('api.v1.assets.index');
        Route::post('/assets', [AssetController::class, 'store'])->middleware('throttle:20,1,api.v1.assets.store')->name('api.v1.assets.store');
        Route::post('/assets/{asset}/issue', [AssetController::class, 'issue'])
            ->whereNumber('asset')->middleware('throttle:20,1,api.v1.assets.issue')->name('api.v1.assets.issue');
        Route::get('/assets/{asset}/documents', [AssetController::class, 'documents'])
            ->whereNumber('asset')->name('api.v1.assets.documents.index');
        Route::post('/assets/{asset}/documents', [AssetController::class, 'uploadDocument'])
            ->whereNumber('asset')->middleware('throttle:20,1,api.v1.assets.documents.store')->name('api.v1.assets.documents.store');
        Route::get('/assets/{asset}/documents/{document}/download', [AssetController::class, 'downloadDocument'])
            ->whereNumber(['asset', 'document'])->name('api.v1.assets.documents.download');
        Route::post('/asset-assignments/{assignment}/transfer', [AssetController::class, 'transfer'])
            ->whereNumber('assignment')->middleware('throttle:20,1,api.v1.asset-assignments.transfer')->name('api.v1.asset-assignments.transfer');
        Route::post('/asset-assignments/{assignment}/return', [AssetController::class, 'return'])
            ->whereNumber('assignment')->middleware('throttle:20,1,api.v1.asset-assignments.return')->name('api.v1.asset-assignments.return');

        Route::get('/employees/{employee}/exits', [EmployeeExitController::class, 'index'])
            ->whereNumber('employee')->name('api.v1.employees.exits.index');
        Route::post('/employee-exits', [EmployeeExitController::class, 'start'])
            ->middleware('throttle:10,1,api.v1.employee-exits.store')->name('api.v1.employee-exits.store');
        Route::post('/employee-exits/{exit}/complete', [EmployeeExitController::class, 'complete'])
            ->whereNumber('exit')->middleware('throttle:10,1,api.v1.employee-exits.complete')->name('api.v1.employee-exits.complete');

        Route::get('/employee-directory', [EmployeeDirectoryController::class, 'index'])
            ->name('api.v1.employee-directory.index');
        Route::post('/employee-imports/preview', [EmployeeImportController::class, 'preview'])
            ->middleware('throttle:5,1,api.v1.employee-imports.preview')->name('api.v1.employee-imports.preview');
        Route::post('/employee-imports/{batch}/confirm', [EmployeeImportController::class, 'confirm'])
            ->whereNumber('batch')->middleware('throttle:5,1,api.v1.employee-imports.confirm')->name('api.v1.employee-imports.confirm');
        Route::get('/employee-imports/{batch}', [EmployeeImportController::class, 'show'])
            ->whereNumber('batch')->name('api.v1.employee-imports.show');

        Route::get('/notices', [NoticeController::class, 'index'])->name('api.v1.notices.index');
        Route::get('/hr/notices', [NoticeController::class, 'manageIndex'])->name('api.v1.hr.notices.index');
        Route::post('/notices', [NoticeController::class, 'store'])
            ->middleware('throttle:10,1,api.v1.notices.store')->name('api.v1.notices.store');
        Route::post('/notices/{notice}/publish', [NoticeController::class, 'publish'])
            ->whereNumber('notice')->middleware('throttle:10,1,api.v1.notices.publish')->name('api.v1.notices.publish');
        Route::post('/notices/{notice}/withdraw', [NoticeController::class, 'withdraw'])
            ->whereNumber('notice')->middleware('throttle:10,1,api.v1.notices.withdraw')->name('api.v1.notices.withdraw');
        Route::post('/notices/{notice}/read', [NoticeController::class, 'markRead'])
            ->whereNumber('notice')->middleware('throttle:30,1,api.v1.notices.read')->name('api.v1.notices.read');

        Route::get('/hr/holidays', [HolidayManagementController::class, 'index'])->name('api.v1.hr.holidays.index');
        Route::post('/hr/holidays', [HolidayManagementController::class, 'store'])
            ->middleware('throttle:20,1,api.v1.hr.holidays.store')->name('api.v1.hr.holidays.store');
        Route::post('/hr/holidays/import', [HolidayManagementController::class, 'import'])
            ->middleware('throttle:10,1,api.v1.hr.holidays.import')->name('api.v1.hr.holidays.import');
        Route::post('/hr/holidays/import/preview', [HolidayManagementController::class, 'importPreview'])
            ->middleware('throttle:10,1,api.v1.hr.holidays.import.preview')->name('api.v1.hr.holidays.import.preview');
        Route::patch('/hr/holidays/{holiday}', [HolidayManagementController::class, 'update'])
            ->whereNumber('holiday')->middleware('throttle:20,1,api.v1.hr.holidays.update')->name('api.v1.hr.holidays.update');
        Route::post('/hr/holidays/{holiday}/cancel', [HolidayManagementController::class, 'cancel'])
            ->whereNumber('holiday')->middleware('throttle:10,1,api.v1.hr.holidays.cancel')->name('api.v1.hr.holidays.cancel');

        foreach (['departments', 'designations', 'offices', 'teams'] as $resource) {
            Route::get('/organization/'.$resource, [OrganizationCatalogController::class, 'index'])
                ->defaults('resource', $resource)->name('api.v1.organization.'.$resource.'.index');
            Route::post('/organization/'.$resource, [OrganizationCatalogController::class, 'store'])
                ->defaults('resource', $resource)->middleware('throttle:30,1,api.v1.organization.catalog.store')->name('api.v1.organization.'.$resource.'.store');
            Route::patch('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'update'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:30,1,api.v1.organization.catalog.update')->name('api.v1.organization.'.$resource.'.update');
            Route::delete('/organization/'.$resource.'/{id}', [OrganizationCatalogController::class, 'archive'])
                ->defaults('resource', $resource)->whereNumber('id')->middleware('throttle:10,1,api.v1.organization.catalog.archive')->name('api.v1.organization.'.$resource.'.archive');
        }

        Route::get('/organization/teams/{team}/members', [OrganizationStructureController::class, 'teamMembers'])
            ->whereNumber('team')->name('api.v1.organization.teams.members');
        Route::post('/organization/teams/{team}/members', [OrganizationStructureController::class, 'assignTeamMember'])
            ->whereNumber('team')->middleware('throttle:30,1,api.v1.organization.teams.members.assign')->name('api.v1.organization.teams.members.assign');
        Route::get('/organization/teams/{team}/leader', [OrganizationStructureController::class, 'currentTeamLeader'])
            ->whereNumber('team')->name('api.v1.organization.teams.leader');
        Route::get('/organization/teams/{team}/leadership-history', [OrganizationStructureController::class, 'teamLeadershipHistory'])
            ->whereNumber('team')->name('api.v1.organization.teams.leadership-history');
        Route::post('/organization/teams/{team}/leader-assignments', [OrganizationStructureController::class, 'assignTeamLeader'])
            ->whereNumber('team')->middleware('throttle:20,1,api.v1.organization.teams.leader-assignments.store')->name('api.v1.organization.teams.leader-assignments.store');
        Route::post('/organization/teams/{team}/leader-assignments/{assignment}/remove', [OrganizationStructureController::class, 'removeTeamLeader'])
            ->whereNumber('team')->whereNumber('assignment')->middleware('throttle:20,1,api.v1.organization.teams.leader-assignments.remove')
            ->name('api.v1.organization.teams.leader-assignments.remove');
        Route::post('/organization/employees/{employee}/team-transfers', [OrganizationStructureController::class, 'transferTeamMember'])
            ->whereNumber('employee')->middleware('throttle:20,1,api.v1.organization.employees.team-transfer')->name('api.v1.organization.employees.team-transfer');
        Route::get('/organization/employees/{employee}/team-history', [OrganizationStructureController::class, 'teamHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.team-history');
        Route::post('/organization/reporting-relationships', [OrganizationStructureController::class, 'assignReportingRelationship'])
            ->middleware('throttle:20,1,api.v1.organization.reporting-relationships.store')->name('api.v1.organization.reporting-relationships.store');
        Route::get('/organization/employees/{employee}/reporting-history', [OrganizationStructureController::class, 'reportingHistory'])
            ->whereNumber('employee')->name('api.v1.organization.employees.reporting-history');
        Route::get('/organization/chart', [OrganizationStructureController::class, 'organizationChart'])
            ->name('api.v1.organization.chart');

        Route::get('/projects', [ProjectCatalogController::class, 'index'])->middleware('throttle:60,1,api.v1.projects.index')->name('api.v1.projects.index');
        Route::post('/projects', [ProjectCatalogController::class, 'store'])->middleware('throttle:20,1,api.v1.projects.store')->name('api.v1.projects.store');
        Route::get('/projects/{project}', [ProjectCatalogController::class, 'show'])->whereNumber('project')->middleware('throttle:60,1,api.v1.projects.show')->name('api.v1.projects.show');
        Route::patch('/projects/{project}', [ProjectCatalogController::class, 'update'])->whereNumber('project')
            ->middleware('throttle:30,1,api.v1.projects.update')->name('api.v1.projects.update');
        Route::post('/projects/{project}/status', [ProjectCatalogController::class, 'transition'])->whereNumber('project')
            ->middleware('throttle:20,1,api.v1.projects.status')->name('api.v1.projects.status');
        Route::post('/projects/{project}/archive', [ProjectCatalogController::class, 'archive'])->whereNumber('project')
            ->middleware('throttle:10,1,api.v1.projects.archive')->name('api.v1.projects.archive');
        Route::get('/projects/{project}/history', [ProjectCatalogController::class, 'history'])->whereNumber('project')
            ->name('api.v1.projects.history');
        Route::get('/projects/{project}/members', [ProjectMembershipController::class, 'index'])->whereNumber('project')
            ->name('api.v1.projects.members.index');
        Route::get('/projects/{project}/eligible-employees', [ProjectMembershipController::class, 'eligible'])
            ->whereNumber('project')->name('api.v1.projects.eligible-employees.index');
        Route::post('/projects/{project}/members', [ProjectMembershipController::class, 'store'])->whereNumber('project')
            ->middleware('throttle:20,1,api.v1.projects.members.store')->name('api.v1.projects.members.store');
        Route::post('/projects/{project}/members/{membership}/reassign', [ProjectMembershipController::class, 'reassign'])
            ->whereNumber(['project', 'membership'])->middleware('throttle:20,1,api.v1.projects.members.reassign')->name('api.v1.projects.members.reassign');
        Route::post('/projects/{project}/members/{membership}/end', [ProjectMembershipController::class, 'end'])
            ->whereNumber(['project', 'membership'])->middleware('throttle:20,1,api.v1.projects.members.end')->name('api.v1.projects.members.end');
        Route::get('/projects/{project}/milestones', [ProjectWorkController::class, 'milestones'])->whereNumber('project')
            ->name('api.v1.projects.milestones.index');
        Route::post('/projects/{project}/milestones', [ProjectWorkController::class, 'addMilestone'])->whereNumber('project')
            ->middleware('throttle:20,1,api.v1.projects.milestones.store')->name('api.v1.projects.milestones.store');
        Route::post('/projects/{project}/milestones/{milestone}/status', [ProjectWorkController::class, 'milestoneStatus'])
            ->whereNumber(['project', 'milestone'])->middleware('throttle:20,1,api.v1.projects.milestones.status')->name('api.v1.projects.milestones.status');
        Route::get('/projects/{project}/deliverables', [ProjectWorkController::class, 'deliverables'])->whereNumber('project')
            ->name('api.v1.projects.deliverables.index');
        Route::post('/projects/{project}/deliverables', [ProjectWorkController::class, 'addDeliverable'])->whereNumber('project')
            ->middleware('throttle:20,1,api.v1.projects.deliverables.store')->name('api.v1.projects.deliverables.store');
        Route::post('/projects/{project}/deliverables/{deliverable}/status', [ProjectWorkController::class, 'deliverableStatus'])
            ->whereNumber(['project', 'deliverable'])->middleware('throttle:20,1,api.v1.projects.deliverables.status')->name('api.v1.projects.deliverables.status');
        Route::get('/projects/{project}/kpis', [ProjectWorkController::class, 'kpis'])->whereNumber('project')
            ->name('api.v1.projects.kpis.index');
        Route::post('/projects/{project}/kpis', [ProjectWorkController::class, 'addKpi'])->whereNumber('project')
            ->middleware('throttle:20,1,api.v1.projects.kpis.store')->name('api.v1.projects.kpis.store');
        Route::patch('/projects/{project}/kpis/{kpi}', [ProjectWorkController::class, 'updateKpi'])
            ->whereNumber(['project', 'kpi'])->middleware('throttle:20,1,api.v1.projects.kpis.update')->name('api.v1.projects.kpis.update');
        Route::get('/projects/{project}/tasks', [ProjectWorkController::class, 'tasks'])->whereNumber('project')
            ->middleware('throttle:60,1,api.v1.projects.tasks.index')->name('api.v1.projects.tasks.index');
        Route::post('/projects/{project}/tasks', [ProjectWorkController::class, 'addTask'])->whereNumber('project')
            ->middleware('throttle:30,1,api.v1.projects.tasks.store')->name('api.v1.projects.tasks.store');
        Route::patch('/projects/{project}/tasks/{task}', [ProjectWorkController::class, 'updateTask'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1,api.v1.projects.tasks.update')->name('api.v1.projects.tasks.update');
        Route::get('/projects/{project}/tasks/{task}', [ProjectWorkController::class, 'task'])->whereNumber(['project', 'task'])
            ->name('api.v1.projects.tasks.show');
        Route::post('/projects/{project}/tasks/{task}/status', [ProjectWorkController::class, 'status'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1,api.v1.projects.tasks.status')->name('api.v1.projects.tasks.status');
        Route::patch('/projects/{project}/tasks/{task}/progress', [ProjectWorkController::class, 'progress'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1,api.v1.projects.tasks.progress')->name('api.v1.projects.tasks.progress');
        Route::post('/projects/{project}/tasks/{task}/reassign', [ProjectWorkController::class, 'reassign'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.reassign')->name('api.v1.projects.tasks.reassign');
        Route::get('/projects/{project}/tasks/{task}/history', [ProjectWorkController::class, 'history'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.history');
        Route::get('/projects/{project}/tasks/{task}/assignments', [ProjectWorkController::class, 'assignmentHistory'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.assignments.index');
        Route::get('/projects/{project}/tasks/{task}/comments', [ProjectWorkController::class, 'comments'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.comments.index');
        Route::post('/projects/{project}/tasks/{task}/comments', [ProjectWorkController::class, 'addComment'])
            ->whereNumber(['project', 'task'])->middleware('throttle:30,1,api.v1.projects.tasks.comments.store')->name('api.v1.projects.tasks.comments.store');
        Route::get('/projects/{project}/tasks/{task}/attachments', [ProjectWorkController::class, 'attachments'])
            ->whereNumber(['project', 'task'])->name('api.v1.projects.tasks.attachments.index');
        Route::post('/projects/{project}/tasks/{task}/attachments', [ProjectWorkController::class, 'uploadAttachment'])
            ->whereNumber(['project', 'task'])->middleware('throttle:10,1,api.v1.projects.tasks.attachments.store')->name('api.v1.projects.tasks.attachments.store');
        Route::get('/projects/{project}/tasks/{task}/attachments/{attachment}/download', [ProjectWorkController::class, 'downloadAttachment'])
            ->whereNumber(['project', 'task', 'attachment'])->middleware('throttle:30,1,api.v1.projects.tasks.attachments.download')
            ->name('api.v1.projects.tasks.attachments.download');
        Route::get('/project-dashboard/employee', [ProjectDashboardController::class, 'employee'])
            ->middleware('throttle:60,1,api.v1.project-dashboard.employee')->name('api.v1.project-dashboard.employee');
        Route::get('/project-dashboard/team', [ProjectDashboardController::class, 'team'])
            ->name('api.v1.project-dashboard.team');

        // Minimal colleague picker (gap-fix 2026-12-14): any active
        // employee, picker fields only — the full directory stays
        // HR/Admin (employees.directory.view).
        Route::get('/colleagues/search', [ColleagueSearchController::class, 'search'])
            ->middleware('throttle:60,1,api.v1.colleagues.search')->name('api.v1.colleagues.search');

        // --- BEGIN work tasks + deadline extension (2026-12-14, worker B) ---
        // Anyone can assign to anyone; decline/visibility/extension
        // routing are hierarchy-driven in WorkTaskService. Literal
        // segments (extension-requests, for-date) are registered
        // before {task} so they are never captured as a task id.
        Route::post('/work-tasks', [WorkTaskController::class, 'store'])
            ->middleware('throttle:30,1,api.v1.work-tasks.store')->name('api.v1.work-tasks.store');
        Route::get('/work-tasks', [WorkTaskController::class, 'index'])
            ->middleware('throttle:60,1,api.v1.work-tasks.index')->name('api.v1.work-tasks.index');
        Route::get('/work-tasks/extension-requests', [WorkTaskController::class, 'extensionInbox'])
            ->middleware('throttle:60,1,api.v1.work-tasks.extension-requests.index')->name('api.v1.work-tasks.extension-requests.index');
        Route::post('/work-tasks/extension-requests/{extension}/forward', [WorkTaskController::class, 'forwardExtension'])
            ->whereNumber('extension')->middleware('throttle:30,1,api.v1.work-tasks.extension-requests.forward')->name('api.v1.work-tasks.extension-requests.forward');
        Route::post('/work-tasks/extension-requests/{extension}/approve', [WorkTaskController::class, 'approveExtension'])
            ->whereNumber('extension')->middleware('throttle:30,1,api.v1.work-tasks.extension-requests.approve')->name('api.v1.work-tasks.extension-requests.approve');
        Route::post('/work-tasks/extension-requests/{extension}/reject', [WorkTaskController::class, 'rejectExtension'])
            ->whereNumber('extension')->middleware('throttle:30,1,api.v1.work-tasks.extension-requests.reject')->name('api.v1.work-tasks.extension-requests.reject');
        Route::get('/work-tasks/for-date/{date}', [WorkTaskController::class, 'forDate'])
            ->where('date', '\d{4}-\d{2}-\d{2}')->middleware('throttle:60,1,api.v1.work-tasks.for-date')->name('api.v1.work-tasks.for-date');
        Route::get('/work-tasks/{task}', [WorkTaskController::class, 'show'])->whereNumber('task')
            ->middleware('throttle:60,1,api.v1.work-tasks.show')->name('api.v1.work-tasks.show');
        Route::patch('/work-tasks/{task}', [WorkTaskController::class, 'update'])->whereNumber('task')
            ->middleware('throttle:30,1,api.v1.work-tasks.update')->name('api.v1.work-tasks.update');
        Route::patch('/work-tasks/{task}/details', [WorkTaskController::class, 'updateDetails'])->whereNumber('task')
            ->middleware('throttle:30,1,api.v1.work-tasks.details.update')->name('api.v1.work-tasks.details.update');
        Route::delete('/work-tasks/{task}', [WorkTaskController::class, 'destroy'])->whereNumber('task')
            ->middleware('throttle:20,1,api.v1.work-tasks.destroy')->name('api.v1.work-tasks.destroy');
        Route::post('/work-tasks/{task}/decline', [WorkTaskController::class, 'decline'])->whereNumber('task')
            ->middleware('throttle:20,1,api.v1.work-tasks.decline')->name('api.v1.work-tasks.decline');
        Route::post('/work-tasks/{task}/comments', [WorkTaskController::class, 'addComment'])->whereNumber('task')
            ->middleware('throttle:30,1,api.v1.work-tasks.comments.store')->name('api.v1.work-tasks.comments.store');
        Route::post('/work-tasks/{task}/extension-requests', [WorkTaskController::class, 'requestExtension'])->whereNumber('task')
            ->middleware('throttle:20,1,api.v1.work-tasks.extension-requests.store')->name('api.v1.work-tasks.extension-requests.store');
        Route::post('/projects/{project}/extension-requests', [WorkTaskController::class, 'requestProjectExtension'])
            ->whereNumber('project')->middleware('throttle:20,1,api.v1.projects.extension-requests.store')->name('api.v1.projects.extension-requests.store');
        Route::get('/projects/{project}/extension-requests', [WorkTaskController::class, 'projectExtensionHistory'])
            ->whereNumber('project')->middleware('throttle:60,1,api.v1.projects.extension-requests.index')->name('api.v1.projects.extension-requests.index');
        Route::post('/projects/{project}/tasks/{task}/extension-requests', [WorkTaskController::class, 'requestProjectTaskExtension'])
            ->whereNumber(['project', 'task'])->middleware('throttle:20,1,api.v1.projects.tasks.extension-requests.store')->name('api.v1.projects.tasks.extension-requests.store');
        // --- END work tasks + deadline extension ---

        require __DIR__.'/employee-profile.php';
    });
