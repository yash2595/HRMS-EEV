<?php

namespace Tests\Feature;

use App\Models\OvertimeRequest;
use App\Models\User;
use App\Services\Attendance\OvertimeRequestService;
use App\Services\Employees\OrganizationAudit;
use App\Services\Employees\PolicySettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\IdleExceptionFixtures;
use Tests\TestCase;

/**
 * Overtime policy caps (defaults 180 min/day, 900 min/week, Admin
 * policy settings `attendance.max_ot_per_day_minutes` /
 * `attendance.max_ot_per_week_minutes`) enforced in
 * OvertimeRequestService::submit() and ::decide().
 *
 * Semantics under test:
 * - daily cap = overtime for the work date; weekly cap = Monday–Sunday
 *   week containing it.
 * - submit counts approved minutes + pending requested minutes, so
 *   pending requests cannot stack past a cap.
 * - decide (approve) re-checks against approved minutes only, excluding
 *   the request being decided; a cap failure leaves it pending.
 * - the after-hours logout report claims only the remaining allowance
 *   (eligible_minutes keeps full evidence) and is rejected only when no
 *   allowance remains.
 *
 * Isolated in-memory SQLite, minimal schema (IdleExceptionFixtures plus
 * the overtime/approval tables below, mirroring
 * HierarchyApprovalVisibilityTest).
 */
class OvertimeCapsTest extends TestCase
{
    use IdleExceptionFixtures;

    /** @var array<string, list<string>> */
    private array $rolePermissions = [
        'Employee' => ['overtime.requests.manage-own'],
        'Team Leader' => ['overtime.requests.manage-own', 'overtime.requests.review.team'],
        'Admin' => ['overtime.requests.manage-own', 'overtime.requests.review.all'],
    ];

    /** @var array<string, array{user: User, employee_id: int, role: string}> */
    private array $people = [];

    private int $shiftSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
        $this->createOvertimeSchema();
        foreach ($this->rolePermissions as $roleName => $permissions) {
            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }
            Role::findOrCreate($roleName, 'web')->syncPermissions($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->person('admin', 'Admin');
        $this->person('tl', 'Team Leader');
        $this->person('emp', 'Employee');
        DB::table('reporting_relationships')->insert([
            'employee_id' => $this->people['emp']['employee_id'],
            'reports_to_employee_id' => $this->people['tl']['employee_id'],
            'relationship_type' => 'primary', 'status' => 'active',
            'effective_from' => CarbonImmutable::now('UTC')->subDays(30), 'effective_to' => null,
        ]);
        $this->seedTeam($this->people['emp']['employee_id'], $this->people['tl']['employee_id'],
            (int) $this->people['admin']['user']->getKey());
    }

    public function test_submit_over_daily_cap_is_rejected_with_cap_details(): void
    {
        // 240 verified after-shift minutes, manual request for 181.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 240);
        $message = $this->assertValidationFails(fn () => $this->submit($dayId, $sessionId, 181));
        self::assertStringContainsString('daily cap of 180 minutes for 2026-12-14', $message);
        self::assertStringContainsString('0 minutes already approved or pending', $message);
        self::assertStringContainsString('requests 181 minutes', $message);
        self::assertStringContainsString('maximum remaining 180 minutes', $message);
        self::assertSame(0, DB::table('overtime_requests')->count());
    }

    public function test_pending_requests_count_toward_the_daily_cap_at_submit(): void
    {
        [$dayId, $firstId] = $this->overtimeSession('2026-12-14', 120);
        $this->submit($dayId, $firstId, 120);

        // Second session the same day (20:01–22:01 IST): 61 more would
        // stack pending overtime to 181 > 180.
        $secondId = $this->addSession($dayId, '2026-12-14 14:31:00', '2026-12-14 16:31:00');
        $message = $this->assertValidationFails(fn () => $this->submit($dayId, $secondId, 61));
        self::assertStringContainsString('daily cap of 180 minutes', $message);
        self::assertStringContainsString('120 minutes already approved or pending', $message);
        self::assertStringContainsString('maximum remaining 60 minutes', $message);

        $fitting = $this->submit($dayId, $secondId, 60);
        self::assertSame('submitted', $fitting->status);
    }

    public function test_submit_over_weekly_cap_is_rejected_and_next_week_is_free(): void
    {
        // Mon–Fri 2026-12-14..18 at the 180/day cap = 900 pending.
        foreach (['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18'] as $date) {
            [$dayId, $sessionId] = $this->overtimeSession($date, 180);
            $this->submit($dayId, $sessionId, 180);
        }

        // Saturday is within its daily cap but the Mon–Sun week is full.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-19', 60);
        $message = $this->assertValidationFails(fn () => $this->submit($dayId, $sessionId, 60));
        self::assertStringContainsString('weekly cap of 900 minutes for the week 2026-12-14 to 2026-12-20', $message);
        self::assertStringContainsString('900 minutes already approved or pending', $message);
        self::assertStringContainsString('maximum remaining 0 minutes', $message);

        // The following Monday starts a new week.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-21', 60);
        self::assertSame('submitted', $this->submit($dayId, $sessionId, 60)->status);
    }

    public function test_within_cap_submit_and_full_approve_still_works(): void
    {
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 180);
        $request = $this->submit($dayId, $sessionId, 180);

        // Approving the full 180 must not double-count the pending request
        // being decided against itself.
        $decided = app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $request->getKey(), 'approved', 180, null);
        self::assertSame('approved', $decided->status);
        self::assertSame(180, (int) $decided->approved_minutes);

        // Approved minutes now fill the day: even 1 more minute is over.
        $extraId = $this->addSession($dayId, '2026-12-14 15:31:00', '2026-12-14 16:31:00');
        $message = $this->assertValidationFails(fn () => $this->submit($dayId, $extraId, 1));
        self::assertStringContainsString('180 minutes already approved or pending', $message);
    }

    public function test_approve_that_would_exceed_a_lowered_cap_is_rejected_and_stays_pending(): void
    {
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 180);
        $request = $this->submit($dayId, $sessionId, 180);

        // Admin lowers the daily cap after submission; decide() must
        // re-check against the live policy value.
        $this->configureCap('attendance.max_ot_per_day_minutes', 60);
        $message = $this->assertValidationFails(fn () => app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $request->getKey(), 'approved', 180, null));
        self::assertStringContainsString('daily cap of 60 minutes for 2026-12-14', $message);
        self::assertStringContainsString('would approve 180 minutes', $message);
        self::assertStringContainsString('maximum remaining 60 minutes', $message);

        self::assertSame('submitted', DB::table('overtime_requests')->where('id', $request->getKey())->value('status'));
        self::assertSame('pending', DB::table('approval_records')
            ->where('request_type', 'overtime_request')->where('request_id', $request->getKey())->value('decision'));

        // A fitting partial approval still works, and rejection is never
        // cap-blocked (covered by the partial approval resolving it here).
        $decided = app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $request->getKey(), 'approved', 60, null);
        self::assertSame('approved', $decided->status);
        self::assertSame(60, (int) $decided->approved_minutes);
    }

    public function test_custom_policy_caps_are_honoured_at_submit(): void
    {
        $this->configureCap('attendance.max_ot_per_day_minutes', 300);
        $this->configureCap('attendance.max_ot_per_week_minutes', 300);

        // 240 exceeds the 180 default but fits the configured daily cap.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 240);
        self::assertSame('submitted', $this->submit($dayId, $sessionId, 240)->status);

        // 61 more the same week exceeds the configured 300 weekly cap.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-15', 120);
        $message = $this->assertValidationFails(fn () => $this->submit($dayId, $sessionId, 61));
        self::assertStringContainsString('weekly cap of 300 minutes', $message);
        self::assertStringContainsString('240 minutes already approved or pending', $message);
        self::assertStringContainsString('maximum remaining 60 minutes', $message);
    }

    public function test_logout_report_claims_only_remaining_cap_allowance(): void
    {
        // 21:00–01:00 IST crossing midnight: 240 verified minutes, but the
        // daily cap allows a claim of 180. The report is not lost and the
        // full evidence stays in eligible_minutes for the Team Lead.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 240);
        $request = app(OvertimeRequestService::class)->submitLogoutReport($this->act('emp'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'work_summary' => 'Late night incident work',
        ]);
        self::assertSame(240, (int) $request->eligible_minutes);
        self::assertSame(180, (int) $request->requested_minutes);

        $decided = app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $request->getKey(), 'approved', 180, null);
        self::assertSame('approved', $decided->status);

        // With the day's allowance exhausted, a further logout report is
        // rejected with the cap message rather than silently dropped.
        $extraId = $this->addSession($dayId, '2026-12-14 16:31:00', '2026-12-14 17:31:00');
        $message = $this->assertValidationFails(fn () => app(OvertimeRequestService::class)
            ->submitLogoutReport($this->act('emp'), [
                'attendance_day_id' => $dayId,
                'attendance_session_ids' => [$extraId],
                'work_summary' => 'More late night work',
            ]));
        self::assertStringContainsString('daily cap of 180 minutes', $message);
        self::assertStringContainsString('maximum remaining 0 minutes', $message);
    }

    public function test_rejected_overtime_frees_the_cap(): void
    {
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 180);
        $request = $this->submit($dayId, $sessionId, 180);
        app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $request->getKey(), 'rejected', null, 'Not approved work.');

        $secondId = $this->addSession($dayId, '2026-12-14 15:31:00', '2026-12-14 18:31:00');
        self::assertSame('submitted', $this->submit($dayId, $secondId, 180)->status);
    }

    public function test_cancel_and_reject_release_session_allocation_for_resubmit(): void
    {
        // Cancel: the same session can be resubmitted afterwards.
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 120);
        $request = $this->submit($dayId, $sessionId, 120);
        app(OvertimeRequestService::class)->cancel($this->act('emp'), (int) $request->getKey());
        self::assertSame(0, DB::table('overtime_request_sessions')
            ->where('attendance_session_id', $sessionId)->count());
        $resubmitted = $this->submit($dayId, $sessionId, 120);
        self::assertSame('submitted', $resubmitted->status);

        // Reject: allocation released again, resubmit works, and the
        // approved resubmission then locks the session for good.
        app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $resubmitted->getKey(), 'rejected', null, 'Wrong summary.');
        self::assertSame(0, DB::table('overtime_request_sessions')
            ->where('attendance_session_id', $sessionId)->count());
        $third = $this->submit($dayId, $sessionId, 120);
        app(OvertimeRequestService::class)
            ->decide($this->act('tl'), (int) $third->getKey(), 'approved', 120, null);
        try {
            $this->submit($dayId, $sessionId, 60);
            self::fail('Approved allocation must keep blocking the session.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            self::assertSame(1, DB::table('overtime_request_sessions')
                ->where('attendance_session_id', $sessionId)->count());
        }
    }

    public function test_requester_cannot_approve_or_reject_their_own_overtime(): void
    {
        [$dayId, $sessionId] = $this->overtimeSession('2026-12-14', 120);
        $request = $this->submit($dayId, $sessionId, 120);

        // Even with a reviewer permission granted, the requester themself
        // is refused (self-approval guard fires before reviewer scope).
        Permission::findOrCreate('overtime.requests.review.all', 'web');
        Role::findByName('Employee', 'web')->givePermissionTo('overtime.requests.review.all');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['approved', 'rejected'] as $decision) {
            try {
                app(OvertimeRequestService::class)->decide(
                    $this->act('emp'), (int) $request->getKey(), $decision,
                    $decision === 'approved' ? 120 : null,
                    $decision === 'rejected' ? 'Self rejection attempt' : null);
                self::fail('Expected self-'.$decision.' to be refused with 403.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame('submitted',
            DB::table('overtime_requests')->where('id', $request->getKey())->value('status'));
        self::assertSame('pending', DB::table('approval_records')
            ->where('request_type', 'overtime_request')->where('request_id', $request->getKey())->value('decision'));
    }

    // ------------------------------------------------------------------
    // Fixtures / helpers
    // ------------------------------------------------------------------

    private function person(string $key, string $role): void
    {
        $made = $this->makeEmployeeUser($role, $this->rolePermissions[$role],
            $key.'@example.test', 'EEV-'.strtoupper($key));
        $this->people[$key] = ['user' => $made['user'], 'employee_id' => (int) $made['employee_id'], 'role' => $role];
    }

    private function act(string $key): User
    {
        $person = $this->people[$key];
        $this->selectWorkspaceForTest($person['user'], $person['role']);

        return $person['user']->fresh();
    }

    private function configureCap(string $suffix, int $minutes): void
    {
        app(PolicySettings::class)->configure($this->act('admin'), $suffix, $minutes,
            'Overtime cap test configuration', app(OrganizationAudit::class));
    }

    /**
     * Day on a 09:00–18:00 IST shift with one session 09:00 IST until
     * $eligibleMinutes after 18:00 IST. Returns [dayId, sessionId].
     */
    private function overtimeSession(string $workDate, int $eligibleMinutes): array
    {
        $shiftId = (int) DB::table('shifts')->insertGetId([
            'code' => 'GEN-'.(++$this->shiftSeq), 'version' => 1, 'name' => 'General',
            'start_time' => '09:00:00', 'end_time' => '18:00:00', 'break_duration_minutes' => 45,
        ]);
        $dayId = (int) DB::table('attendance_days')->insertGetId([
            'employee_id' => $this->people['emp']['employee_id'], 'shift_id' => $shiftId, 'office_id' => null,
            'work_date' => $workDate, 'work_timezone' => 'Asia/Kolkata', 'status' => 'open',
        ]);
        // 09:00 IST = 03:30 UTC; 18:00 IST = 12:30 UTC.
        $outUtc = CarbonImmutable::parse($workDate.' 12:30:00', 'UTC')->addMinutes($eligibleMinutes);
        $sessionId = $this->addSession($dayId, $workDate.' 03:30:00', $outUtc->format('Y-m-d H:i:s'));

        return [$dayId, $sessionId];
    }

    private function addSession(int $dayId, string $inUtc, string $outUtc): int
    {
        $number = (int) DB::table('attendance_sessions')->where('attendance_day_id', $dayId)->max('session_number') + 1;

        return (int) DB::table('attendance_sessions')->insertGetId([
            'attendance_day_id' => $dayId, 'employee_id' => $this->people['emp']['employee_id'],
            'session_number' => $number,
            'check_in_at_utc' => $inUtc, 'check_out_at_utc' => $outUtc,
            'check_in_source' => 'manual_entry', 'check_out_source' => 'manual_entry',
            'work_mode' => 'remote', 'office_id' => null, 'status' => 'active',
        ]);
    }

    private function submit(int $dayId, int $sessionId, int $requestedMinutes): OvertimeRequest
    {
        return app(OvertimeRequestService::class)->submit($this->act('emp'), [
            'attendance_day_id' => $dayId,
            'attendance_session_ids' => [$sessionId],
            'requested_minutes' => $requestedMinutes,
            'reason' => 'Release work after shift',
            'regular_work_summary' => 'Regular feature work',
            'overtime_work_summary' => 'Release deployment work',
        ]);
    }

    private function assertValidationFails(callable $fn): string
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }
        self::fail('Expected a ValidationException.');
    }

    private function createOvertimeSchema(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('temporary_password_expires_at')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
        });
        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->text('reason')->nullable();
        });
        Schema::create('reporting_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('reports_to_employee_id');
            $table->string('relationship_type')->default('primary');
            $table->string('status')->default('active');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->string('idempotency_key')->nullable()->unique();
            $table->string('category')->nullable();
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('channel')->default('in_app');
            $table->string('delivery_status')->default('delivered');
            $table->dateTime('delivered_at_utc', 6)->nullable();
            $table->dateTime('next_attempt_at_utc', 6)->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('last_error_code')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('status')->default('active');
            $table->boolean('enabled')->default(true);
            $table->text('channels')->nullable();
            $table->text('conditions')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('event_key');
            $table->string('channel');
            $table->boolean('enabled')->default(true);
            $table->string('quiet_hours_start')->nullable();
            $table->string('quiet_hours_end')->nullable();
            $table->string('timezone')->nullable();
            $table->timestamps();
        });
        Schema::create('approval_records', function (Blueprint $table): void {
            $table->id();
            $table->string('request_type');
            $table->unsignedBigInteger('request_id');
            $table->unsignedInteger('step_number')->default(1);
            $table->unsignedBigInteger('requested_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->string('decision')->default('pending');
            $table->text('reason')->nullable();
            $table->text('decision_metadata')->nullable();
            $table->dateTime('requested_at_utc', 6)->nullable();
            $table->dateTime('decided_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('approval_record_history', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('approval_record_id');
            $table->unsignedInteger('event_number');
            $table->unsignedBigInteger('acted_by_user_id');
            $table->unsignedBigInteger('assigned_to_user_id')->nullable();
            $table->string('event_type');
            $table->string('from_decision')->nullable();
            $table->string('to_decision')->nullable();
            $table->text('reason')->nullable();
            $table->text('metadata')->nullable();
            $table->dateTime('occurred_at_utc', 6)->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::drop('overtime_requests');
        Schema::create('overtime_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('requested_by_user_id');
            $table->date('work_date');
            $table->dateTime('planned_start_at_utc', 6)->nullable();
            $table->dateTime('planned_end_at_utc', 6)->nullable();
            $table->unsignedInteger('requested_minutes');
            $table->unsignedInteger('eligible_minutes');
            $table->unsignedInteger('approved_minutes')->nullable();
            $table->dateTime('evidence_calculated_at_utc', 6)->nullable();
            $table->text('reason')->nullable();
            $table->string('status')->default('submitted');
            $table->timestamps();
        });
        Schema::create('overtime_request_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('overtime_request_id');
            $table->unsignedBigInteger('attendance_session_id');
            $table->unsignedBigInteger('attendance_day_id');
            $table->unsignedBigInteger('employee_id');
            $table->dateTime('observed_check_in_at_utc', 6)->nullable();
            $table->dateTime('observed_check_out_at_utc', 6)->nullable();
            $table->unsignedInteger('recorded_minutes')->default(0);
            $table->unsignedInteger('eligible_minutes')->default(0);
            $table->timestamps();
        });
        Schema::create('overtime_work_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('overtime_request_id');
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('submitted_by_user_id');
            $table->unsignedInteger('version')->default(1);
            $table->dateTime('actual_start_at_utc', 6)->nullable();
            $table->dateTime('actual_end_at_utc', 6)->nullable();
            $table->unsignedInteger('reported_minutes')->default(0);
            $table->text('work_summary')->nullable();
            $table->text('regular_work_summary')->nullable();
            $table->string('status')->default('submitted');
            $table->dateTime('submitted_at_utc', 6)->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('name')->nullable();
            $table->date('holiday_date');
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }
}
