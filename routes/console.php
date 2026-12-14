<?php

use App\Jobs\DeliverNotificationEmail;
use App\Services\Attendance\WorkModeService;
use App\Services\Employees\ApprovalReminderService;
use App\Services\Employees\AttendanceAlertService;
use App\Services\Employees\AutomationControlService;
use App\Services\Employees\LeaveBalanceService;
use App\Services\Employees\NoticeManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('attendance:reconcile-expired-work-modes')->everyMinute()->withoutOverlapping();
Schedule::command('attendance:close-stale-system-work')->everyMinute()->withoutOverlapping();
Schedule::command('task-time:reconcile-expired')->everyMinute()->withoutOverlapping();

Artisan::command('attendance:close-stale-system-work', function (WorkModeService $workModes): void {
    $closed = $workModes->closeAllStaleSystemWorkOnHeartbeatLoss();
    $this->info("Flagged {$closed} stale attendance session(s) on heartbeat loss. Sessions stay open until the employee clocks out.");
})->purpose('Flag open attendance sessions whose desktop heartbeat exceeded the grace window (never closes them)');

Artisan::command('notifications:dispatch', function (): int {
    if (config('queue.default') !== 'database') {
        // Fail loudly: silently no-oping here meant pending email
        // notifications piled up forever with a green scheduler.
        // A non-zero exit + error log surfaces in schedule monitoring
        // until QUEUE_CONNECTION=database is restored.
        Log::error('notifications.dispatch_queue_misconfigured', [
            'queue_connection' => (string) config('queue.default'),
        ]);
        $this->error('Database queue is required for notification delivery (QUEUE_CONNECTION=database); got "'.config('queue.default').'". No emails were dispatched.');

        return 1;
    }
    DB::table('notifications')->where('channel', 'email')->whereIn('delivery_status', ['pending', 'failed'])
        ->where('attempt_count', '<', 3)->where('next_attempt_at_utc', '<=', now('UTC'))
        ->orderBy('next_attempt_at_utc')->limit(100)->pluck('id')
        ->each(fn (string $id) => DeliverNotificationEmail::dispatch($id));

    return 0;
})->purpose('Queue eligible notification emails from durable database records');

Schedule::command('notifications:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:evaluate', function (AttendanceAlertService $alerts): void {
    $created = $alerts->evaluate();
    foreach ($created as $event => $count) {
        $this->info("{$event}: {$count} notification(s) created.");
    }
    $this->info('Total: '.array_sum($created).' notification(s) created.');
})->purpose('Evaluate attendance alert automations (late login, idle, logout reminder, low productivity)');

// Every five minutes: frequent enough that a late login or an idle
// episode alerts within minutes, sparse enough that the idempotent
// evaluation (one alert per employee-day / per idle episode) stays cheap.
Schedule::command('notifications:evaluate')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('notifications:remind', function (ApprovalReminderService $reminders): void {
    $this->info($reminders->run().' eligible reminders processed.');
})->purpose('Publish configured pending approval reminders');

// Approval / work-summary / attendance-exception reminders must fire
// on their own schedule, not only when an admin happens to configure
// an automation rule (automation:run). Five minutes matches the
// minimum rule repeat window and notifications:evaluate. Duplicates
// cannot occur if both this and automation:run fire: every reminder
// carries an occurrence key (approval.reminder.N etc.) that becomes
// the notification's unique idempotency_key via insertOrIgnore, so a
// second run inside the same occurrence window inserts nothing.
Schedule::command('notifications:remind')->everyFiveMinutes()->withoutOverlapping();

// Daily off-peak cleanup of expired/ephemeral rows only (sessions,
// reset tokens, queue bookkeeping, old read notifications,
// orientation playback events) — conservative windows in
// config/retention.php; audit/payroll-relevant records are never
// pruned. 02:30 business time (IST) is outside office hours.
Schedule::command('records:prune')
    ->dailyAt('02:30')
    ->timezone(config('app.business_timezone', 'Asia/Kolkata'))
    ->withoutOverlapping();

Artisan::command('automation:run', function (AutomationControlService $automations): void {
    $this->info($automations->runDue().' automation execution(s) completed.');
})->purpose('Run configured, allowlisted reminder automations and record execution history');

Schedule::command('automation:run')->everyMinute()->withoutOverlapping();

Artisan::command('notices:dispatch', function (NoticeManagementService $notices): void {
    $this->info($notices->dispatchDueNotices().' scheduled notice(s) published.');
})->purpose('Publish scheduled company notices and notify eligible employees');

Schedule::command('notices:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('leave:accrue {month?}', function (LeaveBalanceService $balances): void {
    $month = $this->argument('month')
        ?? CarbonImmutable::now('UTC')->startOfMonth()->subMonth()->format('Y-m');
    $this->info($balances->accrueMonth((string) $month).' leave balances accrued for '.$month.'.');
})->purpose('Accrue monthly leave using active, approved, effective-dated leave policies');

Schedule::command('leave:accrue')->monthlyOn(1, '02:00')->timezone('UTC')->withoutOverlapping();
