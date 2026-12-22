<?php

namespace Tests\Feature;

use App\Events\EmployeeInvitationIssued;
use App\Http\Controllers\Api\V1\EmployeeInvitationController;
use App\Mail\EmployeeInvitationMail;
use App\Models\AttendanceDay;
use App\Models\AttendanceSession;
use App\Models\AttendanceWorkModeInterval;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Office;
use App\Models\ReportingRelationship;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\FirstLoginOtpService;
use App\Services\Employees\EmployeeArchiveService;
use App\Services\Employees\EmployeeInvitationDelivery;
use App\Services\Employees\EmployeeInvitationService;
use App\Services\Employees\EmployeeScopedAuthorization;
use App\Services\Employees\ReportingRelationshipService;
use App\Services\Employees\TeamMembershipService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Laravel\Sanctum\TransientToken;
use PDO;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EmployeeFoundationTest extends TestCase
{
    private ?object $testConnection = null;

    private ?string $previousDefaultConnection = null;

    private array $created = [
        'employees' => [],
        'users' => [],
        'teams' => [],
        'designations' => [],
        'offices' => [],
        'departments' => [],
    ];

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

        $this->previousDefaultConnection = config('database.default');

        config([
            'database.connections.organization_test' => [
                'driver' => 'mysql',
                'host' => $settings['host'],
                'port' => $settings['port'],
                'database' => $settings['database'],
                'username' => $settings['username'],
                'password' => $settings['password'],
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'prefix_indexes' => true,
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $settings['ssl_ca'],
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ],
        ]);

        DB::purge('organization_test');
        DB::setDefaultConnection('organization_test');
        $this->testConnection = DB::connection('organization_test');

        $identity = $this->testConnection->selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame($settings['database'], $identity->schema_name);
        $this->assertNotSame('eev_workforce', $identity->schema_name);
        $this->assertNotSame('eev_app', explode('@', $identity->account_name)[0]);

        $cipher = $this->testConnection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $this->assertNotEmpty($cipher->Value ?? null);

        foreach (['employees', 'team_members', 'reporting_relationships', 'employee_invitations'] as $table) {
            $this->assertTrue(Schema::connection('organization_test')->hasTable($table));
        }

        $grants = array_map(
            fn (object $grant): string => (string) array_values((array) $grant)[0],
            $this->testConnection->select('SHOW GRANTS'),
        );
        $grantText = implode(' ', $grants);
        $this->assertStringContainsString("SELECT, INSERT, UPDATE, DELETE ON `{$settings['database']}`.*", $grantText);
        $this->assertDoesNotMatchRegularExpression('/GRANT (?!USAGE).* ON \*\.\*/i', $grantText);
        $this->assertDoesNotMatchRegularExpression('/\b(CREATE|ALTER|DROP|INDEX|REFERENCES|TRIGGER)\b/i', $grantText);
        $this->assertStringNotContainsString('WITH GRANT OPTION', strtoupper($grantText));
    }

    protected function tearDown(): void
    {
        if ($this->testConnection !== null) {
            $employeeIds = $this->created['employees'];

            if ($this->created['users'] !== []) {
                $batches = $this->testConnection->table('employee_import_batches')
                    ->whereIn('issued_by_user_id', $this->created['users'])
                    ->get(['id', 'storage_disk', 'storage_key']);
                foreach ($batches as $batch) {
                    if ($batch->storage_disk === 'private') {
                        Storage::disk('private')->delete($batch->storage_key);
                    }
                }
                $batchIds = $batches->pluck('id');
                if ($batchIds->isNotEmpty()) {
                    $this->testConnection->table('employee_import_rows')->whereIn('employee_import_batch_id', $batchIds)->delete();
                    $this->testConnection->table('employee_import_batches')->whereIn('id', $batchIds)->delete();
                }
            }

            if ($employeeIds !== []) {
                $onboardingRecordIds = $this->testConnection->table('employee_onboarding_records')
                    ->whereIn('employee_id', $employeeIds)->pluck('id');
                if ($onboardingRecordIds->isNotEmpty()) {
                    $this->testConnection->table('employee_onboarding_submission_history')
                        ->whereIn('employee_onboarding_record_id', $onboardingRecordIds)->delete();
                }
                $this->testConnection->table('employee_onboarding_submission_history')
                    ->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_onboarding_records')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_invitations')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
                $this->testConnection->table('sessions')->whereIn('user_id', $this->created['users'])->delete();
                $this->testConnection->table('reporting_relationships')
                    ->whereIn('employee_id', $employeeIds)
                    ->orWhereIn('reports_to_employee_id', $employeeIds)
                    ->delete();
                $this->testConnection->table('team_members')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_office_assignments')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('attendance_location_records')->whereIn('employee_id', $employeeIds)->delete();
                $sessionIds = $this->testConnection->table('attendance_sessions')->whereIn('employee_id', $employeeIds)->pluck('id');
                if ($sessionIds->isNotEmpty()) {
                    $intervalIds = $this->testConnection->table('attendance_work_mode_intervals')->whereIn('attendance_session_id', $sessionIds)->pluck('id');
                    if ($intervalIds->isNotEmpty()) {
                        $this->testConnection->table('audit_logs')->where('entity_type', 'attendance_work_mode_interval')->whereIn('entity_id', $intervalIds)->delete();
                        $this->testConnection->table('attendance_work_mode_intervals')->whereIn('id', $intervalIds)->delete();
                    }
                    $this->testConnection->table('attendance_sessions')->whereIn('id', $sessionIds)->delete();
                }
                $this->testConnection->table('attendance_days')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('system_access_sessions')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_personal_details')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_addresses')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('educational_records')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employee_emergency_contacts')->whereIn('employee_id', $employeeIds)->delete();
                $this->testConnection->table('employees')->whereIn('id', $employeeIds)->delete();
            }

            foreach (['users', 'teams', 'designations', 'offices', 'departments'] as $table) {
                if ($this->created[$table] !== []) {
                    $this->testConnection->table($table)->whereIn('id', $this->created[$table])->delete();
                }
            }
        }

        DB::setDefaultConnection($this->previousDefaultConnection ?? 'sqlite');
        DB::purge('organization_test');

        parent::tearDown();
    }

    public function test_hr_provisions_a_pending_employee_with_role_and_organization_links(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Mail::fake();
        config([
            'app.invitation_url' => 'https://portal.example.test/activate',
            'mail.default' => 'array',
            'auth.employee_invitation_expire_minutes' => 1440,
        ]);
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $manager->user()->firstOrFail()->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hr = $this->createEmployee($organization['designation'], $organization['office']);
        $hrUser = $hr->user()->firstOrFail();
        $hrUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hrUser->assignRole(Role::findByName('HR', 'web'));
        $this->selectWorkspaceForTest($hrUser->fresh(), 'HR');
        Sanctum::actingAs($hrUser->fresh(), [], 'web');

        $payload = $this->employeeProvisioningPayload($organization, $manager);
        $response = $this->postJson('/api/v1/employees', $payload, ['Host' => 'untrusted.example.test'])
            ->assertCreated()
            ->assertJsonPath('data.account_status', 'pending')
            ->assertJsonPath('data.role', 'Employee')
            ->assertJsonPath('data.invitation_status', 'pending')
            ->assertJsonPath('data.invitation_delivery_status', 'sent')
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.token')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Pragma', 'no-cache');
        $activationCode = (string) $response->json('data.activation_code');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $activationCode);
        $this->assertNotSame($response->json('data.employee_number'), $activationCode);

        $employee = Employee::query()
            ->with(['user.roles', 'personalDetails'])
            ->where('employee_number', $response->json('data.employee_number'))
            ->firstOrFail();
        $this->created['employees'][] = (int) $employee->getKey();
        $this->created['users'][] = (int) $employee->user_id;

        $this->assertSame($payload['easy_timepro_id'], $employee->employee_number);
        $this->assertSame('pending', $employee->user->account_status);
        $this->assertNull($employee->user->email_verified_at);
        $this->assertTrue($employee->user->must_change_password);
        $this->assertFalse($employee->user->canAuthenticate());
        $this->assertSame(['Employee'], $employee->user->roles->pluck('name')->all());
        $this->assertSame($payload['mobile_number'], $employee->personalDetails->mobile_number);
        $this->assertSame($payload['employment_type'], $employee->employment_type);
        $this->assertSame($payload['pre_onboarding_date'], $employee->pre_onboarding_date->toDateString());
        $officeAssignment = DB::table('employee_office_assignments')->where('employee_id', $employee->getKey())->first();
        $this->assertNotNull($officeAssignment);
        $this->assertSame('scheduled', $officeAssignment->status);
        $this->assertSame((int) $organization['office']->getKey(), (int) $officeAssignment->office_id);
        $this->assertSame($payload['joining_date'], substr((string) $officeAssignment->effective_from_utc, 0, 10));

        $reporting = ReportingRelationship::query()
            ->where('employee_id', $employee->getKey())
            ->where('relationship_type', 'primary')
            ->firstOrFail();
        $membership = $this->testConnection->table('team_members')
            ->where('employee_id', $employee->getKey())
            ->where('membership_type', 'primary')
            ->first();
        $this->assertSame($manager->getKey(), $reporting->reports_to_employee_id);
        $this->assertSame($organization['team']->getKey(), $membership->team_id);
        $this->assertSame('scheduled', $reporting->status);
        $this->assertSame('scheduled', $membership->status);
        $invitation = EmployeeInvitation::query()->where('employee_id', $employee->getKey())->firstOrFail();
        $this->assertSame('pending', $invitation->status);
        $this->assertEqualsWithDelta(
            CarbonImmutable::now('UTC')->addDay()->getTimestamp(),
            $invitation->expires_at->getTimestamp(),
            5,
        );
        Mail::assertSent(EmployeeInvitationMail::class, function (EmployeeInvitationMail $mail) use ($payload, $employee, $invitation, $activationCode): bool {
            $body = $mail->render();
            preg_match('/token=([a-f0-9]{64})/', $body, $matches);
            $token = $matches[1] ?? '';

            return $mail->hasTo($payload['official_email'])
                && $mail->employeeNumber === $employee->employee_number
                && str_contains($body, $employee->employee_number)
                && str_contains($body, 'one-time activation code')
                && str_contains($body, $payload['official_email'])
                && str_contains($body, 'https://portal.example.test/activate?token=')
                && ! str_contains($body, 'untrusted.example.test')
                && $token !== ''
                && $token === $activationCode
                && hash('sha256', $token) === $invitation->getRawOriginal('token_hash')
                && str_contains($body, 'expires')
                && ! str_contains($body, 'password=');
        });

        $this->getJson('/api/v1/employee-invitations?status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.id', $invitation->getKey())
            ->assertJsonPath('data.0.recipient_email', strtolower($payload['official_email']))
            ->assertJsonMissingPath('data.0.activation_code');

        $reissueResponse = $this->postJson('/api/v1/employee-invitations/'.$invitation->getKey().'/reissue')
            ->assertCreated()
            ->assertJsonMissingPath('data.token')
            ->assertHeader('Cache-Control', 'no-store, private');
        $reissuedCode = (string) $reissueResponse->json('data.activation_code');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $reissuedCode);
        $this->assertNotSame($activationCode, $reissuedCode);
        $this->assertSame('cancelled', $invitation->fresh()->status);
        $this->assertSame(1, EmployeeInvitation::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', 'pending')
            ->count());
        Mail::assertSent(EmployeeInvitationMail::class, 2);

        $audit = $this->testConnection->table('audit_logs')
            ->where('entity_type', 'employee')
            ->where('entity_id', $employee->getKey())
            ->where('action', 'employee.provisioned')
            ->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($payload['official_email'], (string) $audit->after_state);
        $this->assertStringNotContainsString($payload['mobile_number'], (string) $audit->after_state);

        $this->postJson('/api/v1/employees', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['official_email']);
        $this->assertSame(1, User::query()->where('email', strtolower($payload['official_email']))->count());
        preg_match('/token=([a-f0-9]{64})/', Mail::sent(EmployeeInvitationMail::class)->last()->render(), $matches);
        app(EmployeeInvitationService::class)->accept($matches[1], 'Secure!NewPassword123');
        $newUser = $employee->user->fresh();
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($newUser, 'Employee');
        Sanctum::actingAs($newUser, [], 'web');
        $this->getJson('/api/v1/onboarding')->assertOk()->assertJsonPath('data.stage', 'profile_pending');
        $this->postJson('/api/v1/attendance/work-sessions', [])->assertForbidden()->assertJsonPath('code', 'onboarding_required');
        $this->getJson('/api/v1/finance/expense-categories')->assertForbidden()->assertJsonPath('code', 'onboarding_required');
        $this->getJson('/api/v1/employees/'.$manager->id.'/profile')->assertForbidden();
        $this->patchJson('/api/v1/onboarding/employment-classification', ['employment_category' => 'fresher'])->assertOk();
        $this->postJson('/api/v1/onboarding/submit')->assertUnprocessable();
        $this->postJson('/api/v1/onboarding/profile-submit')->assertOk()->assertJsonPath('data.stage', 'policies_pending');
        $this->patchJson('/api/v1/onboarding/personal-information', [
            'father_name' => 'Synthetic Father', 'mother_name' => 'Synthetic Mother',
            'date_of_birth' => '1994-04-12', 'gender' => 'prefer_not_to_say',
            'personal_email' => 'personal-'.strtolower(bin2hex(random_bytes(4))).'@example.test',
            'mobile_number' => '9876543210',
        ])->assertOk();
        $this->patchJson('/api/v1/onboarding/addresses-and-contacts', [
            'same_as_current_address' => true,
            'current_address' => [
                'line_1' => '12 Synthetic Flat', 'locality' => 'Synthetic Locality', 'city' => 'Pune',
                'district' => 'Pune', 'state' => 'Maharashtra', 'postal_code' => '411001', 'country_code' => 'IN',
            ],
        ])->assertOk();
        // Regression (live 2026-12-21): the first saved contact must become
        // primary even when the form sends is_primary=false, otherwise the
        // candidate is stuck and Next section never unlocks.
        $this->postJson('/api/v1/employees/'.$employee->id.'/emergency-contacts', [
            'contact_name' => 'Synthetic Emergency Contact', 'relationship' => 'Parent',
            'phone_number' => '9876543211', 'alternate_phone_number' => '9876543212', 'is_primary' => false,
        ])->assertCreated()->assertJsonPath('data.is_primary', true);
        $this->postJson('/api/v1/onboarding/submit')->assertUnprocessable();
        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => $this->code('POL'), 'version' => '1', 'title' => 'Onboarding policy',
            'storage_key' => 'test-policy.pdf', 'sha256' => str_repeat('a', 64),
            'status' => 'published', 'mandatory' => true, 'effective_from_utc' => now('UTC')->subMinute(),
        ]);
        try {
            DB::table('employee_policy_acceptances')->insert([
                'employee_id' => $employee->id, 'policy_document_id' => $policyId,
                'scrolled_to_end_at_utc' => now('UTC'), 'accepted_at_utc' => now('UTC'),
            ]);
            $videoBytes = pack('N', 24).'ftypmp42synthetic-video';
            Storage::fake('private');
            Storage::disk('private')->put('orientation/test-v1.mp4', $videoBytes);
            config([
                'onboarding.orientation_version' => 'test-v1',
                'onboarding.orientation_duration_seconds' => 60,
                'onboarding.orientation_storage_disk' => 'private',
                'onboarding.orientation_storage_key' => 'orientation/test-v1.mp4',
                'onboarding.orientation_sha256' => hash('sha256', $videoBytes),
            ]);
            $this->getJson('/api/v1/onboarding')->assertOk()->assertJsonPath('data.stage', 'orientation_pending');
            DB::table('employee_orientation_video_progress')->insert([
                'employee_id' => $employee->id, 'content_version' => 'test-v1', 'duration_seconds' => 60,
                'last_position_seconds' => 60, 'watched_seconds' => 60,
                'playback_session_id' => (string) Str::uuid(),
                'last_event_id' => (string) Str::uuid(),
                'last_event_sequence' => 1, 'tracking_state' => 'server_tracked',
                'last_watched_at_utc' => now('UTC'), 'completed_at_utc' => now('UTC'),
            ]);
            $education = $employee->educationRecords()->create([
                'qualification' => 'Synthetic completed qualification', 'course' => 'Computer Science',
                'institution' => 'Synthetic University', 'board_or_university' => 'Synthetic University Board',
                'passing_year' => 2022, 'score_type' => 'percentage', 'score_value' => 85.5,
            ]);
            $education->forceFill(['qualification_status' => 'completed'])->save();
            $this->postJson('/api/v1/onboarding/submit')->assertOk()->assertJsonPath('data.stage', 'hr_review');
            $this->postJson('/api/v1/employees/'.$employee->id.'/onboarding/review', ['decision' => 'approved'])->assertForbidden();
            Auth::forgetGuards();
            $this->selectWorkspaceForTest($hrUser->fresh(), 'HR');
            Sanctum::actingAs($hrUser->fresh(), [], 'web');
            $this->postJson('/api/v1/employees/'.$employee->id.'/onboarding/review', ['decision' => 'approved'])->assertOk();
            Auth::forgetGuards();
            $this->selectWorkspaceForTest($newUser->fresh(), 'Employee');
            Sanctum::actingAs($newUser->fresh(), [], 'web');
            $this->getJson('/api/v1/onboarding')->assertOk();
            $this->postJson('/api/v1/attendance/work-sessions', [])->assertForbidden()->assertJsonPath('code', 'employment_not_started');
            $this->getJson('/api/v1/finance/expense-categories')->assertForbidden()->assertJsonPath('code', 'employment_not_started');
            CarbonImmutable::setTestNow(CarbonImmutable::parse($payload['joining_date'].' 12:00:00', config('app.business_timezone')));
            try {
                $response = $this->postJson('/api/v1/attendance/work-sessions', []);
                $this->assertNotSame('employment_not_started', $response->json('code'));
                $this->assertLessThan(500, $response->status());
            } finally {
                CarbonImmutable::setTestNow();
            }
        } finally {
            DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)->delete();
            DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)->delete();
            DB::table('policy_documents')->where('id', $policyId)->delete();
        }
    }

    public function test_admin_can_provision_an_hr_account_in_the_admin_workspace(): void
    {
        Mail::fake();
        config(['app.invitation_url' => 'https://portal.example.test/activate', 'mail.default' => 'array']);
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $manager->user()->firstOrFail()->forceFill([
            'account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false,
        ])->save();
        $admin = $this->createEmployee($organization['designation'], $organization['office']);
        $adminUser = $admin->user()->firstOrFail();
        $adminUser->forceFill([
            'account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false,
        ])->save();
        $adminUser->assignRole(Role::findByName('Admin', 'web'));
        $this->selectWorkspaceForTest($adminUser->fresh(), 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');

        $payload = [...$this->employeeProvisioningPayload($organization, $manager), 'role' => 'HR'];
        $response = $this->postJson('/api/v1/employees', $payload)
            ->assertCreated()
            ->assertJsonPath('data.role', 'HR')
            ->assertJsonPath('data.invitation_delivery_status', 'sent');
        $employee = Employee::query()->with('user.roles')->whereKey($response->json('data.employee_id'))->firstOrFail();
        $this->created['employees'][] = (int) $employee->getKey();
        $this->created['users'][] = (int) $employee->user_id;
        $this->assertSame(['HR'], $employee->user->roles->pluck('name')->all());
        Mail::assertSent(EmployeeInvitationMail::class, fn (EmployeeInvitationMail $mail): bool => $mail->hasTo($payload['official_email']));
    }

    public function test_admin_can_provision_a_manager_account_with_switchable_workspaces(): void
    {
        // Go-live onboarding order is Manager/TL/HR first: Admin must be
        // able to provision a Manager through the API (previously role
        // validation only allowed Employee/HR, so Manager needed a
        // manual DB grant). Manager auto-gets Team Leader + Employee
        // workspaces for role switching.
        Mail::fake();
        config(['app.invitation_url' => 'https://portal.example.test/activate', 'mail.default' => 'array']);
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $manager->user()->firstOrFail()->forceFill([
            'account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false,
        ])->save();
        $admin = $this->createEmployee($organization['designation'], $organization['office']);
        $adminUser = $admin->user()->firstOrFail();
        $adminUser->forceFill([
            'account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false,
        ])->save();
        $adminUser->assignRole(Role::findByName('Admin', 'web'));
        $this->selectWorkspaceForTest($adminUser->fresh(), 'Admin');
        Sanctum::actingAs($adminUser->fresh(), [], 'web');

        $payload = [...$this->employeeProvisioningPayload($organization, $manager), 'role' => 'Manager'];
        $response = $this->postJson('/api/v1/employees', $payload)
            ->assertCreated()
            ->assertJsonPath('data.role', 'Manager');
        $employee = Employee::query()->with('user.roles')->whereKey($response->json('data.employee_id'))->firstOrFail();
        $this->created['employees'][] = (int) $employee->getKey();
        $this->created['users'][] = (int) $employee->user_id;
        $this->assertSame(
            ['Employee', 'Manager', 'Team Leader'],
            $employee->user->roles->pluck('name')->sort()->values()->all()
        );

        // HR may not provision a Manager (privileged workspace).
        $hr = $this->createEmployee($organization['designation'], $organization['office']);
        $hrUser = $hr->user()->firstOrFail();
        $hrUser->forceFill([
            'account_status' => 'active', 'email_verified_at' => CarbonImmutable::now('UTC'), 'must_change_password' => false,
        ])->save();
        $hrUser->assignRole(Role::findByName('HR', 'web'));
        $this->selectWorkspaceForTest($hrUser->fresh(), 'HR');
        Sanctum::actingAs($hrUser->fresh(), [], 'web');
        $hrPayload = [...$this->employeeProvisioningPayload($organization, $manager), 'role' => 'Manager'];
        $this->postJson('/api/v1/employees', $hrPayload)->assertForbidden();
    }

    public function test_employee_import_previews_duplicates_then_creates_only_pending_onboarding_accounts_once(): void
    {
        Storage::fake('private');
        Mail::fake();
        config([
            'app.invitation_url' => 'https://portal.example.test/activate',
            'mail.default' => 'array',
            'auth.employee_invitation_expire_minutes' => 1440,
        ]);
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $managerUser = $manager->user()->firstOrFail();
        $managerUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $managerUser->assignRole(Role::findByName('Employee', 'web'));

        $existing = $this->createEmployee($organization['designation'], $organization['office']);
        $existingUser = $existing->user()->firstOrFail();
        $existingUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $existingUser->assignRole(Role::findByName('Employee', 'web'));

        $employeeActor = $this->createEmployee($organization['designation'], $organization['office']);
        $employeeUser = $employeeActor->user()->firstOrFail();
        $employeeUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $employeeUser->assignRole(Role::findByName('Employee', 'web'));

        $hr = $this->createEmployee($organization['designation'], $organization['office']);
        $hrUser = $hr->user()->firstOrFail();
        $hrUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hrUser->assignRole(Role::findByName('HR', 'web'));

        $events = 0;
        Event::listen(EmployeeInvitationIssued::class, static function () use (&$events): void {
            $events++;
        });
        $headers = ['full_name', 'easy_timepro_id', 'official_email', 'mobile_number', 'department_id', 'designation_id', 'office_id',
            'reporting_manager_employee_id', 'team_id', 'joining_date', 'pre_onboarding_date', 'employment_type'];
        $email = 'import-'.strtolower(bin2hex(random_bytes(5))).'@example.test';
        $joining = CarbonImmutable::now('UTC')->toDateString();
        $prior = CarbonImmutable::now('UTC')->subDay()->toDateString();
        $validRow = ['Imported Synthetic Employee', 'TP-IMPORT-'.strtoupper(bin2hex(random_bytes(3))), $email, '+91 12345 67890', (string) $organization['department']->id,
            (string) $organization['designation']->id, (string) $organization['office']->id, (string) $manager->id,
            (string) $organization['team']->id, $joining, $prior, 'Full-time'];
        $duplicateRow = ['Duplicate Synthetic Employee', 'TP-IMPORT-DUP-'.strtoupper(bin2hex(random_bytes(3))), $existingUser->email, '+91 12345 67891',
            (string) $organization['department']->id, (string) $organization['designation']->id,
            (string) $organization['office']->id, (string) $manager->id, '', $joining, $prior, 'Full-time'];
        $encodeRow = static fn (array $cells): string => implode(',', array_map(
            static fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"',
            $cells,
        ));
        $csv = implode("\r\n", [$encodeRow($headers), $encodeRow($validRow), $encodeRow($duplicateRow)])."\r\n";

        $this->selectWorkspaceForTest($employeeUser->fresh(), 'Employee');
        Sanctum::actingAs($employeeUser->fresh(), [], 'web');
        $this->post('/api/v1/employee-imports/preview', [
            'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
        ], ['Accept' => 'application/json'])->assertForbidden();

        Auth::forgetGuards();
        $this->selectWorkspaceForTest($hrUser->fresh(), 'HR');
        Sanctum::actingAs($hrUser->fresh(), [], 'web');
        $preview = $this->post('/api/v1/employee-imports/preview', [
            'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.valid_rows', 1)
            ->assertJsonPath('data.rejected_rows', 1)
            ->assertJsonPath('rows.1.errors.official_email.0', 'invalid_or_duplicate_value')
            ->json();
        $batchId = $preview['data']['id'];
        $this->assertArrayNotHasKey('storage_key', $preview['data']);
        $this->assertStringNotContainsString($email, json_encode($preview, JSON_THROW_ON_ERROR));

        $result = $this->postJson('/api/v1/employee-imports/'.$batchId.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed_with_errors')
            ->assertJsonPath('data.created_rows', 1)
            ->assertJsonPath('data.rejected_rows', 1);
        $createdId = $result->json('rows.0.employee_id');
        $this->assertNotNull($createdId);
        $createdEmployee = Employee::query()->findOrFail($createdId);
        $this->created['employees'][] = (int) $createdEmployee->id;
        $this->created['users'][] = (int) $createdEmployee->user_id;
        $this->assertSame('pending', $createdEmployee->user()->value('account_status'));
        $this->assertSame('draft', $this->testConnection->table('employee_onboarding_records')
            ->where('employee_id', $createdId)->value('status'));
        $this->assertSame(1, $events);

        $this->postJson('/api/v1/employee-imports/'.$batchId.'/confirm')->assertOk()
            ->assertJsonPath('data.created_rows', 1);
        $this->assertSame(1, $events);
        $this->getJson('/api/v1/employee-imports/'.$batchId)->assertOk()
            ->assertJsonPath('data.status', 'completed_with_errors');
    }

    public function test_employee_provisioning_requires_hr_permission_and_rejects_escalation_and_invalid_references(): void
    {
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $employeeActor = $this->createEmployee($organization['designation'], $organization['office']);
        $payload = $this->employeeProvisioningPayload($organization, $manager);

        Auth::forgetGuards();
        $this->postJson('/api/v1/employees', $payload)->assertUnauthorized();

        $employeeUser = $employeeActor->user()->firstOrFail();
        $employeeUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $employeeUser->assignRole(Role::findByName('Employee', 'web'));
        $this->selectWorkspaceForTest($employeeUser->fresh(), 'Employee');
        Sanctum::actingAs($employeeUser->fresh(), [], 'web');
        $this->postJson('/api/v1/employees', $payload)->assertForbidden();

        Auth::forgetGuards();
        $managerUser = $manager->user()->firstOrFail();
        $managerUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $managerUser->assignRole(Role::findByName('Manager', 'web'));
        $this->selectWorkspaceForTest($managerUser->fresh(), 'Manager');
        Sanctum::actingAs($managerUser->fresh(), [], 'web');
        $this->postJson('/api/v1/employees', $payload)->assertForbidden();

        Auth::forgetGuards();
        $hr = $this->createEmployee($organization['designation'], $organization['office']);
        $hrUser = $hr->user()->firstOrFail();
        $hrUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hrUser->assignRole(Role::findByName('HR', 'web'));
        $this->selectWorkspaceForTest($hrUser->fresh(), 'HR');
        Sanctum::actingAs($hrUser->fresh(), [], 'web');

        $beforeProvisioningUsers = User::query()->count();
        config(['app.invitation_url' => null]);
        $this->postJson('/api/v1/employees', $payload)->assertStatus(503);
        $this->assertSame($beforeProvisioningUsers, User::query()->count());
        config(['app.invitation_url' => 'https://portal.example.test/activate']);

        $otherDepartment = Department::query()->create([
            'code' => $this->code('DEP'),
            'name' => 'Other Department '.$this->suffix(),
        ]);
        $this->created['departments'][] = (int) $otherDepartment->getKey();
        $otherDesignation = $otherDepartment->designations()->create([
            'code' => $this->code('DSG'),
            'name' => 'Other Designation '.$this->suffix(),
        ]);
        $this->created['designations'][] = (int) $otherDesignation->getKey();

        $this->postJson('/api/v1/employees', [...$payload, 'designation_id' => $otherDesignation->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['designation_id']);
        $this->postJson('/api/v1/employees', [...$payload, 'office_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['office_id']);
        $this->postJson('/api/v1/employees', [...$payload, 'pre_onboarding_date' => CarbonImmutable::parse($payload['joining_date'])->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['pre_onboarding_date']);
        $this->postJson('/api/v1/employees', [...$payload, 'role' => 'Admin'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
        $this->assertSame(0, User::query()->where('email', strtolower($payload['official_email']))->count());
    }

    public function test_concurrent_employee_provisioning_creates_only_one_account_for_an_email(): void
    {
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $manager->user()->firstOrFail()->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hr = $this->createEmployee($organization['designation'], $organization['office']);
        $hrUser = $hr->user()->firstOrFail();
        $hrUser->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $hrUser->assignRole(Role::findByName('HR', 'web'));
        $hrRoleId = (int) Role::findByName('HR', 'web')->getKey();
        $payload = $this->employeeProvisioningPayload($organization, $manager);

        $script = <<<'PHP'
            $root = $argv[1];
            require $root.'/vendor/autoload.php';
            $app = require $root.'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (getenv('APP_ENV') !== 'testing'
                || getenv('DB_CONNECTION') !== 'sqlite'
                || getenv('DB_DATABASE') !== ':memory:'
                || getenv('DB_URL') !== ''
                || getenv('ORG_TEST_DB_HOST') !== '127.0.0.1'
                || getenv('ORG_TEST_DB_PORT') !== '13318'
                || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test'
                || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                fwrite(STDERR, 'isolated test database guard rejected configuration');
                exit(10);
            }
            $sslCa = getenv('ORG_TEST_DB_SSL_CA');
            config(['database.connections.employee_provisioning_concurrency_test' => [
                'driver' => 'mysql',
                'host' => getenv('ORG_TEST_DB_HOST'),
                'port' => getenv('ORG_TEST_DB_PORT'),
                'database' => getenv('ORG_TEST_DB_DATABASE'),
                'username' => getenv('ORG_TEST_DB_USERNAME'),
                'password' => getenv('ORG_TEST_DB_PASSWORD'),
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
                'timezone' => '+00:00',
                'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => $sslCa,
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ]]);
            Illuminate\Support\Facades\DB::purge('employee_provisioning_concurrency_test');
            Illuminate\Support\Facades\DB::setDefaultConnection('employee_provisioning_concurrency_test');
            $request = app('request');
            $request->attributes->set('workspace.user_id', (int) $argv[2]);
            $request->attributes->set('workspace.role_id', (int) $argv[3]);
            $request->attributes->set('workspace.role_name', 'HR');
            $request->attributes->set('workspace.invalidated', false);
            $actor = App\Models\User::query()->findOrFail((int) $argv[2]);
            $data = json_decode(base64_decode($argv[4]), true, 512, JSON_THROW_ON_ERROR);
            try {
                $result = app(App\Services\Employees\EmployeeProvisioningService::class)->provision($actor, $data);
                echo 'CREATED|'.$result['employee']->id.'|'.$result['user']->id;
            } catch (Illuminate\Validation\ValidationException $exception) {
                if (array_key_exists('official_email', $exception->errors())) {
                    echo 'DUPLICATE';
                } else {
                    fwrite(STDERR, get_class($exception));
                    exit(1);
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
                exit(1);
            }
            PHP;

        $environment = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) getenv('APP_KEY'),
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
            'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
            'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
            'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
            'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
            'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
            'INVITATION_URL' => 'https://portal.example.test/activate',
        ];
        $arguments = [PHP_BINARY, '-r', $script, base_path(), (string) $hrUser->getKey(), (string) $hrRoleId, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))];
        $first = new Process($arguments, base_path(), $environment, timeout: 30);
        $second = new Process($arguments, base_path(), $environment, timeout: 30);
        $lockName = 'eev_workforce_employee_structure_v1';
        $lock = $this->testConnection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        $this->assertSame(1, (int) $lock->acquired);

        try {
            $first->start();
            $second->start();
            usleep(700_000);
            $this->assertTrue($first->isRunning() && $second->isRunning(), 'Both independent provisioning requests must wait for the shared structure lock.');
        } finally {
            $this->testConnection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }

        $first->wait();
        $second->wait();
        $this->assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $this->assertSame(0, $second->getExitCode(), $second->getErrorOutput());
        $outputs = [$first->getOutput(), $second->getOutput()];
        $created = array_values(array_filter($outputs, static fn (string $output): bool => str_starts_with($output, 'CREATED|')));
        $this->assertCount(1, $created, implode(' | ', $outputs));
        $this->assertContains('DUPLICATE', $outputs);

        [, $employeeId, $userId] = explode('|', $created[0]);
        $this->created['employees'][] = (int) $employeeId;
        $this->created['users'][] = (int) $userId;
        $this->assertSame(1, User::query()->where('email', strtolower($payload['official_email']))->count());
        $this->assertSame(1, Employee::query()->where('user_id', $userId)->count());
    }

    public function test_employee_relations_and_archive_preserve_reporting_and_team_history(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $startedAt = CarbonImmutable::now('UTC')->subDays(2)->startOfSecond();
        $teamMembership = app(TeamMembershipService::class)->assign(
            $employee->id,
            $organization['team']->id,
            'primary',
            $startedAt,
        );
        $reporting = app(ReportingRelationshipService::class)->assign(
            $employee->id,
            $manager->id,
            'primary',
            $startedAt,
        );

        $archivedAt = CarbonImmutable::now('UTC')->subMinute();
        [$session, $interval] = DB::transaction(function () use ($employee, $archivedAt): array {
            $day = AttendanceDay::query()->create([
                'employee_id' => $employee->id,
                'work_date' => $archivedAt->setTimezone('Asia/Kolkata')->toDateString(),
                'work_timezone' => 'Asia/Kolkata',
            ]);
            $session = AttendanceSession::query()->create([
                'attendance_day_id' => $day->id,
                'employee_id' => $employee->id,
                'session_number' => 1,
                'check_in_at_utc' => $archivedAt->subHour(),
                'check_in_source' => 'manual_entry',
                'work_mode' => 'remote',
            ]);
            $interval = new AttendanceWorkModeInterval;
            $interval->forceFill([
                'attendance_day_id' => $day->id,
                'attendance_session_id' => $session->id,
                'employee_id' => $employee->id,
                'started_by_user_id' => $employee->user_id,
                'mode' => 'SYSTEM_WORK',
                'started_at_utc' => $archivedAt->subSeconds(30),
            ])->save();

            return [$session, $interval];
        });

        $this->assertTrue($employee->user->is($employee->user()->first()));
        $this->assertTrue($employee->designation->is($organization['designation']));
        $this->assertTrue($employee->department->is($organization['department']));
        $this->assertTrue($employee->office->is($organization['office']));
        $this->assertTrue($organization['department']->employees->contains('id', $employee->id));
        $this->assertTrue($organization['team']->employees->contains('id', $employee->id));
        $this->assertTrue($teamMembership->employee->is($employee));
        $this->assertTrue($teamMembership->team->is($organization['team']));
        $this->assertTrue($reporting->employee->is($employee));
        $this->assertTrue($reporting->reportsTo->is($manager));
        $this->assertTrue($employee->reportsToEmployees->contains('id', $manager->id));
        $this->assertTrue($manager->directReports->contains('id', $employee->id));

        $archived = app(EmployeeArchiveService::class)->archive($employee->id, $archivedAt);

        $this->assertSame('archived', $archived->status);
        $this->assertNotNull($archived->archived_at);
        $this->assertNotNull($archived->employment_ended_at);
        $this->assertSame('ended', $teamMembership->fresh()->status);
        $this->assertSame('ended', $reporting->fresh()->status);
        $this->assertSame('disabled', $employee->user()->withTrashed()->firstOrFail()->account_status);
        $this->assertSame('account_inactive', $interval->fresh()->ended_reason);
        $this->assertSame($archivedAt->format('Y-m-d H:i:s.u'), $interval->fresh()->ended_at_utc->format('Y-m-d H:i:s.u'));
        $this->assertNull($interval->fresh()->ended_by_user_id);
        $this->assertNull($session->fresh()->check_out_at_utc);
        $this->assertTrue(Employee::query()->whereKey($employee->id)->exists());
        $this->assertFalse($employee->fresh()->teams()->exists());
        $this->assertFalse($employee->fresh()->reportsToEmployees()->exists());

        try {
            $employee->delete();
            $this->fail('Historical employee records must be protected from hard deletion.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_invitations_are_authorized_hashed_single_use_and_reissuable(): void
    {
        $organization = $this->createOrganization();
        $issuerEmployee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee->user->forceFill(['password' => Hash::make('InitialPendingPassword!123')])->save();
        $this->assertFalse($employee->user->fresh()->canAuthenticate());
        $this->postJson('/login', [
            'email' => $employee->user->email,
            'password' => 'InitialPendingPassword!123',
        ])->assertUnprocessable();
        $issuer = $issuerEmployee->user;
        $issuer->account_status = 'active';
        $issuer->must_change_password = false;
        $issuer->email_verified_at = now('UTC');
        $issuer->save();
        $service = app(EmployeeInvitationService::class);

        try {
            $service->issue($issuer, $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->fail('Issuer without permission must be denied.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $role = Role::query()->create(['name' => 'Invitation issuer '.$this->suffix(), 'guard_name' => 'web']);
        $otherRole = Role::query()->create(['name' => 'Invitation secondary '.$this->suffix(), 'guard_name' => 'web']);
        $adminRole = Role::query()->firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $createdAdminRole = $adminRole->wasRecentlyCreated;
        $adminHadPermission = $adminRole->hasPermissionTo($permission);

        try {
            $role->givePermissionTo($permission);
            $adminRole->givePermissionTo($permission);
            $issuer->assignRole($role, $otherRole, $adminRole);
            $this->assertCount(3, $issuer->fresh()->roles);
            $this->selectWorkspaceForTest($issuer->fresh(), 'Admin');

            $staleIssuer = $issuer->fresh();
            $issuer->account_status = 'suspended';
            $issuer->save();
            try {
                $service->issue($staleIssuer, $employee->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('A suspended issuer must not be able to use stale model state.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $issuer->account_status = 'active';
            $issuer->save();

            $first = $service->issue($issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertNotSame($first['token'], $first['invitation']->getRawOriginal('token_hash'));
            $this->assertSame(hash('sha256', $first['token']), $first['invitation']->getRawOriginal('token_hash'));
            $this->assertSame($issuer->id, $first['invitation']->issuer->id);
            $this->assertTrue($employee->invitations->contains('id', $first['invitation']->id));

            $second = $service->issue($issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertSame('cancelled', $first['invitation']->fresh()->status);
            $this->assertNotNull($first['invitation']->fresh()->cancelled_at);
            $this->assertSame(1, EmployeeInvitation::query()->where('employee_id', $employee->id)->where('status', 'pending')->count());

            $reissueEmployee = $this->createEmployee($organization['designation'], $organization['office']);
            $toReissue = $service->issue($issuer->fresh(), $reissueEmployee->id, CarbonImmutable::now('UTC')->addDay());
            $reissued = $service->reissue($issuer->fresh(), $toReissue['invitation']->id, CarbonImmutable::now('UTC')->addHours(23));
            $this->assertSame('cancelled', $toReissue['invitation']->fresh()->status);
            $this->assertSame('pending', $reissued['invitation']->fresh()->status);
            $this->assertNotSame($toReissue['token'], $reissued['token']);
            $this->assertSame(1, EmployeeInvitation::query()->where('employee_id', $reissueEmployee->id)->where('status', 'pending')->count());

            try {
                $service->accept($toReissue['token'], 'Valid!Password123456');
                $this->fail('A superseded token must not activate its account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $service->cancel($issuer->fresh(), $reissued['invitation']->id);

            $this->assertQueryRejected(fn () => DB::table('employee_invitations')->insert([
                'employee_id' => $employee->id,
                'user_id' => $employee->user_id,
                'issued_by_user_id' => $issuer->id,
                'recipient_email' => $employee->user->email,
                'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                'status' => 'pending',
                'expires_at' => CarbonImmutable::now('UTC')->addDay(),
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]));

            try {
                $service->accept($first['token'], 'Valid!Password123456');
                $this->fail('Cancelled invitation must not activate an account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $secondEmployee = $this->createEmployee($organization['designation'], $organization['office']);
            $expiring = $service->issue($issuer->fresh(), $secondEmployee->id, CarbonImmutable::now('UTC')->addDay());
            DB::table('employee_invitations')->where('id', $expiring['invitation']->id)->update([
                'created_at' => CarbonImmutable::now('UTC')->subDays(2),
                'expires_at' => CarbonImmutable::now('UTC')->subDay(),
            ]);
            try {
                $service->accept($expiring['token'], 'Valid!Password123456');
                $this->fail('Expired invitation must not activate an account.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame('pending', $secondEmployee->user->fresh()->account_status);
            $this->assertSame('cancelled', $service->cancel($issuer->fresh(), $expiring['invitation']->id)->status);

            // First-login OTP (Group 5): activation posts below carry the
            // emailed code; the code is not consumed by failed attempts.
            $otpCode = app(FirstLoginOtpService::class)->request($second['invitation'])['code'];

            $this->postJson('/api/v1/invitations/activate', [
                'token' => $second['token'],
                'otp' => $otpCode,
                'password' => 'weak',
                'password_confirmation' => 'weak',
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->postJson('/api/v1/invitations/activate', [
                'token' => $second['token'],
                'otp' => $otpCode,
                'password' => 'Valid!Password123456',
                'password_confirmation' => 'Different!Password123456',
            ])->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->assertSame('pending', $second['invitation']->fresh()->status);

            $this->postJson('/api/v1/invitations/activate', [
                'email' => 'other@example.test',
                'token' => $second['token'],
                'otp' => $otpCode,
                'password' => 'Valid!Password123456',
                'password_confirmation' => 'Valid!Password123456',
            ])->assertUnprocessable()->assertJsonValidationErrors('invitation');
            $this->assertSame('pending', $second['invitation']->fresh()->status);

            $accepted = $service->accept($second['token'], 'Valid!Password123456', $employee->user->email);
            $this->assertSame('accepted', $accepted->status);
            $this->assertNotNull($accepted->accepted_at);
            $this->assertSame('active', $employee->user->fresh()->account_status);
            $this->assertTrue(Hash::check('Valid!Password123456', $employee->user->fresh()->password));
            $this->assertNotNull($employee->user->fresh()->email_verified_at);
            $this->assertTrue($employee->user->fresh()->canAuthenticate());
            $this->assertGuest('web');
            $this->assertSame(0, DB::table('sessions')->where('user_id', $employee->user_id)->count());
            $this->postJson('/login', [
                'email' => $employee->user->email,
                'password' => 'Valid!Password123456',
                'location' => [
                    'latitude' => 19.076,
                    'longitude' => 72.8777,
                    'accuracy_meters' => 20,
                    'captured_at' => now('UTC')->toIso8601String(),
                ],
            ])->assertOk();
            $this->assertAuthenticatedAs($employee->user->fresh(), 'web');

            try {
                $service->accept($second['token'], 'Valid!Password123456');
                $this->fail('Consumed invitation must not be accepted twice.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $this->assertQueryRejected(fn () => DB::table('employee_invitations')->insert([
                'employee_id' => $secondEmployee->id,
                'user_id' => $employee->user_id,
                'issued_by_user_id' => $issuer->id,
                'recipient_email' => $employee->user->email,
                'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                'status' => 'pending',
                'expires_at' => CarbonImmutable::now('UTC')->addDay(),
                'created_at' => CarbonImmutable::now('UTC'),
                'updated_at' => CarbonImmutable::now('UTC'),
            ]));
        } finally {
            $role->delete();
            $otherRole->delete();
            if ($createdAdminRole) {
                $adminRole->delete();
            }
            if (! $adminHadPermission && $adminRole->exists) {
                $adminRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_invitation_issuance_requires_admin_or_a_scoped_manager_with_permission(): void
    {
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $directReport = $this->createEmployee($organization['designation'], $organization['office']);
        $outOfScope = $this->createEmployee($organization['designation'], $organization['office']);
        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $role = Role::query()->firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $managerHadPermission = $role->hasPermissionTo($permission);
        $role->givePermissionTo($permission);
        $employeeRole = null;
        $employeeHadPermission = false;
        $manager->user->forceFill([
            'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
        ])->save();
        $manager->user->assignRole($role);
        $this->selectWorkspaceForTest($manager->user->fresh(), 'Manager');
        app(ReportingRelationshipService::class)->assign(
            $directReport->id,
            $manager->id,
            'primary',
            CarbonImmutable::now('UTC')->subMinute(),
        );

        try {
            $service = app(EmployeeInvitationService::class);
            $issued = $service->issue($manager->user->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
            $this->assertSame('pending', $issued['invitation']->status);
            $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $manager->user->id)
                ->where('category', 'onboarding')->where('reference_type', 'employee_invitation')
                ->where('reference_id', $issued['invitation']->id)->where('channel', 'in_app')->count());

            try {
                $service->issue($manager->user->fresh(), $outOfScope->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('Managers must not invite outside their active direct report scope.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $deliveredEvent = null;
            Event::listen(EmployeeInvitationIssued::class, function (EmployeeInvitationIssued $event) use (&$deliveredEvent): void {
                $deliveredEvent = $event;
            });
            config([
                'app.invitation_url' => 'https://portal.example.test/activate',
                'mail.default' => 'smtp',
                'mail.mailers.smtp.transport' => 'smtp',
                'mail.mailers.smtp.host' => 'smtp.example.test',
                'mail.mailers.smtp.port' => 465,
                'mail.mailers.smtp.username' => 'connect@example.test',
                'mail.mailers.smtp.password' => 'test-mailbox-password',
                'mail.from.address' => 'connect@example.test',
            ]);
            Mail::fake();
            $authenticatedManager = $manager->user->fresh();
            $authenticatedManager->withAccessToken(new TransientToken($authenticatedManager));
            Auth::guard('sanctum')->setUser($authenticatedManager);
            $this->postJson('/api/v1/employee-invitations', ['employee_id' => $outOfScope->id])
                ->assertUnprocessable();
            $apiResponse = $this->postJson('/api/v1/employee-invitations', ['employee_id' => $directReport->id], ['Host' => 'untrusted.example.test'])
                ->assertCreated()
                ->assertJsonMissingPath('data.token');
            $this->assertInstanceOf(EmployeeInvitationIssued::class, $deliveredEvent);
            $this->assertSame($apiResponse->json('data.id'), $deliveredEvent->invitation->id);
            $this->assertSame('https://portal.example.test/activate', config('app.invitation_url'));
            $this->assertSame(
                hash('sha256', $deliveredEvent->token),
                DB::table('employee_invitations')->where('id', $deliveredEvent->invitation->id)->value('token_hash'),
            );

            $employeeRole = Role::query()->firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
            $employeeHadPermission = $employeeRole->hasPermissionTo($permission);
            $employeeRole->givePermissionTo($permission);
            $employeeUser = $outOfScope->user;
            $employeeUser->forceFill([
                'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
            ])->save();
            $employeeUser->assignRole($employeeRole);
            $this->selectWorkspaceForTest($employeeUser->fresh(), 'Employee');

            try {
                $service->issue($employeeUser->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('An employee role must not issue invitations even when granted the permission.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $manager->user->forceFill(['two_factor_confirmed_at' => now('UTC')])->save();
            $this->selectWorkspaceForTest($manager->user->fresh(), 'Manager');

            try {
                $service->issue($manager->user->fresh(), $directReport->id, CarbonImmutable::now('UTC')->addDay());
                $this->fail('An account blocked by pending MFA must not issue invitations.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            $audit = DB::table('audit_logs')->where('entity_type', 'employee_invitation')->where('entity_id', $issued['invitation']->id)->first();
            $this->assertNotNull($audit);
            $this->assertSame('invitation.issued', $audit->action);
            $this->assertStringNotContainsString($issued['token'], json_encode([$audit->before_state, $audit->after_state]));
        } finally {
            if (! $managerHadPermission) {
                $role->revokePermissionTo($permission);
            }
            if ($employeeRole !== null && ! $employeeHadPermission) {
                $employeeRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_scoped_authorization_uses_active_workspace_and_temporal_employee_scope(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tableCount = $this->testConnection->selectOne(
            "SELECT COUNT(*) AS table_count FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
        );
        $this->assertSame(154, (int) $tableCount->table_count);
        $organization = $this->createOrganization();
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $directReport = $this->createEmployee($organization['designation'], $organization['office']);
        $indirectReport = $this->createEmployee($organization['designation'], $organization['office']);
        $teammate = $this->createEmployee($organization['designation'], $organization['office']);
        $expiredReport = $this->createEmployee($organization['designation'], $organization['office']);
        $unrelated = $this->createEmployee($organization['designation'], $organization['office']);

        $managerUser = $manager->user;
        $managerUser->forceFill([
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now('UTC'),
        ])->save();
        $managerRole = Role::findByName('Manager', 'web');
        $employeeRole = Role::findByName('Employee', 'web');
        $managerUser->assignRole($managerRole, $employeeRole);

        $from = CarbonImmutable::now('UTC')->subMinute();
        app(ReportingRelationshipService::class)->assign($directReport->id, $manager->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign($indirectReport->id, $directReport->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign(
            $expiredReport->id,
            $manager->id,
            'primary',
            CarbonImmutable::now('UTC')->subDays(2),
            CarbonImmutable::now('UTC')->subDay(),
        );
        app(TeamMembershipService::class)->assign($manager->id, $organization['team']->id, 'primary', $from);
        app(TeamMembershipService::class)->assign($teammate->id, $organization['team']->id, 'secondary', $from);

        $scope = app(EmployeeScopedAuthorization::class);
        $this->selectWorkspaceForTest($managerUser, 'Employee');
        $this->assertFalse($scope->hasPermission($managerUser, 'wfh.requests.decide'));
        $this->assertSame([], $scope->employees($managerUser, 'wfh.requests.decide', ['direct_reports'])->pluck('employees.id')->all());

        $this->selectWorkspaceForTest($managerUser, 'Manager');
        $directIds = $scope->employees($managerUser, 'wfh.requests.decide', ['direct_reports'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($directReport->id, $directIds);
        $this->assertNotContains($indirectReport->id, $directIds);
        $this->assertNotContains($expiredReport->id, $directIds);
        $this->assertNotContains($unrelated->id, $directIds);
        $this->assertTrue(Gate::forUser($managerUser)->allows('view', [$directReport, 'wfh.requests.decide', ['direct_reports']]));
        $this->assertFalse(Gate::forUser($managerUser)->allows('view', [$unrelated, 'wfh.requests.decide', ['direct_reports']]));

        $indirectIds = $scope->employees($managerUser, 'wfh.requests.decide', ['indirect_reports'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($indirectReport->id, $indirectIds);
        $this->assertNotContains($directReport->id, $indirectIds);
        $this->assertSame([$manager->id], $scope->employees($managerUser, 'wfh.requests.manage-own', ['self'])->pluck('employees.id')->map(intval(...))->all());

        $teamIds = $scope->employees($managerUser, 'wfh.requests.decide', ['shared_teams'])->pluck('employees.id')->map(intval(...))->all();
        $this->assertContains($teammate->id, $teamIds);
        $this->assertNotContains($unrelated->id, $teamIds);

        $plan = $this->testConnection->select(
            'EXPLAIN SELECT employee_id FROM reporting_relationships WHERE reports_to_employee_id = ? AND relationship_type = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$manager->id, 'primary', 'active', $from, $from],
        );
        $this->assertSame('reporting_manager_status_from_index', $plan[0]->key);

        $teamPlan = $this->testConnection->select(
            'EXPLAIN SELECT employee_id FROM team_members WHERE team_id = ? AND status = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [$organization['team']->id, 'active', $from, $from],
        );
        $this->assertSame('team_members_team_status_from_index', $teamPlan[0]->key);

        $this->testConnection->table('reporting_relationships')->insert([
            'employee_id' => $manager->id,
            'reports_to_employee_id' => $indirectReport->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from,
            'effective_to' => null,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->assertSame([], $scope->employees($managerUser, 'wfh.requests.decide', ['indirect_reports'])->pluck('employees.id')->all());

        $this->selectWorkspaceForTest($managerUser, 'Manager');
        $managerUser->removeRole($managerRole);
        $this->forgetWorkspaceContextForTest();
        $this->assertFalse($scope->hasPermission($managerUser->fresh(), 'wfh.requests.decide'));
        $this->assertSame([], $scope->employees($managerUser->fresh(), 'wfh.requests.decide', ['organization'])->pluck('employees.id')->all());
    }

    public function test_invitation_api_fails_closed_without_trusted_delivery_contract(): void
    {
        $this->seed(DatabaseSeeder::class);
        $organization = $this->createOrganization();
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $issuerEmployee = $this->createEmployee($organization['designation'], $organization['office']);
        $issuer = $issuerEmployee->user()->firstOrFail();
        $issuer->forceFill([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
        ])->save();
        $issuer->assignRole(Role::findByName('Admin', 'web'));
        $this->selectWorkspaceForTest($issuer->fresh(), 'Admin');

        $request = Request::create('/api/v1/employee-invitations', 'POST', [
            'employee_id' => $employee->id,
        ]);
        $request->setUserResolver(fn (): User => $issuer->fresh());
        config(['app.invitation_url' => null, 'mail.default' => 'array']);

        try {
            app(EmployeeInvitationController::class)->store(
                $request,
                app(EmployeeInvitationService::class),
                app(EmployeeInvitationDelivery::class),
            );
            $this->fail('Invitation issuance must fail when its trusted email integration is missing.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertStringContainsString('INVITATION_URL', $exception->getMessage());
            $this->assertStringContainsString('No employee record was created', $exception->getMessage());
        }

        $this->assertSame(0, EmployeeInvitation::query()->where('employee_id', $employee->id)->count());
    }

    public function test_invitation_delivery_accepts_a_complete_hostinger_smtp_configuration(): void
    {
        config([
            'app.invitation_url' => 'https://portal.example.test/activate',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.hostinger.com',
            'mail.mailers.smtp.port' => 465,
            'mail.mailers.smtp.username' => 'connect@example.test',
            'mail.mailers.smtp.password' => 'test-mailbox-password',
            'mail.from.address' => 'connect@example.test',
        ]);

        $this->assertTrue(Event::hasListeners(EmployeeInvitationIssued::class));
        app(EmployeeInvitationDelivery::class)->assertAvailable();
        $this->assertSame('smtp', config('mail.default'));
    }

    public function test_concurrent_invitation_inserts_allow_only_one_pending_record(): void
    {
        $organization = $this->createOrganization();
        $issuer = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                $now = Carbon\CarbonImmutable::now('UTC');
                Illuminate\Support\Facades\DB::table('employee_invitations')->insert([
                    'employee_id' => (int) getenv('TEST_INVITE_EMPLOYEE_ID'),
                    'user_id' => (int) getenv('TEST_INVITE_USER_ID'),
                    'issued_by_user_id' => (int) getenv('TEST_INVITE_ISSUER_ID'),
                    'recipient_email' => getenv('TEST_INVITE_EMAIL'),
                    'token_hash' => hash('sha256', bin2hex(random_bytes(32))),
                    'status' => 'pending',
                    'expires_at' => $now->addDay(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                echo 'created';
            } catch (Illuminate\Database\QueryException) {
                echo 'rejected';
            } catch (Throwable) {
                echo 'failed';
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $environment['TEST_INVITE_EMPLOYEE_ID'] = (string) $employee->id;
        $environment['TEST_INVITE_USER_ID'] = (string) $employee->user_id;
        $environment['TEST_INVITE_ISSUER_ID'] = (string) $issuer->user_id;
        $environment['TEST_INVITE_EMAIL'] = $employee->user->email;
        $processes = [];

        for ($i = 0; $i < 2; $i++) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame('', $stderr);
            $this->assertSame(0, proc_close($process));
            $outcomes[] = trim($stdout);
        }

        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(1, DB::table('employee_invitations')->where('employee_id', $employee->id)->where('status', 'pending')->count());
    }

    public function test_concurrent_activation_requests_consume_invitation_once_on_isolated_mysql(): void
    {
        $organization = $this->createOrganization();
        $issuerEmployee = $this->createEmployee($organization['designation'], $organization['office']);
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $issuer = $issuerEmployee->user;
        $issuer->forceFill([
            'account_status' => 'active', 'must_change_password' => false, 'email_verified_at' => now('UTC'),
        ])->save();
        $permission = Permission::query()->firstOrCreate(['name' => 'employees.invite', 'guard_name' => 'web']);
        $createdPermission = $permission->wasRecentlyCreated;
        $adminRole = Role::query()->firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $issuer->assignRole($adminRole);
        $adminHadPermission = $adminRole->hasPermissionTo($permission);
        $adminRole->givePermissionTo($permission);
        $employeeRole = Role::query()->firstOrCreate(['name' => 'Employee', 'guard_name' => 'web']);
        $employee->user->assignRole($employeeRole);
        $this->selectWorkspaceForTest($issuer->fresh(), 'Admin');
        $employee->user->forceFill([
            'two_factor_secret' => 'preserved-mfa-secret',
            'two_factor_recovery_codes' => 'preserved-recovery-codes',
            'two_factor_confirmed_at' => now('UTC'),
            'remember_token' => 'old-remember-token',
        ])->save();
        $issued = app(EmployeeInvitationService::class)->issue(
            $issuer->fresh(), $employee->id, CarbonImmutable::now('UTC')->addDay(),
        );
        $preActivationSession = 'activation-session-'.bin2hex(random_bytes(8));
        DB::table('sessions')->insert([
            'id' => $preActivationSession, 'user_id' => $employee->user_id, 'payload' => 'test', 'last_activity' => time(),
        ]);
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class,
            'tokenable_id' => $employee->user_id,
            'name' => 'activation-test',
            'token' => hash('sha256', bin2hex(random_bytes(32))),
            'abilities' => '["*"]',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        try {
            $worker = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                if (getenv('ORG_TEST_DB_HOST') !== '127.0.0.1' || getenv('ORG_TEST_DB_PORT') !== '13318'
                    || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test' || getenv('ORG_TEST_DB_USERNAME') !== 'eev_test_runner') {
                    exit(2);
                }
                $connection = config('database.connections.mysql');
                $connection['host'] = getenv('ORG_TEST_DB_HOST');
                $connection['port'] = getenv('ORG_TEST_DB_PORT');
                $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
                $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
                $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
                $connection['options'] = [PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'), PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true];
                config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
                app('db')->purge('mysql');
                $identity = app('db')->connection()->selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
                if ($identity->schema_name !== 'eev_workforce_test' || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                    || empty(app('db')->connection()->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value)) {
                    exit(3);
                }
                echo "READY\n";
                flush();
                fgets(STDIN);
                $request = Illuminate\Http\Request::create('/api/v1/invitations/activate', 'POST', [
                    'token' => getenv('TEST_INVITATION_TOKEN'),
                    'otp' => getenv('TEST_ACTIVATION_OTP'),
                    'password' => getenv('TEST_ACTIVATION_PASSWORD'),
                    'password_confirmation' => getenv('TEST_ACTIVATION_PASSWORD'),
                ], [], [], ['HTTP_ACCEPT' => 'application/json']);
                $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
                echo $response->getStatusCode();
                $app->make(Illuminate\Contracts\Http\Kernel::class)->terminate($request, $response);
                PHP;

            $environment = getenv();
            $this->assertIsArray($environment);
            $environment['TEST_INVITATION_TOKEN'] = $issued['token'];
            // First-login OTP (Group 5): both racing workers carry the
            // same emailed code; the winner consumes it, the loser 422s.
            $environment['TEST_ACTIVATION_OTP'] = app(FirstLoginOtpService::class)->request($issued['invitation'])['code'];
            $workers = [];
            foreach (['FirstActivationPassword!123', 'SecondActivationPassword!123'] as $password) {
                $environment['TEST_ACTIVATION_PASSWORD'] = $password;
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $worker], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes, $password];
            }

            $ready = [];
            foreach ($workers as [, $pipes]) {
                stream_set_timeout($pipes[1], 15);
                $ready[] = trim((string) fgets($pipes[1]));
            }
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
            }

            $outcomes = [];
            foreach ($workers as $index => [$process, $pipes, $password]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame('READY', $ready[$index], 'An activation worker did not connect to the verified isolated MySQL database.');
                $this->assertSame('', $stderr, 'An activation worker emitted an error.');
                $this->assertSame(0, proc_close($process), 'An activation worker failed.');
                $outcomes[$password] = trim($stdout);
            }

            $this->assertEqualsCanonicalizing(['200', '422'], array_values($outcomes));
            $winner = array_search('200', $outcomes, true);
            $loser = array_search('422', $outcomes, true);
            $activated = $employee->user->fresh();
            $this->assertTrue(Hash::check($winner, $activated->password));
            $this->assertFalse(Hash::check($loser, $activated->password));
            $this->assertSame('active', $activated->account_status);
            $this->assertFalse($activated->must_change_password);
            $this->assertNotNull($activated->email_verified_at);
            $this->assertSame('preserved-mfa-secret', $activated->two_factor_secret);
            $this->assertSame('preserved-recovery-codes', $activated->two_factor_recovery_codes);
            $this->assertNotNull($activated->two_factor_confirmed_at);
            $this->assertNotSame('old-remember-token', $activated->getRememberToken());
            $this->assertFalse($activated->canAuthenticate());
            $this->assertSame(['Employee'], $activated->roles()->pluck('name')->all());
            $this->assertSame('accepted', $issued['invitation']->fresh()->status);
            $this->assertSame('invitation.accepted', DB::table('audit_logs')->where('entity_id', $issued['invitation']->id)->where('action', 'invitation.accepted')->value('action'));
            $this->assertSame(0, DB::table('sessions')->where('id', $preActivationSession)->count());
            $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $activated->id)->count());
        } finally {
            if (! $adminHadPermission) {
                $adminRole->revokePermissionTo($permission);
            }
            if ($createdPermission) {
                $permission->delete();
            }
        }
    }

    public function test_multi_level_reporting_and_temporal_reassignment_reject_cycles(): void
    {
        $organization = $this->createOrganization();
        $first = $this->createEmployee($organization['designation'], $organization['office']);
        $second = $this->createEmployee($organization['designation'], $organization['office']);
        $third = $this->createEmployee($organization['designation'], $organization['office']);
        $fourth = $this->createEmployee($organization['designation'], $organization['office']);
        $service = app(ReportingRelationshipService::class);
        $start = CarbonImmutable::now('UTC')->subDays(3)->startOfSecond();

        $firstToSecond = $service->assign($first->id, $second->id, 'primary', $start);
        $secondToThird = $service->assign($second->id, $third->id, 'primary', $start);
        $matrix = $service->assign($first->id, $fourth->id, 'matrix', $start);

        $this->assertSame('active', $firstToSecond->status);
        $this->assertSame('active', $secondToThird->status);
        $this->assertSame('active', $matrix->status);
        $this->assertCount(2, $first->fresh()->reportsToEmployees);
        $this->assertTrue($third->fresh()->directReports->contains('id', $second->id));

        try {
            $service->assign($third->id, $first->id, 'primary', $start);
            $this->fail('A multi-level reporting cycle must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->assign($first->id, $first->id, 'matrix', $start);
            $this->fail('Self-reporting must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $futureStart = CarbonImmutable::now('UTC')->addDays(2)->startOfSecond();
        $reassignment = $service->assign($first->id, $third->id, 'primary', $futureStart);

        $this->assertSame('scheduled', $reassignment->status);
        $currentAssignment = $firstToSecond->fresh();
        $this->assertSame('active', $currentAssignment->status);
        $this->assertTrue($currentAssignment->effective_to->equalTo($futureStart));
        $this->assertFalse(ReportingRelationship::query()->effectiveAt($futureStart)->whereKey($currentAssignment->id)->exists());
        $this->assertTrue(ReportingRelationship::query()->effectiveAt($futureStart)->whereKey($reassignment->id)->exists());
        $this->assertSame($second->id, $first->fresh()->reportsToEmployees()->whereKey($second->id)->value('employees.id'));
    }

    public function test_database_constraints_reject_duplicate_assignments_self_reporting_and_invalid_dates(): void
    {
        $organization = $this->createOrganization();
        $employee = $this->createEmployee($organization['designation'], $organization['office']);
        $manager = $this->createEmployee($organization['designation'], $organization['office']);
        $otherTeam = $this->createTeam($organization['department'], $organization['office']);
        $from = CarbonImmutable::now('UTC')->subDay()->startOfSecond();

        app(TeamMembershipService::class)->assign($employee->id, $organization['team']->id, 'primary', $from);
        app(ReportingRelationshipService::class)->assign($employee->id, $manager->id, 'primary', $from);

        $this->assertQueryRejected(fn () => DB::table('team_members')->insert([
            'employee_id' => $employee->id,
            'team_id' => $otherTeam->id,
            'membership_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from->addSecond(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('reporting_relationships')->insert([
            'employee_id' => $employee->id,
            'reports_to_employee_id' => $manager->id,
            'relationship_type' => 'primary',
            'status' => 'active',
            'effective_from' => $from->addSecond(),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('reporting_relationships')->insert([
            'employee_id' => $employee->id,
            'reports_to_employee_id' => $employee->id,
            'relationship_type' => 'matrix',
            'status' => 'active',
            'effective_from' => $from,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        $this->assertQueryRejected(fn () => DB::table('team_members')->insert([
            'employee_id' => $employee->id,
            'team_id' => $otherTeam->id,
            'membership_type' => 'secondary',
            'status' => 'active',
            'effective_from' => $from,
            'effective_to' => $from,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]));

        try {
            app(TeamMembershipService::class)->assign($employee->id, $organization['team']->id, 'primary', $from);
            $this->fail('Overlapping primary team membership must be rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_temporal_indexes_and_runtime_tls_privileges_are_available(): void
    {
        $plans = DB::select(
            'EXPLAIN SELECT id FROM reporting_relationships WHERE employee_id = ? AND status IN (?, ?) AND effective_from <= ? AND (effective_to IS NULL OR effective_to > ?)',
            [1, 'active', 'scheduled', now('UTC'), now('UTC')],
        );
        $this->assertNotEmpty($plans);
        $this->assertStringContainsString('reporting_employee_status_from_index', (string) $plans[0]->possible_keys);
        $this->assertTrue(config('database.connections.organization_test.options')[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT]);
    }

    public function test_concurrent_reporting_updates_cannot_create_a_cycle(): void
    {
        $organization = $this->createOrganization();
        $first = $this->createEmployee($organization['designation'], $organization['office']);
        $second = $this->createEmployee($organization['designation'], $organization['office']);
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $connection = config('database.connections.mysql');
            $connection['host'] = getenv('ORG_TEST_DB_HOST');
            $connection['port'] = getenv('ORG_TEST_DB_PORT');
            $connection['database'] = getenv('ORG_TEST_DB_DATABASE');
            $connection['username'] = getenv('ORG_TEST_DB_USERNAME');
            $connection['password'] = getenv('ORG_TEST_DB_PASSWORD');
            $connection['options'][PDO::MYSQL_ATTR_SSL_CA] = getenv('ORG_TEST_DB_SSL_CA');
            $connection['options'][PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            config(['database.default' => 'mysql', 'database.connections.mysql' => $connection]);
            Illuminate\Support\Facades\DB::purge('mysql');
            try {
                usleep(random_int(100000, 300000));
                app(App\Services\Employees\ReportingRelationshipService::class)->assign(
                    (int) getenv('TEST_REPORTING_EMPLOYEE_ID'),
                    (int) getenv('TEST_REPORTING_MANAGER_ID'),
                    'primary',
                    Carbon\CarbonImmutable::parse(getenv('TEST_REPORTING_START'), 'UTC'),
                );
                echo 'created';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            } catch (Throwable) {
                echo 'failed';
                exit(1);
            }
            PHP;

        $environment = getenv();
        $this->assertIsArray($environment);
        $start = CarbonImmutable::now('UTC')->subSeconds(2)->startOfSecond()->format('Y-m-d H:i:s');
        $assignments = [
            [$first->id, $second->id],
            [$second->id, $first->id],
        ];
        $processes = [];

        foreach ($assignments as [$employeeId, $managerId]) {
            $processEnvironment = $environment;
            $processEnvironment['TEST_REPORTING_EMPLOYEE_ID'] = (string) $employeeId;
            $processEnvironment['TEST_REPORTING_MANAGER_ID'] = (string) $managerId;
            $processEnvironment['TEST_REPORTING_START'] = $start;
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, '-r', $worker],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                $processEnvironment,
            );

            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame('', $stderr);
            $this->assertSame(0, $exitCode);
            $outcomes[] = trim($stdout);
        }

        $this->assertEqualsCanonicalizing(['created', 'rejected'], $outcomes);
        $this->assertSame(
            1,
            DB::table('reporting_relationships')
                ->whereIn('employee_id', [$first->id, $second->id])
                ->whereIn('reports_to_employee_id', [$first->id, $second->id])
                ->where('status', 'active')
                ->count(),
        );
    }

    private function createOrganization(): array
    {
        $department = Department::query()->create([
            'code' => $this->code('DEP'),
            'name' => 'Test Department '.$this->suffix(),
        ]);
        $this->created['departments'][] = $department->id;

        $designation = $department->designations()->create([
            'code' => $this->code('DSG'),
            'name' => 'Test Designation '.$this->suffix(),
        ]);
        $this->created['designations'][] = $designation->id;

        $office = Office::query()->create([
            'code' => $this->code('OFF'),
            'name' => 'Test Office '.$this->suffix(),
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
        ]);
        $this->created['offices'][] = $office->id;

        $team = $this->createTeam($department, $office);

        return compact('department', 'designation', 'office', 'team');
    }

    private function createTeam(Department $department, Office $office): Team
    {
        $team = $department->teams()->create([
            'office_id' => $office->id,
            'code' => $this->code('TEM'),
            'name' => 'Test Team '.$this->suffix(),
        ]);
        $this->created['teams'][] = $team->id;

        return $team;
    }

    private function createEmployee(Designation $designation, Office $office): Employee
    {
        $user = User::query()->create([
            'name' => 'Synthetic test user',
            'email' => 'employee-'.$this->suffix().'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $this->created['users'][] = $user->id;

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $designation->id,
            'office_id' => $office->id,
            'employee_number' => $this->code('EMP'),
            'employment_started_at' => CarbonImmutable::now('UTC')->subDays(90)->toDateString(),
        ])->refresh();
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    /** @return array<string, mixed> */
    private function employeeProvisioningPayload(array $organization, Employee $manager): array
    {
        $joiningDate = CarbonImmutable::now('UTC')->addDays(10)->toDateString();

        return [
            'full_name' => 'New Hire '.$this->suffix(),
            'easy_timepro_id' => 'TP-'.strtoupper($this->suffix()),
            'official_email' => 'new-hire-'.$this->suffix().'@example.test',
            'mobile_number' => '+91 98765 43210',
            'department_id' => (int) $organization['department']->getKey(),
            'designation_id' => (int) $organization['designation']->getKey(),
            'office_id' => (int) $organization['office']->getKey(),
            'reporting_manager_employee_id' => (int) $manager->getKey(),
            'team_id' => (int) $organization['team']->getKey(),
            'joining_date' => $joiningDate,
            'pre_onboarding_date' => CarbonImmutable::parse($joiningDate, 'UTC')->subDays(3)->toDateString(),
            'employment_type' => 'Full-time',
        ];
    }

    private function assertQueryRejected(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('MySQL should reject data that violates an employee foundation constraint.');
    }

    private function code(string $prefix): string
    {
        return $prefix.'-'.strtoupper($this->suffix());
    }

    private function suffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}
