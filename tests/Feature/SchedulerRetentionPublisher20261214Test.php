<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotificationEmail;
use App\Jobs\PublishWorkflowNotification;
use App\Services\Employees\ApprovalReminderService;
use App\Services\Employees\NotificationPublisher;
use App\Services\Employees\RecordRetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Production sweep round 2 (2026-12-14) — Worker H: scheduler gaps,
 * cleanup/pruning, publisher swallow.
 *
 * - notifications:remind is scheduled (not only via automation rules)
 *   and occurrence-key idempotency prevents duplicates across both
 *   entry points.
 * - records:prune prunes only provably expired/ephemeral rows with
 *   conservative windows; unread/failed/suppressed notifications,
 *   unfinished job batches and null-age reset tokens survive.
 * - PublishWorkflowNotification failures propagate (job retry) via
 *   publishOrFail, while synchronous publish() still swallows so a
 *   business transaction never rolls back; the mail_not_configured
 *   suppressed row is a success outcome, not an exception.
 * - notifications:dispatch fails loudly on a non-database queue.
 */
class SchedulerRetentionPublisher20261214Test extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-14 12:00:00', 'UTC');
        CarbonImmutable::setTestNow($this->now);
        config(['cache.default' => 'array', 'mail.default' => 'array']);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_reminders_and_prune_are_scheduled(): void
    {
        $this->assertSame(0, Artisan::call('schedule:list'));
        $output = Artisan::output();
        $this->assertStringContainsString('notifications:remind', $output);
        $this->assertStringContainsString('records:prune', $output);
    }

    public function test_reminder_occurrence_key_prevents_duplicates_across_entry_points(): void
    {
        $userId = $this->activeUserWithEmployee();
        DB::table('notification_rules')->insert([
            'event_key' => 'work_summary.reminder', 'version' => 1,
            'channels' => json_encode(['in_app']), 'delay_minutes' => 0,
            'enabled' => true, 'status' => 'active',
            'conditions' => json_encode(['after_minutes' => 60, 'repeat_minutes' => 60]),
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        DB::table('attendance_work_summaries')->insert([
            'employee_id' => 1, 'status' => 'pending',
            'created_at' => $this->now->subMinutes(90), 'updated_at' => $this->now->subMinutes(90),
        ]);

        $reminders = app(ApprovalReminderService::class);
        // Scheduled path, then automation path, then scheduled again:
        // same occurrence window, so exactly one notification total.
        $this->assertSame(1, $reminders->run());
        $this->assertSame(0, $reminders->run('work_summary_reminders'));
        $this->assertSame(0, $reminders->run());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $userId)->count());
    }

    public function test_prune_only_removes_expired_ephemeral_rows(): void
    {
        $this->seedPruneFixtures();
        $retention = app(RecordRetentionService::class);

        $dry = $retention->prune(dryRun: true);
        $this->assertSame([
            'sessions' => 1,
            'password_reset_tokens' => 1,
            'failed_jobs' => 1,
            'job_batches' => 1,
            'notifications' => 1,
            'orientation_playback_events' => 1,
            'cache' => 0,
            'cache_locks' => 0,
        ], $dry);
        // Dry run deleted nothing.
        $this->assertSame(3, DB::table('sessions')->count());
        $this->assertSame(6, DB::table('notifications')->count());

        $this->assertSame(0, Artisan::call('records:prune'));
        $this->assertStringContainsString('sessions: 1 pruned.', Artisan::output());

        // Survivors: recent rows and every protected variant.
        $this->assertSame(['past-lifetime-but-within-retention', 'recent'],
            DB::table('sessions')->orderBy('id')->pluck('id')->all());
        $this->assertSame(['null-age@example.test', 'recent@example.test'],
            DB::table('password_reset_tokens')->orderBy('email')->pluck('email')->all());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(['finished-recent', 'unfinished-old'],
            DB::table('job_batches')->orderBy('id')->pluck('id')->all());
        $this->assertSame(5, DB::table('notifications')->count());
        $this->assertSame(0, DB::table('notifications')
            ->where('read_at', '<', $this->now->subDays(365))
            ->where('delivery_status', 'delivered')
            ->whereNotNull('read_at')->count());
        $this->assertSame(1, DB::table('orientation_playback_events')->count());
    }

    public function test_publish_failure_propagates_to_job_but_sync_publish_swallows(): void
    {
        $userId = $this->activeUserWithEmployee();
        Schema::drop('notifications');

        // Synchronous business-transaction path: swallowed, returns false.
        $this->assertFalse(app(NotificationPublisher::class)->publish(
            $userId, 'leave.approved', 'leave', 'leave_application', 1, 'Approved', 'Body'));

        // Queued path: the failure must throw so tries/backoff engage.
        $job = new PublishWorkflowNotification($userId, 'leave.approved', 'leave', 'leave_application', 1, 'Approved', 'Body');
        $this->assertSame(3, $job->tries);
        try {
            $job->handle(app(NotificationPublisher::class));
            $this->fail('PublishWorkflowNotification must rethrow publish failures for job retry.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_mail_not_configured_suppressed_row_is_success_not_exception(): void
    {
        $userId = $this->activeUserWithEmployee();
        DB::table('notification_rules')->insert([
            'event_key' => 'leave.approved', 'version' => 1,
            'channels' => json_encode(['in_app', 'email']), 'delay_minutes' => 0,
            'enabled' => true, 'status' => 'active', 'conditions' => null,
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);

        // mail.default=array is not a delivering mailer: publishOrFail
        // must still succeed and persist the suppressed email row.
        $this->assertTrue(app(NotificationPublisher::class)->publishOrFail(
            $userId, 'leave.approved', 'leave', 'leave_application', 7, 'Approved', 'Body'));
        $email = DB::table('notifications')->where('channel', 'email')->first();
        $this->assertNotNull($email);
        $this->assertSame('suppressed', $email->delivery_status);
        $this->assertSame('mail_not_configured', $email->last_error_code);
        $this->assertNull($email->next_attempt_at_utc);
    }

    public function test_dispatch_fails_loudly_on_wrong_queue_connection(): void
    {
        config(['queue.default' => 'sync']);
        $this->assertSame(1, Artisan::call('notifications:dispatch'));
        $this->assertStringContainsString('QUEUE_CONNECTION=database', Artisan::output());
    }

    public function test_dispatch_queues_eligible_and_attempt_cap_is_intact(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $eligible = $this->emailNotification('pending', 0);
        $this->emailNotification('pending', 3); // at cap: never dispatched

        $this->assertSame(0, Artisan::call('notifications:dispatch'));
        Queue::assertPushed(DeliverNotificationEmail::class, 1);
        Queue::assertPushed(DeliverNotificationEmail::class,
            fn (DeliverNotificationEmail $job): bool => $job->notificationId === $eligible);

        // The job itself also enforces the cap: attempt 3 is terminal.
        $capped = $this->emailNotification('failed', 3);
        (new DeliverNotificationEmail($capped))->handle(app(NotificationPublisher::class));
        $row = DB::table('notifications')->where('id', $capped)->first();
        $this->assertSame('failed', $row->delivery_status);
        $this->assertSame('retry_exhausted', $row->last_error_code);
        $this->assertNull($row->next_attempt_at_utc);
    }

    private function emailNotification(string $status, int $attempts): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id, 'type' => 'workflow', 'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1, 'data' => json_encode(['event_key' => 'leave.approved', 'title' => 'T', 'body' => 'B']),
            'category' => 'leave', 'reference_type' => 'leave_application', 'reference_id' => 1,
            'channel' => 'email', 'delivery_status' => $status, 'attempt_count' => $attempts,
            'idempotency_key' => hash('sha256', $id),
            'next_attempt_at_utc' => $this->now->subMinute(),
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);

        return $id;
    }

    private function activeUserWithEmployee(): int
    {
        DB::table('users')->insert([
            'id' => 1, 'name' => 'Employee One', 'email' => 'one@example.test',
            'email_verified_at' => $this->now, 'account_status' => 'active',
            'must_change_password' => false, 'password' => 'x',
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        DB::table('employees')->insert([
            'id' => 1, 'user_id' => 1, 'status' => 'active',
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);

        return 1;
    }

    private function seedPruneFixtures(): void
    {
        foreach ([
            ['id' => 'expired-old', 'last_activity' => $this->now->subDays(8)->timestamp],
            ['id' => 'past-lifetime-but-within-retention', 'last_activity' => $this->now->subHours(9)->timestamp],
            ['id' => 'recent', 'last_activity' => $this->now->subHour()->timestamp],
        ] as $session) {
            DB::table('sessions')->insert($session + ['payload' => 'x']);
        }
        foreach ([
            ['email' => 'old@example.test', 'created_at' => $this->now->subDays(8)],
            ['email' => 'recent@example.test', 'created_at' => $this->now->subDay()],
            ['email' => 'null-age@example.test', 'created_at' => null],
        ] as $token) {
            DB::table('password_reset_tokens')->insert($token + ['token' => 't']);
        }
        foreach ([$this->now->subDays(91), $this->now->subDays(89)] as $i => $failedAt) {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
                'payload' => '{}', 'exception' => 'x', 'failed_at' => $failedAt,
            ]);
        }
        foreach ([
            ['id' => 'finished-old', 'finished_at' => $this->now->subDays(91)->timestamp],
            ['id' => 'finished-recent', 'finished_at' => $this->now->subDays(10)->timestamp],
            ['id' => 'unfinished-old', 'finished_at' => null],
        ] as $batch) {
            DB::table('job_batches')->insert($batch + [
                'name' => 'b', 'total_jobs' => 1, 'pending_jobs' => 0, 'failed_jobs' => 0,
                'failed_job_ids' => '[]', 'created_at' => $this->now->subDays(200)->timestamp,
            ]);
        }
        // [read days ago|null, delivery_status] — only the first prunes.
        foreach ([
            [366, 'delivered'], [364, 'delivered'], [null, 'delivered'],
            [400, 'failed'], [400, 'suppressed'], [400, 'pending'],
        ] as [$readDaysAgo, $status]) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => 'workflow',
                'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => 1,
                'data' => '{}', 'channel' => 'in_app', 'delivery_status' => $status,
                'read_at' => $readDaysAgo === null ? null : $this->now->subDays($readDaysAgo),
                'created_at' => $this->now->subDays(400), 'updated_at' => $this->now->subDays(400),
            ]);
        }
        foreach ([$this->now->subDays(91), $this->now->subDays(89)] as $createdAt) {
            DB::table('orientation_playback_events')->insert([
                'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
        }
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('account_status')->default('pending');
            $table->boolean('must_change_password')->default(true);
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->date('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->unsignedSmallInteger('version')->default(1);
            $table->json('channels');
            $table->json('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('enabled')->default(true);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type')->nullable();
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->json('data')->nullable();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->nullable();
            $table->string('delivery_status')->nullable();
            $table->string('last_error_code')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->dateTime('next_attempt_at_utc')->nullable();
            $table->dateTime('delivered_at_utc')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('attendance_work_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->nullable();
        });
        Schema::create('job_batches', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
        Schema::create('orientation_playback_events', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }
}
