<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OvertimeRequestController;
use App\Jobs\DeliverNotificationEmail;
use App\Models\AttendanceCorrectionRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DesktopDevice;
use App\Models\Employee;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Services\Attendance\AttendanceAuthorization;
use App\Services\Attendance\AttendanceCorrectionService;
use App\Services\Attendance\AttendanceReconciliationService;
use App\Services\Attendance\AttendanceService;
use App\Services\Attendance\AttendanceWorkSummaryService;
use App\Services\Attendance\DailyTcrEvidenceReader;
use App\Services\Attendance\OvertimeRequestService;
use App\Services\Attendance\TcrDraftService;
use App\Services\Attendance\WorkModeLifecycleService;
use App\Services\Attendance\WorkModeService;
use App\Services\Desktop\DesktopActivitySyncService;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Desktop\DesktopSessionHandoffService;
use App\Services\Desktop\OfflineAuthorizationLease;
use App\Services\Employees\ApprovalReminderService;
use App\Services\Employees\CentralApprovalService;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use App\Services\Employees\EmployeeOfficeAssignmentService;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\OfficeGeofenceService;
use App\Services\Employees\SystemAccessSessionService;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;
use PDO;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class AttendanceFoundationTest extends TestCase
{
    public function test_daily_tcr_evidence_is_read_only_recomputed_and_employee_scoped(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.history.view-own']);
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id, 'office_id' => $context['office']->id,
            'work_date' => '2026-12-02', 'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'session_number' => 1, 'check_in_at_utc' => '2026-12-02 17:30:00',
            'check_out_at_utc' => '2026-12-02 19:30:00',
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => $context['office']->id,
        ]);
        $reader = app(DailyTcrEvidenceReader::class);
        $asOf = CarbonImmutable::parse('2026-12-03 01:00:00', 'UTC');
        $this->selectWorkspaceForTest($context['user'], $context['user']->roles()->firstOrFail()->name);
        $first = $reader->forEmployeeOnWorkDate($context['user'], $context['employee']->id, '2026-12-02', $asOf);
        $this->assertSame(7200, $first['candidate_covered_seconds']);
        $this->assertSame(['2026-12-02' => 3600, '2026-12-03' => 3600], $first['local_calendar_coverage_seconds']);
        $this->assertSame($first, $reader->forEmployeeOnWorkDate($context['user'], $context['employee']->id, '2026-12-02', $asOf));
        $this->assertNull($first['task_allocated_seconds']);
        $this->assertNotEmpty($first['evidence_fingerprint']);
        $this->selectWorkspaceForTest($context['otherUser'], $context['otherUser']->roles()->firstOrFail()->name);
        $this->assertThrowsHttpStatus(fn () => $reader->forEmployeeOnWorkDate(
            $context['otherUser'], $context['employee']->id, '2026-12-02', $asOf), 404);
    }

    public function test_configured_work_summary_reminder_stops_after_submission(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC')])->save();
        $day = AttendanceDay::query()->create(['employee_id' => $context['employee']->id,
            'work_date' => '2026-12-01', 'work_timezone' => 'Asia/Kolkata']);
        $summaryId = $this->testConnection->table('attendance_work_summaries')->insertGetId([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'status' => 'pending', 'created_at' => CarbonImmutable::now('UTC')->subMinutes(12),
            'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'SUM-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => 'work_summary.reminder',
            'channels' => json_encode(['in_app']), 'recipient_rules' => json_encode(['owner']),
            'conditions' => json_encode(['after_minutes' => 5, 'repeat_minutes' => 60]),
            'status' => 'active', 'enabled' => true, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $reminders = app(ApprovalReminderService::class);
        $this->assertSame(1, $reminders->run());
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, $this->testConnection->table('notifications')->where('category', 'work_summary')
            ->where('notifiable_id', $context['user']->id)->count());
        $this->testConnection->table('attendance_work_summaries')->where('id', $summaryId)->update([
            'status' => 'submitted', 'submitted_by_user_id' => $context['user']->id,
            'submitted_at_utc' => now('UTC'), 'regular_minutes' => 1,
            'regular_work_summary' => 'Completed one minute of work.', 'updated_at' => now('UTC'),
        ]);
        $this->assertSame(0, $reminders->run());
    }

    public function test_enabled_email_rule_uses_isolated_mail_fake_and_durable_delivery_state(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC')])->save();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'test.invalid',
            'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
            'mail.from.address' => 'test@example.invalid']);
        Mail::fake();
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'TEST-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => 'test.email',
            'channels' => json_encode(['email']), 'recipient_rules' => json_encode(['recipient']),
            'status' => 'active', 'enabled' => true, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $localNow = CarbonImmutable::now('Asia/Kolkata');
        $this->testConnection->table('notification_preferences')->insert([
            'employee_id' => $context['employee']->id, 'event_key' => 'test.email', 'channel' => 'email',
            'enabled' => true, 'quiet_hours_start' => $localNow->subMinute()->format('H:i:s'),
            'quiet_hours_end' => $localNow->addMinutes(10)->format('H:i:s'), 'timezone' => 'Asia/Kolkata',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $publisher = app(NotificationPublisher::class);
        $this->assertTrue($publisher->publish((int) $context['user']->id, 'test.email', 'attendance_exception', 'employee',
            (int) $context['employee']->id, 'Review needed', 'A work record needs attention.'));
        $emailId = $this->testConnection->table('notifications')->where('channel', 'email')
            ->where('notifiable_id', $context['user']->id)->value('id');
        $this->assertNotNull($emailId);
        $this->assertGreaterThan(CarbonImmutable::now('UTC'), CarbonImmutable::parse(
            $this->testConnection->table('notifications')->where('id', $emailId)->value('next_attempt_at_utc'), 'UTC'));
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'attendance_test']);
        $this->testConnection->table('notifications')->where('id', $emailId)
            ->update(['next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        Artisan::call('notifications:dispatch');
        $queued = Queue::connection('database')->pop('default');
        $this->assertNotNull($queued);
        $queued->fire();
        $queued->delete();
        $job = new DeliverNotificationEmail($emailId);
        $job->handle($publisher);
        Mail::assertSentCount(1);
        $this->assertSame('delivered', $this->testConnection->table('notifications')->where('id', $emailId)->value('delivery_status'));
        $this->assertSame(1, $this->testConnection->table('notifications')->where('id', $emailId)->value('attempt_count'));
        $publisher->publish((int) $context['user']->id, 'test.email', 'attendance_exception', 'employee',
            (int) $context['employee']->id, 'Review needed', 'A work record needs attention.', 'retry-occurrence');
        $retryId = $this->testConnection->table('notifications')->where('channel', 'email')
            ->where('notifiable_id', $context['user']->id)->where('id', '!=', $emailId)->value('id');
        $this->testConnection->table('notifications')->where('id', $retryId)
            ->update(['next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        $mailManager = Mail::getFacadeRoot()->manager;
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Synthetic transport failure'));
        try {
            (new DeliverNotificationEmail($retryId))->handle($publisher);
            $this->fail('The synthetic transport failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic transport failure', $exception->getMessage());
        }
        $this->assertSame('failed', $this->testConnection->table('notifications')->where('id', $retryId)->value('delivery_status'));
        $this->assertSame(1, $this->testConnection->table('notifications')->where('id', $retryId)->value('attempt_count'));
        $this->assertGreaterThan(CarbonImmutable::now('UTC'), CarbonImmutable::parse(
            $this->testConnection->table('notifications')->where('id', $retryId)->value('next_attempt_at_utc'), 'UTC'));
        $this->testConnection->table('notifications')->where('id', $retryId)
            ->update(['next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        Mail::swap($mailManager);
        Mail::fake();
        (new DeliverNotificationEmail($retryId))->handle($publisher);
        $this->assertSame(2, $this->testConnection->table('notifications')->where('id', $retryId)->value('attempt_count'));
        $this->assertSame('delivered', $this->testConnection->table('notifications')->where('id', $retryId)->value('delivery_status'));
        $publisher->publish((int) $context['user']->id, 'test.email', 'attendance_exception', 'employee',
            (int) $context['employee']->id, 'Review needed', 'A work record needs attention.', 'second-occurrence');
        $secondId = $this->testConnection->table('notifications')->where('channel', 'email')
            ->where('notifiable_id', $context['user']->id)->whereNotIn('id', [$emailId, $retryId])->value('id');
        $this->assertNotNull($secondId);
        $this->testConnection->table('notification_rules')->where('event_key', 'test.email')->update(['enabled' => false]);
        $this->testConnection->table('notifications')->where('id', $secondId)
            ->update(['next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond()]);
        (new DeliverNotificationEmail($secondId))->handle($publisher);
        $this->assertSame('suppressed', $this->testConnection->table('notifications')->where('id', $secondId)->value('delivery_status'));
        Mail::assertSentCount(1);
    }

    public function test_concurrent_email_workers_claim_one_durable_notification_once(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC')])->save();
        $eventKey = 'test.concurrent.'.strtolower($this->suffix());
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'TEST-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => $eventKey,
            'channels' => json_encode(['email']), 'recipient_rules' => json_encode(['recipient']),
            'status' => 'active', 'enabled' => true, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
            'mail.from.address' => 'test@example.invalid']);
        $publisher = app(NotificationPublisher::class);
        $this->assertTrue($publisher->publish((int) $context['user']->id, $eventKey, 'attendance_exception', 'employee',
            (int) $context['employee']->id, 'Review needed', 'A synthetic work record needs review.'));
        $notificationId = (string) $this->testConnection->table('notifications')->where('channel', 'email')
            ->where('notifiable_id', $context['user']->id)->value('id');
        $this->assertNotSame('', $notificationId);
        $this->testConnection->table('notifications')->where('id', $notificationId)->update([
            'next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond(),
        ]);
        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => 0,
            'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
            'role_ids' => [],
            'notification_id' => $notificationId,
            'notification_rule_event_key' => $eventKey,
        ];

        $gate = 'eev_notify_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['APP_ENV'] = 'testing';
        $environment['DB_CONNECTION'] = 'sqlite';
        $environment['DB_DATABASE'] = ':memory:';
        $environment['DB_URL'] = '';
        $environment['TEST_NOTIFICATION_ID'] = $notificationId;
        $environment['TEST_NOTIFICATION_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite'
                || getenv('DB_DATABASE') !== ':memory:' || (getenv('DB_URL') !== false && getenv('DB_URL') !== '')
                || getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['unix_socket'] = '';
            $connection['charset'] = 'utf8mb4';
            $connection['collation'] = 'utf8mb4_unicode_ci';
            $connection['timezone'] = '+00:00';
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'notification_worker', 'database.connections.notification_worker' => $connection]);
            Illuminate\Support\Facades\DB::purge('notification_worker');
            $db = Illuminate\Support\Facades\DB::connection('notification_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            echo "READY\n";
            flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_NOTIFICATION_GATE')])->owner !== null) {
                usleep(1000);
            }
            config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1',
                'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
                'mail.from.address' => 'test@example.invalid']);
            $mailFake = Illuminate\Support\Facades\Mail::fake();
            try {
                (new App\Jobs\DeliverNotificationEmail((string) getenv('TEST_NOTIFICATION_ID')))
                    ->handle(app(App\Services\Employees\NotificationPublisher::class));
                $row = $db->table('notifications')->where('id', getenv('TEST_NOTIFICATION_ID'))
                    ->first(['delivery_status', 'attempt_count']);
                $sentCount = $mailFake->sent(App\Mail\WorkflowNotificationMail::class)->count();
                echo 'DONE:'.$row->delivery_status.':'.$row->attempt_count.':'.$sentCount;
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception));
                exit(4);
            }
            PHP;

        $processes = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 30);
                stream_set_timeout($pipes[2], 30);
                $processes[] = [$process, $pipes];
            }
            foreach ($processes as [, $pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);

            $outcomes = [];
            $errors = [];
            $exitCodes = [];
            foreach ($processes as $index => [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $outcomes[] = trim((string) $output);
                $errors[] = $error;
                $exitCodes[] = proc_close($process);
                $processes[$index] = [null, []];
            }
            $this->assertSame(['', ''], $errors);
            $this->assertSame([0, 0], $exitCodes);
            $this->assertCount(2, $outcomes);
            $this->assertEqualsCanonicalizing([0, 1], array_map(
                static fn (string $outcome): int => (int) substr($outcome, -1), $outcomes));
            foreach ($outcomes as $outcome) {
                $this->assertMatchesRegularExpression('/^DONE:(pending|delivered):1:[01]$/', $outcome);
            }
            $this->assertSame(1, $this->testConnection->table('notifications')->where('id', $notificationId)->value('attempt_count'));
            $this->assertSame('delivered', $this->testConnection->table('notifications')->where('id', $notificationId)->value('delivery_status'));
        } finally {
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            foreach ($processes as [$process, $pipes]) {
                if (is_resource($process)) {
                    $status = proc_get_status($process);
                    if ($status['running']) {
                        proc_terminate($process);
                    }
                    proc_close($process);
                }
                foreach ([1, 2] as $pipeIndex) {
                    if (isset($pipes[$pipeIndex]) && is_resource($pipes[$pipeIndex])) {
                        fclose($pipes[$pipeIndex]);
                    }
                }
            }
        }
    }

    public function test_email_delivery_revalidates_the_current_reporting_reviewer(): void
    {
        $context = $this->createContext();
        $replacementUser = $this->createUser('replacement-reviewer');
        $replacementEmployee = $this->createEmployee($replacementUser, $context['designation'], $context['office']);
        foreach ([$context['otherUser'], $replacementUser] as $reviewer) {
            $reviewer->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
                'password_changed_at' => CarbonImmutable::now('UTC')])->save();
            $this->grantWorkspace($reviewer, ['wfh.requests.decide']);
        }
        $now = CarbonImmutable::now('UTC');
        $relationshipId = $this->testConnection->table('reporting_relationships')->insertGetId([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => $now->subDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $requestId = $this->testConnection->table('employee_wfh_requests')->insertGetId([
            'employee_id' => $context['employee']->id, 'requested_by_user_id' => $context['user']->id,
            'period_type' => 'full_day', 'reason' => 'Synthetic notification verification request.',
            'work_timezone' => 'UTC', 'starts_at_utc' => $now->addDay(), 'ends_at_utc' => $now->addDays(2),
            'status' => 'pending', 'requested_at_utc' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'TEST-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => 'wfh.requested',
            'channels' => json_encode(['email']), 'recipient_rules' => json_encode(['assigned_reviewer']),
            'status' => 'active', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.username' => 'synthetic', 'mail.mailers.smtp.password' => 'synthetic',
            'mail.from.address' => 'test@example.invalid']);
        Mail::fake();
        $publisher = app(NotificationPublisher::class);
        $this->assertSame((int) $context['otherUser']->id,
            $publisher->assignedReviewer((int) $context['employee']->id, 'wfh.requests.decide'));
        $this->assertTrue($publisher->publish((int) $context['otherUser']->id, 'wfh.requested', 'wfh',
            'employee_wfh', $requestId, 'WFH request pending', 'A request in your reporting scope needs review.',
            requiredPermission: 'wfh.requests.decide'));
        $notificationId = $this->testConnection->table('notifications')->where('channel', 'email')
            ->where('notifiable_id', $context['otherUser']->id)->value('id');
        $this->assertNotNull($notificationId);

        $switchedAt = CarbonImmutable::now('UTC');
        $this->testConnection->table('reporting_relationships')->where('id', $relationshipId)->update([
            'status' => 'ended', 'effective_to' => $switchedAt, 'updated_at' => $switchedAt,
        ]);
        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $replacementEmployee->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => $switchedAt, 'created_at' => $switchedAt, 'updated_at' => $switchedAt,
        ]);
        $this->testConnection->table('notifications')->where('id', $notificationId)->update([
            'next_attempt_at_utc' => CarbonImmutable::now('UTC')->subSecond(),
        ]);

        (new DeliverNotificationEmail((string) $notificationId))->handle($publisher);

        $this->assertSame('suppressed', $this->testConnection->table('notifications')->where('id', $notificationId)->value('delivery_status'));
        $this->assertSame(0, $this->testConnection->table('notifications')->where('id', $notificationId)->value('attempt_count'));
        $this->assertSame('recipient_or_mail_unavailable', $this->testConnection->table('notifications')->where('id', $notificationId)->value('last_error_code'));
        Mail::assertNothingOutgoing();
    }

    public function test_notification_delivery_is_idempotent_rollback_safe_and_owner_scoped(): void
    {
        $context = $this->createContext();
        foreach ([$context['user'], $context['otherUser']] as $user) {
            $user->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
                'password_changed_at' => CarbonImmutable::now('UTC')])->save();
            $this->grantWorkspace($user, []);
        }
        $publisher = app(NotificationPublisher::class);
        $recipientId = (int) $context['user']->id;
        $employeeId = (int) $context['employee']->id;
        try {
            DB::transaction(function () use ($publisher, $recipientId, $employeeId): void {
                $publisher->publish($recipientId, 'test.rollback', 'attendance_exception', 'employee', $employeeId,
                    'Review needed', 'A work record needs attention.');
                throw new \RuntimeException('Rollback fixture');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Rollback fixture', $exception->getMessage());
        }
        $this->assertSame(0, $this->testConnection->table('notifications')->where('notifiable_id', $recipientId)->count());

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $publisher->publish($recipientId, 'test.delivered', 'attendance_exception', 'employee', $employeeId,
                'Review needed', 'A work record needs attention.');
        }
        $notificationId = $this->testConnection->table('notifications')->where('notifiable_id', $recipientId)->value('id');
        $this->assertNotNull($notificationId);
        $this->assertSame(1, $this->testConnection->table('notifications')->where('notifiable_id', $recipientId)->count());

        $this->authenticateForApi($context['otherUser']);
        $this->getJson('https://localhost/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson('https://localhost/api/v1/notifications/'.$notificationId.'/read')->assertNotFound();

        $this->authenticateForApi($context['user']);
        $this->getJson('https://localhost/api/v1/notifications?state=unread&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $notificationId);
        $this->getJson('https://localhost/api/v1/notifications/counts')->assertOk()->assertJsonPath('data.unread', 1);
        $this->postJson('https://localhost/api/v1/notifications/'.$notificationId.'/read')->assertOk();
        $this->postJson('https://localhost/api/v1/notifications/'.$notificationId.'/read')->assertOk();
        $this->getJson('https://localhost/api/v1/notifications/counts')->assertOk()->assertJsonPath('data.unread', 0);
        $this->testConnection->table('notification_preferences')->insert([
            'employee_id' => $context['employee']->id, 'event_key' => 'test.muted', 'channel' => 'in_app',
            'enabled' => false, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $publisher->publish($recipientId, 'test.muted', 'attendance_exception', 'employee', $employeeId,
            'Muted notification', 'This should follow the disabled preference.');
        $this->assertSame(1, $this->testConnection->table('notifications')->where('notifiable_id', $recipientId)->count());
        $publisher->publish($recipientId, 'test.reviewer', 'wfh', 'employee', $employeeId,
            'WFH request pending', 'A request needs review.', requiredPermission: 'wfh.requests.decide');
        $this->getJson('https://localhost/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 1);
        $this->grantWorkspace($context['user'], ['wfh.requests.decide']);
        $reviewRoleId = $context['user']->roles()->whereHas('permissions', fn ($query) => $query->where('name', 'wfh.requests.decide'))->value('roles.id');
        $this->putJson('https://localhost/api/v1/me/workspace', ['workspace_id' => $reviewRoleId])->assertOk();
        $this->getJson('https://localhost/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 2);
        $context['user']->forceFill(['account_status' => 'disabled'])->save();
        $publisher->publish($recipientId, 'test.inactive', 'attendance_exception', 'employee', $employeeId,
            'Review needed', 'A work record needs attention.');
        $this->assertSame(2, $this->testConnection->table('notifications')->where('notifiable_id', $recipientId)->count());
    }

    public function test_central_approval_queue_uses_correction_scope_and_domain_decision_history(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['otherUser'], ['attendance.corrections.review.all']);
        $context['otherUser']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-12-01',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'session_number' => 1, 'check_in_at_utc' => '2026-12-01 03:30:00',
            'check_in_source' => 'manual_entry', 'check_out_at_utc' => '2026-12-01 12:30:00',
            'check_out_source' => 'manual_entry', 'work_mode' => 'office', 'office_id' => $context['office']->id,
        ]);
        $correction = AttendanceCorrectionRequest::query()->create([
            'attendance_day_id' => $day->id, 'attendance_session_id' => $session->id,
            'employee_id' => $context['employee']->id, 'requested_by_user_id' => $context['user']->id,
            'boundary' => 'check_in', 'action' => 'change',
            'original_at_utc' => '2026-12-01 03:30:00', 'proposed_at_utc' => '2026-12-01 03:45:00',
            'reason' => 'Clock correction requested',
        ]);
        $context['otherUser']->roles()->firstOrFail()->givePermissionTo(Permission::query()->firstOrCreate([
            'name' => 'attendance.corrections.review.team', 'guard_name' => 'web',
        ]));
        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'COR-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => 'approval.reminder',
            'channels' => json_encode(['in_app']), 'recipient_rules' => json_encode(['reporting_manager']),
            'conditions' => json_encode(['after_minutes' => 5, 'repeat_minutes' => 60]),
            'status' => 'active', 'enabled' => true, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('attendance_correction_requests')->where('id', $correction->id)
            ->update(['created_at' => CarbonImmutable::now('UTC')->subMinutes(12)]);
        $reminders = app(ApprovalReminderService::class);
        $this->assertGreaterThanOrEqual(1, $reminders->run());
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, $this->testConnection->table('notifications')
            ->where('category', 'attendance_correction')->where('reference_type', 'attendance_correction_request')
            ->where('reference_id', $correction->id)->where('notifiable_id', $context['otherUser']->id)->count());

        $this->grantWorkspace($context['user'], ['attendance.corrections.review.all']);
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->authenticateForApi($context['user']);
        $this->getJson('https://localhost/api/v1/approvals/counts')->assertOk()->assertJsonPath('data.total', 0);
        $this->postJson('https://localhost/api/v1/approvals/attendance_correction/'.$correction->id.'/decision', [
            'decision' => 'approved', 'reason' => 'Self approval must be denied',
        ])->assertNotFound();

        $this->authenticateForApi($context['otherUser']);
        $this->getJson('https://localhost/api/v1/approvals?category=attendance_correction&status=pending')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.request_id', $correction->id);
        $this->getJson('https://localhost/api/v1/approvals/counts')
            ->assertOk()->assertJsonPath('data.by_category.attendance_correction', 1);
        $requestDate = CarbonImmutable::parse($this->testConnection->table('attendance_correction_requests')
            ->where('id', $correction->id)->value('created_at'), 'UTC')->format('Y-m-d');
        $this->getJson('https://localhost/api/v1/approvals?category=attendance_correction&status=pending&per_page=1&from='.$requestDate.'&to='.$requestDate)
            ->assertOk()->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 1);
        $this->getJson('https://localhost/api/v1/approvals/attendance_correction/'.$correction->id)
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson('https://localhost/api/v1/approvals/attendance_correction/'.$correction->id.'/decision', [
            'decision' => 'rejected', 'reason' => 'Evidence does not support a changed check-in',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson('https://localhost/api/v1/approvals/attendance_correction/'.$correction->id.'/decision', [
            'decision' => 'approved', 'reason' => 'Attempt to reverse a completed decision',
        ])->assertNotFound();
        $this->getJson('https://localhost/api/v1/approvals?category=attendance_correction&status=rejected')
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('https://localhost/api/v1/approvals/counts')->assertOk()->assertJsonPath('data.total', 0);
        $this->assertSame('rejected', $correction->fresh()->status);
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, $this->testConnection->table('notifications')->where('category', 'attendance_correction')
            ->where('notifiable_id', $context['user']->id)->count());
        $this->assertSame('2026-12-01 03:30:00', $session->fresh()->check_in_at_utc->format('Y-m-d H:i:s'));
    }

    private ?object $testConnection = null;

    private ?string $previousConnection = null;

    private bool $committedFixture = false;

    private array $committedContext = [];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [
            'host' => getenv('ORG_TEST_DB_HOST') ?: null,
            'port' => getenv('ORG_TEST_DB_PORT') ?: null,
            'database' => getenv('ORG_TEST_DB_DATABASE') ?: null,
            'username' => getenv('ORG_TEST_DB_USERNAME') ?: null,
            'password' => getenv('ORG_TEST_DB_PASSWORD') ?: null,
            'ssl_ca' => getenv('ORG_TEST_DB_SSL_CA') ?: null,
        ];

        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('A dedicated isolated MySQL test database is required.');
        }

        $this->previousConnection = config('database.default');
        config([
            'cache.default' => 'array',
            'database.connections.attendance_test' => [
                'driver' => 'mysql',
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);

        DB::purge('attendance_test');
        DB::setDefaultConnection('attendance_test');
        $this->testConnection = DB::connection('attendance_test');
        $identity = $this->testConnection->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');

        $this->assertSame($settings['database'], $identity->schema_name);
        $this->assertNotSame('eev_workforce', $identity->schema_name, 'Aiven must never be used for synthetic test records.');
        $this->assertSame('eev_test_runner', explode('@', $identity->account_name)[0]);
        $version = $this->testConnection->selectOne('SELECT VERSION() AS version');
        $this->assertStringStartsWith('8.4.13', (string) $version->version);
        $schemaSettings = $this->testConnection->selectOne('SELECT @@character_set_database AS charset, @@collation_database AS collation, @@default_storage_engine AS engine');
        $this->assertSame('utf8mb4', $schemaSettings->charset);
        $this->assertSame('utf8mb4_unicode_ci', $schemaSettings->collation);
        $this->assertSame('InnoDB', $schemaSettings->engine);
        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null, 'The isolated MySQL test connection must use verified TLS.');

        foreach (['attendance_days', 'attendance_sessions', 'attendance_correction_requests', 'attendance_break_sessions', 'attendance_location_records', 'attendance_reconciliations', 'biometric_attendance_punches'] as $table) {
            $this->assertTrue(Schema::connection('attendance_test')->hasTable($table));
        }
        $tableCount = $this->testConnection->table('information_schema.tables')
            ->where('table_schema', $settings['database'])
            ->where('table_type', 'BASE TABLE')
            ->count();
        $this->assertSame(154, $tableCount, 'The isolated MySQL schema should contain every current application table.');
        $migrationCount = $this->testConnection->table('migrations')->count();
        $expectedMigrationCount = count(glob(database_path('migrations/*.php')) ?: []);
        $this->assertSame($expectedMigrationCount, $migrationCount, 'Every checked-in migration should be applied to the isolated schema.');

        $grants = $this->testConnection->select('SHOW GRANTS');
        $grantText = implode("\n", array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], $grants));
        $this->assertStringContainsString('eev_workforce_test', $grantText);
        $this->assertStringNotContainsString('GRANT OPTION', strtoupper($grantText));
        $globalGrants = array_filter(
            array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], $grants),
            static fn (string $grant): bool => str_contains($grant, 'ON *.*'),
        );
        $this->assertCount(1, $globalGrants);
        $this->assertStringContainsString('GRANT USAGE ON *.*', reset($globalGrants));

        $this->testConnection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null && $this->testConnection->transactionLevel() > 0) {
            $this->testConnection->rollBack();
        }

        if ($this->committedFixture && $this->testConnection !== null) {
            $this->testConnection->beginTransaction();
            $dayId = $this->committedContext['day_id'];
            $deviceId = $this->committedContext['device_id'];
            $workSummaryIds = $this->testConnection->table('attendance_work_summaries')->where('attendance_day_id', $dayId)->pluck('id')->all();
            if ($workSummaryIds !== []) {
                $this->testConnection->table('audit_logs')->where('entity_type', 'attendance_work_summary')->whereIn('entity_id', $workSummaryIds)->delete();
                $this->testConnection->table('attendance_work_summaries')->whereIn('id', $workSummaryIds)->delete();
            }
            $desktopDeviceIds = $this->committedContext['desktop_device_ids'] ?? [];
            if ($desktopDeviceIds !== []) {
                $this->testConnection->table('desktop_activity_intervals')->whereIn('desktop_device_id', $desktopDeviceIds)->delete();
                $desktopRows = $this->testConnection->table('desktop_devices')->whereIn('id', $desktopDeviceIds)->get(['id', 'access_token_id']);
                $desktopTokenIds = $desktopRows->pluck('access_token_id')->filter()->all();
                $this->testConnection->table('desktop_devices')->whereIn('id', $desktopDeviceIds)->update([
                    'status' => 'revoked',
                    'enrollment_token_hash' => null,
                    'enrollment_expires_at_utc' => null,
                    'access_token_id' => null,
                    'credential_expires_at_utc' => null,
                    'revoked_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                    'revoked_by_user_id' => $this->committedContext['users'][0],
                    'offline_lease_id' => null,
                    'offline_lease_from_utc' => null,
                    'offline_lease_until_utc' => null,
                    'offline_attendance_session_id' => null,
                    'offline_attendance_day_id' => null,
                    'offline_work_mode_interval_id' => null,
                    'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
                $this->testConnection->table('desktop_devices')->whereIn('id', $desktopDeviceIds)->delete();
                if ($desktopTokenIds !== []) {
                    $this->testConnection->table('personal_access_tokens')->whereIn('id', $desktopTokenIds)->delete();
                }
                $this->testConnection->table('audit_logs')->where('entity_type', 'desktop_device')->whereIn('entity_id', $desktopDeviceIds)->delete();
            }
            $modeIds = $this->testConnection->table('attendance_work_mode_intervals')->where('attendance_day_id', $dayId)->pluck('id')->all();
            if ($modeIds !== []) {
                $this->testConnection->table('audit_logs')->where('entity_type', 'attendance_work_mode_interval')->whereIn('entity_id', $modeIds)->delete();
                $this->testConnection->table('attendance_work_mode_intervals')->whereIn('id', $modeIds)->delete();
            }
            $overtimeIds = $this->testConnection->table('overtime_requests')->where('attendance_day_id', $dayId)->pluck('id')->all();
            if ($overtimeIds !== []) {
                $approvalIds = $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')->whereIn('request_id', $overtimeIds)->pluck('id')->all();
                $this->testConnection->table('approval_record_history')->whereIn('approval_record_id', $approvalIds)->delete();
                $this->testConnection->table('approval_records')->whereIn('id', $approvalIds)->delete();
                $this->testConnection->table('audit_logs')->where('entity_type', 'overtime_request')->whereIn('entity_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_work_reports')->whereIn('overtime_request_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_request_sessions')->whereIn('overtime_request_id', $overtimeIds)->delete();
                $this->testConnection->table('overtime_requests')->whereIn('id', $overtimeIds)->delete();
            }
            $this->testConnection->delete('DELETE FROM attendance_correction_requests WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_sessions WHERE attendance_day_id = ?', [$dayId]);
            $this->testConnection->delete('DELETE FROM attendance_days WHERE id = ?', [$dayId]);
            $this->testConnection->table('reporting_relationships')->whereIn('employee_id', $this->committedContext['employees'])->delete();
            $officeAssignmentIds = $this->testConnection->table('employee_office_assignments')
                ->whereIn('employee_id', $this->committedContext['employees'])->pluck('id')->all();
            if ($officeAssignmentIds !== []) {
                $this->testConnection->table('audit_logs')->where('entity_type', 'employee_office_assignment')
                    ->whereIn('entity_id', $officeAssignmentIds)->delete();
                $this->testConnection->table('employee_office_assignments')->whereIn('id', $officeAssignmentIds)->delete();
            }
            if (($userIds = $this->committedContext['users'] ?? []) !== []) {
                $this->testConnection->table('audit_logs')->whereIn('actor_user_id', $userIds)->delete();
            }
            if (($notificationId = $this->committedContext['notification_id'] ?? null) !== null) {
                $this->testConnection->table('notifications')->where('id', $notificationId)->delete();
            }
            if (($eventKey = $this->committedContext['notification_rule_event_key'] ?? null) !== null) {
                $this->testConnection->table('notification_rules')->where('event_key', $eventKey)->delete();
            }
            $accessSessionIds = $this->committedContext['access_session_ids'] ?? [];
            if ($accessSessionIds !== []) {
                $this->testConnection->table('attendance_location_records')->whereIn('system_access_session_id', $accessSessionIds)->delete();
                $this->testConnection->table('system_access_sessions')->whereIn('id', $accessSessionIds)->delete();
                foreach ($desktopDeviceIds as $desktopDeviceId) {
                    app(DesktopSessionHandoffService::class)->clearDeviceBinding(
                        (int) $desktopDeviceId,
                        (int) $accessSessionIds[0],
                    );
                }
            }
            $this->testConnection->delete('DELETE FROM biometric_attendance_punches WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_ingestion_records WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_ingestion_batches WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_device_employee_mappings WHERE device_id = ?', [$deviceId]);
            $this->testConnection->delete('DELETE FROM biometric_devices WHERE id = ?', [$deviceId]);
            foreach (['employees', 'users', 'shifts', 'offices', 'designations', 'departments'] as $table) {
                $ids = $this->committedContext[$table] ?? [];
                if ($ids !== []) {
                    $this->testConnection->delete("DELETE FROM {$table} WHERE id IN (".implode(',', array_fill(0, count($ids), '?')).')', $ids);
                }
            }
            foreach ($this->committedContext['role_ids'] ?? [] as $roleId) {
                $this->testConnection->table('model_has_roles')->where('role_id', $roleId)->delete();
                $this->testConnection->table('role_has_permissions')->where('role_id', $roleId)->delete();
                $this->testConnection->table('roles')->where('id', $roleId)->delete();
            }
            $this->testConnection->commit();
        }

        DB::setDefaultConnection($this->previousConnection ?? 'sqlite');
        DB::purge('attendance_test');

        parent::tearDown();
    }

    public function test_daily_records_support_multiple_overnight_sessions_and_preserve_biometric_evidence(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $overnight = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'check_out_at_utc' => '2026-12-01 00:30:00',
            'check_out_source' => 'biometric',
            'check_out_punch_id' => $context['punches'][1],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $second = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-12-01 02:00:00',
            'check_in_source' => 'manual_import',
            'work_mode' => 'remote',
        ]);

        $request = AttendanceCorrectionRequest::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'attendance_session_id' => $overnight->id,
            'requested_by_user_id' => $context['user']->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'original_at_utc' => '2026-11-30 16:30:00',
            'proposed_at_utc' => '2026-11-30 16:35:00',
            'reason' => 'Clock correction request for local integration test.',
        ]);

        $this->assertSame('open', $day->status);
        $this->assertCount(2, $day->sessions()->get());
        $this->assertSame('2026-11-30', $day->work_date->format('Y-m-d'));
        $this->assertSame($context['punches'][0], $overnight->checkInPunch->id);
        $this->assertSame($context['punches'][1], $overnight->checkOutPunch->id);
        $this->assertNull($second->check_out_at_utc);
        $this->assertSame('pending', $request->status);
        $this->assertSame('2026-11-30 16:30:00.000000', $request->original_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertTrue($overnight->checkInPunch->checkInSessions()->whereKey($overnight->id)->exists());
        $this->assertThrowsValidation(fn () => AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 3,
            'check_in_at_utc' => '2026-12-01 00:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-01 01:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'remote',
        ]));
    }

    public function test_unique_and_composite_constraints_reject_conflicting_or_cross_employee_records(): void
    {
        $context = $this->createContext();
        $otherEmployee = $this->createEmployee($this->createUser('other'), $context['designation'], $context['office']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $otherEmployee->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['otherPunch'],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('attendance_sessions')->insert([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 2,
            'check_in_at_utc' => '2026-11-30 17:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-11-30 17:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertThrowsValidation(fn () => AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-12-01',
            'work_timezone' => 'Mars/Olympus_Mons',
        ]));
    }

    public function test_historical_shift_and_biometric_references_cannot_be_deleted(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('shifts')->where('id', $context['shift']->id)->delete());
        $this->assertQueryFails(fn () => DB::connection('attendance_test')->table('biometric_attendance_punches')->where('id', $context['punches'][0])->delete());
    }

    public function test_concurrent_work_mode_transitions_create_one_effective_interval(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $role = $context['user']->roles()->firstOrFail();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => CarbonImmutable::now('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => CarbonImmutable::now('UTC')->subHour()->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $this->desktopExemptionRequest($context);
        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => $day->id,
            'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
            'role_ids' => [$role->id],
        ];
        $gate = 'eev_modes_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_MODE_USER_ID'] = (string) $context['user']->id;
        $environment['TEST_MODE_ROLE_ID'] = (string) $role->id;
        $environment['TEST_MODE_ROLE_NAME'] = $role->name;
        $environment['TEST_MODE_SESSION_ID'] = (string) $session->id;
        $environment['TEST_MODE_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'mode_worker', 'database.connections.mode_worker' => $connection, 'cache.default' => 'array']);
            Illuminate\Support\Facades\DB::purge('mode_worker');
            $db = Illuminate\Support\Facades\DB::connection('mode_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $request = Illuminate\Http\Request::create('/api/v1/attendance/work-sessions/1/work-mode', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_MODE_USER_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_MODE_ROLE_ID'));
            $request->attributes->set('workspace.role_name', getenv('TEST_MODE_ROLE_NAME'));
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_MODE_GATE')])->owner !== null) {
                usleep(1000);
            }
            try {
                app(App\Services\Attendance\WorkModeService::class)->switch(
                    App\Models\User::findOrFail((int) getenv('TEST_MODE_USER_ID')),
                    (int) getenv('TEST_MODE_SESSION_ID'),
                    ['mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting',
                        'description' => 'Concurrent approved meeting declaration.'],
                    $request,
                );
                echo 'CREATED';
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                echo 'REJECTED';
            } catch (Throwable $exception) {
                echo 'ERROR:'.get_class($exception);
                exit(4);
            }
            PHP;

        $processes = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 30);
                $processes[] = [$process, $pipes];
            }
            foreach ($processes as [, $pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            $outcomes = [];
            foreach ($processes as [$process, $pipes]) {
                $outcomes[] = trim(stream_get_contents($pipes[1]));
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('', $stderr);
                $this->assertSame(0, proc_close($process));
            }
            $this->assertEqualsCanonicalizing(['CREATED', 'REJECTED'], $outcomes);
            $this->assertSame(1, $this->testConnection->table('attendance_work_mode_intervals')
                ->where('attendance_session_id', $session->id)->whereNull('ended_at_utc')->count());
        } finally {
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
        }
    }

    public function test_concurrent_overtime_submissions_allocate_one_attendance_session_once(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['overtime.requests.manage-own']);
        $role = $context['user']->roles()->firstOrFail();
        $this->grantWorkspace($context['otherUser'], ['overtime.requests.review.direct']);
        $reviewerRole = $context['otherUser']->roles()->firstOrFail();
        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-01 00:35:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-01 01:35:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'remote',
        ]);
        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => $day->id,
            'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
            'role_ids' => [$role->id, $reviewerRole->id],
        ];
        $gate = 'eev_overtime_'.bin2hex(random_bytes(8));
        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_OT_USER_ID'] = (string) $context['user']->id;
        $environment['TEST_OT_ROLE_ID'] = (string) $role->id;
        $environment['TEST_OT_ROLE_NAME'] = $role->name;
        $environment['TEST_OT_DAY_ID'] = (string) $day->id;
        $environment['TEST_OT_SESSION_ID'] = (string) $session->id;
        $environment['TEST_OT_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'overtime_worker', 'database.connections.overtime_worker' => $connection, 'cache.default' => 'array']);
            Illuminate\Support\Facades\DB::purge('overtime_worker');
            $db = Illuminate\Support\Facades\DB::connection('overtime_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                exit(3);
            }
            $request = Illuminate\Http\Request::create('/api/v1/overtime/requests', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_OT_USER_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_OT_ROLE_ID'));
            $request->attributes->set('workspace.role_name', getenv('TEST_OT_ROLE_NAME'));
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_OT_GATE')])->owner !== null) {
                usleep(1000);
            }
            try {
                if (getenv('TEST_OT_MODE') === 'decision') {
                    app(App\Services\Attendance\OvertimeRequestService::class)->decide(
                        App\Models\User::findOrFail((int) getenv('TEST_OT_USER_ID')),
                        (int) getenv('TEST_OT_REQUEST_ID'), 'approved', 30, 'Verified concurrent review.'
                    );
                    echo 'APPROVED';
                } else {
                    app(App\Services\Attendance\OvertimeRequestService::class)->submit(
                        App\Models\User::findOrFail((int) getenv('TEST_OT_USER_ID')),
                        ['attendance_day_id' => (int) getenv('TEST_OT_DAY_ID'),
                            'attendance_session_ids' => [(int) getenv('TEST_OT_SESSION_ID')],
                            'requested_minutes' => 45, 'reason' => 'Verified concurrent overtime request.',
                            'regular_work_summary' => 'Completed scheduled work before overtime.',
                            'overtime_work_summary' => 'Resolved additional work after the shift.']
                    );
                    echo 'CREATED';
                }
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                echo 'REJECTED';
            } catch (Throwable $exception) {
                echo 'ERROR:'.get_class($exception);
                exit(4);
            }
            PHP;

        $race = function (array $settings, array $expected) use ($worker, $gate): void {
            $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
            $processes = [];
            try {
                for ($index = 0; $index < 2; $index++) {
                    $pipes = [];
                    $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $settings);
                    $this->assertIsResource($process);
                    fclose($pipes[0]);
                    stream_set_timeout($pipes[1], 30);
                    $processes[] = [$process, $pipes];
                }
                foreach ($processes as [, $pipes]) {
                    $this->assertSame("READY\n", fgets($pipes[1]));
                }
                $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
                $outcomes = [];
                foreach ($processes as [$process, $pipes]) {
                    $outcomes[] = trim(stream_get_contents($pipes[1]));
                    $stderr = stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $this->assertSame('', $stderr);
                    $this->assertSame(0, proc_close($process));
                }
                $this->assertEqualsCanonicalizing($expected, $outcomes);
            } finally {
                $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            }
        };
        $race($environment, ['CREATED', 'REJECTED']);
        $this->assertSame(1, $this->testConnection->table('overtime_request_sessions')->where('attendance_session_id', $session->id)->count());
        $requestId = (int) $this->testConnection->table('overtime_requests')->where('attendance_day_id', $day->id)->sole()->id;
        $environment['TEST_OT_MODE'] = 'decision';
        $environment['TEST_OT_USER_ID'] = (string) $context['otherUser']->id;
        $environment['TEST_OT_ROLE_ID'] = (string) $reviewerRole->id;
        $environment['TEST_OT_ROLE_NAME'] = $reviewerRole->name;
        $environment['TEST_OT_REQUEST_ID'] = (string) $requestId;
        $race($environment, ['APPROVED', 'REJECTED']);
        $this->assertSame(30, (int) $this->testConnection->table('overtime_requests')->where('id', $requestId)->value('approved_minutes'));
    }

    public function test_concurrent_overlapping_sessions_are_serialized_by_the_attendance_day_lock(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => $day->id,
            'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
        ];

        $worker = <<<'PHP'
            putenv('DB_CONNECTION=sqlite');
            $_ENV['DB_CONNECTION'] = 'sqlite';
            $_SERVER['DB_CONNECTION'] = 'sqlite';
            $loader = require 'vendor/autoload.php';
            $loader->addPsr4('App'.chr(92), getcwd().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR, true);
            $app = require 'bootstrap/app.php';
            $app->make('Illuminate'.chr(92).'Contracts'.chr(92).'Console'.chr(92).'Kernel')->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'attendance_worker', 'database.connections.attendance_worker' => $connection]);
            app('db')->purge('attendance_worker');
            try {
                usleep(random_int(50000, 150000));
                app('db')->connection('attendance_worker')->transaction(function () use ($loader): void {
                    $session = new ('App'.chr(92).'Models'.chr(92).'AttendanceSession')([
                        'attendance_day_id' => (int) getenv('TEST_ATTENDANCE_DAY_ID'),
                        'employee_id' => (int) getenv('TEST_ATTENDANCE_EMPLOYEE_ID'),
                        'session_number' => (int) getenv('TEST_ATTENDANCE_SESSION_NUMBER'),
                        'check_in_at_utc' => getenv('TEST_ATTENDANCE_CHECK_IN'),
                        'check_in_source' => 'manual_entry',
                        'check_out_at_utc' => getenv('TEST_ATTENDANCE_CHECK_OUT'),
                        'check_out_source' => 'manual_entry',
                        'work_mode' => 'remote',
                    ]);
                    $session->save();
                });
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable $e) {
                echo 'failed:'.get_class($e);
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $workers = [];
        foreach ([
            [2, '2026-11-30 17:00:00', '2026-11-30 18:00:00'],
            [3, '2026-11-30 17:30:00', '2026-11-30 18:30:00'],
        ] as [$number, $checkIn, $checkOut]) {
            $processEnvironment = $environment;
            $processEnvironment['TEST_ATTENDANCE_DAY_ID'] = (string) $day->id;
            $processEnvironment['TEST_ATTENDANCE_EMPLOYEE_ID'] = (string) $context['employee']->id;
            $processEnvironment['TEST_ATTENDANCE_SESSION_NUMBER'] = (string) $number;
            $processEnvironment['TEST_ATTENDANCE_CHECK_IN'] = $checkIn;
            $processEnvironment['TEST_ATTENDANCE_CHECK_OUT'] = $checkOut;
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, getcwd(), $processEnvironment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr, 'A concurrency worker emitted an error.');
            $this->assertSame(0, proc_close($process), 'A concurrency worker failed with a sanitized outcome: '.trim($stdout));
            $outcomes[] = trim($stdout);
        }

        sort($outcomes);
        $this->assertSame(['created', 'rejected'], $outcomes);
        $this->assertSame(1, AttendanceSession::query()->where('attendance_day_id', $day->id)->count());
    }

    public function test_work_session_start_requires_current_location_and_rejects_duplicate_checkin(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $this->testConnection->table('approved_work_locations')->insert([
            'office_id' => $context['office']->id,
            'employee_id' => null,
            'approved_by_user_id' => $context['user']->id,
            'name' => 'Attendance test office geofence',
            'location_type' => 'office',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'geofence_radius_meters' => 250,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'status' => 'approved',
            'approved_at_utc' => '2026-12-01 00:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $request = Request::create('/api/v1/attendance/work-sessions', 'POST');

        try {
            $this->assertThrowsValidation(fn () => app(AttendanceService::class)->start(
                $context['user'],
                $request,
                ['work_mode' => 'office', 'office_id' => $context['office']->id],
            ));

            $data = [
                'work_mode' => 'office',
                'office_id' => $context['office']->id,
                'location' => [
                    'latitude' => 12.9716,
                    'longitude' => 77.5946,
                    'accuracy_meters' => 10.0,
                    'captured_at' => '2026-12-02T08:00:00Z',
                ],
            ];
            $session = app(AttendanceService::class)->start($context['user'], $request, $data);

            $this->assertSame('manual_entry', $session->check_in_source);
            $this->assertSame('verified', $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())
                ->value('verification_status'));
            $this->assertSame(1, $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())->count());

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:01', 'UTC'));
            $data['location']['captured_at'] = '2026-12-02T08:00:01Z';
            $this->assertThrowsConflict(fn () => app(AttendanceService::class)->start($context['user'], $request, $data));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_active_wfh_approval_exempts_location_and_revocation_immediately_reinstates_requirement(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 08:00:00', 'UTC'));
        $wfhRequestId = $this->testConnection->table('employee_wfh_requests')->insertGetId([
            'employee_id' => $context['employee']->id,
            'requested_by_user_id' => $context['user']->id,
            'period_type' => 'full_day',
            'reason' => 'Isolated attendance WFH exemption test.',
            'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => '2026-12-02 07:00:00',
            'ends_at_utc' => '2026-12-02 10:00:00',
            'status' => 'approved',
            'requested_at_utc' => '2026-12-01 08:00:00',
            'decided_by_user_id' => $context['otherUser']->id,
            'decided_at_utc' => '2026-12-01 09:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $attendance = app(AttendanceService::class);
        $request = Request::create('/api/v1/attendance/work-sessions', 'POST');

        try {
            $session = $attendance->start($context['user'], $request, ['work_mode' => 'remote']);
            $this->assertSame('not_provided', $this->testConnection->table('attendance_location_records')
                ->where('attendance_session_id', $session->getKey())
                ->value('verification_status'));

            $this->testConnection->table('employee_wfh_requests')->where('id', $wfhRequestId)->update([
                'status' => 'revoked',
                'revoked_by_user_id' => $context['otherUser']->id,
                'revoked_at_utc' => '2026-12-02 08:01:00',
                'revocation_reason' => 'Revoked for isolated verification.',
                'updated_at' => '2026-12-02 08:01:00',
            ]);

            $this->assertThrowsValidation(fn () => $attendance->end(
                $context['user'],
                $request,
                (int) $session->getKey(),
                [],
            ));
            $this->assertNull($session->fresh()->check_out_at_utc);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_expired_wfh_interval_is_reconciled_at_authoritative_boundary_without_checkout(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $this->testConnection->table('employee_wfh_requests')->insert([
            [
                'employee_id' => $context['employee']->id, 'requested_by_user_id' => $context['user']->id,
                'period_type' => 'full_day', 'reason' => 'Expiry reconciliation integration test.',
                'work_timezone' => 'Asia/Kolkata', 'starts_at_utc' => '2026-12-02 07:00:00',
                'ends_at_utc' => '2026-12-02 07:20:00', 'status' => 'approved',
                'requested_at_utc' => '2026-12-01 08:00:00', 'decided_by_user_id' => $context['otherUser']->id,
                'decided_at_utc' => '2026-12-01 09:00:00', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ],
            [
                'employee_id' => $context['employee']->id, 'requested_by_user_id' => $context['user']->id,
                'period_type' => 'partial_day', 'reason' => 'Continuous approved coverage test.',
                'work_timezone' => 'Asia/Kolkata', 'starts_at_utc' => '2026-12-02 07:15:00',
                'ends_at_utc' => '2026-12-02 07:30:00', 'status' => 'approved',
                'requested_at_utc' => '2026-12-01 08:00:00', 'decided_by_user_id' => $context['otherUser']->id,
                'decided_at_utc' => '2026-12-01 09:00:00', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ],
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id, 'work_date' => '2026-12-02', 'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id, 'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 07:10:00', 'check_in_source' => 'manual_entry', 'work_mode' => 'remote',
        ]);

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:11:00', 'UTC'));
            $interval = app(WorkModeService::class)->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:20:00', 'UTC'));
            $this->assertSame(0, app(WorkModeLifecycleService::class)->reconcileExpiredWfh());
            $this->assertNull($interval->fresh()->ended_at_utc);

            $this->assertSame(0, Artisan::call('schedule:list'));
            $this->assertStringContainsString('attendance:reconcile-expired-work-modes', Artisan::output());

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:30:00', 'UTC'));
            $this->assertSame(0, Artisan::call('attendance:reconcile-expired-work-modes'));
            $this->assertSame('Closed 1 expired work-mode interval(s).', trim(Artisan::output()));
            $this->assertSame('2026-12-02 07:30:00.000000', $interval->fresh()->ended_at_utc->format('Y-m-d H:i:s.u'));
            $this->assertSame('wfh_expired', $interval->fresh()->ended_reason);
            $this->assertNull($interval->fresh()->ended_by_user_id);
            $this->assertNull($session->fresh()->check_out_at_utc);
            $this->assertSame(0, app(WorkModeLifecycleService::class)->reconcileExpiredWfh());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_employee_archival_closes_work_mode_at_the_effective_time_without_checkout(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $now = CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        try {
            $day = AttendanceDay::query()->create([
                'employee_id' => $context['employee']->getKey(),
                'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
                'work_timezone' => 'Asia/Kolkata',
            ]);
            $session = AttendanceSession::query()->create([
                'attendance_day_id' => $day->getKey(),
                'employee_id' => $context['employee']->getKey(),
                'session_number' => 1,
                'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
                'check_in_source' => 'manual_entry',
                'work_mode' => 'office',
                'office_id' => $context['office']->getKey(),
            ]);
            $interval = app(WorkModeService::class)->switch($context['user'], (int) $session->getKey(), ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            $effectiveAt = $now->addSeconds(5);
            $structureLock = 'eev_workforce_employee_structure_v1';
            $this->assertSame(1, (int) $this->testConnection
                ->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$structureLock])->acquired);
            try {
                app(EmployeeArchiveService::class)->archive((int) $context['employee']->getKey(), $effectiveAt, $context['user']);
            } finally {
                $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$structureLock]);
            }

            $this->assertSame('2026-12-03 08:00:05.000000', $interval->fresh()->ended_at_utc->format('Y-m-d H:i:s.u'));
            $this->assertSame('account_inactive', $interval->fresh()->ended_reason);
            $this->assertNull($session->fresh()->check_out_at_utc);
            $this->assertSame('archived', $context['employee']->fresh()->status);
            $this->assertSame('disabled', $context['user']->fresh()->account_status);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_break_sessions_are_serialized_and_end_after_the_start(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:30:00', 'UTC'));

        try {
            $attendance = app(AttendanceService::class);
            $break = $attendance->startBreak($context['user'], (int) $session->getKey(), ['break_type' => 'scheduled'], $this->desktopExemptionRequest($context));
            $this->assertSame('active', $break->status);
            $this->assertThrowsConflict(fn () => $attendance->startBreak(
                $context['user'],
                (int) $session->getKey(),
                ['break_type' => 'unscheduled'],
                $this->desktopExemptionRequest($context),
            ));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:45:00', 'UTC'));
            $ended = $attendance->endBreak($context['user'], (int) $session->getKey(), (int) $break->getKey(), $this->desktopExemptionRequest($context));
            $this->assertSame('ended', $ended->status);
            $this->assertSame(900, abs(
                CarbonImmutable::parse($ended->ended_at_utc)->getTimestamp()
                - CarbonImmutable::parse($ended->started_at_utc)->getTimestamp(),
            ));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_tcr_draft_displays_declared_offline_work_and_unverified_attendance_evidence(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], [
            'tcr.manage.own', 'tcr.view.own', 'attendance.sessions.manage-own', 'attendance.history.view-own',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id, 'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id, 'work_date' => '2026-12-02', 'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id, 'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00', 'check_in_source' => 'manual_entry',
            'work_mode' => 'office', 'office_id' => $context['office']->id,
        ]);
        $modes = app(WorkModeService::class);
        $attendance = app(AttendanceService::class);
        $request = Request::create('/api/v1/attendance/work-sessions/'.$session->id.'/end', 'POST');

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:01:00', 'UTC'));
            $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:06:00', 'UTC'));
            $modes->switch($context['user'], $session->id, [
                'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting',
                'description' => 'Offline client planning meeting.',
            ], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:10:00', 'UTC'));
            $break = $attendance->startBreak($context['user'], $session->id, [], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:15:00', 'UTC'));
            $attendance->endBreak($context['user'], $session->id, $break->id, $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:16:00', 'UTC'));
            $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:20:00', 'UTC'));
            $attendance->end($context['user'], $request, $session->id, ['location' => [
                'latitude' => 12.9716, 'longitude' => 77.5946, 'accuracy_meters' => 10,
                'captured_at' => '2026-12-02T06:20:00Z',
            ], 'work_summary' => [
                ['minutes' => 10, 'work_done' => 'Reviewed the client plan and prepared the day task list.'],
            ]]);

            try {
                app(TcrDraftService::class)->save($context['user'], '2026-12-02', [[
                    'work_description' => 'Must not overlap the recorded break', 'start_time' => '11:40',
                    'hours' => 0, 'minutes' => 10,
                ]]);
                $this->fail('A timed TCR entry must not overlap a recorded break.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('entries.0.start_time', $exception->errors());
            }
            $draft = app(TcrDraftService::class)->save($context['user'], '2026-12-02', []);
            $this->assertSame(1200, $draft['work_evidence']['computer_activity']['gross_recorded_seconds']);
            $this->assertSame(300, $draft['work_evidence']['time_classification']['break_seconds']);
            $this->assertSame(240, $draft['work_evidence']['time_classification']['declared_non_system_seconds']);
            $this->assertSame(540, $draft['work_evidence']['time_classification']['system_work_seconds']);
            $this->assertSame(660, $draft['work_evidence']['computer_activity']['unknown_or_unverified_seconds']);
            $this->assertSame(0, $draft['work_evidence']['computer_activity']['system_idle_seconds']);
            $this->assertSame('Offline client planning meeting.', $draft['work_evidence']['non_system_work'][0]['description']);
            $this->assertSame(240, $draft['work_evidence']['non_system_work'][0]['recorded_seconds']);
            $this->assertSame(0, $draft['work_evidence']['overtime']['requested_minutes']);
            $this->assertFalse($draft['work_evidence']['overtime']['counted_again_in_tcr_total']);
            $this->assertTrue($draft['work_evidence']['manual_review_flag']);
            $this->assertFalse($draft['work_evidence']['productivity_certified']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_tcr_preparation_uses_submitted_session_summaries_and_preserves_employee_edits(): void
    {
        $context = $this->createContext();
        $context['shift']->forceFill(['start_time' => '09:00:00', 'end_time' => '17:00:00'])->save();
        $this->grantWorkspace($context['user'], [
            'tcr.manage.own', 'tcr.view.own', 'attendance.history.view-own', 'attendance.work-summary.submit-own',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id, 'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id, 'work_date' => '2026-12-02', 'work_timezone' => 'Asia/Kolkata',
        ]);
        $eventId = DB::table('calendar_events')->insertGetId([
            'created_by_user_id' => $context['user']->id, 'event_type' => 'meeting',
            'title' => 'Synthetic attended work meeting', 'starts_at_utc' => '2026-12-02 09:30:00',
            'ends_at_utc' => '2026-12-02 10:00:00', 'timezone' => 'Asia/Kolkata',
            'is_private' => true, 'status' => 'completed', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $meetingId = DB::table('meetings')->insertGetId([
            'calendar_event_id' => $eventId, 'organizer_user_id' => $context['user']->id,
            'meeting_type' => 'team', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $participantId = DB::table('meeting_participants')->insertGetId([
            'meeting_id' => $meetingId, 'employee_id' => $context['employee']->id,
            'participant_role' => 'required', 'response_status' => 'attended',
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        foreach ([
            [1, 'Completed customer onboarding review.', 30, 15, '2026-12-02 11:00:00', '2026-12-02 12:00:00'],
            [2, 'Prepared the team delivery plan.', 45, 0, '2026-12-02 08:00:00', '2026-12-02 09:00:00'],
        ] as [$number, $description, $regularMinutes, $afterHoursMinutes, $startedAt, $endedAt]) {
            $session = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
                'session_number' => $number, 'check_in_at_utc' => $startedAt,
                'check_out_at_utc' => $endedAt, 'check_in_source' => 'manual_entry',
                'check_out_source' => 'manual_entry', 'work_mode' => 'office', 'office_id' => $context['office']->id,
            ]);
            app(AttendanceWorkSummaryService::class)->saveOwnSession($context['user'], (int) $session->id, [
                'version' => 0, 'completed_work' => $description,
                'regular_minutes' => $regularMinutes, 'after_hours_minutes' => $afterHoursMinutes,
            ], true);
        }

        $drafts = app(TcrDraftService::class);
        $prepared = $drafts->prepareFromEvidence($context['user'], '2026-12-02');
        $this->assertTrue($prepared['preparation']['created']);
        $this->assertSame(90, $prepared['total_minutes']);
        $this->assertSame([30, 15, 45], array_map(
            static fn (array $entry): int => $entry['hours'] * 60 + $entry['minutes'], $prepared['entries'],
        ));
        $this->assertSame(['Completed customer onboarding review.', 'Completed customer onboarding review.',
            'Prepared the team delivery plan.'], array_column($prepared['entries'], 'work_description'));
        $this->assertNull($prepared['entries'][0]['project_id']);
        $this->assertNull($prepared['entries'][0]['project_task_id']);
        $meetingEvidence = $prepared['work_evidence']['daily_reconciliation']['meeting_evidence'];
        $this->assertCount(1, $meetingEvidence);
        $this->assertSame($participantId, $meetingEvidence[0]['participant_id']);
        $this->assertNull($meetingEvidence[0]['recorded_duration_seconds']);
        $this->assertFalse($meetingEvidence[0]['counted_as_work']);
        $this->assertSame(90, $prepared['total_minutes']);

        $reportId = (int) $prepared['report']['id'];
        $edited = $drafts->save($context['user'], '2026-12-02', [[
            'work_description' => 'Employee revised the summary after review.', 'hours' => 1, 'minutes' => 20,
        ]]);
        $again = $drafts->prepareFromEvidence($context['user'], '2026-12-02');
        $this->assertFalse($again['preparation']['created']);
        $this->assertSame($reportId, $again['report']['id']);
        $this->assertSame('Employee revised the summary after review.', $again['entries'][0]['work_description']);
        $this->assertSame($edited['total_minutes'], $again['total_minutes']);
    }

    public function test_work_mode_switches_suspend_for_breaks_and_close_with_the_attendance_session(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'attendance.history.view-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $modes = app(WorkModeService::class);
        $attendance = app(AttendanceService::class);
        $request = Request::create('/api/v1/attendance/work-sessions/'.$session->id.'/end', 'POST');

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:10:00', 'UTC'));
            $this->assertNull($modes->current($context['user'], $session->id));
            $system = $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            $this->assertThrowsConflict(fn () => $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context)));
            $this->assertThrowsValidation(fn () => $modes->switch($context['user'], $session->id, ['mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting'], $this->desktopExemptionRequest($context)));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:20:00', 'UTC'));
            $declared = $modes->switch($context['user'], $session->id, [
                'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'meeting', 'description' => 'Interview panel discussion.',
            ], $this->desktopExemptionRequest($context));
            $this->assertSame('switched', $system->fresh()->ended_reason);
            $this->assertSame('NON_SYSTEM_WORK', $declared->mode);
            $this->assertSame(1, AttendanceWorkModeInterval::query()->where('attendance_session_id', $session->id)->whereNull('ended_at_utc')->count());

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:30:00', 'UTC'));
            $break = $attendance->startBreak($context['user'], $session->id, [], $this->desktopExemptionRequest($context));
            $this->assertSame('break_started', $declared->fresh()->ended_reason);
            $this->assertNull($modes->current($context['user'], $session->id));
            $this->assertThrowsConflict(fn () => $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context)));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:45:00', 'UTC'));
            $attendance->endBreak($context['user'], $session->id, $break->id, $this->desktopExemptionRequest($context));
            $this->assertNull($modes->current($context['user'], $session->id));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:46:00', 'UTC'));
            $resumed = $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 07:00:00', 'UTC'));
            $attendance->end($context['user'], $request, $session->id, ['location' => [
                'latitude' => 12.9716, 'longitude' => 77.5946, 'accuracy_meters' => 10,
                'captured_at' => '2026-12-02T07:00:00Z',
            ], 'work_summary' => [
                ['minutes' => 30, 'work_done' => 'Worked through the planned system tasks and the team meeting.'],
            ]]);
            $this->assertSame('session_ended', $resumed->fresh()->ended_reason);
            $this->assertNull($modes->current($context['user'], $session->id));
            $summary = $modes->dailySummary($context['user'], $context['employee']->id, '2026-12-02');
            $this->assertSame(2700, $summary['classification']['recorded_work_seconds']);
            $this->assertSame(1440, $summary['classification']['system_work_seconds']);
            $this->assertSame(600, $summary['classification']['declared_non_system_seconds']);
            $this->assertSame(660, $summary['classification']['unclassified_seconds']);
            $this->assertSame(600, $summary['classification']['computer_idle_excluded_seconds']);
            $this->assertNull($summary['classification']['verified_productivity_seconds']);
            $this->assertSame(3600, $summary['activity']['gross_recorded_seconds']);
            $this->assertSame(2700, $summary['activity']['net_recorded_seconds']);
            $this->assertSame(900, $summary['activity']['break_seconds']);
            $this->assertSame(0, $summary['activity']['system_active_seconds']);
            $this->assertSame(0, $summary['activity']['system_idle_seconds']);
            $this->assertSame(2100, $summary['activity']['unknown_or_unverified_seconds']);
            $this->assertSame(0, $summary['activity']['approved_overtime_seconds']);
            $this->assertSame(3, $modes->history($context['user'], $context['employee']->id, $session->id, 20)->total());
            $this->assertThrowsConflict(fn () => $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context)));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_end_work_creates_pending_summary_and_submission_is_bounded_and_idempotent(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], [
            'attendance.sessions.manage-own', 'attendance.history.view-own', 'attendance.work-summary.submit-own',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 16:30:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 17:30:00', 'UTC'));
            app(AttendanceService::class)->end($context['user'], Request::create('/end', 'POST'), $session->id, [
                'location' => ['latitude' => 12.9716, 'longitude' => 77.5946, 'accuracy_meters' => 10,
                    'captured_at' => '2026-12-02T17:30:00Z'],
                'work_summary' => [
                    ['minutes' => 30, 'work_done' => 'Completed the scheduled shift work and handover notes.'],
                ],
            ]);
            $summaries = app(AttendanceWorkSummaryService::class);
            $pending = $summaries->own($context['user'], '2026-12-02');
            $this->assertSame('pending', $pending['status']);
            $this->assertTrue($pending['pending_summary_exception']);

            AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $context['employee']->id,
                'session_number' => 2,
                'check_in_at_utc' => '2026-12-03 01:00:00',
                'check_in_source' => 'manual_entry',
                'check_out_at_utc' => '2026-12-03 01:30:00',
                'check_out_source' => 'manual_entry',
                'work_mode' => 'office',
                'office_id' => $context['office']->id,
            ]);
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 01:31:00', 'UTC'));
            $valid = [
                'regular_minutes' => 60,
                'regular_work_summary' => 'Completed scheduled project planning.',
                'after_hours_minutes' => 30,
                'after_hours_work_summary' => 'Completed additional support work.',
                'remarks' => 'Two completed work sessions.',
            ];
            $this->assertThrowsValidation(fn () => $summaries->submitOwn($context['user'], '2026-12-02', array_replace($valid, ['regular_minutes' => 61])));
            $submitted = $summaries->submitOwn($context['user'], '2026-12-02', $valid);
            $this->assertSame('submitted', $submitted['status']);
            $this->assertFalse($submitted['pending_summary_exception']);
            $this->assertSame(60, $submitted['regular_minutes']);
            $this->assertSame(30, $submitted['after_hours_minutes']);
            $this->assertSame($submitted, $summaries->submitOwn($context['user'], '2026-12-02', $valid));
            $this->assertThrowsConflict(fn () => $summaries->submitOwn($context['user'], '2026-12-02', array_replace($valid, ['remarks' => 'Changed after submission.'])));
            $this->assertSame(1, DB::table('attendance_work_summaries')->where('attendance_day_id', $day->id)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_session_summaries_preserve_drafts_and_separate_multiple_sessions(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.history.view-own', 'attendance.work-summary.submit-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $first = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'session_number' => 1, 'check_in_at_utc' => '2026-12-02 09:00:00',
            'check_in_source' => 'manual_entry', 'work_mode' => 'office', 'office_id' => $context['office']->id,
        ]);
        $summaries = app(AttendanceWorkSummaryService::class);
        $draft = [
            'version' => 0, 'completed_work' => 'Prepared a draft update.',
            'pending_work' => 'Finish review.', 'regular_minutes' => 0, 'after_hours_minutes' => 0,
        ];
        $this->assertSame(1, $summaries->saveOwnSession($context['user'], $first->id, $draft, false)['version']);
        $this->assertSame('Finish review.', $summaries->ownSession($context['user'], $first->id)['pending_work']);
        $this->assertSame(1, $summaries->saveOwnSession($context['user'], $first->id, $draft, false)['version']);
        $this->assertThrowsValidation(fn () => $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['version' => 1, 'regular_minutes' => 1441]), false));
        $this->assertThrowsConflict(fn () => $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['completed_work' => 'Conflicting stale draft.']), false));
        $this->assertThrowsConflict(fn () => $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['version' => 1]), true));

        $first->check_out_at_utc = '2026-12-02 10:00:00';
        $first->check_out_source = 'manual_entry';
        $first->save();
        $submitted = $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['version' => 1, 'regular_minutes' => 30]), true);
        $this->assertSame('submitted', $submitted['status']);
        $this->assertSame(3600, $submitted['recorded_activity']['net_recorded_seconds']);
        $this->assertSame(0, $submitted['offline_seconds']);
        $this->assertSame(2, $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['version' => 1, 'regular_minutes' => 30]), true)['version']);
        $this->assertThrowsConflict(fn () => $summaries->saveOwnSession($context['user'], $first->id,
            array_replace($draft, ['version' => 2]), true));

        $second = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'session_number' => 2, 'check_in_at_utc' => '2026-12-02 11:00:00',
            'check_in_source' => 'manual_entry', 'check_out_at_utc' => '2026-12-02 12:00:00',
            'check_out_source' => 'manual_entry', 'work_mode' => 'office', 'office_id' => $context['office']->id,
        ]);
        $this->assertSame('not_started', $summaries->ownSession($context['user'], $second->id)['status']);
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_session_work_summaries')->insert([
            'attendance_session_id' => $first->id, 'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id, 'status' => 'submitted', 'version' => 1,
            'completed_work' => 'Duplicate session report.', 'regular_minutes' => 30, 'after_hours_minutes' => 0,
            'submitted_by_user_id' => $context['user']->id, 'submitted_at_utc' => now('UTC'),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]));
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_session_work_summaries')->insert([
            'attendance_session_id' => $second->id, 'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id, 'status' => 'submitted', 'version' => 1,
            'submitted_by_user_id' => $context['user']->id, 'submitted_at_utc' => now('UTC'),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]));
        $this->assertSame('draft', $summaries->saveOwnSession($context['user'], $second->id,
            array_replace($draft, ['completed_work' => 'Prepared the second session draft.']), false)['status']);
        $this->assertSame(2, $this->testConnection->table('attendance_session_work_summaries')->where('attendance_day_id', $day->id)->count());
        $this->assertNull($summaries->ownSession($context['user'], $first->id)['recorded_activity']['approved_overtime_seconds']);
        $context['user']->forceFill(['email_verified_at' => now('UTC')])->save();
        $context['otherUser']->forceFill(['email_verified_at' => now('UTC')])->save();
        $this->authenticateForApi($context['user']);
        $url = 'https://localhost/api/v1/attendance/me/work-sessions/'.$first->id.'/work-summary';
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson('https://localhost/logout')->assertOk();
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view-own']);
        $this->authenticateForApi($context['otherUser']);
        $this->getJson($url)->assertNotFound();
    }

    public function test_activity_report_is_bounded_and_employee_scoped(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.history.view-own']);
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 09:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-02 10:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->selectWorkspaceForTest($context['user'], $context['user']->roles()->firstOrFail()->name);
        $report = app(WorkModeService::class)->activityReport($context['user'], $context['employee']->id, '2026-12-01', '2026-12-03', 1);
        $this->assertSame(1, $report->total());
        $this->assertSame(3600, $report->items()[0]['activity']['net_recorded_seconds']);
        $this->assertSame(3600, $report->items()[0]['activity']['unknown_or_unverified_seconds']);
        $this->assertSame(0, $report->items()[0]['activity']['approved_overtime_seconds']);
        $this->assertSame('not_ready', $report->items()[0]['work_summary_status']);
        $context['user']->forceFill(['email_verified_at' => now('UTC')])->save();
        $context['otherUser']->forceFill(['email_verified_at' => now('UTC')])->save();
        $this->authenticateForApi($context['user']);
        $endpoint = 'https://localhost/api/v1/attendance/employees/'.$context['employee']->id.'/activity-report';
        $this->getJson($endpoint.'?from=2026-12-01&to=2026-12-03&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.activity.net_recorded_seconds', 3600);
        $this->getJson($endpoint.'?from=2026-12-03&to=2026-12-01')->assertUnprocessable();
        $this->getJson($endpoint.'?from=2026-01-01&to=2026-12-03')->assertUnprocessable();
        $this->get('https://localhost/api/v1/attendance/employees/'.$context['employee']->id.'/activity-export?from=2026-12-01&to=2026-12-03')
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->authenticateForApi($context['otherUser']);
        $this->getJson($endpoint.'?from=2026-12-01&to=2026-12-03')->assertNotFound();
        try {
            app(WorkModeService::class)->activityReport($context['otherUser'], $context['employee']->id, '2026-12-01', '2026-12-03', 1);
            $this->fail('A different employee must not receive this activity report.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_unscheduled_summary_keeps_declared_time_separate_from_approved_overtime(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], [
            'attendance.work-summary.submit-own', 'attendance.history.view-own',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 09:00:00',
            'check_in_source' => 'manual_entry',
            'check_out_at_utc' => '2026-12-02 10:00:00',
            'check_out_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $summary = app(AttendanceWorkSummaryService::class)->submitOwn($context['user'], '2026-12-02', [
            'regular_minutes' => 30,
            'regular_work_summary' => 'Completed regular planning work.',
            'after_hours_minutes' => 30,
            'after_hours_work_summary' => 'Completed extra support work.',
        ]);
        $this->assertSame('submitted', $summary['status']);
        $this->assertSame(30, $summary['regular_minutes']);
        $this->assertSame(30, $summary['after_hours_minutes']);
        $activity = app(WorkModeService::class)->dailySummary($context['user'], $context['employee']->id, '2026-12-02')['activity'];
        $this->assertNull($activity['recorded_outside_schedule_seconds']);
        $this->assertSame(0, $activity['approved_overtime_seconds']);
    }

    public function test_manager_activity_scope_follows_effective_reporting_relationships(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view.department']);
        $modes = app(WorkModeService::class);
        $this->assertThrowsHttpStatus(fn () => $modes->activityReport($context['otherUser'], $context['employee']->id,
            '2026-12-01', '2026-12-03', 20), 404);

        $relationshipId = DB::table('reporting_relationships')->insertGetId([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->assertSame(0, $modes->activityReport($context['otherUser'], $context['employee']->id,
            '2026-12-01', '2026-12-03', 20)->total());

        DB::table('reporting_relationships')->where('id', $relationshipId)
            ->update(['effective_to' => CarbonImmutable::now('UTC')->subMinute()]);
        $this->assertThrowsHttpStatus(fn () => $modes->activityReport($context['otherUser'], $context['employee']->id,
            '2026-12-01', '2026-12-03', 20), 404);
    }

    public function test_office_geofence_and_scheduled_assignment_enforce_scope_and_history(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['organization.employee-offices.manage']);
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view-own']);
        $office = Office::query()->create([
            'code' => $this->code('OFF'), 'name' => 'Second test office',
            'latitude' => 0, 'longitude' => 0, 'geofence_radius_meters' => 100,
        ]);
        $from = CarbonImmutable::now('UTC')->addHour();
        $assignments = app(EmployeeOfficeAssignmentService::class);
        $geofences = app(OfficeGeofenceService::class);
        $this->assertThrowsHttpStatus(fn () => $assignments->assign($context['otherUser'], $context['employee']->id,
            $office->id, $from), 403);
        $this->selectWorkspaceForTest($context['user'], $context['user']->roles()->firstOrFail()->name);
        $scheduled = $assignments->assign($context['user'], $context['employee']->id, $office->id, $from);
        $this->assertSame('scheduled', $scheduled['status']);
        $resolver = app(EmployeeOfficeAssignmentResolver::class);
        $this->assertSame((int) $context['office']->id, $resolver->officeIdAt($context['employee'], $from->subSecond()));
        $this->assertSame((int) $office->id, $resolver->officeIdAt($context['employee'], $from));
        $this->assertSame((int) $context['office']->id, (int) $context['employee']->fresh()->office_id,
            'The legacy office column remains unchanged; effective-dated history is authoritative.');
        $this->assertSame((int) $context['office']->id, (int) $geofences->effectiveOffice($context['employee'], $from->subSecond())->id);
        $this->assertSame((int) $office->id, (int) $geofences->effectiveOffice($context['employee'], $from)->id);
        $this->assertThrowsConflict(fn () => $assignments->assign($context['user'], $context['employee']->id,
            $office->id, $from));
        $location = ['latitude' => 0.0, 'longitude' => 0.0, 'accuracy_meters' => 100.0,
            'captured_at' => $from->toIso8601String()];
        $this->assertSame($office->id, $geofences->verify($context['employee'], $location, $from, $office->id)['office_id']);
        $this->assertThrowsValidation(fn () => $geofences->verify($context['employee'], $location, $from, $context['office']->id));
        $this->assertThrowsValidation(fn () => $geofences->verify($context['employee'],
            array_replace($location, ['longitude' => 1.0]), $from, $office->id));
        $cancelled = $assignments->cancel($context['user'], $context['employee']->id, (int) $scheduled['id']);
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame($context['office']->id, $geofences->effectiveOffice($context['employee'], $from)->id);
    }

    public function test_authorized_location_report_exposes_outcome_without_coordinates(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.history.view-own']);
        $context['user']->forceFill(['email_verified_at' => now('UTC')])->save();
        $this->testConnection->table('attendance_location_records')->insert([
            'employee_id' => $context['employee']->id,
            'system_access_session_id' => null,
            'event_type' => 'login', 'latitude' => 12.9716, 'longitude' => 77.5946,
            'accuracy_meters' => 12, 'captured_at_utc' => '2026-12-02 08:00:00',
            'verification_status' => 'verified', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticateForApi($context['user']);
        $response = $this->getJson('https://localhost/api/v1/attendance/employees/'.$context['employee']->id
            .'/location-events?from=2026-12-02&to=2026-12-02')->assertOk();
        $response->assertJsonPath('data.0.office_id', $context['office']->id)
            ->assertJsonPath('data.0.accuracy_meters', 12)
            ->assertJsonPath('data.0.verification_status', 'verified');
        $this->assertArrayNotHasKey('latitude', $response->json('data.0'));
        $this->assertArrayNotHasKey('longitude', $response->json('data.0'));
    }

    public function test_concurrent_office_assignments_serialize_and_employee_archive_closes_them(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['organization.employee-offices.manage']);
        $role = $context['user']->roles()->firstOrFail();
        $secondOffice = Office::query()->create([
            'code' => $this->code('OFF'), 'name' => 'Assignment race office',
            'latitude' => 0, 'longitude' => 0, 'geofence_radius_meters' => 100,
        ]);
        $effectiveFrom = CarbonImmutable::now('UTC')->subSeconds(10)->startOfSecond();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => 0, 'device_id' => $context['device']->id,
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id], 'offices' => [$context['office']->id, $secondOffice->id],
            'designations' => [$context['designation']->id], 'departments' => [$context['department']->id],
            'role_ids' => [$role->id],
        ];
        $this->testConnection->commit();

        $gate = 'eev_office_'.bin2hex(random_bytes(8));
        $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
        $environment = getenv();
        $environment['TEST_OFFICE_USER_ID'] = (string) $context['user']->id;
        $environment['TEST_OFFICE_EMPLOYEE_ID'] = (string) $context['employee']->id;
        $environment['TEST_OFFICE_ID'] = (string) $secondOffice->id;
        $environment['TEST_OFFICE_FROM'] = $effectiveFrom->toIso8601String();
        $environment['TEST_OFFICE_ROLE_ID'] = (string) $role->id;
        $environment['TEST_OFFICE_ROLE_NAME'] = $role->name;
        $environment['TEST_OFFICE_GATE'] = $gate;
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') exit(2);
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'office_worker', 'database.connections.office_worker' => $connection, 'cache.default' => 'array']);
            Illuminate\Support\Facades\DB::purge('office_worker');
            $db = Illuminate\Support\Facades\DB::connection('office_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) exit(3);
            $request = Illuminate\Http\Request::create('/office-assignment-worker', 'POST');
            $request->attributes->set('workspace.user_id', (int) getenv('TEST_OFFICE_USER_ID'));
            $request->attributes->set('workspace.role_id', (int) getenv('TEST_OFFICE_ROLE_ID'));
            $request->attributes->set('workspace.role_name', getenv('TEST_OFFICE_ROLE_NAME'));
            $request->attributes->set('workspace.invalidated', false);
            $app->instance('request', $request);
            echo "READY\n"; flush();
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_OFFICE_GATE')])->owner !== null) usleep(1000);
            try {
                app(App\Services\Employees\EmployeeOfficeAssignmentService::class)->assign(
                    App\Models\User::findOrFail((int) getenv('TEST_OFFICE_USER_ID')),
                    (int) getenv('TEST_OFFICE_EMPLOYEE_ID'), (int) getenv('TEST_OFFICE_ID'),
                    Carbon\CarbonImmutable::parse(getenv('TEST_OFFICE_FROM'))->utc()
                );
                echo 'ASSIGNED';
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) { echo 'CONFLICT'; }
            catch (Illuminate\Database\QueryException) { echo 'CONFLICT'; }
            PHP;
        $processes = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 30);
                $processes[] = [$process, $pipes];
            }
            foreach ($processes as [, $pipes]) {
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            $outcomes = [];
            foreach ($processes as [$process, $pipes]) {
                $outcomes[] = trim(stream_get_contents($pipes[1]));
                $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('', $error);
                $this->assertSame(0, proc_close($process));
            }
            $this->assertEqualsCanonicalizing(['ASSIGNED', 'CONFLICT'], $outcomes);
            $assignment = $this->testConnection->table('employee_office_assignments')
                ->where('employee_id', $context['employee']->id)->sole();
            $this->assertSame((int) $secondOffice->id, (int) $assignment->office_id);
            $this->assertThrowsHttpStatus(fn () => app(EmployeeOfficeAssignmentService::class)->assign(
                $context['user'], $context['employee']->id, $context['office']->id, $effectiveFrom), 409);
            $this->assertSame(1, $this->testConnection->table('employee_office_assignments')
                ->where('employee_id', $context['employee']->id)->count());

            $archiveAt = CarbonImmutable::now('UTC')->addMinute();
            $active = app(EmployeeOfficeAssignmentService::class)->assign($context['user'], $context['employee']->id,
                $context['office']->id, CarbonImmutable::now('UTC')->subSeconds(2));
            $future = app(EmployeeOfficeAssignmentService::class)->assign($context['user'], $context['employee']->id,
                $secondOffice->id, $archiveAt->addMinute());
            app(EmployeeArchiveService::class)->archive($context['employee']->id, $archiveAt, $context['user']);
            $this->assertSame($archiveAt->format('Y-m-d H:i:s'), substr((string) $this->testConnection
                ->table('employee_office_assignments')->where('id', $active['id'])->value('effective_to_utc'), 0, 19));
            $this->assertSame('cancelled', $this->testConnection->table('employee_office_assignments')
                ->where('id', $future['id'])->value('status'));
        } finally {
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            foreach ($processes as [$process, $pipes]) {
                if (is_resource($process)) {
                    foreach (array_slice($pipes, 1) as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
            }
        }
    }

    public function test_work_mode_constraints_scopes_logout_and_account_invalidation(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'attendance.history.view-own']);
        $this->grantWorkspace($context['otherUser'], ['attendance.history.view.team']);
        $ownerRole = $context['user']->roles()->firstOrFail();
        $otherRole = $context['otherUser']->roles()->firstOrFail();
        $this->selectWorkspaceForTest($context['user'], $ownerRole->name);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $modes = app(WorkModeService::class);
        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:10:00', 'UTC'));
            $system = $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            $this->selectWorkspaceForTest($context['otherUser'], $otherRole->name);
            $this->assertThrowsHttpStatus(fn () => $modes->history($context['otherUser'], $context['employee']->id, null, 20), 404);
            $this->selectWorkspaceForTest($context['user'], $ownerRole->name);
            $this->assertQueryFails(fn () => $this->testConnection->table('attendance_work_mode_intervals')->insert([
                'attendance_day_id' => $day->id, 'attendance_session_id' => $session->id,
                'employee_id' => $context['employee']->id, 'started_by_user_id' => $context['user']->id,
                'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-02 06:11:00',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]));

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:20:00', 'UTC'));
            $modes->closeForUser($context['user'], 'logout');
            $this->assertSame('logout', $system->fresh()->ended_reason);
            $this->assertNull($modes->current($context['user'], $session->id));
            $this->assertNull($session->fresh()->check_out_at_utc);
            $this->assertQueryFails(fn () => $this->testConnection->table('attendance_work_mode_intervals')->insert([
                'attendance_day_id' => $day->id, 'attendance_session_id' => $session->id,
                'employee_id' => $context['otherEmployee']->id, 'started_by_user_id' => $context['user']->id,
                'mode' => 'SYSTEM_WORK', 'started_at_utc' => '2026-12-02 06:21:00',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]));
            $this->assertQueryFails(fn () => $this->testConnection->table('attendance_work_mode_intervals')->insert([
                'attendance_day_id' => $day->id, 'attendance_session_id' => $session->id,
                'employee_id' => $context['employee']->id, 'started_by_user_id' => $context['user']->id,
                'mode' => 'NON_SYSTEM_WORK', 'started_at_utc' => '2026-12-02 06:21:00',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]));
            try {
                $system->fresh()->forceFill(['description' => 'Attempted historical edit.'])->save();
                $this->fail('Closed work-mode history must be immutable through the application model.');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }

            $next = $modes->switch($context['user'], $session->id, [
                'mode' => 'NON_SYSTEM_WORK', 'non_system_category' => 'physical_documentation',
                'description' => 'Prepared signed physical records.',
            ], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:30:00', 'UTC'));
            $modes->closeForUser($context['user'], 'access_revoked');
            $this->assertSame('access_revoked', $next->fresh()->ended_reason);
            $last = $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            $context['user']->account_status = 'suspended';
            $context['user']->save();
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 06:40:00', 'UTC'));
            $modes->closeForUser($context['user'], 'account_inactive');
            $this->assertSame('account_inactive', $last->fresh()->ended_reason);
            $this->assertThrowsHttpStatus(fn () => $modes->switch($context['user'], $session->id, ['mode' => 'NON_SYSTEM_WORK',
                'non_system_category' => 'meeting', 'description' => 'Should be denied.'], $this->desktopExemptionRequest($context)), 403);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_break_and_location_foreign_keys_reject_cross_employee_links_and_invalid_break_state(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 06:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);

        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_break_sessions')->insert([
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'employee_id' => $context['otherEmployee']->id,
            'started_by_user_id' => $context['user']->id,
            'break_type' => 'scheduled',
            'started_at_utc' => '2026-12-02 06:15:00',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_break_sessions')->insert([
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'employee_id' => $context['employee']->id,
            'started_by_user_id' => $context['user']->id,
            'break_type' => 'scheduled',
            'started_at_utc' => '2026-12-02 06:15:00',
            'status' => 'ended',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
        $this->assertQueryFails(fn () => $this->testConnection->table('attendance_location_records')->insert([
            'employee_id' => $context['otherEmployee']->id,
            'attendance_session_id' => $session->id,
            'system_access_session_id' => null,
            'approved_work_location_id' => null,
            'event_type' => 'attendance_checkin',
            'captured_at_utc' => '2026-12-02 06:00:00',
            'verification_status' => 'pending',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));
    }

    public function test_reconciliation_is_idempotent_keeps_sources_separate_and_never_marks_absence(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], [
            'attendance.reconciliation.run',
            'attendance.history.view.all',
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);

        $reconciler = app(AttendanceReconciliationService::class);
        $first = $reconciler->reconcile($context['user'], (int) $day->getKey());
        $second = $reconciler->reconcile($context['user'], (int) $day->getKey());

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame('partial', $second->biometric_status);
        $this->assertSame('missing', $second->system_session_status);
        $this->assertSame('missing', $second->tcr_status);
        $this->assertSame('review_required', $second->result_status);
        $this->assertSame(1, $this->testConnection->table('attendance_reconciliations')
            ->where('attendance_day_id', $day->getKey())->count());
        $this->assertSame(4, $this->testConnection->table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())->count());
        $this->assertSame(3, $this->testConnection->table('biometric_attendance_punches')
            ->whereIn('id', [$context['punches'][0], $context['punches'][1], $context['otherPunch']])->count());

        AttendanceSession::query()->create([
            'attendance_day_id' => $day->getKey(),
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'check_out_at_utc' => '2026-12-01 00:30:00',
            'check_out_source' => 'biometric',
            'check_out_punch_id' => $context['punches'][1],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $this->testConnection->table('system_access_sessions')->insert([
            'employee_id' => $context['employee']->id,
            'session_fingerprint' => hash('sha256', $this->code('SESSION')),
            'logged_in_at_utc' => '2026-11-30 16:20:00',
            'logged_out_at_utc' => '2026-12-01 00:40:00',
            'status' => 'closed',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('daily_tcr_reports')->insert([
            'employee_id' => $context['employee']->id,
            'submitted_by_user_id' => $context['user']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
            'version' => 1,
            'status' => 'submitted',
            'submitted_at_utc' => '2026-12-01 01:00:00',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $reconciled = $reconciler->reconcile($context['user'], (int) $day->getKey());
        $this->assertSame('present', $reconciled->biometric_status);
        $this->assertSame('present', $reconciled->system_session_status);
        $this->assertSame('submitted', $reconciled->tcr_status);
        $this->assertSame('verified', $reconciled->result_status);
        $this->assertSame('verified', $reconciled->system_status);
        $this->assertSame(4, $this->testConnection->table('attendance_exceptions')
            ->where('attendance_day_id', $day->getKey())
            ->where('status', 'resolved')
            ->count());
    }

    public function test_reconciliation_decisions_require_explicit_hr_permission_and_lock_versioned_records(): void
    {
        $context = $this->createContext();
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $now = CarbonImmutable::now('UTC');
        $id = $this->testConnection->table('attendance_reconciliations')->insertGetId([
            'attendance_day_id' => $day->id, 'employee_id' => $context['employee']->id,
            'biometric_status' => 'present', 'system_session_status' => 'present', 'tcr_status' => 'submitted',
            'result_status' => 'review_required', 'system_status' => 'review_required', 'rules_version' => 1,
            'reconciled_at_utc' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->grantWorkspace($context['user'], ['attendance.history.view.all']);
        $this->actingAs($context['user'])->postJson('https://localhost/api/v1/attendance/reconciliations/'.$id.'/decision', [
            'final_status' => 'verified', 'expected_version' => 0,
        ])->assertForbidden();

        $reviewer = $context['otherUser'];
        $this->grantWorkspace($reviewer, ['attendance.history.view.all', 'attendance.reconciliation.review']);
        $this->actingAs($reviewer)->postJson('https://localhost/api/v1/attendance/reconciliations/'.$id.'/decision', [
            'final_status' => 'verified', 'expected_version' => 0,
        ])->assertStatus(422);
        $this->postJson('https://localhost/api/v1/attendance/reconciliations/'.$id.'/decision', [
            'final_status' => 'exception', 'reason' => 'Biometric evidence requires HR review.', 'expected_version' => 0,
        ])->assertOk()->assertJsonPath('data.final_status', 'exception')->assertJsonPath('data.decision_version', 1);

        $this->postJson('https://localhost/api/v1/attendance/reconciliations/'.$id.'/decision', [
            'final_status' => 'exception', 'expected_version' => 1,
        ])->assertStatus(409);
        $this->assertSame(1, $this->testConnection->table('audit_logs')->where('action', 'attendance.reconciliation.overridden')
            ->where('entity_id', $id)->count());
    }

    public function test_reconciliation_rules_publish_as_complete_versions(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.reconciliation.rules.manage']);
        $rules = app(\App\Services\Attendance\AttendanceReconciliationRuleEngine::class)->defaults();

        $this->actingAs($context['user'])->putJson('https://localhost/api/v1/attendance/reconciliation-rules', [
            'rules' => $rules,
        ])->assertCreated()->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'active');
        $this->putJson('https://localhost/api/v1/attendance/reconciliation-rules', [
            'rules' => array_slice($rules, 0, 7),
        ])->assertStatus(422);
        $this->assertSame(1, $this->testConnection->table('attendance_reconciliation_rule_sets')->where('status', 'active')->count());
    }

    public function test_correction_review_is_scoped_blocks_self_approval_and_preserves_raw_punch_evidence(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.corrections.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-11-30 16:30:00',
            'check_in_source' => 'biometric',
            'check_in_punch_id' => $context['punches'][0],
            'check_out_at_utc' => '2026-12-01 00:30:00',
            'check_out_source' => 'biometric',
            'check_out_punch_id' => $context['punches'][1],
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $corrections = app(AttendanceCorrectionService::class);
        $request = $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'proposed_at_utc' => '2026-11-30T16:40:00Z',
            'reason' => 'Correct a verified device timestamp variance.',
        ]);

        $this->assertSame('pending', $request->status);
        $this->assertSame('2026-11-30 16:30:00.000000', $request->original_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('2026-11-30 16:30:00.000000', $this->testConnection->table('biometric_attendance_punches')
            ->where('id', $context['punches'][0])->value('occurred_at_utc'));
        $this->assertThrowsConflict(fn () => $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'proposed_at_utc' => '2026-11-30T16:41:00Z',
            'reason' => 'A duplicate pending correction.',
        ]));
        $this->assertThrowsHttpStatus(
            fn () => $corrections->review($context['user'], (int) $request->getKey(), 'approved'),
            403,
        );

        $reviewer = $this->createUser('reviewer');
        $this->grantWorkspace($reviewer, [
            'attendance.history.view.all',
            'attendance.corrections.review.all',
        ]);
        $approved = $corrections->review($reviewer, (int) $request->getKey(), 'approved', 'Evidence reviewed.');

        $session->refresh();
        $this->assertSame('approved', $approved->status);
        $this->assertSame((int) $reviewer->getKey(), (int) $approved->reviewed_by_user_id);
        $this->assertSame('2026-11-30 16:40:00.000000', $session->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('approved_correction', $session->check_in_source);
        $this->assertSame((int) $context['punches'][0], (int) $session->check_in_punch_id);
        $this->assertSame('2026-11-30 16:30:00.000000', $this->testConnection->table('biometric_attendance_punches')
            ->where('id', $context['punches'][0])->value('occurred_at_utc'));
        $this->assertSame(1, $this->testConnection->table('audit_logs')
            ->where('entity_type', 'attendance_correction_request')
            ->where('entity_id', $request->getKey())
            ->where('action', 'attendance.correction.approved')
            ->count());
        $this->assertThrowsConflict(fn () => $corrections->review($reviewer, (int) $request->getKey(), 'approved'));
    }

    public function test_hr_cannot_open_or_rewrite_an_open_manual_checkin_without_a_live_device_or_exemption(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['attendance.corrections.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => now('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => null,
            'check_out_at_utc' => null,
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
            'status' => 'active',
        ]);
        $corrections = app(AttendanceCorrectionService::class);
        $request = $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'add',
            'proposed_at_utc' => CarbonImmutable::now('UTC')->subMinute()->toIso8601String(),
            'reason' => 'Recover a missing active check-in boundary.',
        ]);
        $reviewer = $this->createUser('manual-entry-reviewer');
        $this->grantWorkspace($reviewer, ['attendance.history.view.all', 'attendance.corrections.review.all']);

        $this->assertThrowsHttpStatus(
            fn () => $corrections->review($reviewer, (int) $request->getKey(), 'approved'),
            409,
        );
        $this->assertNull($session->fresh()->check_in_at_utc);
        $this->assertSame('pending', $request->fresh()->status);

        $now = CarbonImmutable::now('UTC');
        $deviceId = DB::table('desktop_devices')->insertGetId([
            'employee_id' => $context['employee']->id,
            'device_name' => 'Employee paired desktop',
            'access_token_id' => 901,
            'credential_expires_at_utc' => $now->addDays(30)->format('Y-m-d H:i:s.u'),
            'last_heartbeat_at_utc' => $now->format('Y-m-d H:i:s.u'),
            'status' => 'active',
        ]);

        $approved = $corrections->review($reviewer, (int) $request->getKey(), 'approved');
        $this->assertSame('approved', $approved->status);
        $this->assertSame('approved_correction', $session->fresh()->check_in_source);
        $this->assertNotNull($session->fresh()->desktop_device_id);
        $this->assertTrue((bool) $session->fresh()->desktop_pairing_enforced);

        $checkedInAt = $session->fresh()->check_in_at_utc;
        $change = $corrections->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $session->id,
            'boundary' => 'check_in',
            'action' => 'change',
            'proposed_at_utc' => CarbonImmutable::now('UTC')->subSeconds(30)->toIso8601String(),
            'reason' => 'Correct the open check-in boundary after the desktop disconnected.',
        ]);
        DB::table('desktop_devices')->where('id', $deviceId)->update(['status' => 'revoked']);
        $this->assertThrowsHttpStatus(
            fn () => $corrections->review($reviewer, (int) $change->getKey(), 'approved'),
            409,
        );
        $this->assertSame($checkedInAt->format('Y-m-d H:i:s.u'), $session->fresh()->check_in_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertSame('pending', $change->fresh()->status);
    }

    public function test_team_attendance_scope_requires_an_effective_team_lead_assignment(): void
    {
        $context = $this->createContext();
        $thirdUser = $this->createUser('third');
        $thirdEmployee = $this->createEmployee($thirdUser, $context['designation'], $context['office']);
        $team = $this->testConnection->table('teams')->insertGetId([
            'department_id' => $context['department']->id,
            'office_id' => $context['office']->id,
            'code' => $this->code('TEAM'),
            'name' => 'Attendance leader scope test team',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $otherTeam = $this->testConnection->table('teams')->insertGetId([
            'department_id' => $context['department']->id,
            'office_id' => $context['office']->id,
            'code' => $this->code('TEAM'),
            'name' => 'Attendance unrelated scope test team',
            'status' => 'active',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $effectiveFrom = CarbonImmutable::now('UTC')->subDay();
        foreach ([[$team, $context['employee']], [$team, $context['otherEmployee']], [$otherTeam, $thirdEmployee]] as [$teamId, $member]) {
            $this->testConnection->table('team_members')->insert([
                'employee_id' => $member->id,
                'team_id' => $teamId,
                'membership_type' => 'primary',
                'status' => 'active',
                'effective_from' => $effectiveFrom,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        }
        $this->testConnection->table('team_lead_assignments')->insert([
            'team_id' => $team,
            'employee_id' => $context['employee']->id,
            'assigned_by_user_id' => $context['user']->id,
            'status' => 'active',
            'effective_from' => $effectiveFrom,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->grantWorkspace($context['user'], ['attendance.history.view.team']);

        $visibleIds = app(AttendanceAuthorization::class)->viewableEmployees($context['user'])
            ->pluck('employees.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->assertEqualsCanonicalizing([$context['employee']->id, $context['otherEmployee']->id], $visibleIds);

        $this->grantWorkspace($context['otherUser'], ['attendance.history.view.team']);
        $nonLeaderIds = app(AttendanceAuthorization::class)->viewableEmployees($context['otherUser'])->pluck('employees.id')->all();
        $this->assertSame([], $nonLeaderIds);
    }

    public function test_department_attendance_scope_does_not_include_other_departments(): void
    {
        $context = $this->createContext();
        $otherDepartment = Department::query()->create([
            'code' => $this->code('DEP'),
            'name' => 'Attendance unrelated department',
        ]);
        $otherDesignation = Designation::query()->create([
            'department_id' => $otherDepartment->id,
            'code' => $this->code('DSG'),
            'name' => 'Attendance unrelated designation',
        ]);
        $outsideEmployee = $this->createEmployee(
            $this->createUser('outside-department'),
            $otherDesignation,
            $context['office'],
        );
        $this->grantWorkspace($context['user'], ['attendance.history.view.department']);

        $authorization = app(AttendanceAuthorization::class);
        $visibleIds = $authorization->viewableEmployees($context['user'])
            ->pluck('employees.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->assertEqualsCanonicalizing(
            [$context['employee']->id, $context['otherEmployee']->id],
            $visibleIds,
        );
        $this->assertThrowsHttpStatus(
            fn () => $authorization->assertCanViewEmployee($context['user'], $outsideEmployee),
            404,
        );
    }

    public function test_overtime_submission_uses_multiple_owned_closed_sessions_and_partial_approval_is_scoped(): void
    {
        $context = $this->createContext();
        $this->grantWorkspace($context['user'], ['overtime.requests.manage-own', 'overtime.requests.review.direct', 'attendance.corrections.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-11-30',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $sessions = [];
        foreach ([['2026-12-01 00:35:00', '2026-12-01 01:35:00'], ['2026-12-01 02:00:00', '2026-12-01 03:00:00']] as $index => [$in, $out]) {
            $sessions[] = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $context['employee']->id,
                'session_number' => $index + 1,
                'check_in_at_utc' => $in,
                'check_in_source' => 'manual_entry',
                'check_out_at_utc' => $out,
                'check_out_source' => 'manual_entry',
                'work_mode' => $index === 0 ? 'office' : 'remote',
                'office_id' => $index === 0 ? $context['office']->id : null,
            ]);
        }
        $service = app(OvertimeRequestService::class);
        $input = [
            'attendance_day_id' => $day->id,
            'attendance_session_ids' => array_map(fn ($session) => $session->id, $sessions),
            'requested_minutes' => 100,
            'reason' => 'Completed urgent assigned work after the regular shift.',
            'regular_work_summary' => 'Completed assigned tasks during the scheduled shift.',
            'overtime_work_summary' => 'Resolved the urgent customer issue after the scheduled shift.',
        ];
        $this->assertThrowsValidation(fn () => $service->submit($context['user'], array_replace($input, ['regular_work_summary' => '  '])));
        $request = $service->submit($context['user'], $input);
        $this->assertSame('submitted', $request->status);
        $this->assertSame(120, $request->eligible_minutes);
        $this->assertSame(2, $this->testConnection->table('overtime_request_sessions')->where('overtime_request_id', $request->id)->count());
        $report = $request->latestWorkReport;
        $this->assertSame($input['regular_work_summary'], $report->regular_work_summary);
        $this->assertSame($input['overtime_work_summary'], $report->work_summary);
        $this->assertSame(120, $report->reported_minutes);
        $ownerRequest = Request::create('/api/v1/overtime/me/requests', 'GET');
        $ownerRequest->setUserResolver(fn () => $context['user']);
        $ownerPayload = json_decode(app(OvertimeRequestController::class)->own($ownerRequest, $service)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['regular_work_summary'], $ownerPayload['data'][0]['regular_work_summary']);
        $this->assertSame($input['overtime_work_summary'], $ownerPayload['data'][0]['overtime_work_summary']);
        $this->assertThrowsConflict(fn () => $service->submit($context['user'], $input));
        $this->assertThrowsHttpStatus(fn () => $service->decide($context['user'], $request->id, 'approved', 100, null), 403);
        $correction = app(AttendanceCorrectionService::class)->request($context['user'], [
            'attendance_day_id' => $day->id,
            'attendance_session_id' => $sessions[0]->id,
            'boundary' => 'check_out',
            'action' => 'change',
            'proposed_at_utc' => '2026-12-01T01:40:00Z',
            'reason' => 'Review a recorded device boundary after overtime submission.',
        ]);
        $this->grantWorkspace($context['otherUser'], ['overtime.requests.review.direct', 'attendance.corrections.review.all']);
        $this->assertThrowsHttpStatus(fn () => $service->decide($context['otherUser'], $request->id, 'approved', 100, null), 404);
        $this->assertThrowsConflict(fn () => app(AttendanceCorrectionService::class)->review($context['otherUser'], $correction->id, 'approved'));

        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $context['employee']->id,
            'reports_to_employee_id' => $context['otherEmployee']->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDay(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $context['otherUser']->forceFill(['email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC')])->save();
        $this->testConnection->table('notification_rules')->insert([
            'code' => 'REM-'.strtoupper($this->suffix()), 'version' => 1, 'event_key' => 'approval.reminder',
            'channels' => json_encode(['in_app']), 'recipient_rules' => json_encode(['reporting_manager']),
            'conditions' => json_encode(['after_minutes' => 5, 'repeat_minutes' => 60]),
            'status' => 'active', 'enabled' => true, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')
            ->where('request_id', $request->id)->update(['requested_at_utc' => CarbonImmutable::now('UTC')->subMinutes(12)]);
        $reminders = app(ApprovalReminderService::class);
        $this->assertGreaterThanOrEqual(1, $reminders->run());
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, $this->testConnection->table('notifications')->where('category', 'overtime')
            ->where('reference_type', 'overtime_request')->where('reference_id', $request->id)
            ->where('notifiable_id', $context['otherUser']->id)->count());
        $this->assertSame(1, $service->reviewQueue($context['otherUser'], 20)->total());
        $reviewRequest = Request::create('/api/v1/overtime/requests/review-queue', 'GET');
        $reviewRequest->setUserResolver(fn () => $context['otherUser']);
        $queueResponse = app(OvertimeRequestController::class)->reviewQueue($reviewRequest, $service);
        $queuePayload = json_decode($queueResponse->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($input['regular_work_summary'], $queuePayload['data'][0]['regular_work_summary']);
        $this->assertSame($input['overtime_work_summary'], $queuePayload['data'][0]['overtime_work_summary']);
        $central = app(CentralApprovalService::class);
        $this->assertSame(1, $central->counts($context['otherUser'])['by_category']['overtime']);
        $this->assertSame($request->id, $central->queue($context['otherUser'], ['category' => 'overtime'])['data'][0]['request_id']);
        $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')
            ->where('request_id', $request->id)->update(['assigned_to_user_id' => $context['user']->id]);
        $this->assertThrowsHttpStatus(fn () => $service->decide($context['otherUser'], $request->id, 'approved', 70, 'Review'), 403);
        $this->assertSame(0, $central->counts($context['otherUser'])['by_category']['overtime'] ?? 0);
        $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')
            ->where('request_id', $request->id)->update(['assigned_to_user_id' => null]);
        $approved = $service->decide($context['otherUser'], $request->id, 'approved', 70, 'Verified the completed work.');
        $this->assertSame('approved', $approved->status);
        $this->assertSame(0, $reminders->run());
        $this->assertSame(70, $approved->approved_minutes);
        $this->assertSame($input['overtime_work_summary'], $approved->fresh()->latestWorkReport->work_summary);
        $this->assertSame(1, $this->testConnection->table('overtime_work_reports')->where('overtime_request_id', $request->id)->count());
        $this->assertSame(2, $this->testConnection->table('approval_record_history')->where('approval_record_id',
            $this->testConnection->table('approval_records')->where('request_type', 'overtime_request')->where('request_id', $request->id)->value('id'))->count());
        $this->assertThrowsConflict(fn () => $service->decide($context['otherUser'], $request->id, 'approved', 80, null));
        $this->assertThrowsConflict(fn () => app(AttendanceCorrectionService::class)->review($context['otherUser'], $correction->id, 'approved'));
        $this->assertQueryFails(fn () => $this->testConnection->table('overtime_requests')->where('id', $request->id)->update(['approved_minutes' => 121]));
    }

    public function test_desktop_enrollment_and_activity_sync_are_single_use_and_server_authoritative(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'desktop.devices.manage-own']);
        $workspaceRoleName = (string) $context['user']->roles()->where('roles.guard_name', 'web')->value('roles.name');
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 08:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $base = CarbonImmutable::parse('2026-12-02 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($base);

        try {
            $modes = app(WorkModeService::class);
            $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));

            $expiredUuid = (string) Str::uuid();
            $this->authenticateForApi($context['user']);
            $expiredEnrollment = $this->postJson('https://localhost/api/v1/desktop/enrollments', [
                'client_device_uuid' => $expiredUuid,
                'device_name' => 'Isolated desktop expiry test',
                'platform' => 'windows',
                'app_version' => 'test',
            ])->assertCreated();
            $expiredDeviceId = (int) $expiredEnrollment->json('data.device_id');
            $expiredCode = (string) $expiredEnrollment->json('data.pairing_code');
            $this->assertTrue(hash_equals(
                hash('sha256', $expiredCode),
                (string) $this->testConnection->table('desktop_devices')->where('id', $expiredDeviceId)->value('enrollment_token_hash'),
            ));

            CarbonImmutable::setTestNow($base->addMinutes(6));
            $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
                'pairing_code' => $expiredCode,
                'client_device_uuid' => $expiredUuid,
            ])->assertUnprocessable();
            $this->assertSame('pending', $this->testConnection->table('desktop_devices')->where('id', $expiredDeviceId)->value('status'));

            $deviceUuid = (string) Str::uuid();
            $this->authenticateForApi($context['user']);
            $enrollment = $this->postJson('https://localhost/api/v1/desktop/enrollments', [
                'client_device_uuid' => $deviceUuid,
                'device_name' => 'Isolated desktop synchronization test',
                'platform' => 'windows',
                'app_version' => 'test',
            ])->assertCreated();
            $deviceId = (int) $enrollment->json('data.device_id');
            $pairingCode = (string) $enrollment->json('data.pairing_code');

            $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
                'pairing_code' => $pairingCode,
                'client_device_uuid' => (string) Str::uuid(),
            ])->assertUnprocessable();

            $consumed = $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
                'pairing_code' => $pairingCode,
                'client_device_uuid' => $deviceUuid,
            ])->assertCreated();
            $accessToken = (string) $consumed->json('data.access_token');
            $tokenParts = explode('|', $accessToken, 2);
            $this->assertSame(2, count($tokenParts));
            $tokenRecord = $this->testConnection->table('personal_access_tokens')->where('id', (int) ($tokenParts[0] ?? 0))->first();
            $this->assertNotNull($tokenRecord);
            $this->assertTrue(hash_equals((string) $tokenRecord->token, hash('sha256', (string) ($tokenParts[1] ?? ''))));
            $this->assertSame(['desktop:companion'], json_decode($tokenRecord->abilities, true, flags: JSON_THROW_ON_ERROR));
            $this->assertNull($this->testConnection->table('desktop_devices')->where('id', $deviceId)->value('enrollment_token_hash'));
            $this->assertSame('active', $this->testConnection->table('desktop_devices')->where('id', $deviceId)->value('status'));
            $systemAccessSessionId = $this->bindDesktopSession($context['user'], $deviceId, (int) ($tokenParts[0] ?? 0));

            $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
                'pairing_code' => $pairingCode,
                'client_device_uuid' => $deviceUuid,
            ])->assertUnprocessable();

            Auth::forgetGuards();
            config()->set('desktop.idle_threshold_seconds', 240);
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/heartbeat', [
                'activity_state' => 'system_active',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
                'idle_threshold_seconds' => 60,
            ])->assertUnprocessable();
            $heartbeat = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/heartbeat', [
                'activity_state' => 'system_active',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ])->assertOk();
            $lease = $heartbeat->json('data.offline_authorization');
            $this->assertSame(240, $heartbeat->json('data.idle_threshold_seconds'));
            $this->assertTrue($heartbeat->json('data.authorized_for_collection'));
            $businessTimezone = (string) config('app.business_timezone', 'Asia/Kolkata');
            $serverNow = CarbonImmutable::parse($heartbeat->json('data.server_now_utc'))->utc();
            $businessDayStart = $serverNow->setTimezone($businessTimezone)->startOfDay();
            $this->assertSame($businessTimezone, $heartbeat->json('data.business_timezone'));
            $this->assertSame($businessDayStart->utc()->format('Y-m-d\\TH:i:s.u\\Z'), $heartbeat->json('data.business_day_start_utc'));
            $this->assertSame($businessDayStart->addDay()->utc()->format('Y-m-d\\TH:i:s.u\\Z'), $heartbeat->json('data.business_day_end_utc'));
            $this->assertTrue(app(OfflineAuthorizationLease::class)->verify($lease));
            $leaseStart = CarbonImmutable::parse($lease['issued_at_utc'])->utc();

            $intervals = [];
            $expectedEventIds = [];
            for ($index = 0; $index < 50; $index++) {
                $eventId = (string) Str::uuid();
                $start = $leaseStart->addSeconds($index * 5);
                $intervals[] = [
                    'client_event_uuid' => $eventId,
                    'activity_state' => $index % 2 === 0 ? 'system_active' : 'system_idle',
                    'connection_state' => $index === 1 ? 'offline' : 'connected',
                    ... ($index === 2 ? ['end_reason' => 'segment_limit'] : []),
                    'started_at_utc' => $start->format('Y-m-d\\TH:i:s.u\\Z'),
                    'ended_at_utc' => $start->addSeconds(5)->format('Y-m-d\\TH:i:s.u\\Z'),
                ];
                $expectedEventIds[] = $eventId;
            }

            $batch = [
                'attendance_session_id' => (int) $session->id,
                'offline_lease' => $lease,
                'intervals' => array_reverse($intervals),
            ];
            $clientThresholdOverride = $batch;
            $clientThresholdOverride['idle_threshold_seconds'] = 60;
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $clientThresholdOverride)->assertUnprocessable();
            $clientThresholdOverride = $batch;
            $clientThresholdOverride['intervals'][0]['idle_threshold_seconds'] = 60;
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $clientThresholdOverride)->assertUnprocessable();
            $this->assertSame(0, $this->testConnection->table('desktop_activity_intervals')->where('desktop_device_id', $deviceId)->count());
            CarbonImmutable::setTestNow($leaseStart->addSeconds(252));
            $leaseExpiresAt = CarbonImmutable::parse($lease['expires_at_utc'])->utc();
            $this->assertSame($deviceId, (int) $lease['device_id']);
            $this->assertSame((int) $context['employee']->id, (int) $lease['employee_id']);
            $this->assertGreaterThan(0, (int) $lease['system_access_session_id']);
            $this->assertSame((int) $session->id, (int) $lease['attendance_session_id']);
            $this->assertFalse((int) $lease['device_id'] !== $deviceId);
            $this->assertFalse((int) $lease['employee_id'] !== (int) $context['employee']->id);
            $this->assertFalse((int) $lease['system_access_session_id'] < 1);
            $this->assertFalse((int) $lease['attendance_session_id'] !== (int) $batch['attendance_session_id']);
            $this->assertTrue($leaseExpiresAt->greaterThan($leaseStart));
            $maximumLeaseMicros = (int) config('desktop.offline_authorization_minutes', 5) * 60 * 1_000_000;
            $this->assertFalse(($leaseExpiresAt->getPreciseTimestamp(6) - $leaseStart->getPreciseTimestamp(6)) > $maximumLeaseMicros);
            $maximumSkew = (int) config('desktop.maximum_future_skew_seconds', 30);
            $this->assertFalse($leaseStart->greaterThan(CarbonImmutable::now('UTC')->addSeconds($maximumSkew)));
            $firstSync = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $batch)->assertOk();
            $this->assertSame($expectedEventIds, $firstSync->json('data.accepted_event_uuids'));
            $this->assertSame([], $firstSync->json('data.duplicate_event_uuids'));
            $this->assertSame(50, $this->testConnection->table('desktop_activity_intervals')->where('desktop_device_id', $deviceId)->count());
            $this->assertSame(1, $this->testConnection->table('desktop_activity_intervals')
                ->where('desktop_device_id', $deviceId)->where('connectivity_state', 'offline')->count());
            $this->assertSame('segment_limit', $this->testConnection->table('desktop_activity_intervals')
                ->where('client_event_uuid', $intervals[2]['client_event_uuid'])->value('client_end_reason'));

            $retry = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $batch)->assertOk();
            $this->assertSame([], $retry->json('data.accepted_event_uuids'));
            $this->assertSame($expectedEventIds, $retry->json('data.duplicate_event_uuids'));

            $legacyEvent = $intervals[0];
            $legacyCanonical = [
                'lease_id' => (string) $lease['lease_id'],
                'attendance_session_id' => (int) $lease['attendance_session_id'],
                'client_event_uuid' => $legacyEvent['client_event_uuid'],
                'activity_state' => $legacyEvent['activity_state'],
                'started_at_utc' => CarbonImmutable::parse($legacyEvent['started_at_utc'])->utc()->format('Y-m-d H:i:s.u'),
                'ended_at_utc' => CarbonImmutable::parse($legacyEvent['ended_at_utc'])->utc()->format('Y-m-d H:i:s.u'),
            ];
            $this->testConnection->table('desktop_activity_intervals')->where('client_event_uuid', $legacyEvent['client_event_uuid'])
                ->update(['payload_hash' => hash('sha256', json_encode($legacyCanonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))]);
            $legacyRetry = $legacyEvent;
            unset($legacyRetry['connection_state']);
            $legacyReplay = app(DesktopActivitySyncService::class)->sync(
                $context['user'],
                DesktopDevice::query()->findOrFail($deviceId),
                [
                    'attendance_session_id' => (int) $session->id,
                    'offline_lease' => $lease,
                    'intervals' => [$legacyRetry],
                ],
                (int) ($tokenParts[0] ?? 0),
            );
            $this->assertSame([$legacyEvent['client_event_uuid']], $legacyReplay['duplicate_event_uuids']);

            $tamperedReplay = $batch;
            $tamperedReplay['intervals'][0]['activity_state'] = $tamperedReplay['intervals'][0]['activity_state'] === 'system_active'
                ? 'system_idle'
                : 'system_active';
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $tamperedReplay)->assertStatus(409);
            $tamperedConnectivity = $batch;
            $tamperedConnectivity['intervals'][0]['connection_state'] = $tamperedConnectivity['intervals'][0]['connection_state'] === 'offline'
                ? 'connected'
                : 'offline';
            $this->assertThrowsConflict(fn () => app(DesktopActivitySyncService::class)->sync(
                $context['user'],
                DesktopDevice::query()->findOrFail($deviceId),
                $tamperedConnectivity,
                (int) ($tokenParts[0] ?? 0),
            ));

            $foreignSessionBatch = $batch;
            $foreignSessionBatch['attendance_session_id'] = $session->id + 100000;
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $foreignSessionBatch)->assertUnprocessable();

            CarbonImmutable::setTestNow($leaseStart->addSeconds(260));
            app(SystemAccessSessionService::class)->touchActiveSession($context['user'], request());
            $this->selectWorkspaceForTest($context['user'], $workspaceRoleName);
            $modes->switch($context['user'], $session->id, [
                'mode' => 'NON_SYSTEM_WORK',
                'non_system_category' => 'meeting',
                'description' => 'Declared test meeting; not desktop activity.',
            ], $this->desktopExemptionRequest($context));
            $nonSystemHeartbeat = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/heartbeat', [
                'activity_state' => 'system_active',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ])->assertOk();
            $this->assertSame('non_system_work', $nonSystemHeartbeat->json('data.work_state'));
            $this->assertFalse($nonSystemHeartbeat->json('data.authorized_for_collection'));

            $outsideModeBatch = $batch;
            $outsideModeBatch['intervals'] = [[
                'client_event_uuid' => (string) Str::uuid(),
                'activity_state' => 'system_active',
                'started_at_utc' => $leaseStart->addSeconds(261)->format('Y-m-d\\TH:i:s.u\\Z'),
                'ended_at_utc' => $leaseStart->addSeconds(266)->format('Y-m-d\\TH:i:s.u\\Z'),
            ]];
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $outsideModeBatch)->assertUnprocessable();

            CarbonImmutable::setTestNow($leaseStart->addSeconds(267));
            $this->selectWorkspaceForTest($context['user'], $workspaceRoleName);
            $modes->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            CarbonImmutable::setTestNow($leaseStart->addSeconds(270));
            app(SystemAccessSessionService::class)->touchActiveSession($context['user'], request());
            $session->forceFill([
                'check_out_at_utc' => $leaseStart->addSeconds(270)->format('Y-m-d H:i:s.u'),
                'check_out_source' => 'manual_entry',
            ])->save();
            $closedSessionHeartbeat = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/heartbeat', [
                'activity_state' => 'system_active',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ])->assertOk();
            $this->assertSame('unknown', $closedSessionHeartbeat->json('data.work_state'));
            $this->assertFalse($closedSessionHeartbeat->json('data.authorized_for_collection'));

            $outsideSessionBatch = $batch;
            $outsideSessionBatch['intervals'] = [[
                'client_event_uuid' => (string) Str::uuid(),
                'activity_state' => 'system_active',
                'started_at_utc' => $leaseStart->addSeconds(271)->format('Y-m-d\\TH:i:s.u\\Z'),
                'ended_at_utc' => $leaseStart->addSeconds(276)->format('Y-m-d\\TH:i:s.u\\Z'),
            ]];
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/activity-batches', $outsideSessionBatch)->assertUnprocessable();

            $context['user']->forceFill(['account_status' => 'disabled'])->save();
            Auth::forgetGuards();
            $this->withToken($accessToken)->getJson('https://localhost/api/v1/desktop/me')->assertUnauthorized();

            $context['user']->forceFill(['account_status' => 'active'])->save();
            Auth::forgetGuards();
            $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/device/revoke')->assertNoContent();
            $this->assertSame('revoked', $this->testConnection->table('desktop_devices')->where('id', $deviceId)->value('status'));
            Auth::forgetGuards();
            $this->withToken($accessToken)->getJson('https://localhost/api/v1/desktop/me')->assertUnauthorized();
        } finally {
            Auth::forgetGuards();
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * Backfill-guard flag (Dec 2026, spec-gaps §1 FLAG): when the desktop
     * re-sends an already-synced active slice flipped to idle under the
     * explicit `reclassifications` key, the sync service flips the row in
     * place and persists `reclassified_from_active` + `reclassified_at_utc`
     * so the summary can tell a backdated idle episode from a
     * threshold-crossing one. Requires the isolated MySQL test DB (like
     * the rest of this class); it skips where that DB is unavailable.
     */
    public function test_reclassification_sync_persists_reclassified_flag_on_the_interval(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'desktop.devices.manage-own']);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 08:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        $base = CarbonImmutable::parse('2026-12-02 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($base);

        try {
            app(WorkModeService::class)->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));

            $deviceUuid = (string) Str::uuid();
            $this->authenticateForApi($context['user']);
            $enrollment = $this->postJson('https://localhost/api/v1/desktop/enrollments', [
                'client_device_uuid' => $deviceUuid,
                'device_name' => 'Reclassify flag test device',
                'platform' => 'windows',
                'app_version' => 'test',
            ])->assertCreated();
            $deviceId = (int) $enrollment->json('data.device_id');
            $pairingCode = (string) $enrollment->json('data.pairing_code');
            $consumed = $this->postJson('https://localhost/api/v1/desktop/enrollments/consume', [
                'pairing_code' => $pairingCode,
                'client_device_uuid' => $deviceUuid,
            ])->assertCreated();
            $accessToken = (string) $consumed->json('data.access_token');
            $tokenParts = explode('|', $accessToken, 2);
            $systemAccessSessionId = $this->bindDesktopSession($context['user'], $deviceId, (int) ($tokenParts[0] ?? 0));
            $heartbeat = $this->withToken($accessToken)->postJson('https://localhost/api/v1/desktop/heartbeat', [
                'activity_state' => 'system_active',
                'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ])->assertOk();
            $lease = $heartbeat->json('data.offline_authorization');
            $leaseStart = CarbonImmutable::parse($lease['issued_at_utc'])->utc();

            $eventId = (string) Str::uuid();
            $start = $leaseStart->addSeconds(10);
            $active = [
                'client_event_uuid' => $eventId,
                'activity_state' => 'system_active',
                'started_at_utc' => $start->format('Y-m-d\\TH:i:s.u\\Z'),
                'ended_at_utc' => $start->addSeconds(15)->format('Y-m-d\\TH:i:s.u\\Z'),
            ];
            CarbonImmutable::setTestNow($leaseStart->addSeconds(30));
            $first = app(DesktopActivitySyncService::class)->sync(
                $context['user'],
                DesktopDevice::query()->findOrFail($deviceId),
                [
                    'attendance_session_id' => (int) $session->id,
                    'offline_lease' => $lease,
                    'intervals' => [$active],
                ],
                (int) ($tokenParts[0] ?? 0),
            );
            $this->assertSame([$eventId], $first['accepted_event_uuids']);
            $row = $this->testConnection->table('desktop_activity_intervals')->where('client_event_uuid', $eventId)->first();
            $this->assertSame('system_active', $row->activity_state);
            $this->assertSame(0, (int) $row->reclassified_from_active);
            $this->assertNull($row->reclassified_at_utc);

            // The desktop backdates the slice to idle and re-sends it
            // under the explicit `reclassifications` key.
            $flipped = $active;
            $flipped['activity_state'] = 'system_idle';
            $reclassified = app(DesktopActivitySyncService::class)->sync(
                $context['user'],
                DesktopDevice::query()->findOrFail($deviceId),
                [
                    'attendance_session_id' => (int) $session->id,
                    'offline_lease' => $lease,
                    'reclassifications' => [$flipped],
                ],
                (int) ($tokenParts[0] ?? 0),
            );
            $this->assertSame([$eventId], $reclassified['reclassified_event_uuids']);
            $row = $this->testConnection->table('desktop_activity_intervals')->where('client_event_uuid', $eventId)->first();
            $this->assertSame('system_idle', $row->activity_state);
            $this->assertSame(1, (int) $row->reclassified_from_active);
            $this->assertNotNull($row->reclassified_at_utc);
            // One row, not two: the flip updates in place.
            $this->assertSame(1, $this->testConnection->table('desktop_activity_intervals')->where('client_event_uuid', $eventId)->count());
        } finally {
            Auth::forgetGuards();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_desktop_offline_lease_is_bounded_by_wfh_expiry_and_allows_only_covered_history(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'desktop.devices.manage-own']);

        $start = CarbonImmutable::parse('2026-12-02 09:00:00', 'UTC');
        $expiresAt = $start->addSeconds(30);
        $this->testConnection->table('employee_wfh_requests')->insert([
            'employee_id' => $context['employee']->id,
            'requested_by_user_id' => $context['user']->id,
            'period_type' => 'partial_day',
            'reason' => 'Isolated desktop WFH lease boundary test.',
            'work_timezone' => 'Asia/Kolkata',
            'starts_at_utc' => $start->subHour()->format('Y-m-d H:i:s.u'),
            'ends_at_utc' => $expiresAt->format('Y-m-d H:i:s.u'),
            'status' => 'approved',
            'requested_at_utc' => $start->subDay()->format('Y-m-d H:i:s.u'),
            'decided_by_user_id' => $context['otherUser']->id,
            'decided_at_utc' => $start->subDay()->addMinute()->format('Y-m-d H:i:s.u'),
            'created_at' => $start->subDay()->format('Y-m-d H:i:s.u'),
            'updated_at' => $start->subDay()->format('Y-m-d H:i:s.u'),
        ]);
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'work_date' => '2026-12-02',
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => '2026-12-02 08:00:00',
            'check_in_source' => 'manual_entry',
            'work_mode' => 'remote',
        ]);

        CarbonImmutable::setTestNow($start);
        try {
            app(WorkModeService::class)->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));
            $devices = app(DesktopDeviceService::class);
            $deviceUuid = (string) Str::uuid();
            $enrollment = $devices->createEnrollment($context['user'], [
                'client_device_uuid' => $deviceUuid,
                'device_name' => 'Isolated WFH lease test',
                'platform' => 'windows',
                'app_version' => 'test',
            ]);
            $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
            $tokenParts = explode('|', $credential['access_token'], 2);
            $this->assertSame(2, count($tokenParts));
            $device = DesktopDevice::query()->findOrFail($credential['device_id']);
            $tokenId = (int) ($tokenParts[0] ?? 0);
            $systemAccessSessionId = $this->bindDesktopSession($context['user'], (int) $credential['device_id'], $tokenId);

            $heartbeat = $devices->heartbeat($context['user'], $device, [
                'activity_state' => 'system_active',
                'client_time_utc' => $start->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ], $tokenId);
            $lease = $heartbeat['offline_authorization'];
            $this->assertTrue($heartbeat['authorized_for_collection']);
            $this->assertSame($expiresAt->format('Y-m-d\\TH:i:s.u\\Z'), $lease['expires_at_utc']);

            CarbonImmutable::setTestNow($expiresAt);
            $expiredHeartbeat = $devices->heartbeat($context['user'], $device->fresh(), [
                'activity_state' => 'system_active',
                'client_time_utc' => $expiresAt->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => $systemAccessSessionId,
            ], $tokenId);
            $this->assertSame('unknown', $expiredHeartbeat['work_state']);
            $this->assertFalse($expiredHeartbeat['authorized_for_collection']);
            $this->assertNull($expiredHeartbeat['offline_authorization']);

            CarbonImmutable::setTestNow($expiresAt->addSeconds(5));
            $acceptedId = (string) Str::uuid();
            $coveredBatch = [
                'attendance_session_id' => (int) $session->id,
                'offline_lease' => $lease,
                'intervals' => [[
                    'client_event_uuid' => $acceptedId,
                    'activity_state' => 'system_active',
                    'started_at_utc' => $expiresAt->subSeconds(6)->format('Y-m-d\\TH:i:s.u\\Z'),
                    'ended_at_utc' => $expiresAt->subSecond()->format('Y-m-d\\TH:i:s.u\\Z'),
                ]],
            ];
            $accepted = app(DesktopActivitySyncService::class)->sync(
                $context['user'], $device->fresh(), $coveredBatch, $tokenId,
            );
            $this->assertSame([$acceptedId], $accepted['accepted_event_uuids']);

            $outsideApprovalBatch = $coveredBatch;
            $outsideApprovalBatch['intervals'][0]['client_event_uuid'] = (string) Str::uuid();
            $outsideApprovalBatch['intervals'][0]['started_at_utc'] = $expiresAt->subSeconds(2)->format('Y-m-d\\TH:i:s.u\\Z');
            $outsideApprovalBatch['intervals'][0]['ended_at_utc'] = $expiresAt->addSeconds(3)->format('Y-m-d\\TH:i:s.u\\Z');
            $this->assertThrowsValidation(fn () => app(DesktopActivitySyncService::class)->sync(
                $context['user'], $device->fresh(), $outsideApprovalBatch, $tokenId,
            ));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_desktop_handoff_survives_browser_tab_close_and_replaces_a_stale_desktop_session(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);
        $browserRequest = $this->newBrowserSessionRequest();
        app(SystemAccessSessionService::class)->recordLogin($context['user'], $browserRequest, null);

        $devices = app(DesktopDeviceService::class);
        $deviceUuid = (string) Str::uuid();
        $enrollment = $devices->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'Session handoff integration test',
            'platform' => 'windows',
            'app_version' => 'test',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $tokenParts = explode('|', $credential['access_token'], 2);
        $this->assertCount(2, $tokenParts);
        $deviceId = (int) $credential['device_id'];

        $this->withCredentials()->withCookie(config('session.cookie'), $browserRequest->session()->getId());
        $this->withHeader('Origin', 'https://localhost')->withHeader('Referer', 'https://localhost/');
        $this->authenticateForApi($context['user']);
        $issued = $this->postJson('https://localhost/api/v1/desktop/session-handoffs', [])->assertOk();
        $this->assertSame('launch_ready', $issued->json('data.status'));
        $launchUrl = (string) $issued->json('data.launch_url');
        $this->assertMatchesRegularExpression('/\\Aeevworkforce:\/\/session\/start\\?handoff=[a-f0-9]{64}\\z/', $launchUrl);
        parse_str((string) parse_url($launchUrl, PHP_URL_QUERY), $query);
        $sessionId = app(SystemAccessSessionService::class)->activeSessionIdForEmployee((int) $context['employee']->id, request());
        $this->assertNotNull($sessionId);
        $browserSessionId = request()->session()->getId();
        $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserSessionId);
        $tokenId = (int) $tokenParts[0];
        $deviceRow = $this->testConnection->table('desktop_devices')->where('id', $deviceId)->first();
        $tokenRow = $this->testConnection->table('personal_access_tokens')->where('id', $tokenId)->first();
        $this->assertSame('active', $deviceRow->status);
        $this->assertSame($tokenId, (int) $deviceRow->access_token_id);
        $this->assertSame((int) $context['user']->getKey(), (int) $tokenRow->tokenable_id);
        $this->assertSame(['desktop:companion'], json_decode($tokenRow->abilities, true, 512, JSON_THROW_ON_ERROR));
        $this->assertTrue($context['user']->fresh()->canCompleteAuthentication());

        Auth::forgetGuards();
        unset($this->defaultCookies[config('session.cookie')]);
        unset($this->defaultHeaders['Origin'], $this->defaultHeaders['Referer']);
        $this->withCredentials = false;
        $status = $this->withToken($credential['access_token'])->getJson('https://localhost/api/v1/desktop/me');
        $this->assertSame(200, $status->status(), $status->getContent());
        $pendingHeartbeat = $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'unknown',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'system_access_session_id' => $sessionId + 100000,
        ])->assertOk()->assertJsonPath('data.browser_session_active', false);
        $this->assertSame($query['handoff'], $pendingHeartbeat->json('data.pending_handoff_code'));
        $consume = $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/session-handoffs/consume', [
            'handoff_code' => $query['handoff'] ?? '',
        ]);
        $this->assertSame(200, $consume->status(), $consume->getContent());
        $this->assertSame($sessionId, $consume->json('data.system_access_session_id'));
        $this->assertSame($deviceId, $consume->json('data.device_id'));
        $this->assertSame($issued->json('data.session_ref'), $consume->json('data.session_ref'));
        $this->assertArrayNotHasKey('access_token', $consume->json('data'));
        $this->assertNull(app(DesktopSessionHandoffService::class)->pendingHandoffForDevice(
            \App\Models\DesktopDevice::query()->findOrFail($deviceId),
        ));
        $replayedConsume = $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/session-handoffs/consume', [
            'handoff_code' => $query['handoff'] ?? '',
        ])->assertOk();
        $this->assertSame($sessionId, $replayedConsume->json('data.system_access_session_id'));
        $this->assertSame($consume->json('data.session_ref'), $replayedConsume->json('data.session_ref'));

        $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'system_active',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
            'system_access_session_id' => $sessionId,
        ])->assertOk()->assertJsonPath('data.browser_session_active', true);

        $this->authenticateForApi($context['user']);
        $this->withCredentials()
            ->withCookie(config('session.cookie'), $browserSessionId)
            ->withHeader('Origin', 'https://localhost')
            ->withHeader('Referer', 'https://localhost/');
        $this->postJson('https://localhost/api/v1/desktop/session-handoffs', [
            'device_id' => $deviceId,
        ])->assertOk()->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.device_id', $deviceId);
        $this->getJson('https://localhost/api/v1/desktop/status')->assertOk()->assertJsonPath('data.connected', true);
        $pulse = $this->postJson('https://localhost/api/v1/desktop/session-pulse', [])->assertOk();
        $this->assertSame($issued->json('data.session_ref'), $pulse->json('data.session_ref'));

        unset($this->defaultCookies[config('session.cookie')]);
        unset($this->defaultHeaders['Origin'], $this->defaultHeaders['Referer']);
        $this->withCredentials = false;
        $this->testConnection->table('system_access_sessions')->where('id', $sessionId)->update([
            'updated_at' => CarbonImmutable::now('UTC')->subMinutes(5)->format('Y-m-d H:i:s.u'),
        ]);
        Auth::forgetGuards();
        $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'system_active',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
            'system_access_session_id' => $sessionId,
        ])->assertOk()->assertJsonPath('data.browser_session_active', true);

        $this->testConnection->table('sessions')->where('id', $browserSessionId)->update([
            'last_activity' => CarbonImmutable::now('UTC')->subMinutes((int) config('session.lifetime') + 1)->getTimestamp(),
        ]);
        $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'system_active',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
            'system_access_session_id' => $sessionId,
        ])->assertOk()->assertJsonPath('data.browser_session_active', false)
            ->assertJsonPath('data.authorized_for_collection', false);
    }

    public function test_desktop_handoff_rejects_a_browser_session_with_pending_mfa(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
            'two_factor_secret' => 'desktop handoff MFA test secret',
            'two_factor_confirmed_at' => CarbonImmutable::now('UTC'),
        ])->save();

        $request = $this->newBrowserSessionRequest();
        $this->assertThrowsHttpStatus(
            fn () => app(DesktopSessionHandoffService::class)->issue($context['user'], $request, 1),
            401,
        );
    }

    public function test_revoked_remembered_desktop_returns_pairing_recovery_instead_of_404(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);

        $browserRequest = $this->newBrowserSessionRequest();
        app(SystemAccessSessionService::class)->recordLogin($context['user'], $browserRequest, null);
        $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserRequest->session()->getId());

        $deviceUuid = (string) Str::uuid();
        $enrollment = app(DesktopDeviceService::class)->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'Revoked handoff recovery test',
            'platform' => 'windows',
            'app_version' => 'test',
        ]);
        $credential = app(DesktopDeviceService::class)->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $deviceId = (int) $credential['device_id'];
        $tokenId = (int) explode('|', $credential['access_token'], 2)[0];

        app(DesktopDeviceService::class)->revokeCurrentDevice(
            $context['user'],
            \App\Models\DesktopDevice::query()->findOrFail($deviceId),
            $tokenId,
        );

        $result = app(DesktopSessionHandoffService::class)->issue($context['user'], $browserRequest, $deviceId);

        $this->assertSame('not_paired', $result['status']);
        $this->assertSame([], $result['devices']);
    }

    public function test_desktop_handoff_requires_approved_onboarding_and_an_effective_joining_date(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $handoffs = app(DesktopSessionHandoffService::class);
        $now = CarbonImmutable::now('UTC');
        $this->assertTrue($handoffs->isEligibleForDesktopAccess($context['user'], $now));

        $futureStart = $now->setTimezone((string) config('app.business_timezone', 'Asia/Kolkata'))->addDay()->toDateString();
        $context['employee']->forceFill(['employment_started_at' => $futureStart])->save();
        $this->assertFalse($handoffs->isEligibleForDesktopAccess($context['user'], $now));

        $context['employee']->forceFill(['employment_started_at' => '2020-01-01'])->save();
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $context['employee']->id,
            'created_by_user_id' => $context['user']->id,
            'status' => 'draft',
            'submission_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->assertFalse($handoffs->isEligibleForDesktopAccess($context['user'], $now));
        $this->assertThrowsHttpStatus(
            fn () => $handoffs->issue($context['user'], $this->newBrowserSessionRequest()),
            403,
        );
    }

    public function test_eligible_browser_login_issues_a_one_time_handoff_for_a_paired_desktop(): void
    {
        $context = $this->createContext();
        $password = 'DesktopLoginPassword!123';
        $context['user']->forceFill([
            'password' => $password,
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);

        $deviceUuid = (string) Str::uuid();
        $devices = app(DesktopDeviceService::class);
        $enrollment = $devices->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'Browser login handoff integration test',
            'platform' => 'windows',
            'app_version' => 'test',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $tokenId = (int) explode('|', $credential['access_token'], 2)[0];

        $this->withToken($credential['access_token'])->postJson('https://localhost/api/v1/desktop/heartbeat', [
            'activity_state' => 'unknown',
            'client_time_utc' => CarbonImmutable::now('UTC')->format('Y-m-d\\TH:i:s.u\\Z'),
            'system_access_session_id' => null,
        ])->assertOk()
            ->assertJsonPath('data.connection_state', 'online')
            ->assertJsonPath('data.browser_session_active', false)
            ->assertJsonPath('data.authorized_for_collection', false);
        unset($this->defaultHeaders['Authorization']);
        $this->assertNotNull(DesktopDevice::query()->findOrFail($credential['device_id'])->last_heartbeat_at_utc);

        $login = $this->postJson('/login', [
            'email' => $context['user']->email,
            'password' => $password,
            'location' => [
                'latitude' => 12.9716,
                'longitude' => 77.5946,
                'accuracy_meters' => 10,
                'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
        ])->assertOk()->assertJsonPath('desktop_companion.status', 'launch_ready');

        $launchUrl = (string) $login->json('desktop_companion.launch_url');
        $this->assertMatchesRegularExpression('/\\Aeevworkforce:\/\/session\/start\\?handoff=[a-f0-9]{64}\\z/', $launchUrl);
        $this->assertStringNotContainsString($credential['access_token'], $launchUrl);
        parse_str((string) parse_url($launchUrl, PHP_URL_QUERY), $query);
        $browserSessionId = request()->session()->getId();
        $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserSessionId);
        $accessSessionId = app(SystemAccessSessionService::class)
            ->activeSessionIdForEmployee((int) $context['employee']->getKey(), request());
        $this->assertNotNull($accessSessionId);

        $device = DesktopDevice::query()->with('employee')->findOrFail($credential['device_id']);
        $handoffs = app(DesktopSessionHandoffService::class);
        $consumed = $handoffs->consume($context['user'], $device, [
            'handoff_code' => (string) ($query['handoff'] ?? ''),
        ], $tokenId);
        $this->assertSame((int) $context['employee']->getKey(), $consumed['employee_id']);
        $this->assertSame((int) $accessSessionId, $consumed['system_access_session_id']);
        $this->assertArrayNotHasKey('access_token', $consumed);
        $this->assertThrowsValidation(fn () => $handoffs->consume($context['user'], $device, [
            'handoff_code' => (string) ($query['handoff'] ?? ''),
        ], $tokenId));

        $this->withCredentials()->withCookie(config('session.cookie'), $browserSessionId);
        $logout = $this->postJson('/logout')->assertOk()
            ->assertJsonPath('desktop_companion.status', 'shutdown_requested');
        $this->assertSame('closed', $this->testConnection->table('system_access_sessions')
            ->where('id', $accessSessionId)->value('status'));
        $this->assertStringContainsString('eevworkforce://session/end?session_ref=', $logout->json('desktop_companion.shutdown_url'));
    }

    public function test_account_and_physical_desktop_can_only_have_one_active_pairing(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);

        $browserRequest = $this->newBrowserSessionRequest();
        app(SystemAccessSessionService::class)->recordLogin($context['user'], $browserRequest, null);
        $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserRequest->session()->getId());

        $devices = app(DesktopDeviceService::class);
        $deviceUuid = (string) Str::uuid();
        $enrollment = $devices->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'E2V Workforce Windows Desktop',
            'platform' => 'windows',
            'app_version' => 'test-1',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $deviceId = (int) $credential['device_id'];

        // Fresh heartbeat: the paired desktop is live, so a replacement
        // pairing must still 409. (A never-heartbeated or stale device is
        // auto-revoked instead — see DesktopStaleDeviceReplacementTest.)
        DesktopDevice::query()->whereKey($deviceId)->update([
            'last_heartbeat_at_utc' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $this->assertThrowsConflict(fn () => $devices->createEnrollment($context['user'], [
            'client_device_uuid' => (string) Str::uuid(),
            'device_name' => 'Second E2V desktop',
            'platform' => 'windows',
            'app_version' => 'test-2',
        ]));

        $otherAccount = $this->createContext();
        $otherAccount['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($otherAccount['user'], ['desktop.devices.manage-own']);
        $this->assertThrowsConflict(fn () => $devices->createEnrollment($otherAccount['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'Shared E2V desktop',
            'platform' => 'windows',
            'app_version' => 'test-3',
        ]));

        $handoffs = app(DesktopSessionHandoffService::class);
        $firstLaunch = $handoffs->issue($context['user'], $browserRequest);
        $this->assertSame('launch_ready', $firstLaunch['status']);
        $this->assertSame($deviceId, $firstLaunch['device_id']);
        $secondLaunch = $handoffs->issue($context['user'], $browserRequest, $deviceId);
        $this->assertSame('launch_ready', $secondLaunch['status']);

        parse_str((string) parse_url($firstLaunch['launch_url'], PHP_URL_QUERY), $firstQuery);
        $device = DesktopDevice::query()->with('employee')->findOrFail($deviceId);
        $tokenId = (int) explode('|', $credential['access_token'], 2)[0];
        $this->assertThrowsValidation(fn () => $handoffs->consume($context['user'], $device, [
            'handoff_code' => (string) ($firstQuery['handoff'] ?? ''),
        ], $tokenId));
    }

    public function test_successful_mfa_completion_issues_a_desktop_handoff_after_session_rotation(): void
    {
        $context = $this->createContext();
        $password = 'MfaDesktopPassword!123';
        $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
        $context['user']->forceFill([
            'password' => $password,
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);

        $devices = app(DesktopDeviceService::class);
        $deviceUuid = (string) Str::uuid();
        $enrollment = $devices->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'MFA session handoff integration test',
            'platform' => 'windows',
            'app_version' => 'test',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $oldSessionId = $this->app['session']->driver()->getId();

        $challenge = $this->postJson('/login', [
            'email' => $context['user']->email,
            'password' => $password,
            'location' => [
                'latitude' => 12.9716,
                'longitude' => 77.5946,
                'accuracy_meters' => 10,
                'captured_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
        ])->assertAccepted()->assertJsonPath('code', 'mfa_required');
        $this->assertGuest('web');

        $completion = $this->postJson('/two-factor-challenge', [
            'challenge_id' => $challenge->json('challenge_id'),
            'code' => app(Google2FA::class)->getCurrentOtp($secret),
        ])->assertOk()->assertJsonPath('desktop_companion.status', 'launch_ready');
        $this->assertAuthenticatedAs($context['user']->fresh(), 'web');
        $this->assertNotSame($oldSessionId, $this->app['session']->driver()->getId());

        $browserSessionId = $this->app['session']->driver()->getId();
        $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserSessionId);
        $launchUrl = (string) $completion->json('desktop_companion.launch_url');
        parse_str((string) parse_url($launchUrl, PHP_URL_QUERY), $query);
        $device = DesktopDevice::query()->with('employee')->findOrFail($credential['device_id']);
        $consumed = app(DesktopSessionHandoffService::class)->consume(
            $context['user']->fresh(),
            $device,
            ['handoff_code' => (string) ($query['handoff'] ?? '')],
            (int) explode('|', $credential['access_token'], 2)[0],
        );

        $this->assertSame((int) $context['employee']->getKey(), $consumed['employee_id']);
        $this->assertSame(
            (int) $this->testConnection->table('system_access_sessions')
                ->where('employee_id', $context['employee']->getKey())->value('id'),
            $consumed['system_access_session_id'],
        );
        $this->assertArrayNotHasKey('access_token', $consumed);
    }

    public function test_desktop_binding_enforces_absolute_authentication_session_duration(): void
    {
        $start = CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC');
        CarbonImmutable::setTestNow($start);
        try {
            $context = $this->createContext();
            $context['user']->forceFill([
                'email_verified_at' => $start,
                'password_changed_at' => $start,
            ])->save();
            $this->grantWorkspace($context['user'], ['desktop.devices.manage-own']);
            $browserRequest = $this->newBrowserSessionRequest();
            app(SystemAccessSessionService::class)->recordLogin($context['user'], $browserRequest, null);
            $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserRequest->session()->getId());

            $devices = app(DesktopDeviceService::class);
            $deviceUuid = (string) Str::uuid();
            $enrollment = $devices->createEnrollment($context['user'], [
                'client_device_uuid' => $deviceUuid,
                'device_name' => 'Absolute session duration integration test',
                'platform' => 'windows',
                'app_version' => 'test',
            ]);
            $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
            $deviceId = (int) $credential['device_id'];
            $sessionId = app(SystemAccessSessionService::class)
                ->activeSessionIdForEmployee((int) $context['employee']->getKey(), $browserRequest);
            $this->assertNotNull($sessionId);
            $eligibleUser = $context['user']->fresh();
            $this->assertTrue($eligibleUser->canCompleteAuthentication());
            $this->assertNull($eligibleUser->two_factor_confirmed_at);
            $this->assertSame('active', $context['employee']->fresh()->status);
            $enrolledDevice = DesktopDevice::query()->findOrFail($deviceId);
            $this->assertSame('active', $enrolledDevice->status);
            $this->assertGreaterThan(
                $start,
                CarbonImmutable::parse($enrolledDevice->credential_expires_at_utc, 'UTC'),
            );
            try {
                $issued = app(DesktopSessionHandoffService::class)->issue($eligibleUser, $browserRequest, $deviceId);
                $this->assertFalse(app(DesktopSessionHandoffService::class)->isBoundSessionActive(
                    $deviceId, (int) $context['employee']->getKey(), (int) $sessionId, CarbonImmutable::now('UTC'),
                ));
                parse_str((string) parse_url($issued['launch_url'], PHP_URL_QUERY), $handoffQuery);
                $tokenId = (int) explode('|', $credential['access_token'], 2)[0];
                app(DesktopSessionHandoffService::class)->consume(
                    $eligibleUser, $enrolledDevice, ['handoff_code' => $handoffQuery['handoff']], $tokenId,
                );
            } catch (HttpExceptionInterface $exception) {
                $this->fail('Expected eligible session handoff issuance; received HTTP '.$exception->getStatusCode().'.');
            }

            CarbonImmutable::setTestNow($start->addHours(11));
            $this->testConnection->table('sessions')->where('id', $browserRequest->session()->getId())->update([
                'last_activity' => CarbonImmutable::now('UTC')->getTimestamp(),
            ]);
            $this->assertTrue(app(DesktopSessionHandoffService::class)->isBoundSessionActive(
                $deviceId,
                (int) $context['employee']->getKey(),
                (int) $sessionId,
                CarbonImmutable::now('UTC'),
            ));

            CarbonImmutable::setTestNow($start->addHours(13));
            $this->testConnection->table('sessions')->where('id', $browserRequest->session()->getId())->update([
                'last_activity' => CarbonImmutable::now('UTC')->getTimestamp(),
            ]);
            $this->assertFalse(app(DesktopSessionHandoffService::class)->isBoundSessionActive(
                $deviceId,
                (int) $context['employee']->getKey(),
                (int) $sessionId,
                CarbonImmutable::now('UTC'),
            ));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_concurrent_desktop_activity_replay_is_serialized_and_persisted_once(): void
    {
        $context = $this->createContext();
        $context['user']->forceFill([
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'password_changed_at' => CarbonImmutable::now('UTC'),
        ])->save();
        $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'desktop.devices.manage-own']);
        $role = $context['user']->roles()->firstOrFail();
        $now = CarbonImmutable::now('UTC');
        $day = AttendanceDay::query()->create([
            'employee_id' => $context['employee']->id,
            'shift_id' => $context['shift']->id,
            'office_id' => $context['office']->id,
            'work_date' => $now->setTimezone('Asia/Kolkata')->toDateString(),
            'work_timezone' => 'Asia/Kolkata',
        ]);
        $session = AttendanceSession::query()->create([
            'attendance_day_id' => $day->id,
            'employee_id' => $context['employee']->id,
            'session_number' => 1,
            'check_in_at_utc' => $now->subHour()->format('Y-m-d H:i:s.u'),
            'check_in_source' => 'manual_entry',
            'work_mode' => 'office',
            'office_id' => $context['office']->id,
        ]);
        app(WorkModeService::class)->switch($context['user'], $session->id, ['mode' => 'SYSTEM_WORK'], $this->desktopExemptionRequest($context));

        $devices = app(DesktopDeviceService::class);
        $deviceUuid = (string) Str::uuid();
        $enrollment = $devices->createEnrollment($context['user'], [
            'client_device_uuid' => $deviceUuid,
            'device_name' => 'Isolated desktop concurrency test',
            'platform' => 'windows',
            'app_version' => 'test',
        ]);
        $credential = $devices->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
        $tokenParts = explode('|', $credential['access_token'], 2);
        $this->assertSame(2, count($tokenParts));
        $device = DesktopDevice::query()->findOrFail($credential['device_id']);
        $tokenId = (int) ($tokenParts[0] ?? 0);
        $systemAccessSessionId = $this->bindDesktopSession($context['user'], (int) $credential['device_id'], $tokenId);
        $heartbeat = $devices->heartbeat($context['user'], $device, [
            'activity_state' => 'system_active',
            'client_time_utc' => $now->format('Y-m-d\\TH:i:s.u\\Z'),
            'system_access_session_id' => $systemAccessSessionId,
        ], $tokenId);
        $lease = $heartbeat['offline_authorization'];
        $this->assertTrue($heartbeat['authorized_for_collection']);

        $eventId = (string) Str::uuid();
        $leaseStart = CarbonImmutable::parse($lease['issued_at_utc'])->utc();
        $payload = [
            'attendance_session_id' => (int) $session->id,
            'offline_lease' => $lease,
            'intervals' => [[
                'client_event_uuid' => $eventId,
                'activity_state' => 'system_active',
                'started_at_utc' => $leaseStart->addSecond()->format('Y-m-d\\TH:i:s.u\\Z'),
                'ended_at_utc' => $leaseStart->addSeconds(6)->format('Y-m-d\\TH:i:s.u\\Z'),
            ]],
        ];

        $this->testConnection->commit();
        $this->committedFixture = true;
        $this->committedContext = [
            'day_id' => $day->id,
            'access_session_ids' => [$systemAccessSessionId],
            'device_id' => $context['device']->id,
            'desktop_device_ids' => [$device->id],
            'employees' => [$context['employee']->id, $context['otherEmployee']->id],
            'users' => [$context['user']->id, $context['otherUser']->id],
            'shifts' => [$context['shift']->id],
            'offices' => [$context['office']->id],
            'designations' => [$context['designation']->id],
            'departments' => [$context['department']->id],
            'role_ids' => [$role->id],
        ];

        $gate = 'eev_desktop_sync_'.bin2hex(random_bytes(8));
        $readyLocks = [$gate.'_worker_a', $gate.'_worker_b'];
        $this->assertSame(1, (int) $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$gate])->acquired);
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'APP_KEY' => (string) getenv('APP_KEY'),
            'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
            'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
            'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
            'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
            'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
            'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
            'TEST_DESKTOP_SYNC_USER_ID' => (string) $context['user']->id,
            'TEST_DESKTOP_SYNC_DEVICE_ID' => (string) $device->id,
            'TEST_DESKTOP_SYNC_TOKEN_ID' => (string) $tokenId,
            'TEST_DESKTOP_SYNC_PAYLOAD' => json_encode($payload, JSON_THROW_ON_ERROR),
            'TEST_DESKTOP_SYNC_GATE' => $gate,
            'TEST_DESKTOP_SYNC_READY_LOCK' => '',
        ];
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite' || getenv('DB_DATABASE') !== ':memory:'
                || (getenv('DB_URL') !== false && getenv('DB_URL') !== '') || getenv('ORG_TEST_DB_HOST') !== '127.0.0.1'
                || getenv('ORG_TEST_DB_PORT') !== '13318' || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test'
                || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                exit(2);
            }
            $connection = config('database.connections.mysql');
            $connection['url'] = null;
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['unix_socket'] = '';
            $connection['charset'] = 'utf8mb4';
            $connection['collation'] = 'utf8mb4_unicode_ci';
            $connection['timezone'] = '+00:00';
            $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
            config(['database.default' => 'desktop_sync_worker', 'database.connections.desktop_sync_worker' => $connection, 'cache.default' => 'array']);
            Illuminate\Support\Facades\DB::purge('desktop_sync_worker');
            $db = Illuminate\Support\Facades\DB::connection('desktop_sync_worker');
            $identity = $db->selectOne('SELECT DATABASE() AS schema_name, CURRENT_USER() AS account_name');
            $cipher = $db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1' || empty($cipher->Value)) {
                exit(3);
            }
            if ((int) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [getenv('TEST_DESKTOP_SYNC_READY_LOCK')])->acquired !== 1) {
                exit(5);
            }
            while ($db->selectOne('SELECT IS_USED_LOCK(?) AS owner', [getenv('TEST_DESKTOP_SYNC_GATE')])->owner !== null) {
                usleep(1000);
            }
            $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [getenv('TEST_DESKTOP_SYNC_READY_LOCK')]);
            try {
                $payload = json_decode(getenv('TEST_DESKTOP_SYNC_PAYLOAD'), true, 512, JSON_THROW_ON_ERROR);
                $result = app(App\Services\Desktop\DesktopActivitySyncService::class)->sync(
                    App\Models\User::query()->findOrFail((int) getenv('TEST_DESKTOP_SYNC_USER_ID')),
                    App\Models\DesktopDevice::query()->findOrFail((int) getenv('TEST_DESKTOP_SYNC_DEVICE_ID')),
                    $payload,
                    (int) getenv('TEST_DESKTOP_SYNC_TOKEN_ID'),
                );
                $eventId = $payload['intervals'][0]['client_event_uuid'];
                echo in_array($eventId, $result['accepted_event_uuids'], true) ? 'ACCEPTED' : 'DUPLICATE';
                fflush(STDOUT);
            } catch (Throwable $exception) {
                $diagnostic = get_class($exception);
                if ($exception instanceof Illuminate\Validation\ValidationException) {
                    $diagnostic .= ' fields='.implode(',', array_keys($exception->errors()));
                }
                fwrite(STDERR, $diagnostic);
                exit(4);
            }
            PHP;

        $processes = [];
        $windowsEnvironment = [];
        foreach (['SystemRoot', 'windir', 'Path', 'TEMP', 'TMP', 'LOCALAPPDATA', 'APPDATA', 'USERPROFILE', 'HOMEDRIVE', 'HOMEPATH', 'ComSpec', 'PATHEXT', 'OS', 'PROCESSOR_ARCHITECTURE'] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $windowsEnvironment[$name] = $value;
            }
        }

        try {
            foreach ($readyLocks as $index => $readyLock) {
                $pipes = [];
                $workerEnvironment = array_merge($windowsEnvironment, $environment);
                $workerEnvironment['TEST_DESKTOP_SYNC_READY_LOCK'] = $readyLock;
                $process = proc_open(
                    [PHP_BINARY, '-r', $worker],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    base_path(),
                    $workerEnvironment,
                );
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes, 'exit_code' => null];
            }

            $readyDeadline = microtime(true) + 15;
            do {
                $readyCount = 0;
                foreach ($readyLocks as $readyLock) {
                    $readyCount += $this->testConnection->selectOne('SELECT IS_USED_LOCK(?) AS owner', [$readyLock])->owner !== null ? 1 : 0;
                }
                if ($readyCount === count($readyLocks)) {
                    break;
                }
                usleep(25000);
            } while (microtime(true) < $readyDeadline);

            if ($readyCount !== count($readyLocks)) {
                $workerErrors = [];
                foreach ($processes as &$entry) {
                    $state = proc_get_status($entry['process']);
                    if ($state['running']) {
                        proc_terminate($entry['process']);
                        $workerDeadline = microtime(true) + 2;
                        do {
                            usleep(10000);
                            $state = proc_get_status($entry['process']);
                        } while ($state['running'] && microtime(true) < $workerDeadline);
                    }
                    $entry['exit_code'] = $state['exitcode'];
                    $stderr = stream_get_contents($entry['pipes'][2]);
                    $diagnostic = 'none';
                    if (preg_match('/Uncaught\s+([A-Za-z0-9_\\\\]+)/', $stderr, $match) === 1) {
                        $diagnostic = $match[1];
                    } elseif (preg_match('/(Parse error|Fatal error)/', $stderr, $match) === 1) {
                        $diagnostic = $match[1];
                    }
                    if (preg_match('/SQLSTATE\[([A-Z0-9]+)\]\s+\[(\d+)\]/', $stderr, $match) === 1) {
                        $diagnostic .= ' sqlstate='.$match[1].' errno='.$match[2];
                    }
                    $workerErrors[] = 'worker_exit='.$entry['exit_code'].'; diagnostic='.$diagnostic;
                }
                unset($entry);
                $this->fail('Both isolated desktop workers did not complete TLS-verified readiness.'.($workerErrors === [] ? '' : ' Worker diagnostics: '.implode('; ', $workerErrors)));
            }
            $eventEnd = CarbonImmutable::parse($payload['intervals'][0]['ended_at_utc'])->utc();
            $remainingMicroseconds = $eventEnd->getPreciseTimestamp(6) - CarbonImmutable::now('UTC')->getPreciseTimestamp(6) + 100_000;
            if ($remainingMicroseconds > 0) {
                usleep((int) $remainingMicroseconds);
            }
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);

            $workerDeadline = microtime(true) + 30;
            do {
                $running = false;
                foreach ($processes as &$entry) {
                    $state = proc_get_status($entry['process']);
                    if ($state['running']) {
                        $running = true;
                    } else {
                        $entry['exit_code'] = $state['exitcode'];
                    }
                }
                unset($entry);
                if (! $running) {
                    break;
                }
                usleep(25000);
            } while (microtime(true) < $workerDeadline);

            $outcomes = [];
            foreach ($processes as &$entry) {
                if ($entry['exit_code'] === null) {
                    proc_terminate($entry['process']);
                    $entry['exit_code'] = proc_get_status($entry['process'])['exitcode'];
                }
                $outcomes[] = trim(stream_get_contents($entry['pipes'][1]));
                $stderr = stream_get_contents($entry['pipes'][2]);
                fclose($entry['pipes'][1]);
                fclose($entry['pipes'][2]);
                $closeCode = proc_close($entry['process']);
                $this->assertSame('', $stderr, 'A desktop replay worker emitted an error.');
                $this->assertSame(0, $entry['exit_code'] >= 0 ? $entry['exit_code'] : $closeCode, 'A desktop replay worker failed or timed out.');
            }
            unset($entry);
            $processes = [];
            sort($outcomes);
            $this->assertSame(['ACCEPTED', 'DUPLICATE'], $outcomes);
            $this->assertSame(1, $this->testConnection->table('desktop_activity_intervals')->where('client_event_uuid', $eventId)->count());
        } finally {
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$gate]);
            foreach ($processes as $entry) {
                $process = $entry['process'];
                $pipes = $entry['pipes'];
                if (is_resource($process)) {
                    $state = proc_get_status($process);
                    if ($state['running']) {
                        proc_terminate($process);
                    }
                    foreach (array_slice($pipes, 1) as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($process);
                }
            }
        }
    }

    public function test_system_work_requires_a_recent_desktop_heartbeat_bound_to_the_current_browser_session(): void
    {
        $now = CarbonImmutable::parse('2026-12-08 08:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        try {
            $context = $this->createContext();
            $context['user']->forceFill([
                'email_verified_at' => $now,
                'password_changed_at' => $now,
            ])->save();
            $this->grantWorkspace($context['user'], ['attendance.sessions.manage-own', 'desktop.devices.manage-own']);
            $role = $context['user']->roles()->where('roles.name', 'Employee')->where('roles.guard_name', 'web')->firstOrFail();

            $browserRequest = $this->newBrowserSessionRequest();
            $browserRequest->attributes->set('workspace.user_id', (int) $context['user']->getKey());
            $browserRequest->attributes->set('workspace.role_id', (int) $role->getKey());
            $browserRequest->attributes->set('workspace.role_name', (string) $role->name);
            $browserRequest->attributes->set('workspace.invalidated', false);
            $browserRequest->attributes->set('workspace.assigned.'.(int) $context['user']->getKey().'.'.(int) $role->getKey(), true);
            $this->app->instance('request', $browserRequest);

            $accessSessions = app(SystemAccessSessionService::class);
            $accessSessions->recordLogin($context['user'], $browserRequest, null);
            $this->persistSessionRecordForTest((int) $context['user']->getKey(), $browserRequest->session()->getId());
            $modes = app(WorkModeService::class);
            $this->assertThrowsConflict(fn () => $modes->assertSystemWorkCanStart($context['user'], $browserRequest));

            $desktop = app(DesktopDeviceService::class);
            $deviceUuid = (string) Str::uuid();
            $enrollment = $desktop->createEnrollment($context['user'], [
                'client_device_uuid' => $deviceUuid,
                'device_name' => 'Heartbeat guard regression test',
                'platform' => 'windows',
                'app_version' => 'test',
            ]);
            $credential = $desktop->consumeEnrollment($enrollment['pairing_code'], $deviceUuid);
            $tokenParts = explode('|', $credential['access_token'], 2);
            $this->assertCount(2, $tokenParts);
            $deviceId = (int) $credential['device_id'];
            $device = DesktopDevice::query()->findOrFail($deviceId);
            $handoffs = app(DesktopSessionHandoffService::class);
            $issued = $handoffs->issue($context['user'], $browserRequest, $deviceId);
            parse_str((string) parse_url($issued['launch_url'], PHP_URL_QUERY), $query);
            $bound = $handoffs->consume($context['user'], $device, ['handoff_code' => (string) ($query['handoff'] ?? '')], (int) $tokenParts[0]);
            $this->assertSame('launch_ready', $issued['status']);
            $this->assertThrowsConflict(fn () => $modes->assertSystemWorkCanStart($context['user'], $browserRequest));

            $desktop->heartbeat($context['user'], $device, [
                'activity_state' => 'system_idle',
                'client_time_utc' => $now->format('Y-m-d\\TH:i:s.u\\Z'),
                'system_access_session_id' => (int) $bound['system_access_session_id'],
            ], (int) $tokenParts[0]);
            $this->assertTrue($handoffs->hasLiveDesktopBoundToBrowserSession($context['user'], $browserRequest));
            $modes->assertSystemWorkCanStart($context['user'], $browserRequest);

            $otherSession = $this->app['session']->driver();
            $otherSession->setId((string) Str::uuid());
            $otherSession->start();
            $otherBrowserRequest = Request::create('https://localhost/api/v1/attendance/work-mode-guard-test', 'POST');
            $otherBrowserRequest->setLaravelSession($otherSession);
            $otherBrowserRequest->attributes->set('workspace.role_id', (int) $role->getKey());
            $this->assertFalse($handoffs->hasLiveDesktopBoundToBrowserSession($context['user'], $otherBrowserRequest));

            $device->forceFill(['last_heartbeat_at_utc' => $now->subSeconds(91)->format('Y-m-d H:i:s.u')])->save();
            $this->assertFalse($handoffs->hasLiveDesktopBoundToBrowserSession($context['user'], $browserRequest));
            $this->assertThrowsConflict(fn () => $modes->assertSystemWorkCanStart($context['user'], $browserRequest));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function authenticateForApi(User $user): void
    {
        Auth::forgetGuards();
        $role = app(WorkspaceContext::class)->initialRole($user->roles()->where('roles.guard_name', 'web')->get());
        $this->assertNotNull($role, 'An authenticated test user must have an authorized workspace.');
        $this->selectWorkspaceForTest($user, (string) $role->name);
        Sanctum::actingAs($user, [], 'web');
    }

    private function bindDesktopSession(User $user, int $deviceId, int $accessTokenId): int
    {
        $accessSessions = app(SystemAccessSessionService::class);
        $browserRequest = $this->newBrowserSessionRequest();
        $accessSessions->recordLogin($user, $browserRequest, null);
        $this->persistSessionRecordForTest((int) $user->getKey(), $browserRequest->session()->getId());
        $handoffs = app(DesktopSessionHandoffService::class);
        $issued = $handoffs->issue($user, $browserRequest, $deviceId);
        $this->assertSame('launch_ready', $issued['status']);
        parse_str((string) parse_url($issued['launch_url'], PHP_URL_QUERY), $query);
        $device = DesktopDevice::query()->with('employee')->findOrFail($deviceId);
        $consumed = $handoffs->consume($user, $device, ['handoff_code' => (string) ($query['handoff'] ?? '')], $accessTokenId);
        $this->assertSame($deviceId, $consumed['device_id']);

        return $consumed['system_access_session_id'];
    }

    private function persistSessionRecordForTest(int $userId, string $sessionId): void
    {
        $this->testConnection->table('sessions')->updateOrInsert(['id' => $sessionId], [
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'isolated-test',
            'payload' => '{}',
            'last_activity' => CarbonImmutable::now('UTC')->getTimestamp(),
        ]);
    }

    private function newBrowserSessionRequest(): Request
    {
        $session = $this->app['session']->driver();
        $session->start();

        $request = Request::create('https://localhost/api/v1/desktop/session-handoffs', 'POST');
        $request->setLaravelSession($session);

        return $request;
    }

    private function createContext(): array
    {
        $departmentCode = $this->code('DEP');
        $department = Department::query()->create(['code' => $departmentCode, 'name' => 'Attendance test department '.$departmentCode]);
        $designation = Designation::query()->create(['department_id' => $department->id, 'code' => $this->code('DSG'), 'name' => 'Attendance test designation']);
        $office = Office::query()->create([
            'code' => $this->code('OFF'), 'name' => 'Attendance test office',
            'latitude' => 12.9716, 'longitude' => 77.5946, 'geofence_radius_meters' => 250,
        ]);
        $user = $this->createUser('owner');
        $employee = $this->createEmployee($user, $designation, $office);
        $shift = Shift::query()->create([
            'code' => $this->code('SHF'),
            'version' => 1,
            'name' => 'Attendance overnight test shift',
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'break_duration_minutes' => 30,
            'arrival_grace_minutes' => 0,
            'departure_grace_minutes' => 0,
        ]);
        $device = BiometricDevice::query()->create([
            'office_id' => $office->id,
            'registered_by_user_id' => $user->id,
            'code' => $this->code('DEV'),
            'name' => 'Attendance test device',
            'source_timezone' => 'Asia/Kolkata',
        ]);
        $mapping = $this->createMapping($device, $employee, $user);
        $otherUser = $this->createUser('punch-other');
        $otherEmployee = $this->createEmployee($otherUser, $designation, $office);
        $otherMapping = $this->createMapping($device, $otherEmployee, $user);
        $batch = DB::connection('attendance_test')->table('biometric_ingestion_batches')->insertGetId([
            'device_id' => $device->id,
            'issued_by_user_id' => $user->id,
            'source' => 'manual_import',
            'idempotency_key' => hash('sha256', $this->code('BATCH')),
            'request_fingerprint' => hash('sha256', $this->code('REQUEST')),
            'status' => 'queued',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $punches = [
            $this->createPunch($batch, $device, $employee, $mapping, 1, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-11-30 16:30:00'),
            $this->createPunch($batch, $device, $employee, $mapping, 2, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-12-01 00:30:00'),
        ];
        $otherPunch = $this->createPunch($batch, $device, $otherEmployee, $otherMapping, 3, 'ATT-SRC-'.strtoupper(bin2hex(random_bytes(4))), '2026-11-30 16:35:00');

        return compact('department', 'designation', 'office', 'user', 'employee', 'shift', 'device', 'mapping', 'punches', 'otherPunch', 'otherEmployee', 'otherUser');
    }

    private function createMapping(BiometricDevice $device, Employee $employee, User $assigner): BiometricDeviceEmployeeMapping
    {
        return BiometricDeviceEmployeeMapping::query()->create([
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'assigned_by_user_id' => $assigner->id,
            'external_employee_identifier' => 'ATT-'.strtoupper(bin2hex(random_bytes(5))),
            'effective_from' => '2020-01-01 00:00:00',
            'status' => 'active',
        ]);
    }

    private function createPunch(int $batch, BiometricDevice $device, Employee $employee, BiometricDeviceEmployeeMapping $mapping, int $rowNumber, string $sourceId, string $occurredAt): int
    {
        $recordId = DB::connection('attendance_test')->table('biometric_ingestion_records')->insertGetId([
            'batch_id' => $batch,
            'device_id' => $device->id,
            'row_number' => $rowNumber,
            'source_record_id' => $sourceId,
            'external_employee_identifier' => $mapping->external_employee_identifier,
            'original_timestamp' => $occurredAt,
            'source_timezone' => 'Asia/Kolkata',
            'occurred_at_utc' => $occurredAt,
            'source_event_type' => '0',
            'event_fingerprint' => hash('sha256', $sourceId),
            'employee_id' => $employee->id,
            'mapping_id' => $mapping->id,
            'result' => 'accepted',
        ]);

        return DB::connection('attendance_test')->table('biometric_attendance_punches')->insertGetId([
            'ingestion_record_id' => $recordId,
            'device_id' => $device->id,
            'employee_id' => $employee->id,
            'mapping_id' => $mapping->id,
            'source_record_id' => $sourceId,
            'occurred_at_utc' => $occurredAt,
            'classification' => 'accepted',
            'created_at' => now('UTC'),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function desktopExemptionRequest(array $context): Request
    {
        $employeeId = (int) $context['employee']->getKey();
        $exemption = $this->testConnection->table('desktop_clock_in_exemptions')
            ->where('employee_id', $employeeId)
            ->where('status', 'approved')
            ->whereNull('revoked_at_utc')
            ->first();
        if ($exemption === null) {
            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $this->testConnection->table('desktop_clock_in_exemptions')->insert([
                'employee_id' => $employeeId,
                'requested_by_user_id' => $context['user']->getKey(),
                'reason' => 'Approved desktop exemption for the attendance service test.',
                'valid_from_utc' => '2000-01-01 00:00:00.000000',
                'valid_to_utc' => '2099-01-01 00:00:00.000000',
                'status' => 'approved',
                'approved_by_user_id' => $context['otherUser']->getKey(),
                'decision_reason' => 'Approved in isolated test fixture.',
                'decided_at_utc' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $request = Request::create('/api/v1/test/work-start', 'POST');
        $request->setUserResolver(static fn (): User => $context['user']);

        return $request;
    }

    private function createUser(string $label): User
    {
        $user = User::query()->create([
            'name' => 'Synthetic attendance test user',
            'email' => 'attendance-'.$label.'-'.strtolower($this->suffix()).'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $user->account_status = 'active';
        $user->must_change_password = false;
        $user->save();

        return $user;
    }

    private function createEmployee(User $user, Designation $designation, Office $office): Employee
    {
        return Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => '2020-01-01',
        ]);
    }

    private function assertQueryFails(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A database constraint should reject the conflicting record.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertThrowsValidation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid attendance timezone must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertThrowsConflict(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A conflicting attendance operation must be rejected.');
        } catch (ConflictHttpException) {
            $this->addToAssertionCount(1);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $this->assertSame(409, $exception->getResponse()->getStatusCode());
        }
    }

    private function assertThrowsHttpStatus(callable $operation, int $status): void
    {
        try {
            $operation();
            $this->fail('The unauthorized attendance operation must be rejected.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    /** @param list<string> $permissions */
    private function grantWorkspace(User $user, array $permissions): void
    {
        $roleName = match (true) {
            in_array('organization.employee-offices.manage', $permissions, true) => 'HR',
            in_array('attendance.history.view.team', $permissions, true) => 'Team Leader',
            in_array('attendance.history.view.department', $permissions, true) => 'Manager',
            in_array('wfh.requests.decide', $permissions, true),
            in_array('attendance.corrections.review.all', $permissions, true),
            in_array('overtime.requests.review.direct', $permissions, true) => 'Manager',
            default => 'Employee',
        };
        $role = Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $records = collect($permissions)->map(fn (string $name) => Permission::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]));
        $role->givePermissionTo($records);
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user, $role->name);
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(5));
    }
}
