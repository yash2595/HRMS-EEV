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

Artisan::command('notifications:dispatch', function (): void {
    if (config('queue.default') !== 'database') {
        $this->warn('Database queue is required for notification delivery.');

        return;
    }
    DB::table('notifications')->where('channel', 'email')->whereIn('delivery_status', ['pending', 'failed'])
        ->where('attempt_count', '<', 3)->where('next_attempt_at_utc', '<=', now('UTC'))
        ->orderBy('next_attempt_at_utc')->limit(100)->pluck('id')
        ->each(fn (string $id) => DeliverNotificationEmail::dispatch($id));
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
