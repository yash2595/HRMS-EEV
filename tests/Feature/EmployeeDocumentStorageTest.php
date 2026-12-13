<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\DocumentMalwareScanner;
use App\Services\Employees\EmployeeDocumentService;
use App\Services\Employees\EmployeeOnboardingService;
use App\Services\Employees\OnboardingEducationService;
use App\Services\Employees\OnboardingEmploymentClassificationService;
use App\Services\Employees\OnboardingEmploymentHistoryService;
use App\Services\Employees\OrganizationAudit;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\TransientToken;
use PDO;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EmployeeDocumentStorageTest extends TestCase
{
    private ?string $previousConnection = null;

    private array $created = ['employees' => [], 'users' => [], 'designations' => [], 'departments' => [], 'offices' => [], 'policy_documents' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = [];
        foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD', 'SSL_CA'] as $setting) {
            $settings[$setting] = getenv('ORG_TEST_DB_'.$setting) ?: null;
        }
        if (in_array(null, $settings, true)) {
            $this->markTestSkipped('The dedicated isolated MySQL 8.4.13.1 test database is required.');
        }

        $this->previousConnection = config('database.default');
        config(['database.connections.profile_mysql_test' => [
            'driver' => 'mysql',
            'host' => $settings['HOST'],
            'port' => $settings['PORT'],
            'database' => $settings['DATABASE'],
            'username' => $settings['USERNAME'],
            'password' => $settings['PASSWORD'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'timezone' => '+00:00',
            'options' => [PDO::MYSQL_ATTR_SSL_CA => $settings['SSL_CA'], PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
        ]]);
        DB::purge('profile_mysql_test');
        DB::setDefaultConnection('profile_mysql_test');
        $identity = DB::selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');
        $this->assertSame('8.4.13', $identity->version);
        $this->assertSame('eev_workforce_test', $identity->schema_name);
        $this->assertSame('eev_test_runner@127.0.0.1', $identity->account_name);
        $this->assertNotEmpty(DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->Value);
        $grants = implode(' ', array_map(static fn (object $grant): string => (string) array_values((array) $grant)[0], DB::select('SHOW GRANTS')));
        $this->assertStringContainsString('SELECT, INSERT, UPDATE, DELETE ON `eev_workforce_test`.*', $grants);
        $this->assertDoesNotMatchRegularExpression('/\b(CREATE|ALTER|DROP|GRANT OPTION)\b/i', $grants);
        Storage::fake('private');
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        if ($this->previousConnection !== null) {
            DB::table('notifications')->where('notifiable_type', User::class)
                ->whereIn('notifiable_id', $this->created['users'])->delete();
            DB::table('audit_logs')->whereIn('actor_user_id', $this->created['users'])->delete();
            DB::table('attendance_location_records')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('system_access_sessions')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_policy_acceptances')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_orientation_video_progress')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_payroll_bank_details')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_onboarding_submission_history')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_addresses')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_emergency_contacts')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_personal_details')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_onboarding_records')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('educational_records')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('employee_employment_document_requirements')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('salary_slips')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('form16_documents')->whereIn('employee_id', $this->created['employees'])->delete();
            foreach (DB::table('employee_documents')->whereIn('employee_id', $this->created['employees'])->orderByDesc('id')->pluck('id') as $documentId) {
                DB::table('employee_documents')->where('id', $documentId)->delete();
            }
            DB::table('policy_documents')->whereIn('id', $this->created['policy_documents'])->delete();
            if (Schema::hasTable('onboarding_orientation_configs')) {
                DB::table('onboarding_orientation_configs')->whereIn('uploaded_by_user_id', $this->created['users'])->delete();
            }
            DB::table('employment_history')->whereIn('employee_id', $this->created['employees'])->delete();
            DB::table('model_has_roles')->whereIn('model_id', $this->created['users'])->where('model_type', User::class)->delete();
            foreach ($this->created as $table => $ids) {
                DB::table($table)->whereIn('id', $ids)->delete();
            }
            DB::setDefaultConnection($this->previousConnection);
            DB::purge('profile_mysql_test');
        }
        parent::tearDown();
    }

    private function owner(string $role = 'Employee'): Employee
    {
        $employee = $this->employee();
        $user = $employee->user;
        $user->forceFill(['account_status' => 'active', 'email_verified_at' => now(), 'must_change_password' => false])->save();
        $user->assignRole($role);
        $this->selectWorkspaceForTest($user, $role);

        return $employee;
    }

    private function cleanScanner(): void
    {
        $scanner = $this->mock(DocumentMalwareScanner::class);
        $scanner->shouldReceive('assertClean')->andReturnNull();
        $scanner->shouldReceive('assertCleanStoredFile')->andReturnNull();
    }

    private function file(string $name = 'synthetic.pdf', ?string $content = null): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content ?? "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n%%EOF\n");
    }

    private function upload(Employee $employee): EmployeeDocument
    {
        return app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'identity', $this->file());
    }

    private function authenticate(Employee $employee, string $role = 'Employee'): void
    {
        Auth::forgetGuards();
        $user = $employee->user->fresh()->withAccessToken(new TransientToken);
        $this->actingAs($user, 'web');
        $roleId = $user->roles()->where('name', $role)->value('roles.id');
        $this->withSession(['auth.active_workspace_role_id' => ['user_id' => $user->id, 'role_id' => $roleId]]);
    }

    private function uploadEmployment(Employee $employee, int $historyId, string $marker, ?int $expectedId = null, string $type = 'employment_combined_letter')
    {
        return $this->post('/api/v1/employees/'.$employee->id.'/documents', [
            'document_type' => $type, 'employment_history_id' => $historyId, 'expected_document_id' => $expectedId,
            'file' => $this->file('synthetic-employment.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% ".$marker."\n%%EOF\n"),
        ], ['Accept' => 'application/json']);
    }

    public function test_salary_documents_commit_private_file_and_metadata_together(): void
    {
        $hr = $this->owner('HR');
        $employee = $this->owner();
        $this->cleanScanner();
        $this->authenticate($hr, 'HR');

        $this->post('/api/v1/employees/'.$employee->id.'/salary-slips', [
            'period_year' => 2026, 'period_month' => 11, 'file' => $this->file(),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/v1/employees/'.$employee->id.'/form16-documents', [
            'assessment_year' => '2025-2026', 'file' => $this->file(),
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(2, DB::table('employee_documents')->where('employee_id', $employee->id)->count());
        $this->assertSame(1, DB::table('salary_slips')->where('employee_id', $employee->id)->count());
        $this->assertSame(1, DB::table('form16_documents')->where('employee_id', $employee->id)->count());
        $this->assertCount(2, Storage::disk('private')->allFiles('employees/'.$employee->id));
        $this->post('/api/v1/employees/'.$employee->id.'/salary-slips', [
            'period_year' => 2026, 'period_month' => 11, 'file' => $this->file(),
        ], ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertCount(2, Storage::disk('private')->allFiles('employees/'.$employee->id));
    }

    public function test_salary_metadata_failure_rolls_back_document_and_private_file(): void
    {
        $hr = $this->owner('HR');
        $employee = $this->owner();
        $this->cleanScanner();
        $this->authenticate($hr, 'HR');
        $this->mock(OrganizationAudit::class)->shouldReceive('record')->andReturnUsing(
            static function (User $actor, string $action): void {
                if ($action === 'salary.slip.uploaded') {
                    throw new \RuntimeException('Synthetic salary metadata audit failure.');
                }
            },
        );

        $this->post('/api/v1/employees/'.$employee->id.'/salary-slips', [
            'period_year' => 2026, 'period_month' => 11, 'file' => $this->file(),
        ], ['Accept' => 'application/json'])->assertStatus(503);
        $this->assertSame(0, DB::table('employee_documents')->where('employee_id', $employee->id)->count());
        $this->assertSame(0, DB::table('salary_slips')->where('employee_id', $employee->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles('employees/'.$employee->id));
    }

    public function test_employer_documents_keep_exact_version_chains_and_combined_coverage_without_duplicate_files(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(2);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer One', '2020-01-01'));
        $otherHistory = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer Two', '2018-01-01'));
        $first = $this->uploadEmployment($employee, $history->id, 'first')->assertCreated()
            ->assertJsonPath('data.employment_history_id', $history->id)->assertJsonPath('data.supersedes_document_id', null)->json('data.id');
        $listing = '/api/v1/onboarding/employment-history/'.$history->id.'/documents';
        $this->getJson($listing)->assertOk()
            ->assertJsonPath('data.coverage.experience.uploaded_document_ids', [$first])
            ->assertJsonPath('data.coverage.relieving.uploaded_document_ids', [$first])
            ->assertJsonPath('data.coverage.experience.verified_document_ids', [])
            ->assertJsonPath('data.meta.total', 1);
        $this->uploadEmployment($employee, $history->id, 'first')->assertOk()->assertJsonPath('data.id', $first);
        $this->assertSame(1, $employee->documents()->count());
        $this->assertCount(1, Storage::disk('private')->allFiles());
        $old = EmployeeDocument::query()->findOrFail($first);
        $old->forceFill(['verification_status' => 'verified'])->save();
        $this->patchJson('/api/v1/onboarding/employment-history/'.$history->id, ['company_name' => 'Incorrect Reassignment'])
            ->assertConflict();
        $second = $this->uploadEmployment($employee, $history->id, 'second', $first)->assertCreated()
            ->assertJsonPath('data.supersedes_document_id', $first)->json('data.id');
        $this->assertSame('verified', $old->fresh()->verification_status);
        $this->assertSame($old->storage_key, $old->fresh()->storage_key);
        $this->uploadEmployment($employee, $history->id, 'second', $first)->assertOk()->assertJsonPath('data.id', $second);
        $this->uploadEmployment($employee, $history->id, 'stale competing replacement', $first)->assertConflict();
        $this->assertSame(2, $employee->documents()->count());
        $this->assertCount(2, Storage::disk('private')->allFiles());
        $this->getJson($listing)->assertOk()->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.documents.0.id', $second)->assertJsonPath('data.documents.0.is_current', true)
            ->assertJsonPath('data.documents.1.is_current', false)
            ->assertJsonPath('data.coverage.experience.verified_document_ids', []);
        $this->get('/api/v1/employees/'.$employee->id.'/documents/'.$first.'/download')->assertOk();
        $third = $this->uploadEmployment($employee, $otherHistory->id, 'different employer')->assertCreated()
            ->assertJsonPath('data.supersedes_document_id', null)->json('data.id');
        $audit = DB::table('audit_logs')->where('entity_type', 'employee_document')->where('entity_id', $third)->first();
        $this->assertNull(json_decode($audit->after_state, true)['previous_document_id']);
        $this->assertStringNotContainsString('storage_key', $this->getJson($listing)->getContent());
        $this->getJson($listing.'?page=-1')->assertUnprocessable();
        $this->assertCount(3, Storage::disk('private')->allFiles());
    }

    public function test_employer_documents_reject_foreign_ids_unapproved_metadata_and_invalid_input_before_storage(): void
    {
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Own Synthetic Employer', '2020-01-01'));
        $foreign = $this->employee()->employmentHistory()->create($this->employerPayload('Foreign Synthetic Employer', '2020-01-01'));
        $this->mock(DocumentMalwareScanner::class)->shouldNotReceive('assertClean');
        $this->uploadEmployment($employee, $foreign->id, 'foreign')->assertNotFound();
        $this->getJson('/api/v1/onboarding/employment-history/'.$foreign->id.'/documents')->assertNotFound();
        $base = ['document_type' => 'employment_combined_letter', 'employment_history_id' => $history->id,
            'expected_document_id' => null, 'file' => $this->file()];
        foreach ([
            array_diff_key($base, ['employment_history_id' => true]),
            array_diff_key($base, ['expected_document_id' => true]),
            array_replace($base, ['supersedes_document_id' => 123]),
            array_replace($base, ['verification_status' => 'verified']),
            array_replace($base, ['storage_key' => '../x.pdf']),
            array_replace($base, ['document_type' => ['invalid']]),
            array_replace($base, ['document_type' => 'identity']),
        ] as $input) {
            $this->post('/api/v1/employees/'.$employee->id.'/documents', $input, ['Accept' => 'application/json'])->assertUnprocessable();
        }
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(0, $employee->documents()->count());
    }

    public function test_employer_document_scan_and_audit_failures_leave_no_orphaned_versions(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer', '2020-01-01'));
        $first = $this->uploadEmployment($employee, $history->id, 'original')->assertCreated()->json('data.id');
        $files = Storage::disk('private')->allFiles();
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->once()
            ->andThrow(new ServiceUnavailableHttpException(null, 'Synthetic unavailable scanner'));
        $this->uploadEmployment($employee, $history->id, 'scanner failure', $first)->assertStatus(503);
        $this->cleanScanner();
        $this->mock(OrganizationAudit::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Synthetic audit failure'));
        $this->uploadEmployment($employee, $history->id, 'audit failure', $first)->assertStatus(503);
        $this->assertSame(1, $employee->documents()->count());
        $this->assertSame($files, Storage::disk('private')->allFiles());
        $this->assertDatabaseHas('employee_documents', ['id' => $first, 'supersedes_document_id' => null]);
    }

    public function test_employer_identity_change_during_scan_rejects_the_link_and_cleans_the_new_blob(): void
    {
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Original Synthetic Employer', '2020-01-01'));
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->once()->andReturnUsing(function () use ($history): void {
            DB::table('employment_history')->where('id', $history->id)->update(['company_name' => 'Changed Synthetic Employer']);
        });
        $this->uploadEmployment($employee, $history->id, 'context race')->assertConflict();
        $this->assertSame(0, $employee->documents()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame('Changed Synthetic Employer', $history->fresh()->company_name);
    }

    public function test_employer_document_rejected_or_corrupt_duplicate_never_receives_new_verification_credit(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer', '2020-01-01'));
        $id = $this->uploadEmployment($employee, $history->id, 'same content')->assertCreated()->json('data.id');
        $document = EmployeeDocument::query()->findOrFail($id);
        $document->forceFill(['verification_status' => 'rejected'])->save();
        $this->uploadEmployment($employee, $history->id, 'same content', $id)->assertUnprocessable();
        $this->getJson('/api/v1/onboarding/employment-history/'.$history->id.'/documents')->assertOk()
            ->assertJsonPath('data.coverage.experience.uploaded_document_ids', []);
        $document->forceFill(['verification_status' => 'pending'])->save();
        Storage::disk('private')->put($document->storage_key, 'tampered');
        $this->uploadEmployment($employee, $history->id, 'same content', $id)->assertStatus(503);
        $this->assertSame(1, $employee->documents()->count());
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    public function test_employer_document_database_constraints_preserve_owner_type_and_version_lineage(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(2);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer One', '2020-01-01'));
        $otherHistory = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer Two', '2018-01-01'));
        $foreign = $this->employee()->employmentHistory()->create($this->employerPayload('Foreign Synthetic Employer', '2020-01-01'));
        $first = $this->uploadEmployment($employee, $history->id, 'first')->assertCreated()->json('data.id');
        $second = $this->uploadEmployment($employee, $history->id, 'second', $first)->assertCreated()->json('data.id');
        $other = $this->uploadEmployment($employee, $otherHistory->id, 'other')->assertCreated()->json('data.id');
        $third = $this->uploadEmployment($employee, $history->id, 'third', $second)->assertCreated()->json('data.id');
        foreach ([
            [$other, ['employment_history_id' => $foreign->id], 1452],
            [$other, ['supersedes_document_id' => $third], 1452],
            [$third, ['document_type' => 'employment_service_certificate'], 1452],
            [$other, ['document_type' => 'identity'], 3819],
            [$third, ['supersedes_document_id' => $first], 1062],
        ] as [$id, $values, $error]) {
            try {
                DB::table('employee_documents')->where('id', $id)->update($values);
                $this->fail('Invalid employer/version linkage must fail at the database boundary.');
            } catch (QueryException $exception) {
                $this->assertSame($error, (int) ($exception->errorInfo[1] ?? 0));
            }
        }
        $plan = DB::select('EXPLAIN SELECT id FROM employee_documents WHERE employment_history_id = ? AND employee_id = ? AND document_type = ? ORDER BY id DESC LIMIT 20',
            [$history->id, $employee->id, 'employment_combined_letter']);
        $this->assertStringContainsString('employment_document_history_type_index', json_encode($plan));
        $this->assertDatabaseHas('employee_documents', ['id' => $second, 'supersedes_document_id' => $first]);
    }

    public function test_employer_document_hr_upload_still_requires_explicit_permission_in_the_active_workspace(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer', '2020-01-01'));
        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $id = $this->uploadEmployment($employee, $history->id, 'authorized HR upload')->assertCreated()->json('data.id');
        $this->get('/api/v1/employees/'.$employee->id.'/documents/'.$id.'/download')->assertOk();
        $response = $this->getJson('/api/v1/onboarding/employment-history/'.$history->id.'/documents');
        $this->assertContains($response->status(), [403, 404]);
        $hr->user->assignRole('Employee');
        $this->authenticate($hr, 'Employee');
        $this->uploadEmployment($employee, $history->id, 'wrong workspace', $id)->assertStatus(409);
        $this->assertSame(1, $employee->documents()->count());
    }

    public function test_employer_document_uploads_preserve_all_noneditable_onboarding_states(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer', '2020-01-01'));
        $id = $this->uploadEmployment($employee, $history->id, 'original')->assertCreated()->json('data.id');
        foreach (['submitted', 'approved', 'completed', 'rejected'] as $status) {
            DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
                ->update(['status' => $status, 'submitted_at_utc' => now()]);
            $this->uploadEmployment($employee, $history->id, 'blocked replacement', $id)->assertForbidden();
        }
        $this->assertSame(1, $employee->documents()->count());
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    public function test_employer_document_legacy_pending_assignment_reuses_the_blob_without_reassigning_reviewed_history(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(2);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer One', '2020-01-01'));
        $otherHistory = $employee->employmentHistory()->create($this->employerPayload('Synthetic Employer Two', '2018-01-01'));
        // Simulate an existing pre-migration employment document.
        $legacy = $this->upload($employee);
        $legacy->forceFill(['document_type' => 'employment_proof'])->save();
        $files = Storage::disk('private')->allFiles();
        $url = '/api/v1/onboarding/employment-history/'.$history->id.'/documents/'.$legacy->id.'/assignment';
        $this->mock(OrganizationAudit::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Synthetic assignment audit failure'));
        $this->putJson($url)->assertStatus(503);
        $this->assertNull($legacy->fresh()->employment_history_id);
        $this->assertSame($files, Storage::disk('private')->allFiles());
        $this->app->forgetInstance(OrganizationAudit::class);
        $this->putJson($url)->assertOk()->assertJsonPath('data.id', $legacy->id)
            ->assertJsonPath('data.employment_history_id', $history->id)
            ->assertJsonPath('data.verification_status', 'pending');
        $this->putJson($url)->assertOk();
        $this->assertSame(1, $employee->documents()->count());
        $this->assertSame($files, Storage::disk('private')->allFiles());
        $this->assertSame($legacy->storage_key, $legacy->fresh()->storage_key);
        $this->putJson('/api/v1/onboarding/employment-history/'.$otherHistory->id.'/documents/'.$legacy->id.'/assignment')->assertConflict();
        $reviewed = $this->upload($employee);
        $reviewed->forceFill(['document_type' => 'employment_proof', 'verification_status' => 'verified'])->save();
        $this->putJson('/api/v1/onboarding/employment-history/'.$otherHistory->id.'/documents/'.$reviewed->id.'/assignment')->assertConflict();
        $this->assertNull($reviewed->fresh()->employment_history_id);
        $other = $this->owner();
        $foreign = $this->upload($other);
        $this->putJson('/api/v1/onboarding/employment-history/'.$otherHistory->id.'/documents/'.$foreign->id.'/assignment')->assertNotFound();
        $this->putJson('/api/v1/onboarding/employment-history/'.$otherHistory->id.'/documents/999999999/assignment')->assertNotFound();
    }

    public function test_employer_document_real_scanner_upload_link_and_authenticated_download(): void
    {
        if (getenv('EEV_REAL_SCANNER_TESTS') !== '1') {
            $this->markTestSkipped('Real scanner integration requires the explicitly configured local ClamAV runtime.');
        }
        $employee = $this->experiencedDraft(1);
        $history = $employee->employmentHistory()->create($this->employerPayload('Synthetic Real-Scan Employer', '2020-01-01'));
        $id = $this->uploadEmployment($employee, $history->id, 'real clean scan')->assertCreated()->json('data.id');
        $this->get('/api/v1/employees/'.$employee->id.'/documents/'.$id.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertDatabaseHas('employee_documents', ['id' => $id, 'employment_history_id' => $history->id, 'verification_status' => 'pending']);
    }

    public function test_upload_versions_are_immutable_private_and_audited(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $a = $this->upload($employee);
        $b = $this->upload($employee);
        $this->assertNotSame($a->id, $b->id);
        $this->assertNotSame($a->storage_key, $b->storage_key);
        Storage::disk('private')->assertExists([$a->storage_key, $b->storage_key]);
        $this->assertSame(2, $employee->documents()->count());
        $history = DB::table('audit_logs')->where('entity_type', 'employee_document')->where('entity_id', $b->id)->first();
        $this->assertSame($a->id, json_decode($history->after_state, true)['previous_document_id']);
        $this->assertStringNotContainsString('storage_key', $b->toJson());
        $content = app(EmployeeDocumentService::class)->download($employee->user, $employee, $a);
        $this->assertStringStartsWith('%PDF', $content);
    }

    public function test_missing_scanner_fails_closed_and_removes_file(): void
    {
        config(['employee-documents.scanner_binary' => null]);
        $employee = $this->owner();
        try {
            $this->upload($employee);
            $this->fail('Expected unavailable scanner');
        } catch (ServiceUnavailableHttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertSame(0, $employee->documents()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_malware_rejection_removes_file_and_record(): void
    {
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->andThrow(
            ValidationException::withMessages(['file' => 'Security scan failed.'])
        );
        $employee = $this->owner();
        try {
            $this->upload($employee);
            $this->fail('Expected rejected scan');
        } catch (ValidationException) {
            $this->assertSame([], Storage::disk('private')->allFiles());
        }
        $this->assertSame(0, $employee->documents()->count());
    }

    public function test_audit_failure_rolls_back_database_and_compensates_filesystem(): void
    {
        $this->cleanScanner();
        $this->mock(OrganizationAudit::class)->shouldReceive('record')->andThrow(new \RuntimeException('synthetic'));
        $employee = $this->owner();
        try {
            $this->upload($employee);
            $this->fail('Expected rollback');
        } catch (ServiceUnavailableHttpException) {
            $this->assertSame(0, $employee->documents()->count());
        }
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_signature_extension_traversal_and_active_content_are_rejected(): void
    {
        $employee = $this->owner();
        $this->mock(DocumentMalwareScanner::class)->shouldNotReceive('assertClean');
        foreach ([
            ['x.php.pdf', '%PDF-1.4 %%EOF'], ['../x.pdf', 'executable'],
            ['x.pdf', 'MZ executable'], ['x.pdf', '%PDF-1.4 /JavaScript (bad) %%EOF'],
            ['x.png', '%PDF-1.4 %%EOF'], ['x.pdf', ''], ['x.pdf', str_repeat('a', 5242881)],
        ] as [$name, $content]) {
            try {
                app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'identity', $this->file($name, $content));
                $this->fail('Accepted unsafe file');
            } catch (ValidationException) {
                $this->assertSame(0, $employee->documents()->count());
            }
        }
    }

    public function test_cross_employee_and_foreign_child_access_are_denied(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $document = $this->upload($employee);
        $other = $this->owner();
        $this->assertFalse(Gate::forUser($other->user)->allows('download', [$document, $employee]));
        $this->assertFalse(Gate::forUser($other->user)->allows('download', [$document, $other]));
        $this->assertFalse(Gate::forUser($other->user)->allows('upload', [EmployeeDocument::class, $employee]));
    }

    public function test_hr_requires_explicit_permission_in_current_workspace(): void
    {
        $employee = $this->owner();
        $hr = $this->owner('HR');
        $this->assertTrue(Gate::forUser($hr->user)->allows('upload', [EmployeeDocument::class, $employee]));
        $hr->user->assignRole('Employee');
        $this->authenticate($hr, 'HR');
        $this->getJson('/api/v1/me/workspaces')->assertOk()->assertJsonCount(1, 'data.workspaces')
            ->assertJsonPath('data.active_workspace.name', 'HR');
        $this->putJson('/api/v1/me/workspace', ['workspace_id' => Role::findByName('Employee', 'web')->id])->assertNotFound();
        $this->assertTrue(Gate::forUser($hr->user)->allows('upload', [EmployeeDocument::class, $employee]));
        $role = $hr->user->roles()->where('name', 'HR')->first();
        $role->revokePermissionTo('employees.documents.upload.all');
        $this->selectWorkspaceForTest($hr->user, 'HR');
        $this->assertFalse(Gate::forUser($hr->user)->allows('upload', [EmployeeDocument::class, $employee]));
        $this->seed(DatabaseSeeder::class);
    }

    public function test_tampered_blob_is_never_released(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $document = $this->upload($employee);
        Storage::disk('private')->put($document->storage_key, 'tampered');
        $this->expectException(ServiceUnavailableHttpException::class);
        app(EmployeeDocumentService::class)->download($employee->user, $employee, $document);
    }

    public function test_api_reuses_authenticated_session_and_download_headers(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->authenticate($employee);
        $response = $this->post('/api/v1/employees/'.$employee->id.'/documents', ['document_type' => 'identity', 'file' => $this->file()], ['Accept' => 'application/json'])->assertCreated();
        $id = $response->json('data.id');
        $this->get('/api/v1/employees/'.$employee->id.'/documents/'.$id.'/download')
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/octet-stream');
        $this->get('/storage/employees/'.$employee->id.'/'.$id.'.pdf')->assertForbidden();
    }

    public function test_pending_onboarding_can_upload_only_own_documents(): void
    {
        $this->cleanScanner();
        $employee = $this->owner('HR');
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id, 'created_by_user_id' => $employee->user_id,
            'status' => 'draft', 'submission_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $other = $this->owner();
        $this->authenticate($employee, 'HR');
        $this->post('/api/v1/employees/'.$employee->id.'/documents', ['document_type' => 'identity', 'file' => $this->file()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson('/api/v1/employees/'.$other->id.'/documents', [])->assertForbidden()->assertJsonPath('code', 'onboarding_required');
    }

    public function test_disabled_account_mfa_and_password_setup_are_rejected(): void
    {
        $employee = $this->owner();
        foreach ([
            ['account_status' => 'disabled'], ['account_status' => 'active', 'must_change_password' => true],
            ['must_change_password' => false, 'two_factor_confirmed_at' => now()],
        ] as $changes) {
            $employee->user->forceFill($changes)->save();
            $this->authenticate($employee);
            $this->postJson('/api/v1/employees/'.$employee->id.'/documents', [])->assertUnauthorized();
        }
    }

    public function test_rejected_documents_and_forged_storage_keys_are_not_downloaded(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $document = $this->upload($employee);
        $document->forceFill(['verification_status' => 'rejected'])->save();
        $this->assertFalse(Gate::forUser($employee->user)->allows('download', [$document, $employee]));
        $document->forceFill(['verification_status' => 'pending', 'storage_key' => '../private/secret.pdf'])->save();
        $this->expectException(HttpException::class);
        app(EmployeeDocumentService::class)->download($employee->user, $employee, $document);
    }

    public function test_missing_blob_and_scanner_outage_never_release_stored_documents(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $document = $this->upload($employee);
        $this->app->forgetInstance(DocumentMalwareScanner::class);
        config(['employee-documents.scanner_binary' => null]);
        try {
            app(EmployeeDocumentService::class)->download($employee->user, $employee, $document);
            $this->fail('Expected scanner outage denial.');
        } catch (ServiceUnavailableHttpException) {
            $this->assertTrue(Storage::disk('private')->exists($document->storage_key));
        }
        Storage::disk('private')->delete($document->storage_key);
        $this->expectException(HttpException::class);
        app(EmployeeDocumentService::class)->download($employee->user, $employee, $document);
    }

    public function test_account_revocation_during_scan_rolls_back_upload(): void
    {
        $employee = $this->owner();
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->once()->andReturnUsing(function () use ($employee): void {
            DB::table('users')->where('id', $employee->user_id)->update(['account_status' => 'disabled']);
        });
        try {
            $this->upload($employee);
            $this->fail('Revoked account must not commit uploads.');
        } catch (AuthorizationException) {
            $this->assertSame(0, $employee->documents()->count());
            $this->assertSame([], Storage::disk('private')->allFiles());
        }
    }

    public function test_filesystem_failure_never_creates_document_metadata(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('private')->andReturn($disk);
        try {
            $this->upload($employee);
            $this->fail('Failed storage must not commit metadata.');
        } catch (ServiceUnavailableHttpException) {
            $this->assertSame(0, $employee->documents()->count());
        }
    }

    public function test_real_scanner_upload_download_and_test_signature_rejection(): void
    {
        if (getenv('EEV_REAL_SCANNER_TESTS') !== '1') {
            $this->markTestSkipped('Real scanner integration requires an explicitly configured local ClamAV runtime.');
        }
        $this->assertFileExists(config('employee-documents.scanner_binary'));
        $this->assertDirectoryExists(config('employee-documents.scanner_database'));
        $employee = $this->owner();
        $this->authenticate($employee);
        $url = '/api/v1/employees/'.$employee->id.'/documents';
        $response = $this->post($url, ['document_type' => 'identity', 'file' => $this->file()], ['Accept' => 'application/json'])->assertCreated();
        $id = $response->json('data.id');
        $this->get($url.'/'.$id.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        // A test-only hash signature makes a valid synthetic PDF detectable, so the
        // actual engine can exercise the entire API rejection/compensation path.
        // This isolated database never changes the operator's official database.
        $officialDatabase = config('employee-documents.scanner_database');
        $fixtureDisk = Storage::fake('scanner-validation');
        $flagged = "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% EEV synthetic detection fixture\n%%EOF\n";
        foreach (glob($officialDatabase.DIRECTORY_SEPARATOR.'*.cvd') as $definition) {
            $this->assertTrue(copy($definition, $fixtureDisk->path(basename($definition))));
        }
        $fixtureDisk->put('eev-test.hdb', md5($flagged).':'.strlen($flagged).":EEV.Synthetic.Document.Test\n");
        config(['employee-documents.scanner_database' => $fixtureDisk->path('')]);
        $before = Storage::disk('private')->allFiles();
        try {
            $this->post($url, ['document_type' => 'identity', 'file' => $this->file('synthetic-test.pdf', $flagged)], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('file')
                ->assertJsonPath('errors.file.0', 'The document failed its security scan.');
            $this->assertSame(1, $employee->documents()->count());
            $this->assertSame($before, Storage::disk('private')->allFiles());
        } finally {
            config(['employee-documents.scanner_database' => $officialDatabase]);
            $fixtureDisk->delete($fixtureDisk->allFiles());
        }

        config(['employee-documents.scanner_database' => storage_path('framework/testing/missing-definition-database')]);
        try {
            $this->get($url.'/'.$id.'/download', ['Accept' => 'application/json'])->assertStatus(503);
        } finally {
            config(['employee-documents.scanner_database' => $officialDatabase]);
        }
    }

    private function draft(Employee $employee): void
    {
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id, 'created_by_user_id' => $employee->user_id,
            'status' => 'draft', 'submission_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_onboarding_employment_classification_strictly_validates_both_categories(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/employment-classification';

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.employment_category', null)
            ->assertJsonPath('data.employment_history_count', 0);

        foreach ([
            ['employment_category' => 'unknown'],
            ['employment_category' => 'experienced'],
            ['employment_category' => 'experienced', 'declared_experience_years' => 0, 'declared_experience_months' => 0, 'previous_employer_count' => 1],
            ['employment_category' => 'experienced', 'declared_experience_years' => 1, 'declared_experience_months' => 12, 'previous_employer_count' => 1],
            ['employment_category' => 'experienced', 'declared_experience_years' => 1, 'declared_experience_months' => 0, 'previous_employer_count' => 0],
            ['employment_category' => 'experienced', 'declared_experience_years' => 101, 'declared_experience_months' => 0, 'previous_employer_count' => 1],
            ['employment_category' => 'fresher', 'declared_experience_years' => 0],
            ['employment_category' => 'fresher', 'employment_type' => 'Experienced'],
        ] as $input) {
            $this->patchJson($url, $input)->assertUnprocessable();
        }

        $employee->refresh();
        $this->assertNull($employee->employment_category);
        $this->assertNull($employee->declared_experience_years);

        $this->patchJson($url, [
            'employment_category' => 'experienced',
            'declared_experience_years' => 0,
            'declared_experience_months' => 1,
            'previous_employer_count' => 1,
        ])->assertOk()
            ->assertJsonPath('data.employment_category', 'experienced')
            ->assertJsonPath('data.declared_experience_years', 0)
            ->assertJsonPath('data.declared_experience_months', 1)
            ->assertJsonPath('data.previous_employer_count', 1);

        $audit = DB::table('audit_logs')->where('actor_user_id', $employee->user_id)
            ->where('action', 'onboarding.employment_classification_updated')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('"declared_experience_years":0', (string) $audit->after_state);
    }

    public function test_switching_to_fresher_clears_only_declarations_and_never_skips_existing_employment_records(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $history = $employee->employmentHistory()->create([
            'company_name' => 'Synthetic Previous Employer', 'joined_on' => '2020-01-01',
        ]);
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 3,
            'declared_experience_months' => 2, 'previous_employer_count' => 1,
        ])->save();
        $document = app(EmployeeDocumentService::class)->upload(
            $employee->user, $employee, 'employment_proof', $this->file('employment-proof.pdf'), $history->id
        );
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/employment-classification';

        $this->patchJson($url, [
            'employment_category' => 'experienced',
            'declared_experience_years' => 3,
            'declared_experience_months' => 2,
            'previous_employer_count' => 1,
        ])->assertOk();
        $this->patchJson($url, ['employment_category' => 'fresher'])->assertOk()
            ->assertJsonPath('data.declared_experience_years', null)
            ->assertJsonPath('data.declared_experience_months', null)
            ->assertJsonPath('data.previous_employer_count', null)
            ->assertJsonPath('data.employment_history_count', 1);

        $this->assertDatabaseHas('employment_history', ['id' => $history->id, 'employee_id' => $employee->id]);
        $this->assertDatabaseHas('employee_documents', ['id' => $document->id, 'employee_id' => $employee->id]);
        Storage::disk('private')->assertExists($document->storage_key);

        $this->partialMock(EmployeeOnboardingService::class)->shouldReceive('stage')->andReturn('ready_for_review');
        $this->postJson('/api/v1/onboarding/submit')->assertUnprocessable()->assertJsonValidationErrors('employment_category');
        $this->assertDatabaseHas('employee_onboarding_records', ['employee_id' => $employee->id, 'status' => 'draft']);

        $this->postJson('/api/v1/employees/'.$employee->id.'/employment-history', [
            'company_name' => 'Should Be Blocked', 'joined_on' => '2021-01-01',
        ])->assertForbidden();
        $this->assertDatabaseHas('employment_history', ['id' => $history->id, 'company_name' => 'Synthetic Previous Employer']);
    }

    public function test_employment_category_cannot_change_after_submission_and_database_rejects_invalid_profiles(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/employment-classification';
        $this->patchJson($url, [
            'employment_category' => 'experienced',
            'declared_experience_years' => 2,
            'declared_experience_months' => 3,
            'previous_employer_count' => 1,
        ])->assertOk();

        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update([
            'status' => 'correction_required', 'submitted_at_utc' => now('UTC'),
        ]);
        $this->patchJson($url, ['employment_category' => 'fresher'])->assertUnprocessable()
            ->assertJsonValidationErrors('employment_category');
        $this->assertSame('experienced', $employee->fresh()->employment_category);

        try {
            DB::table('employees')->where('id', $employee->id)->update([
                'employment_category' => 'experienced', 'declared_experience_years' => 0,
                'declared_experience_months' => 0, 'previous_employer_count' => 1,
            ]);
            $this->fail('The database must reject a zero-experience Experienced profile.');
        } catch (QueryException $exception) {
            $this->assertSame(3819, (int) ($exception->errorInfo[1] ?? 0));
        }
    }

    public function test_hr_approval_cannot_treat_preserved_employment_records_as_fresher(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $employee->employmentHistory()->create([
            'company_name' => 'Synthetic Previous Employer', 'joined_on' => '2020-01-01',
        ]);
        $employee->forceFill(['employment_category' => 'fresher'])->save();
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);
        $hr = $this->owner('HR');
        $onboarding = $this->partialMock(EmployeeOnboardingService::class);
        $onboarding->shouldReceive('stage')->andReturn('ready_for_review');

        try {
            $onboarding->review($hr->user, $employee->id, 'approved', null);
            $this->fail('HR approval must recheck preserved employer records.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('employment_category', $exception->errors());
        }

        $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
    }

    public function test_declared_employer_count_matching_hook_checks_saved_records_transactionally(): void
    {
        $employee = $this->owner();
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 4,
            'declared_experience_months' => 0, 'previous_employer_count' => 2,
        ])->save();
        foreach (['Synthetic Employer One', 'Synthetic Employer Two'] as $company) {
            $employee->employmentHistory()->create(['company_name' => $company, 'joined_on' => '2020-01-01']);
        }

        DB::transaction(fn () => app(OnboardingEmploymentClassificationService::class)->assertDeclaredEmployerCountMatchesRecords($employee));
        $employee->forceFill(['previous_employer_count' => 1])->save();
        try {
            DB::transaction(fn () => app(OnboardingEmploymentClassificationService::class)->assertDeclaredEmployerCountMatchesRecords($employee));
            $this->fail('A mismatched declared employer count must fail inside the onboarding transaction.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('previous_employer_count', $exception->errors());
        }
        $this->assertDatabaseCount('employment_history', 2);
    }

    public function test_onboarding_employment_history_caps_records_orders_stable_ids_and_removes_only_in_draft(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 4,
            'declared_experience_months' => 0, 'previous_employer_count' => 3,
        ])->save();
        $other = $this->employee();
        $foreign = $other->employmentHistory()->create(['company_name' => 'Foreign Synthetic Employer', 'joined_on' => '2018-01-01']);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/employment-history';

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.declared_employer_count', 3)
            ->assertJsonPath('data.record_count', 0)
            ->assertJsonPath('data.remaining_slots', 3)
            ->assertJsonPath('data.count_matches', false);

        $first = $this->postJson($url, $this->employerPayload('Synthetic Employer One', '2020-01-01', '100000.00'))
            ->assertCreated()->assertJsonPath('data.last_drawn_monthly_ctc', '100000.00')->json('data.id');
        $second = $this->postJson($url, $this->employerPayload('Synthetic Employer Two', '2018-01-01'))
            ->assertCreated()->json('data.id');
        $third = $this->postJson($url, $this->employerPayload('Synthetic Employer Three', '2016-01-01'))
            ->assertCreated()->json('data.id');

        $this->postJson($url, $this->employerPayload('Extra Synthetic Employer', '2014-01-01'))
            ->assertUnprocessable()->assertJsonValidationErrors('employment_history');

        $this->putJson($url.'/order', ['record_ids' => [$third, $first, $second]])->assertOk()
            ->assertJsonPath('data.record_ids', [$third, $first, $second]);
        $this->assertDatabaseHas('employment_history', ['id' => $third, 'employee_id' => $employee->id, 'onboarding_sort_order' => 1]);
        $this->assertDatabaseHas('employment_history', ['id' => $first, 'employee_id' => $employee->id, 'onboarding_sort_order' => 2]);
        $this->assertDatabaseHas('employment_history', ['id' => $second, 'employee_id' => $employee->id, 'onboarding_sort_order' => 3]);

        $this->putJson($url.'/order', ['record_ids' => [$first, $first, $third]])->assertUnprocessable();
        $this->putJson($url.'/order', ['record_ids' => [$first, $foreign->id, $third]])->assertUnprocessable();
        $this->putJson($url.'/order', ['record_ids' => [$first, $third]])->assertUnprocessable();
        $this->putJson($url.'/order', ['record_ids' => ['first' => $first, 'third' => $third, 'second' => $second]])
            ->assertUnprocessable()->assertJsonValidationErrors('record_ids');

        $this->deleteJson($url.'/'.$second)->assertNoContent();
        $this->assertDatabaseHas('employment_history', ['id' => $third, 'onboarding_sort_order' => 1]);
        $this->assertDatabaseHas('employment_history', ['id' => $first, 'onboarding_sort_order' => 2]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.record_count', 2)
            ->assertJsonPath('data.remaining_slots', 1)->assertJsonPath('data.count_matches', false);

        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update([
            'status' => 'correction_required', 'submitted_at_utc' => now('UTC'),
        ]);
        $this->deleteJson($url.'/'.$first)->assertUnprocessable()->assertJsonValidationErrors('employment_history');
        $this->putJson($url.'/order', ['record_ids' => [$first, $third]])
            ->assertUnprocessable()->assertJsonValidationErrors('employment_history');
        $this->assertDatabaseHas('employment_history', ['id' => $first, 'employee_id' => $employee->id]);

        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'rejected']);
        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id, 'created_by_user_id' => $employee->user_id,
            'status' => 'draft', 'submission_version' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson($url.'/'.$first)->assertUnprocessable()->assertJsonValidationErrors('employment_history');
        $this->putJson($url.'/order', ['record_ids' => [$first, $third]])
            ->assertUnprocessable()->assertJsonValidationErrors('employment_history');
        $this->assertDatabaseHas('employment_history', ['id' => $first, 'employee_id' => $employee->id]);

        $audit = DB::table('audit_logs')->where('actor_user_id', $employee->user_id)
            ->where('entity_type', 'employment_history')->get();
        $this->assertNotEmpty($audit);
        foreach ($audit as $event) {
            $this->assertStringNotContainsString('100000.00', (string) $event->before_state);
            $this->assertStringNotContainsString('100000.00', (string) $event->after_state);
        }
    }

    public function test_employer_count_is_required_only_at_final_submission_and_hr_approval(): void
    {
        $employee = $this->owner();
        $this->addCompleteProfileDetails($employee, '9876543210');
        $this->addCompleteEducationRecord($employee);
        $this->draft($employee);
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 2,
            'declared_experience_months' => 0, 'previous_employer_count' => 2,
        ])->save();
        $this->authenticate($employee);

        // Profile details can be submitted first; employers may still be entered afterward.
        $this->postJson('/api/v1/onboarding/profile-submit')->assertOk();
        $this->postJson('/api/v1/onboarding/employment-history', $this->employerPayload('Synthetic Employer One', '2020-01-01'))
            ->assertCreated();
        $this->partialMock(EmployeeOnboardingService::class)->shouldReceive('stage')->andReturn('ready_for_review');
        $this->postJson('/api/v1/onboarding/submit')->assertUnprocessable()->assertJsonValidationErrors('previous_employer_count');
        $this->postJson('/api/v1/onboarding/employment-history', $this->employerPayload('Synthetic Employer Two', '2018-01-01'))
            ->assertCreated();
        $state = $this->getJson('/api/v1/onboarding/employment-history')->assertOk()->json('data.experience');
        $this->putJson('/api/v1/onboarding/employment-history/latest-employer', [
            'record_id' => $state['latest_employer_candidates'][0], 'snapshot_hash' => $state['snapshot_hash'],
        ])->assertOk();
        $this->postJson('/api/v1/onboarding/submit')->assertOk();
        $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));

        $mismatched = $this->owner();
        $this->draft($mismatched);
        $mismatched->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 1,
            'declared_experience_months' => 0, 'previous_employer_count' => 2,
        ])->save();
        $mismatched->employmentHistory()->create(['company_name' => 'Synthetic Existing Employer', 'joined_on' => '2020-01-01']);
        DB::table('employee_onboarding_records')->where('employee_id', $mismatched->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);
        $hr = $this->owner('HR');
        $review = $this->partialMock(EmployeeOnboardingService::class);
        $review->shouldReceive('stage')->andReturn('ready_for_review');
        try {
            $review->review($hr->user, $mismatched->id, 'approved', null);
            $this->fail('HR approval must reject a declared employer-count mismatch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('previous_employer_count', $exception->errors());
        }
        $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $mismatched->id)->value('status'));
    }

    private function experiencedDraft(int $count): Employee
    {
        $employee = $this->owner();
        $this->draft($employee);
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 1,
            'declared_experience_months' => 0, 'previous_employer_count' => $count,
        ])->save();
        $this->authenticate($employee);

        return $employee;
    }

    public function test_experience_summary_preserves_declarations_and_allows_review_flags_after_confirmation(): void
    {
        $employee = $this->experiencedDraft(3);
        $this->addCompleteProfileDetails($employee);
        $this->addCompleteEducationRecord($employee);
        $url = '/api/v1/onboarding/employment-history';
        foreach ([
            ['2025-01-01', '2025-01-20', 'professional'],
            ['2025-01-15', '2025-01-30', 'professional'],
            ['2025-03-01', '2025-03-10', 'internship'],
        ] as $index => [$start, $end, $kind]) {
            $this->postJson($url, array_replace($this->employerPayload('Synthetic Stint '.$index, $start), [
                'left_on' => $end, 'experience_kind' => $kind,
            ]))->assertCreated();
        }
        $state = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.experience.professional.actual_days', 30)
            ->assertJsonPath('data.experience.professional.whole_months', 0)
            ->assertJsonPath('data.experience.professional.remainder_days', 30)
            ->assertJsonPath('data.experience.professional.double_counted_days_removed', 6)
            ->assertJsonPath('data.experience.internship.actual_days', 10)
            ->assertJsonPath('data.experience.discrepancy.status', 'review_required')
            ->assertJsonPath('data.experience.declared.whole_months', 12)->json('data.experience');
        $this->partialMock(EmployeeOnboardingService::class)->shouldReceive('stage')->andReturn('ready_for_review');
        $this->putJson($url.'/latest-employer', [
            'record_id' => $state['latest_employer_candidates'][0], 'snapshot_hash' => $state['snapshot_hash'],
        ])->assertOk()->assertJsonPath('data.confirmation.status', 'current');
        $this->postJson('/api/v1/onboarding/submit')->assertOk();
        $this->assertSame(1, $employee->fresh()->declared_experience_years);
        $this->assertSame(0, $employee->fresh()->declared_experience_months);
    }

    public function test_incomplete_timeline_future_dates_and_server_owned_confirmation_fields_are_rejected(): void
    {
        $employee = $this->experiencedDraft(1);
        $url = '/api/v1/onboarding/employment-history';
        $id = $this->postJson($url, [
            'company_name' => 'Synthetic Draft Employer', 'joined_on' => '2025-01-01',
        ])->assertCreated()->json('data.id');
        $state = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.experience.is_complete', false)
            ->assertJsonPath('data.experience.totals_are_partial', true)->json('data.experience');
        $this->putJson($url.'/latest-employer', ['record_id' => $id, 'snapshot_hash' => $state['snapshot_hash']])
            ->assertUnprocessable()->assertJsonValidationErrors('employment_history');
        foreach ([
            ['joined_on' => '2025-02-30'], ['joined_on' => '2099-01-01'],
            ['left_on' => '2099-01-01'], ['left_on' => '2024-12-31'], ['experience_kind' => 'contractor'],
            ['latest_employment_history_id' => $id], ['employment_history_confirmed_hash' => str_repeat('a', 64)],
        ] as $input) {
            $this->patchJson($url.'/'.$id, $input)->assertUnprocessable();
        }
        $this->patchJson($url.'/'.$id, ['left_on' => '2025-01-31', 'experience_kind' => 'professional'])->assertOk();
        $this->putJson($url.'/latest-employer', ['record_id' => $id, 'snapshot_hash' => $state['snapshot_hash']])->assertConflict();
        $this->assertNull(DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('latest_employment_history_id'));
    }

    public function test_latest_confirmation_requires_own_candidate_is_idempotent_and_survives_display_reordering(): void
    {
        $employee = $this->experiencedDraft(3);
        $url = '/api/v1/onboarding/employment-history';
        $ids = [];
        foreach (['2025-01-31', '2025-01-31', '2024-01-31'] as $index => $end) {
            $ids[] = $this->postJson($url, array_replace($this->employerPayload('Synthetic Employer '.$index, '2020-01-01'),
                ['left_on' => $end]))->assertCreated()->json('data.id');
        }
        $other = $this->employee();
        $foreign = $other->employmentHistory()->create(['company_name' => 'Foreign Synthetic Employer', 'joined_on' => '2020-01-01']);
        $state = $this->getJson($url)->assertOk()->json('data.experience');
        $this->assertSame([$ids[0], $ids[1]], $state['latest_employer_candidates']);
        $this->putJson($url.'/latest-employer', ['record_id' => $foreign->id, 'snapshot_hash' => $state['snapshot_hash']])->assertNotFound();
        $this->putJson($url.'/latest-employer', ['record_id' => $ids[2], 'snapshot_hash' => $state['snapshot_hash']])
            ->assertUnprocessable()->assertJsonValidationErrors('record_id');
        $confirmation = ['record_id' => $ids[1], 'snapshot_hash' => $state['snapshot_hash']];
        $this->putJson($url.'/latest-employer', $confirmation)->assertOk()->assertJsonPath('data.confirmation.status', 'current');
        $this->putJson($url.'/latest-employer', $confirmation)->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('actor_user_id', $employee->user_id)
            ->where('action', 'onboarding.latest_employer_confirmed')->count());
        $this->putJson($url.'/order', ['record_ids' => array_reverse($ids)])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.experience.snapshot_hash', $state['snapshot_hash'])
            ->assertJsonPath('data.experience.confirmation.status', 'current');
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'submitted', 'submitted_at_utc' => now()]);
        $this->putJson($url.'/latest-employer', $confirmation)->assertForbidden();
    }

    public function test_shared_history_changes_invalidate_confirmation_and_hr_approval_until_corrected(): void
    {
        $employee = $this->experiencedDraft(1);
        $this->addCompleteProfileDetails($employee);
        $this->addCompleteEducationRecord($employee);
        $url = '/api/v1/onboarding/employment-history';
        $id = $this->postJson($url, $this->employerPayload('Synthetic Employer', '2020-01-01'))->assertCreated()->json('data.id');
        $state = $this->getJson($url)->assertOk()->json('data.experience');
        $this->putJson($url.'/latest-employer', ['record_id' => $id, 'snapshot_hash' => $state['snapshot_hash']])->assertOk();
        DB::table('employment_history')->where('id', $id)->update(['joined_on' => '2019-01-01']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.experience.confirmation.status', 'stale');
        $service = $this->partialMock(EmployeeOnboardingService::class);
        $service->shouldReceive('stage')->andReturn('ready_for_review');
        $this->postJson('/api/v1/onboarding/submit')->assertOk();
        DB::table('employees')->where('id', $employee->id)->update(['declared_experience_years' => 2]);
        $hr = $this->owner('HR');
        $this->selectWorkspaceForTest($hr->user, 'HR');
        $service->review($hr->user, $employee->id, 'approved', null);
        $this->assertSame('approved', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
    }

    public function test_confirmation_constraints_prevent_foreign_history_partial_hashes_and_unsafe_deletion(): void
    {
        $employee = $this->experiencedDraft(1);
        $own = $employee->employmentHistory()->create($this->employerPayload('Own Synthetic Employer', '2020-01-01'));
        $foreign = $this->employee()->employmentHistory()->create($this->employerPayload('Foreign Synthetic Employer', '2020-01-01'));
        $query = fn () => DB::table('employee_onboarding_records')->where('employee_id', $employee->id);
        foreach ([
            [['latest_employment_history_id' => $own->id], 3819],
            [['latest_employment_history_id' => $foreign->id, 'employment_history_confirmed_hash' => str_repeat('a', 64)], 1452],
            [['latest_employment_history_id' => $own->id, 'employment_history_confirmed_hash' => str_repeat('A', 64)], 3819],
        ] as [$values, $error]) {
            try {
                $query()->update($values);
                $this->fail('The confirmation database constraint must reject invalid metadata.');
            } catch (QueryException $exception) {
                $this->assertSame($error, (int) ($exception->errorInfo[1] ?? 0));
            }
        }
        $query()->update(['latest_employment_history_id' => $own->id, 'employment_history_confirmed_hash' => str_repeat('a', 64)]);
        try {
            DB::table('employment_history')->where('id', $own->id)->delete();
            $this->fail('A referenced employer must not be deleted by an uncoordinated write.');
        } catch (QueryException $exception) {
            $this->assertSame(1451, (int) ($exception->errorInfo[1] ?? 0));
        }
    }

    public function test_confirmation_audit_failure_rolls_back_and_draft_deletion_withdraws_confirmation(): void
    {
        $employee = $this->experiencedDraft(1);
        $url = '/api/v1/onboarding/employment-history';
        $id = $this->postJson($url, $this->employerPayload('Synthetic Employer', '2020-01-01'))->assertCreated()->json('data.id');
        $state = $this->getJson($url)->assertOk()->json('data.experience');
        $input = ['record_id' => $id, 'snapshot_hash' => $state['snapshot_hash']];
        $this->mock(OrganizationAudit::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Synthetic audit failure'));
        $this->selectWorkspaceForTest($employee->user, 'Employee');
        try {
            app(OnboardingEmploymentHistoryService::class)->confirmLatest($employee->user, $input);
            $this->fail('Confirmation must roll back when its audit cannot be saved.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic audit failure', $exception->getMessage());
        }
        $this->assertNull(DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('latest_employment_history_id'));
        $this->app->forgetInstance(OrganizationAudit::class);
        $this->putJson($url.'/latest-employer', $input)->assertOk();
        $this->deleteJson($url.'/'.$id)->assertNoContent();
        $this->assertDatabaseMissing('employment_history', ['id' => $id]);
        $this->assertNull(DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('employment_history_confirmed_hash'));
    }

    public function test_latest_confirmation_uses_shared_session_account_mfa_and_workspace_checks(): void
    {
        $employee = $this->experiencedDraft(1);
        $url = '/api/v1/onboarding/employment-history';
        $id = $this->postJson($url, $this->employerPayload('Synthetic Employer', '2020-01-01'))->assertCreated()->json('data.id');
        $state = $this->getJson($url)->assertOk()->json('data.experience');
        $input = ['record_id' => $id, 'snapshot_hash' => $state['snapshot_hash']];
        $employee->user->forceFill(['account_status' => 'disabled'])->save();
        $this->authenticate($employee);
        $this->putJson($url.'/latest-employer', $input)->assertUnauthorized();
        $employee->user->forceFill(['account_status' => 'active', 'two_factor_confirmed_at' => now()])->save();
        $this->authenticate($employee);
        $this->putJson($url.'/latest-employer', $input)->assertUnauthorized();
        $employee->user->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->authenticate($employee);
        $this->withSession(['auth.active_workspace_role_id' => ['user_id' => $employee->user_id, 'role_id' => 999999999]]);
        $this->putJson($url.'/latest-employer', $input)->assertConflict();
        $this->assertNull(DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('latest_employment_history_id'));
    }

    public function test_concurrent_employer_creates_cannot_exceed_the_declared_count(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 2,
            'declared_experience_months' => 0, 'previous_employer_count' => 1,
        ])->save();
        $user = $employee->user;
        $roleId = (int) $user->roles()->where('roles.name', 'Employee')->value('roles.id');
        $payload = base64_encode(json_encode($this->employerPayload('Concurrent Synthetic Employer', '2020-01-01'), JSON_THROW_ON_ERROR));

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
            config(['database.connections.employment_history_concurrency_test' => [
                'driver' => 'mysql', 'host' => getenv('ORG_TEST_DB_HOST'), 'port' => getenv('ORG_TEST_DB_PORT'),
                'database' => getenv('ORG_TEST_DB_DATABASE'), 'username' => getenv('ORG_TEST_DB_USERNAME'),
                'password' => getenv('ORG_TEST_DB_PASSWORD'), 'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
                'timezone' => '+00:00', 'options' => [
                    PDO::MYSQL_ATTR_SSL_CA => getenv('ORG_TEST_DB_SSL_CA'),
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                ],
            ]]);
            Illuminate\Support\Facades\DB::purge('employment_history_concurrency_test');
            Illuminate\Support\Facades\DB::setDefaultConnection('employment_history_concurrency_test');
            $identity = Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() schema_name, CURRENT_USER() account_name');
            $tls = Illuminate\Support\Facades\DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            if ($identity->schema_name !== 'eev_workforce_test'
                || $identity->account_name !== 'eev_test_runner@127.0.0.1'
                || empty($tls->Value)) {
                fwrite(STDERR, 'isolated TLS database identity check failed');
                exit(11);
            }
            $request = app('request');
            $request->attributes->set('workspace.user_id', (int) $argv[3]);
            $request->attributes->set('workspace.role_id', (int) $argv[4]);
            $request->attributes->set('workspace.role_name', 'Employee');
            $request->attributes->set('workspace.invalidated', false);
            $actor = App\Models\User::query()->findOrFail((int) $argv[3]);
            $data = json_decode(base64_decode($argv[5]), true, 512, JSON_THROW_ON_ERROR);
            fwrite(STDOUT, "READY\n");
            fflush(STDOUT);
            try {
                $service = app(App\Services\Employees\OnboardingEmploymentHistoryService::class);
                $operation = $argv[6] ?? 'create';
                if ($operation === 'confirm') {
                    $service->confirmLatest($actor, $data);
                    fwrite(STDOUT, "CONFIRMED\n");
                } elseif ($operation === 'update') {
                    $service->update($actor, (int) $data['record_id'], $data['attributes']);
                    fwrite(STDOUT, "UPDATED\n");
                } elseif ($operation === 'document') {
                    config(['filesystems.disks.private' => ['driver' => 'local', 'root' => $data['private_root'], 'throw' => true, 'visibility' => 'private']]);
                    $app->instance(App\Services\Employees\DocumentMalwareScanner::class,
                        new class extends App\Services\Employees\DocumentMalwareScanner {
                            public function assertClean(string $path): void {}
                        });
                    $file = Illuminate\Http\UploadedFile::fake()->createWithContent('synthetic.pdf',
                        "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% ".$data['marker']."\n%%EOF\n");
                    $target = App\Models\Employee::query()->findOrFail((int) $argv[2]);
                    app(App\Services\Employees\EmployeeDocumentService::class)->upload(
                        $actor, $target, 'employment_combined_letter', $file, (int) $data['history_id'], (int) $data['expected_id']);
                    fwrite(STDOUT, "DOC_CREATED\n");
                } else {
                    $service->create($actor, $data);
                    fwrite(STDOUT, "CREATED\n");
                }
            } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                fwrite(STDOUT, "STALE\n");
            } catch (Illuminate\Validation\ValidationException $exception) {
                if (array_key_exists('employment_history', $exception->errors())) {
                    fwrite(STDOUT, "LIMIT\n");
                } else {
                    fwrite(STDERR, get_class($exception));
                    exit(1);
                }
            } catch (Throwable $exception) {
                fwrite(STDERR, get_class($exception));
                exit(1);
            }
            PHP;

        $environment = [
            'APP_ENV' => 'testing', 'APP_KEY' => (string) getenv('APP_KEY'),
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array', 'ORG_TEST_DB_HOST' => (string) getenv('ORG_TEST_DB_HOST'),
            'ORG_TEST_DB_PORT' => (string) getenv('ORG_TEST_DB_PORT'),
            'ORG_TEST_DB_DATABASE' => (string) getenv('ORG_TEST_DB_DATABASE'),
            'ORG_TEST_DB_USERNAME' => (string) getenv('ORG_TEST_DB_USERNAME'),
            'ORG_TEST_DB_PASSWORD' => (string) getenv('ORG_TEST_DB_PASSWORD'),
            'ORG_TEST_DB_SSL_CA' => (string) getenv('ORG_TEST_DB_SSL_CA'),
        ];
        $arguments = [PHP_BINARY, '-r', $script, base_path(), (string) $employee->id,
            (string) $user->id, (string) $roleId, $payload];
        $workers = [
            new Process($arguments, base_path(), $environment, timeout: 30),
            new Process($arguments, base_path(), $environment, timeout: 30),
        ];
        $outputs = $this->runEmploymentWorkers($employee, $workers);
        $outcomes = array_map(static fn (string $output): string => str_contains($output, 'CREATED') ? 'CREATED'
            : (str_contains($output, 'LIMIT') ? 'LIMIT' : 'NO_RESULT'), $outputs);
        sort($outcomes);
        $this->assertSame(['CREATED', 'LIMIT'], $outcomes);
        $this->assertSame(1, $employee->employmentHistory()->count());
        $this->assertSame(1, (int) $employee->employmentHistory()->value('onboarding_sort_order'));

        $this->authenticate($employee);
        $state = $this->getJson('/api/v1/onboarding/employment-history')->assertOk()->json('data.experience');
        $historyId = (int) $employee->employmentHistory()->value('id');
        $confirmArguments = $arguments;
        $confirmArguments[7] = base64_encode(json_encode([
            'record_id' => $historyId, 'snapshot_hash' => $state['snapshot_hash'],
        ], JSON_THROW_ON_ERROR));
        $confirmArguments[8] = 'confirm';
        $updateArguments = $arguments;
        $updateArguments[7] = base64_encode(json_encode([
            'record_id' => $historyId, 'attributes' => ['left_on' => '2023-02-01'],
        ], JSON_THROW_ON_ERROR));
        $updateArguments[8] = 'update';
        $outputs = $this->runEmploymentWorkers($employee, [
            new Process($confirmArguments, base_path(), $environment, timeout: 30),
            new Process($updateArguments, base_path(), $environment, timeout: 30),
        ]);
        $this->assertTrue(str_contains($outputs[0], 'CONFIRMED') || str_contains($outputs[0], 'STALE'));
        $this->assertStringContainsString('UPDATED', $outputs[1]);
        $current = $this->getJson('/api/v1/onboarding/employment-history')->assertOk()->json('data.experience');
        $this->assertContains($current['confirmation']['status'], ['missing', 'stale']);
        DB::transaction(fn () => app(OnboardingEmploymentHistoryService::class)->assertReadyForSubmission($employee));
        $refreshed = $this->getJson('/api/v1/onboarding/employment-history')->assertOk()->json('data.experience');
        $this->assertSame('current', $refreshed['confirmation']['status']);
        $this->assertSame($current['snapshot_hash'], $refreshed['snapshot_hash']);
        $this->cleanScanner();
        $baseDocument = $this->uploadEmployment($employee, $historyId, 'base document')->assertCreated()->json('data.id');
        $documentArguments = [];
        foreach (['race-one', 'race-two'] as $marker) {
            $workerArguments = $arguments;
            $workerArguments[7] = base64_encode(json_encode([
                'history_id' => $historyId, 'expected_id' => $baseDocument, 'marker' => $marker,
                'private_root' => Storage::disk('private')->path(''),
            ], JSON_THROW_ON_ERROR));
            $workerArguments[8] = 'document';
            $documentArguments[] = new Process($workerArguments, base_path(), $environment, timeout: 30);
        }
        $outputs = $this->runEmploymentWorkers($employee, $documentArguments);
        $outcomes = array_map(static fn (string $output): string => str_contains($output, 'DOC_CREATED') ? 'DOC_CREATED'
            : (str_contains($output, 'STALE') ? 'STALE' : 'NO_RESULT'), $outputs);
        sort($outcomes);
        $this->assertSame(['DOC_CREATED', 'STALE'], $outcomes);
        $this->assertSame(2, $employee->documents()->count());
        $this->assertCount(2, Storage::disk('private')->allFiles());
        $this->assertSame(1, $employee->documents()->where('supersedes_document_id', $baseDocument)->count());
    }

    /** @param list<Process> $workers */
    private function runEmploymentWorkers(Employee $employee, array $workers): array
    {
        $outputs = ['', ''];
        $connection = DB::connection();
        $connection->beginTransaction();
        $bothReady = false;
        try {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            foreach ($workers as $index => $worker) {
                $worker->start(function (string $type, string $buffer) use (&$outputs, $index): void {
                    if ($type === Process::OUT) {
                        $outputs[$index] .= $buffer;
                    }
                });
            }
            $deadline = microtime(true) + 15;
            while ((! str_contains($outputs[0], "READY\n") || ! str_contains($outputs[1], "READY\n"))
                && microtime(true) < $deadline) {
                foreach ($workers as $worker) {
                    if (! $worker->isRunning() && $worker->getExitCode() !== null) {
                        break 2;
                    }
                    $worker->checkTimeout();
                }
                usleep(20_000);
            }
            $bothReady = str_contains($outputs[0], "READY\n") && str_contains($outputs[1], "READY\n");
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->commit();
            }
        }

        foreach ($workers as $index => $worker) {
            $worker->wait(function (string $type, string $buffer) use (&$outputs, $index): void {
                if ($type === Process::OUT) {
                    $outputs[$index] .= $buffer;
                }
            });
            $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        }
        $this->assertTrue($bothReady, 'Both independent history requests must reach the employee lock before it is released.');

        return $outputs;
    }

    public function test_management_workspace_cannot_read_another_employees_private_compensation(): void
    {
        $employee = $this->owner();
        $employee->forceFill([
            'employment_category' => 'experienced', 'declared_experience_years' => 1,
            'declared_experience_months' => 0, 'previous_employer_count' => 1,
        ])->save();
        $employee->employmentHistory()->create($this->employerPayload('Private Synthetic Employer', '2020-01-01', '250000.00'));
        $manager = $this->owner('HR');
        $this->assertFalse(Gate::forUser($manager->user)->allows('viewEmploymentHistory', $employee));

        $this->authenticate($manager, 'HR');
        $response = $this->getJson('/api/v1/onboarding/employment-history');
        $this->assertContains($response->status(), [200, 403]);
        $this->assertStringNotContainsString('Private Synthetic Employer', $response->getContent());
        $this->assertStringNotContainsString('250000.00', $response->getContent());
    }

    /** @return array{company_name: string, joined_on: string, left_on: string, last_drawn_monthly_ctc: ?string, experience_kind: string} */
    private function employerPayload(string $company, string $joinedOn, ?string $monthlyCtc = null): array
    {
        return [
            'company_name' => $company,
            'joined_on' => $joinedOn,
            'left_on' => '2023-01-01',
            'last_drawn_monthly_ctc' => $monthlyCtc,
            'experience_kind' => 'professional',
        ];
    }

    public function test_onboarding_personal_information_prefills_updates_and_locks_after_submission(): void
    {
        $employee = $this->owner();
        $employee->personalDetails()->create(['mobile_number' => '9876543210']);
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/personal-information';
        $this->getJson($url)->assertOk()->assertJsonPath('data.mobile_number', '9876543210');
        $this->patchJson($url, ['full_name' => 'Synthetic Person', 'father_name' => 'Synthetic Father',
            'mother_name' => 'Synthetic Mother', 'date_of_birth' => '2000-01-01', 'gender' => 'prefer_not_to_say',
            'personal_email' => 'synthetic@example.test'])->assertOk()->assertJsonPath('data.full_name', 'Synthetic Person');
        $this->assertSame('Synthetic Father', $employee->fresh()->personalDetails->father_name);
        foreach (['submitted', 'approved', 'completed', 'rejected'] as $state) {
            DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => $state]);
            $this->patchJson($url, ['full_name' => 'Forbidden Change'])->assertForbidden();
        }
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'correction_required']);
        $this->patchJson($url, ['father_name' => 'Corrected Name'])->assertOk();
        $this->patchJson('/api/v1/employees/'.$employee->id.'/profile', ['father_name' => 'Other Name'])->assertUnprocessable();
    }

    public function test_onboarding_personal_information_rejects_unapproved_fields_and_invalid_values(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        foreach ([
            ['user_id' => 1], ['photo_document_id' => 1], ['nationality' => 'unapproved'],
            ['date_of_birth' => '2099-01-01'], ['personal_email' => 'invalid'], ['mobile_number' => 'abc'],
        ] as $input) {
            $this->patchJson('/api/v1/onboarding/personal-information', $input)->assertUnprocessable();
        }
        $this->assertNull($employee->fresh()->personalDetails);
    }

    public function test_personal_information_does_not_open_initial_entry_for_existing_activated_employee(): void
    {
        $employee = $this->owner();
        $this->authenticate($employee);
        $this->patchJson('/api/v1/onboarding/personal-information', ['full_name' => 'Other Name'])->assertForbidden();
    }

    public function test_passport_photo_is_scanned_private_and_limited_to_owner_draft(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        if (getenv('EEV_REAL_SCANNER_TESTS') !== '1') {
            $this->cleanScanner();
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 300, 400, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\x80\x80\x80", 300), 400)))
            .$chunk('IEND', '');
        $url = '/api/v1/employees/'.$employee->id.'/documents';
        $this->post($url, ['document_type' => 'passport_photo', 'file' => UploadedFile::fake()->createWithContent('portrait.png', $png)],
            ['Accept' => 'application/json'])->assertCreated();
        $this->getJson('/api/v1/onboarding/personal-information')->assertOk()
            ->assertJsonPath('data.photo_document_id', $employee->documents()->value('id'));
        $this->post($url, ['document_type' => 'passport_photo', 'file' => $this->file()], ['Accept' => 'application/json'])->assertUnprocessable();
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'approved']);
        $this->post($url, ['document_type' => 'passport_photo', 'file' => UploadedFile::fake()->createWithContent('portrait.png', $png)],
            ['Accept' => 'application/json'])->assertForbidden();
    }

    private function addressPayload(): array
    {
        return ['line_1' => '12 Synthetic Flat', 'line_2' => 'Synthetic Street', 'locality' => 'Synthetic Locality',
            'city' => 'Pune', 'district' => 'Pune', 'state' => 'Maharashtra', 'postal_code' => '411001', 'country_code' => 'IN'];
    }

    public function test_onboarding_same_address_copies_once_and_prefills(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        $this->getJson($url)->assertOk()->assertJsonPath('data.current_address', null);
        $this->patchJson($url, ['same_as_current_address' => true, 'current_address' => $this->addressPayload()])
            ->assertOk()->assertJsonPath('data.permanent_address.line_1', '12 Synthetic Flat');
        $this->assertSame(2, $employee->addresses()->count());
        $permanentId = $employee->addresses()->where('address_type', 'permanent')->value('id');
        $this->patchJson($url, ['same_as_current_address' => false,
            'current_address' => array_replace($this->addressPayload(), ['line_1' => 'New Current Flat']),
            'permanent_address' => $this->addressPayload()])->assertOk()
            ->assertJsonPath('data.permanent_address.id', $permanentId)
            ->assertJsonPath('data.current_address.line_1', 'New Current Flat')
            ->assertJsonPath('data.permanent_address.line_1', '12 Synthetic Flat');
        $this->assertSame(2, $employee->addresses()->count());
    }

    public function test_address_copy_failure_preserves_both_addresses_and_audit(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        $this->patchJson($url, ['same_as_current_address' => true, 'current_address' => $this->addressPayload()])->assertOk();
        $employee->addresses()->where('address_type', 'permanent')->update(['verification_status' => 'verified']);
        $before = DB::table('audit_logs')->where('actor_user_id', $employee->user_id)->count();
        $this->patchJson($url, ['same_as_current_address' => true,
            'current_address' => array_replace($this->addressPayload(), ['line_1' => 'Must Roll Back'])])->assertForbidden();
        $this->assertSame('12 Synthetic Flat', $employee->addresses()->where('address_type', 'current')->value('line_1'));
        $this->assertSame($before, DB::table('audit_logs')->where('actor_user_id', $employee->user_id)->count());
    }

    public function test_onboarding_addresses_reject_protected_fields_invalid_pin_and_submitted_state(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        foreach ([
            ['current_address' => $this->addressPayload() + ['verification_status' => 'verified']],
            ['current_address' => array_replace($this->addressPayload(), ['postal_code' => 'invalid'])],
            ['current_address' => $this->addressPayload(), 'permanent_address' => $this->addressPayload()],
            ['current_address' => $this->addressPayload(), 'employee_id' => 1],
        ] as $input) {
            $this->patchJson($url, $input + ['same_as_current_address' => true])->assertUnprocessable();
        }
        $this->assertSame(0, $employee->addresses()->count());
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'submitted']);
        $this->patchJson($url, ['same_as_current_address' => true, 'current_address' => $this->addressPayload()])->assertForbidden();
    }

    public function test_onboarding_emergency_contacts_reuse_primary_and_alternate_number_rules(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/employees/'.$employee->id.'/emergency-contacts';
        $a = $this->postJson($url, ['contact_name' => 'Synthetic Contact A', 'relationship' => 'Sibling',
            'phone_number' => '9876543210', 'alternate_phone_number' => '9876543211', 'is_primary' => true])->assertCreated()->json('data.id');
        $b = $this->postJson($url, ['contact_name' => 'Synthetic Contact B', 'relationship' => 'Parent',
            'phone_number' => '9876543212', 'is_primary' => true])->assertCreated()->json('data.id');
        $this->assertSame(1, $employee->emergencyContacts()->whereNull('effective_to')->where('is_primary', true)->count());
        $this->assertFalse($employee->emergencyContacts()->findOrFail($a)->is_primary);
        $this->getJson('/api/v1/onboarding/addresses-and-contacts')->assertOk()
            ->assertJsonPath('data.emergency_contacts.0.id', $b)
            ->assertJsonPath('data.emergency_contacts.1.alternate_phone_number', '9876543211');
    }

    public function test_address_proof_inventory_does_not_expose_foreign_documents_or_claim_address_links(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $other = $this->owner();
        app(EmployeeDocumentService::class)->upload($other->user, $other, 'address_proof', $this->file());
        $this->authenticate($employee);
        $this->getJson('/api/v1/onboarding/addresses-and-contacts')->assertOk()
            ->assertJsonCount(1, 'data.address_proofs')
            ->assertJsonMissingPath('data.address_proofs.0.storage_key')
            ->assertJsonPath('data.current_address', null);
    }

    public function test_address_proof_links_copy_retain_and_clear_on_address_changes(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $document = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        $this->patchJson($url, ['same_as_current_address' => true,
            'current_address' => $this->addressPayload() + ['proof_document_id' => $document->id]])
            ->assertOk()->assertJsonPath('data.current_address.proof_document_id', $document->id)
            ->assertJsonPath('data.permanent_address.proof_document_id', $document->id);
        $this->assertSame($document->id, $employee->addresses()->where('address_type', 'current')->firstOrFail()->proofDocument->id);
        $this->patchJson($url, ['same_as_current_address' => true, 'current_address' => $this->addressPayload()])
            ->assertOk()->assertJsonPath('data.current_address.proof_document_id', $document->id);
        $this->patchJson($url, ['same_as_current_address' => false,
            'current_address' => array_replace($this->addressPayload(), ['line_1' => 'New Synthetic House']),
            'permanent_address' => $this->addressPayload()])->assertOk()
            ->assertJsonPath('data.current_address.proof_document_id', null)
            ->assertJsonPath('data.permanent_address.proof_document_id', $document->id);
        $permanent = $employee->addresses()->where('address_type', 'permanent')->firstOrFail();
        $this->patchJson('/api/v1/employees/'.$employee->id.'/addresses/'.$permanent->id, ['city' => 'Mumbai'])
            ->assertOk()->assertJsonPath('data.proof_document_id', null);
    }

    public function test_foreign_address_proof_rolls_back_both_addresses(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $own = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $other = $this->owner();
        $foreign = app(EmployeeDocumentService::class)->upload($other->user, $other, 'address_proof', $this->file());
        $this->authenticate($employee);
        $before = DB::table('audit_logs')->where('actor_user_id', $employee->user_id)->count();
        $this->patchJson('/api/v1/onboarding/addresses-and-contacts', [
            'same_as_current_address' => false,
            'current_address' => $this->addressPayload() + ['proof_document_id' => $own->id],
            'permanent_address' => $this->addressPayload() + ['proof_document_id' => $foreign->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('proof_document_id');
        $this->assertSame(0, $employee->addresses()->count());
        $this->assertSame($before, DB::table('audit_logs')->where('actor_user_id', $employee->user_id)->count());
    }

    public function test_rejected_wrong_type_missing_and_tampered_proofs_are_denied(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $document = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        $payload = ['same_as_current_address' => true, 'current_address' => $this->addressPayload() + ['proof_document_id' => $document->id]];
        $document->forceFill(['verification_status' => 'rejected'])->save();
        $this->patchJson($url, $payload)->assertUnprocessable();
        $document->forceFill(['verification_status' => 'pending', 'document_type' => 'education_certificate'])->save();
        $this->patchJson($url, $payload)->assertUnprocessable();
        $document->forceFill(['document_type' => 'address_proof'])->save();
        Storage::disk('private')->put($document->storage_key, 'tampered');
        $this->patchJson($url, $payload)->assertStatus(503);
        Storage::disk('private')->delete($document->storage_key);
        $this->patchJson($url, $payload)->assertStatus(503);
        $this->assertSame(0, $employee->addresses()->count());
    }

    public function test_mysql_prevents_foreign_proof_references_and_deleting_linked_proofs(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $document = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $address = $employee->addresses()->create($this->addressPayload() + ['address_type' => 'current', 'effective_from' => '2026-01-01']);
        $this->assertNull($address->fresh()->proof_document_id);
        $other = $this->owner();
        $foreign = app(EmployeeDocumentService::class)->upload($other->user, $other, 'address_proof', $this->file());
        try {
            DB::table('employee_addresses')->where('id', $address->id)->update(['proof_document_id' => $foreign->id]);
            $this->fail('The FK must reject foreign employee proofs.');
        } catch (QueryException $e) {
            $this->assertSame(1452, (int) $e->errorInfo[1]);
        }
        DB::table('employee_addresses')->where('id', $address->id)->update(['proof_document_id' => $document->id]);
        try {
            $document->delete();
            $this->fail('The FK must preserve referenced document versions.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) $e->errorInfo[1]);
        }
        $this->assertTrue(EmployeeDocument::query()->whereKey($document->id)->exists());
    }

    public function test_address_proof_linking_requires_current_document_permission(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $document = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $role = $employee->user->roles()->where('name', 'Employee')->firstOrFail();
        $role->revokePermissionTo('employees.documents.download-own');
        $this->authenticate($employee);
        try {
            $this->patchJson('/api/v1/onboarding/addresses-and-contacts', [
                'same_as_current_address' => true, 'current_address' => $this->addressPayload() + ['proof_document_id' => $document->id],
            ])->assertForbidden();
            $this->assertSame(0, $employee->addresses()->count());
        } finally {
            $this->seed(DatabaseSeeder::class);
        }
    }

    public function test_owner_can_remove_proof_link_without_deleting_document_version(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $document = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/addresses-and-contacts';
        $this->patchJson($url, ['same_as_current_address' => true,
            'current_address' => $this->addressPayload() + ['proof_document_id' => $document->id]])->assertOk();
        $this->patchJson($url, ['same_as_current_address' => true,
            'current_address' => $this->addressPayload() + ['proof_document_id' => null]])->assertOk()
            ->assertJsonPath('data.current_address.proof_document_id', null)
            ->assertJsonPath('data.permanent_address.proof_document_id', null);
        $this->assertTrue(EmployeeDocument::query()->whereKey($document->id)->exists());
        Storage::disk('private')->assertExists($document->storage_key);
    }

    private function educationPayload(string $qualification = 'Bachelor of Science'): array
    {
        return ['qualification' => $qualification, 'course' => 'Computer Science', 'institution' => 'Synthetic College',
            'board_or_university' => 'Synthetic University', 'passing_year' => 2022, 'score_type' => 'percentage', 'score_value' => 85.5];
    }

    private function addCompleteEducationRecord(Employee $employee): void
    {
        $record = $employee->educationRecords()->create($this->educationPayload('Synthetic Completed Qualification'));
        $record->forceFill(['qualification_status' => 'completed'])->save();
    }

    private function addCompleteProfileDetails(Employee $employee, string $mobileNumber = '9876543210'): void
    {
        $employee->personalDetails()->create([
            'father_name' => 'Synthetic Father', 'mother_name' => 'Synthetic Mother',
            'date_of_birth' => '1998-04-15', 'gender' => 'female',
            'personal_email' => 'personal-'.$employee->id.'@example.test', 'mobile_number' => $mobileNumber,
        ]);
        foreach (['current', 'permanent'] as $type) {
            $employee->addresses()->create([
                'address_type' => $type, 'line_1' => '100 Synthetic Road', 'locality' => 'Central',
                'city' => 'Pune', 'district' => 'Pune', 'state' => 'Maharashtra', 'postal_code' => '411001',
                'country_code' => 'IN', 'effective_from' => now()->toDateString(),
            ]);
        }
        $employee->emergencyContacts()->create([
            'contact_name' => 'Synthetic Contact', 'relationship' => 'Sibling',
            'phone_number' => '9988776655', 'is_primary' => true, 'effective_from' => now()->toDateString(),
        ]);
    }

    public function test_onboarding_supports_multiple_qualifications_with_owned_certificates(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $id = $this->postJson($url, $this->educationPayload() + ['certificate_document_id' => $certificate->id])
            ->assertCreated()->assertJsonPath('data.certificate_document_id', $certificate->id)->json('data.id');
        $this->postJson($url, $this->educationPayload('Professional Certification'))->assertCreated();
        $response = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($certificate->id, $employee->educationRecords()->findOrFail($id)->certificateDocument->id);
        $this->patchJson($url.'/'.$id, ['course' => 'Updated Course'])->assertOk()->assertJsonPath('data.certificate_document_id', null);
        $this->patchJson($url.'/'.$id, ['certificate_document_id' => $certificate->id])->assertOk()
            ->assertJsonPath('data.certificate_document_id', $certificate->id);
        $this->patchJson('/api/v1/employees/'.$employee->id.'/education-records/'.$id, ['institution' => 'New Synthetic College'])->assertOk();
        $this->assertNull($employee->educationRecords()->findOrFail($id)->certificate_document_id);
    }

    public function test_education_certificate_foreign_document_and_child_are_denied(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $own = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'address_proof', $this->file());
        $other = $this->owner();
        $foreign = app(EmployeeDocumentService::class)->upload($other->user, $other, 'education_certificate', $this->file());
        $child = $other->educationRecords()->create($this->educationPayload());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        foreach ([$own->id, $foreign->id] as $id) {
            $this->postJson($url, $this->educationPayload() + ['certificate_document_id' => $id])->assertUnprocessable();
        }
        $this->patchJson($url.'/'.$child->id, ['course' => 'Forbidden Change'])->assertNotFound();
        $this->postJson($url.'/'.$child->id.'/validate')->assertNotFound();
        $this->assertSame(0, $employee->educationRecords()->count());
    }

    public function test_education_validation_rejects_invalid_year_scores_and_unapproved_fields(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        foreach ([
            ['passing_year' => 2099], ['score_value' => 101], ['employee_id' => 1],
            ['score_type' => 'cgpa', 'score_value' => 9], ['verification_status' => 'verified'],
            ['marksheet_document_id' => 1], ['admission_year' => 2020],
        ] as $change) {
            $this->postJson('/api/v1/onboarding/education-records', array_replace($this->educationPayload(), $change))->assertUnprocessable();
        }
        $this->assertSame(0, $employee->educationRecords()->count());
    }

    public function test_verified_qualification_and_submitted_onboarding_are_not_editable(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $id = $this->postJson($url, $this->educationPayload())->assertCreated()->json('data.id');
        $employee->educationRecords()->whereKey($id)->update(['verification_status' => 'verified']);
        $this->patchJson($url.'/'.$id, ['course' => 'Forbidden'])->assertForbidden();
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'submitted']);
        $this->postJson($url, $this->educationPayload('Other Qualification'))->assertForbidden();
    }

    public function test_completed_education_requires_separate_evidence_and_keeps_hr_review_pending(): void
    {
        $this->cleanScanner();
        config(['employee-documents.require_education_evidence' => true]);
        $employee = $this->owner();
        $this->draft($employee);
        $marksheet = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_marksheet', $this->file());
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $payload = array_replace($this->educationPayload(), [
            'specialization' => 'Synthetic Specialization', 'qualification_status' => 'completed',
            'score_type' => 'cgpa', 'score_value' => 9.25, 'score_max' => 10,
        ]);
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.score_max', '10.000')->json('data.id');
        $this->postJson($url.'/'.$id.'/validate')->assertUnprocessable()->assertJsonValidationErrors('marksheet_document_id');
        $this->patchJson($url.'/'.$id, ['marksheet_document_id' => $marksheet->id])->assertOk();
        $this->postJson($url.'/'.$id.'/validate')->assertUnprocessable()->assertJsonValidationErrors('certificate_document_id');
        $this->patchJson($url.'/'.$id, ['certificate_document_id' => $certificate->id])->assertOk();
        $this->postJson($url.'/'.$id.'/validate')->assertOk()->assertJsonPath('data.ready_for_submission', true);
        $record = $employee->educationRecords()->findOrFail($id);
        $this->assertSame($marksheet->id, $record->marksheetDocument->id);
        $this->assertSame('pending', $record->verification_status);
        $this->assertSame('draft', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
    }

    public function test_approved_cgpa_scales_and_merged_partial_updates_enforce_bounds(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $payload = array_replace($this->educationPayload(), ['score_type' => 'cgpa', 'score_value' => 3.5, 'score_max' => 4]);
        $id = $this->postJson($url, $payload)->assertCreated()->json('data.id');
        foreach ([
            ['score_max' => 5], ['score_max' => 0], ['score_type' => 'cgpa', 'score_value' => 4.01],
            ['score_type' => 'percentage', 'score_value' => 101], ['score_value' => 2],
            ['qualification_status' => 'pursuing'], ['qualification_status' => 'unknown'],
            ['qualification_status' => 'completed', 'passing_year' => null],
            ['score_type' => 'percentage', 'score_value' => 80, 'score_max' => 10],
        ] as $change) {
            $this->patchJson($url.'/'.$id, $change)->assertUnprocessable();
        }
        $this->patchJson($url.'/'.$id, ['score_type' => 'cgpa', 'score_value' => 8.5, 'score_max' => 10])->assertOk();
        $this->patchJson($url.'/'.$id, ['score_max' => 4])->assertUnprocessable()->assertJsonValidationErrors('score_value');
        $this->patchJson($url.'/'.$id, ['score_type' => 'percentage', 'score_value' => 80])->assertOk()->assertJsonPath('data.score_max', '100.000');
        $this->patchJson($url.'/'.$id, ['score_type' => null, 'score_value' => null])->assertOk()->assertJsonPath('data.score_max', null);
    }

    public function test_pursuing_discontinued_and_professional_evidence_rules(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        foreach (['pursuing', 'discontinued'] as $status) {
            $id = $this->postJson($url, array_replace($this->educationPayload('Synthetic '.$status), [
                'qualification_status' => $status, 'passing_year' => null,
            ]))->assertCreated()->json('data.id');
            $this->postJson($url.'/'.$id.'/validate')->assertOk();
        }
        $id = $this->postJson($url, array_replace($this->educationPayload('Professional Certification: Exam A'), [
            'qualification_status' => 'completed', 'certificate_document_id' => $certificate->id,
        ]))->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$id.'/validate')->assertOk();
        $this->postJson($url, array_replace($this->educationPayload('Professional Certification: Exam B'), [
            'qualification_status' => 'completed', 'certificate_document_id' => $certificate->id,
        ]))->assertCreated();
    }

    public function test_marksheets_reject_foreign_and_wrong_type_documents_and_clear_stale_links(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $marksheet = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_marksheet', $this->file());
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $other = $this->owner();
        $foreign = app(EmployeeDocumentService::class)->upload($other->user, $other, 'education_marksheet', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $id = $this->postJson($url, $this->educationPayload() + [
            'qualification_status' => 'completed', 'marksheet_document_id' => $marksheet->id,
            'certificate_document_id' => $certificate->id,
        ])->assertCreated()->json('data.id');
        foreach ([$foreign->id, $certificate->id] as $invalid) {
            $this->patchJson($url.'/'.$id, ['marksheet_document_id' => $invalid])->assertUnprocessable();
        }
        $this->patchJson($url.'/'.$id, ['specialization' => 'New Branch'])->assertOk()
            ->assertJsonPath('data.marksheet_document_id', null)->assertJsonPath('data.certificate_document_id', null);
        $this->patchJson($url.'/'.$id, ['marksheet_document_id' => $marksheet->id, 'certificate_document_id' => $certificate->id])->assertOk();
        $this->patchJson('/api/v1/employees/'.$employee->id.'/education-records/'.$id, ['institution' => 'Changed College'])->assertOk();
        $record = $employee->educationRecords()->findOrFail($id);
        $this->assertNull($record->marksheet_document_id);
        $this->assertNull($record->certificate_document_id);
    }

    public function test_database_marksheet_ownership_fk_and_linked_record_deletion_guard(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $marksheet = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_marksheet', $this->file());
        $record = $employee->educationRecords()->create($this->educationPayload());
        $this->assertNull($record->fresh()->qualification_status);
        $this->assertNull($record->fresh()->marksheet_document_id);
        $other = $this->owner();
        $foreign = app(EmployeeDocumentService::class)->upload($other->user, $other, 'education_marksheet', $this->file());
        try {
            DB::table('educational_records')->where('id', $record->id)->update(['marksheet_document_id' => $foreign->id]);
            $this->fail('Foreign marksheet FK must fail.');
        } catch (QueryException $e) {
            $this->assertSame(1452, (int) $e->errorInfo[1]);
        }
        DB::table('educational_records')->where('id', $record->id)->update(['marksheet_document_id' => $marksheet->id]);
        $this->authenticate($employee);
        $this->deleteJson('/api/v1/employees/'.$employee->id.'/education-records/'.$record->id)->assertForbidden();
        try {
            $marksheet->delete();
            $this->fail('Referenced marksheet version must remain.');
        } catch (QueryException $e) {
            $this->assertSame(1451, (int) $e->errorInfo[1]);
        }
    }

    public function test_education_validation_requires_status_and_rechecks_evidence_integrity(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $marksheet = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_marksheet', $this->file());
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $this->authenticate($employee);
        $url = '/api/v1/onboarding/education-records';
        $id = $this->postJson($url, $this->educationPayload())->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$id.'/validate')->assertUnprocessable();
        $this->patchJson($url.'/'.$id, [
            'qualification_status' => 'completed', 'marksheet_document_id' => $marksheet->id,
            'certificate_document_id' => $certificate->id,
        ])->assertOk();
        Storage::disk('private')->put($marksheet->storage_key, 'tampered');
        $this->postJson($url.'/'.$id.'/validate')->assertStatus(503);
    }

    public function test_final_submission_cannot_skip_education_evidence_validation(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $this->addCompleteProfileDetails($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $employee->forceFill(['employment_category' => 'fresher'])->save();
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $this->authenticate($employee);
        // Isolate education's authoritative gate; the real content gates have their own regression tests.
        $this->partialMock(EmployeeOnboardingService::class)->shouldReceive('stage')->andReturn('ready_for_review');
        $url = '/api/v1/onboarding/education-records';
        $id = $this->postJson($url, $this->educationPayload('Professional Certification: Submit Gate'))->assertCreated()->json('data.id');
        $this->postJson('/api/v1/onboarding/submit')->assertUnprocessable();
        $this->assertSame('in_progress', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
        $this->patchJson($url.'/'.$id, ['qualification_status' => 'completed', 'certificate_document_id' => $certificate->id])->assertOk();
        $this->postJson('/api/v1/onboarding/submit')->assertOk();
        $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
    }

    public function test_hr_approval_rechecks_education_integrity_and_document_permissions(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $employee->forceFill(['employment_category' => 'fresher'])->save();
        $certificate = app(EmployeeDocumentService::class)->upload($employee->user, $employee, 'education_certificate', $this->file());
        $employee->educationRecords()->create($this->educationPayload('Professional Certification: Review Gate'))
            ->forceFill(['qualification_status' => 'completed', 'certificate_document_id' => $certificate->id])->save();
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'submitted']);
        $hr = $this->owner('HR');
        $service = $this->partialMock(EmployeeOnboardingService::class);
        $service->shouldReceive('stage')->andReturn('ready_for_review');
        $disk = Storage::disk('private');
        $original = $disk->get($certificate->storage_key);
        $disk->put($certificate->storage_key, 'tampered');
        try {
            $service->review($hr->user, $employee->id, 'approved', null);
            $this->fail('Changed evidence must prevent HR approval.');
        } catch (ServiceUnavailableHttpException) {
            $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
        }
        $disk->put($certificate->storage_key, $original);
        $role = $hr->user->roles()->where('name', 'HR')->firstOrFail();
        $role->revokePermissionTo('employees.documents.download.all');
        $this->selectWorkspaceForTest($hr->user, 'HR');
        try {
            $service->review($hr->user, $employee->id, 'approved', null);
            $this->fail('HR review needs explicit document permission.');
        } catch (AuthorizationException) {
            $this->assertSame('submitted', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
        } finally {
            $this->seed(DatabaseSeeder::class);
            $this->selectWorkspaceForTest($hr->user, 'HR');
        }
        $service->review($hr->user, $employee->id, 'approved', null);
        $this->assertSame('approved', DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->value('status'));
    }

    public function test_salary_slips_are_linked_to_confirmed_employer_and_versioned_per_month(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $historyId = $this->createConfirmedLatestEmployer($employee);
        $url = '/api/v1/employees/'.$employee->id.'/documents';

        $this->postJson($url, [
            'document_type' => 'employment_salary_slip', 'employment_history_id' => $historyId,
            'expected_document_id' => null, 'employment_evidence_period' => '2022-12-02', 'file' => $this->file(),
        ])->assertUnprocessable()->assertJsonValidationErrors('employment_evidence_period');
        $this->postJson($url, [
            'document_type' => 'employment_salary_slip', 'employment_history_id' => $historyId,
            'expected_document_id' => null, 'employment_evidence_period' => '2019-12-01', 'file' => $this->file(),
        ])->assertUnprocessable()->assertJsonValidationErrors('employment_evidence_period');

        $first = $this->uploadSalarySlip($employee, $historyId, '2022-12-01', null, 'december-v1')
            ->assertCreated()->assertJsonPath('data.supersedes_document_id', null)->json('data.id');
        $january = $this->uploadSalarySlip($employee, $historyId, '2023-01-01', null, 'january-v1')
            ->assertCreated()->assertJsonPath('data.supersedes_document_id', null)->json('data.id');
        $replacement = $this->uploadSalarySlip($employee, $historyId, '2022-12-01', $first, 'december-v2')
            ->assertCreated()->assertJsonPath('data.supersedes_document_id', $first)->json('data.id');

        $requirements = $this->getJson('/api/v1/onboarding/employment-history/'.$historyId.'/document-requirements')
            ->assertOk()->assertJsonPath('data.requirements.2.requirement_code', 'salary_slips_last_three')
            ->assertJsonPath('data.requirements.2.applicability_status', 'pending_review')
            ->assertJsonPath('data.requirements.2.onboarding_blocking', false)
            ->json('data.requirements.2');
        $this->assertSame([$january, $replacement], array_column($requirements['salary_periods'], 'document_id'));
        $this->assertSame(['2023-01-01', '2022-12-01'], array_column($requirements['salary_periods'], 'employment_evidence_period'));
        $this->assertSame([$january, $replacement], $requirements['uploaded_document_ids']);
    }

    public function test_only_hr_can_review_sensitive_documents_and_approve_an_onboarding_exception(): void
    {
        $this->cleanScanner();
        $employee = $this->experiencedDraft(1);
        $historyId = $this->createConfirmedLatestEmployer($employee);
        $documentId = $this->uploadSalarySlip($employee, $historyId, '2022-12-01', null, 'reviewable-slip')
            ->assertCreated()->json('data.id');
        $dueDate = now('UTC')->addDay()->toDateString();

        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $this->putJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/review', [
            'verification_status' => 'verified', 'decision_reason_code' => 'hr_approved',
        ])->assertOk()->assertJsonPath('data.verification_status', 'verified');
        $this->putJson('/api/v1/employees/'.$employee->id.'/onboarding/employment-history/'.$historyId.'/document-requirements/salary_slips_last_three', [
            'applicability_status' => 'required', 'onboarding_blocking' => true,
            'resolution_status' => 'open', 'due_date' => null,
            'evidence_document_id' => null, 'decision_reason_code' => null,
        ])->assertOk()->assertJsonPath('data.onboarding_blocking', true);

        $this->assertRequirementStillBlocksOnboarding($employee);
        $this->authenticate($employee);
        $this->postJson('/api/v1/onboarding/employment-history/'.$historyId.'/document-requirements/salary_slips_last_three/exception', [
            'reason_code' => 'pending_issuance', 'due_date' => $dueDate,
        ])->assertCreated()->assertJsonPath('data.resolution_status', 'exception_requested');
        // The employee's request alone cannot clear the HR-approved blocker.
        $this->assertRequirementStillBlocksOnboarding($employee);

        $this->authenticate($hr, 'HR');
        $this->putJson('/api/v1/employees/'.$employee->id.'/onboarding/employment-history/'.$historyId.'/document-requirements/salary_slips_last_three', [
            'applicability_status' => 'required', 'onboarding_blocking' => true,
            'resolution_status' => 'pending_issuance', 'due_date' => $dueDate,
            'evidence_document_id' => null, 'decision_reason_code' => 'document_not_issued',
        ])->assertOk()->assertJsonPath('data.resolution_status', 'pending_issuance');
        DB::transaction(fn () => app(EmployeeDocumentService::class)->assertRequirementsReady($employee->fresh()));

        $manager = $this->owner('Manager');
        $this->authenticate($manager, 'Manager');
        $this->putJson('/api/v1/employees/'.$employee->id.'/documents/'.$documentId.'/review', [
            'verification_status' => 'rejected', 'decision_reason_code' => 'illegible',
        ])->assertForbidden();
        $this->putJson('/api/v1/employees/'.$employee->id.'/onboarding/employment-history/'.$historyId.'/document-requirements/salary_slips_last_three', [
            'applicability_status' => 'not_applicable', 'onboarding_blocking' => false,
            'resolution_status' => 'open', 'due_date' => null,
            'evidence_document_id' => null, 'decision_reason_code' => null,
        ])->assertForbidden();

        $this->travelTo(now('UTC')->addDays(2));
        try {
            $this->assertRequirementStillBlocksOnboarding($employee);
        } finally {
            $this->travelBack();
        }
    }

    public function test_policy_versions_are_private_and_new_publication_requires_a_fresh_acceptance(): void
    {
        Storage::fake('private');
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->twice()->andReturnNull();
        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $upload = fn (string $version) => $this->post('/api/v1/onboarding/policies', [
            'policy_type' => 'nda', 'version' => $version, 'title' => 'Synthetic NDA '.$version,
            'mandatory' => true, 'file' => $this->file('synthetic-policy.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% {$version}\n%%EOF\n"),
        ], ['Accept' => 'application/json']);
        $first = $upload('v1')->assertCreated()->json('data.id');
        $this->created['policy_documents'][] = $first;
        $this->postJson('/api/v1/onboarding/policies/'.$first.'/publish')->assertOk()
            ->assertJsonPath('data.status', 'published');

        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $this->authenticate($employee);
        $this->withHeader('Origin', 'http://localhost');
        $list = $this->getJson('/api/v1/onboarding/policies')->assertOk()
            ->assertJsonPath('data.policies.0.id', $first)
            ->assertJsonPath('data.policies.0.accepted', false);
        $this->assertStringNotContainsString('storage_key', $list->getContent());
        $content = $this->get('/api/v1/onboarding/policies/'.$first.'/content')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('%PDF-1.4', $content->streamedContent());
        $this->postJson('/api/v1/onboarding/policies/'.$first.'/read', ['scroll_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.read_completed', true);
        $this->postJson('/api/v1/onboarding/policies/'.$first.'/accept', ['scroll_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.accepted', true);
        $this->postJson('/api/v1/onboarding/policies/'.$first.'/accept', ['scroll_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.accepted', true);
        $this->assertDatabaseHas('employee_policy_acceptances', ['employee_id' => $employee->id, 'policy_document_id' => $first]);
        $this->assertSame('orientation_pending', app(EmployeeOnboardingService::class)->stage($employee->user->fresh()));

        $this->withoutHeader('Origin');
        $this->authenticate($hr, 'HR');
        $second = $upload('v2')->assertCreated()->json('data.id');
        $this->created['policy_documents'][] = $second;
        $this->postJson('/api/v1/onboarding/policies/'.$second.'/publish')->assertOk();
        $this->authenticate($employee);
        $this->getJson('/api/v1/onboarding/policies')->assertOk()
            ->assertJsonPath('data.policies.0.id', $second)
            ->assertJsonPath('data.policies.0.accepted', false);
        $this->get('/api/v1/onboarding/policies/'.$first.'/content')->assertNotFound();
        $this->assertSame('policies_pending', app(EmployeeOnboardingService::class)->stage($employee->user->fresh()));
    }

    public function test_admin_can_publish_private_mp4_policy_and_employees_can_stream_and_acknowledge_it(): void
    {
        Storage::fake('private');
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertPolicyVideoClean')->once()->andReturnNull();
        $admin = $this->owner('Admin');
        $this->authenticate($admin, 'Admin');
        $mp4 = pack('N', 24).'ftypmp42'.pack('N', 0x200).'mp42isom';
        $upload = $this->post('/api/v1/onboarding/policies', [
            'policy_type' => 'company_policy', 'version' => '2026.1', 'title' => 'Company policy video',
            'mandatory' => true, 'file' => $this->file('company-policy.mp4', $mp4),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.media_type', 'mp4')
            ->assertJsonPath('data.status', 'draft');
        $policyId = (int) $upload->json('data.id');
        $this->created['policy_documents'][] = $policyId;

        $library = $this->getJson('/api/v1/onboarding/policies/manage')->assertOk()
            ->assertJsonPath('data.policies.0.media_type', 'mp4')
            ->assertJsonPath('data.policies.0.status', 'draft');
        $this->assertStringNotContainsString('storage_key', $library->getContent());
        $managerVideoContent = $this->get('/api/v1/onboarding/policies/manage/'.$policyId.'/content')->assertOk()
            ->assertHeader('Content-Type', 'video/mp4');
        $this->assertEqualsCanonicalizing(
            ['private', 'no-store', 'max-age=0'],
            array_map('trim', explode(',', (string) $managerVideoContent->headers->get('Cache-Control'))),
        );
        $this->postJson('/api/v1/onboarding/policies/'.$policyId.'/publish')->assertOk()
            ->assertJsonPath('data.status', 'published');

        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $this->authenticate($employee);
        $this->withHeader('Origin', 'http://localhost');
        $this->getJson('/api/v1/onboarding/policies')->assertOk()
            ->assertJsonPath('data.policies.0.media_type', 'mp4')
            ->assertJsonPath('data.policies.0.original_filename', 'company-policy.mp4');
        $this->get('/api/v1/onboarding/policies/'.$policyId.'/content', ['Range' => 'bytes=0-11'])
            ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4');
        $this->postJson('/api/v1/onboarding/policies/'.$policyId.'/read', ['video_completed' => true])
            ->assertOk()->assertJsonPath('data.read_completed', true);
        $this->postJson('/api/v1/onboarding/policies/'.$policyId.'/accept', ['scroll_acknowledged' => true])
            ->assertOk()->assertJsonPath('data.accepted', true);
    }

    public function test_orientation_progress_uses_ordered_idempotent_server_tracked_events(): void
    {
        Storage::fake('private');
        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => 'nda', 'version' => 'test-v1', 'title' => 'Synthetic NDA',
            'storage_key' => 'onboarding/policies/synthetic.pdf', 'sha256' => str_repeat('a', 64),
            'status' => 'published', 'mandatory' => true, 'effective_from_utc' => now('UTC'),
        ]);
        $this->created['policy_documents'][] = $policyId;
        DB::table('employee_policy_acceptances')->insert([
            'employee_id' => $employee->id, 'policy_document_id' => $policyId,
            'scrolled_to_end_at_utc' => now('UTC'), 'accepted_at_utc' => now('UTC'),
        ]);
        $video = pack('N', 24).'ftypmp42synthetic-video';
        Storage::disk('private')->put('orientation/synthetic-v1.mp4', $video);
        config([
            'onboarding.orientation_provider' => 'private_file',
            'onboarding.orientation_version' => 'synthetic-v1', 'onboarding.orientation_duration_seconds' => 10,
            'onboarding.orientation_storage_disk' => 'private', 'onboarding.orientation_storage_key' => 'orientation/synthetic-v1.mp4',
            'onboarding.orientation_sha256' => hash('sha256', $video),
        ]);
        $this->authenticate($employee);
        $this->get('/api/v1/onboarding/orientation/content')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $firstEvent = (string) Str::uuid();
        $first = ['position_seconds' => 0, 'event_id' => $firstEvent, 'sequence' => 1];
        $start = $this->postJson('/api/v1/onboarding/orientation/progress', $first)->assertOk()
            ->assertJsonPath('data.position_seconds', 0)->json('data');
        $sessionId = (string) $start['session_id'];
        $this->postJson('/api/v1/onboarding/orientation/progress', $first)->assertOk()
            ->assertJsonPath('data.session_id', $sessionId)->assertJsonPath('data.next_event_sequence', 2);
        $skip = ['session_id' => $sessionId, 'position_seconds' => 10,
            'event_id' => (string) Str::uuid(), 'sequence' => 2];
        $this->postJson('/api/v1/onboarding/orientation/progress', $skip)->assertUnprocessable();

        $this->travel(2)->seconds();
        $secondEvent = (string) Str::uuid();
        $second = ['session_id' => $sessionId, 'position_seconds' => 2, 'event_id' => $secondEvent, 'sequence' => 2];
        $this->postJson('/api/v1/onboarding/orientation/progress', $second)->assertOk()
            ->assertJsonPath('data.verified_position_seconds', 2);
        $this->postJson('/api/v1/onboarding/orientation/progress', $first)->assertConflict();

        $this->travel(3)->seconds();
        $third = ['session_id' => $sessionId, 'position_seconds' => 5,
            'event_id' => (string) Str::uuid(), 'sequence' => 3];
        $this->postJson('/api/v1/onboarding/orientation/progress', $third)->assertOk();
        $forgedCompletion = ['session_id' => $sessionId, 'position_seconds' => 10,
            'event_id' => (string) Str::uuid(), 'sequence' => 4];
        $this->postJson('/api/v1/onboarding/orientation/progress', $forgedCompletion)->assertUnprocessable();
        $this->travel(5)->seconds();
        $this->postJson('/api/v1/onboarding/orientation/progress', $forgedCompletion)->assertOk()
            ->assertJsonPath('data.completed', true);
        $this->assertSame('ready_for_review', app(EmployeeOnboardingService::class)->stage($employee->user->fresh()));
        $this->assertDatabaseHas('employee_orientation_video_progress', [
            'employee_id' => $employee->id, 'tracking_state' => 'server_tracked', 'watched_seconds' => 10,
        ]);
    }

    public function test_configured_youtube_orientation_uses_the_supplied_video_and_duration(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $policyId = DB::table('policy_documents')->insertGetId([
            'policy_type' => 'employee_handbook', 'version' => 'test-video-v1', 'title' => 'Synthetic handbook',
            'storage_key' => 'onboarding/policies/synthetic-video.pdf', 'sha256' => str_repeat('b', 64),
            'status' => 'published', 'mandatory' => true, 'effective_from_utc' => now('UTC'),
        ]);
        $this->created['policy_documents'][] = $policyId;
        DB::table('employee_policy_acceptances')->insert([
            'employee_id' => $employee->id, 'policy_document_id' => $policyId,
            'scrolled_to_end_at_utc' => now('UTC'), 'accepted_at_utc' => now('UTC'),
        ]);
        config([
            'app.url' => 'https://hr.example.test',
            'onboarding.orientation_provider' => 'youtube',
            'onboarding.orientation_youtube_video_id' => '5F9Ys0z9i0Q',
            'onboarding.orientation_duration_seconds' => 1507,
        ]);
        $this->authenticate($employee);

        $response = $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.player_provider', 'youtube')
            ->assertJsonPath('data.duration_seconds', 1507)
            ->assertJsonPath('data.max_playback_rate', 1.5);
        parse_str((string) parse_url($response->json('data.content_url'), PHP_URL_QUERY), $parameters);
        $this->assertSame('/embed/5F9Ys0z9i0Q', parse_url($response->json('data.content_url'), PHP_URL_PATH));
        $this->assertSame('0', $parameters['controls']);
        $this->assertSame('1', $parameters['disablekb']);
        $this->assertSame('https://hr.example.test', $parameters['origin']);
    }

    public function test_payroll_bank_account_is_encrypted_masked_and_reviewed_with_scoped_hr_access(): void
    {
        $this->cleanScanner();
        $employee = $this->owner();
        $this->draft($employee);
        $this->authenticate($employee);
        $identity = $this->post('/api/v1/employees/'.$employee->id.'/documents', [
            'document_type' => 'masked_aadhaar', 'file' => $this->file('synthetic-masked-id.pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringNotContainsString('aadhaar_number', $identity->getContent());
        $this->post('/api/v1/employees/'.$employee->id.'/documents', [
            'document_type' => 'masked_aadhaar', 'aadhaar_number' => '123412341234',
            'file' => $this->file('synthetic-full-id.pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $proofId = $this->post('/api/v1/employees/'.$employee->id.'/documents', [
            'document_type' => 'bank_account_proof', 'file' => $this->file('synthetic-bank-proof.pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $input = [
            'account_holder_name' => 'Synthetic Employee', 'bank_name' => 'Synthetic Bank',
            'account_number' => '001234567890', 'account_number_confirmation' => '001234567890',
            'ifsc_code' => 'SYNB0000123', 'proof_document_id' => $proofId,
        ];
        $this->putJson('/api/v1/onboarding/payroll-bank-details', array_replace($input, [
            'account_number_confirmation' => '001234567891',
        ]))->assertUnprocessable();
        $saved = $this->putJson('/api/v1/onboarding/payroll-bank-details', $input)->assertOk()
            ->assertJsonPath('data.account_number_masked', '••••7890')
            ->assertJsonPath('data.verification_status', 'pending');
        $this->assertStringNotContainsString('001234567890', $saved->getContent());
        $stored = DB::table('employee_payroll_bank_details')->where('employee_id', $employee->id)->value('account_number');
        $this->assertNotSame('001234567890', $stored);
        $this->getJson('/api/v1/onboarding/payroll-bank-details')->assertOk()
            ->assertJsonPath('data.account_number_masked', '••••7890');

        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $reviewQueue = $this->getJson('/api/v1/onboarding/document-review-queue')->assertOk();
        $this->assertContains((int) $proofId, array_column($reviewQueue->json('data'), 'id'));
        $this->assertStringNotContainsString('storage_key', $reviewQueue->getContent());
        $this->assertStringNotContainsString('original_filename', $reviewQueue->getContent());
        $this->getJson('/api/v1/onboarding/payroll-bank-details')->assertJsonMissingPath('data.account_number_masked');
        $this->putJson('/api/v1/employees/'.$employee->id.'/documents/'.$proofId.'/review', [
            'verification_status' => 'verified', 'decision_reason_code' => 'hr_approved',
        ])->assertOk();
        $bankReview = $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/payroll-bank-details/review')->assertOk()
            ->assertJsonPath('data.account_number', '001234567890');
        $cacheControl = (string) $bankReview->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $audit = DB::table('audit_logs')->where('action', 'onboarding.payroll_bank_details_viewed')
            ->where('entity_type', 'employee')->where('entity_id', $employee->id)->value('after_state');
        $this->assertIsString($audit);
        $this->assertStringNotContainsString('001234567890', $audit);
        $this->putJson('/api/v1/employees/'.$employee->id.'/onboarding/payroll-bank-details/review', [
            'verification_status' => 'verified', 'decision_reason_code' => 'verified_against_proof',
        ])->assertOk()->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonMissingPath('data.account_number');

        $manager = $this->owner('Manager');
        $this->authenticate($manager, 'Manager');
        $this->getJson('/api/v1/onboarding/document-review-queue')->assertForbidden();
        $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/payroll-bank-details/review')->assertForbidden();
        $this->putJson('/api/v1/employees/'.$employee->id.'/onboarding/payroll-bank-details/review', [
            'verification_status' => 'rejected', 'decision_reason_code' => 'proof_mismatch',
        ])->assertForbidden();
    }

    public function test_hr_onboarding_review_queue_is_scoped_and_partial_corrections_reach_the_employee(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);
        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $queue = $this->getJson('/api/v1/onboarding/review-queue')->assertOk()
            ->assertJsonPath('data.0.employee_id', $employee->id)
            ->assertJsonPath('data.0.submission_version', 1);
        $this->assertStringNotContainsString('account_number', $queue->getContent());
        $this->postJson('/api/v1/employees/'.$employee->id.'/onboarding/review', [
            'decision' => 'correction_required', 'notes' => 'Please correct only the current-address PIN code.',
        ])->assertOk();
        $this->assertDatabaseHas('employee_onboarding_records', [
            'employee_id' => $employee->id, 'status' => 'correction_required',
            'review_notes' => 'Please correct only the current-address PIN code.',
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class, 'notifiable_id' => $employee->user_id, 'category' => 'onboarding',
        ]);

        $manager = $this->owner('Manager');
        $this->authenticate($manager, 'Manager');
        $this->getJson('/api/v1/onboarding/review-queue')->assertForbidden();
        $this->postJson('/api/v1/employees/'.$employee->id.'/onboarding/review', [
            'decision' => 'approved',
        ])->assertForbidden();

        $adminCandidate = $this->owner();
        $this->draft($adminCandidate);
        DB::table('employee_onboarding_records')->where('employee_id', $adminCandidate->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);
        $admin = $this->owner('Admin');
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/onboarding/review-queue')->assertOk()
            ->assertJsonPath('data.0.employee_id', $adminCandidate->id);
        $this->getJson('/api/v1/onboarding/document-review-queue')->assertOk();
        $this->getJson('/api/v1/employees/'.$adminCandidate->id.'/onboarding/review-details')->assertOk()
            ->assertJsonPath('data.employee.id', $adminCandidate->id);
        $this->postJson('/api/v1/employees/'.$adminCandidate->id.'/onboarding/review', [
            'decision' => 'correction_required', 'notes' => 'Please correct the current address.',
        ])->assertOk();
        $this->assertDatabaseHas('employee_onboarding_records', [
            'employee_id' => $adminCandidate->id, 'status' => 'correction_required',
            'review_notes' => 'Please correct the current address.',
        ]);

        // Reviewed submissions remain readable to authorized reviewers after the status transition.
        DB::table('employee_onboarding_records')->where('employee_id', $adminCandidate->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);
        $this->partialMock(EmployeeOnboardingService::class)
            ->shouldReceive('stage')->andReturnUsing(fn (User $user): string =>
                $user->id === $admin->user_id ? 'approved' : 'ready_for_review');
        $this->mock(OnboardingEmploymentClassificationService::class)
            ->shouldReceive('validateForReview')->once();
        $this->mock(OnboardingEducationService::class)
            ->shouldReceive('validateForReview')->once();
        $this->partialMock(EmployeeDocumentService::class)
            ->shouldReceive('assertRequirementsReady')->once();
        $approval = $this->postJson('/api/v1/employees/'.$adminCandidate->id.'/onboarding/review', [
            'decision' => 'approved',
        ]);
        $this->assertSame(200, $approval->status(), $approval->getContent());
        $this->getJson('/api/v1/employees/'.$adminCandidate->id.'/onboarding/review-details')->assertOk()
            ->assertJsonPath('data.submission.status', 'approved');
    }

    public function test_onboarding_review_details_are_scoped_and_exclude_salary_and_private_storage_fields(): void
    {
        $employee = $this->owner();
        $this->draft($employee);
        $employee->personalDetails()->create([
            'father_name' => 'Synthetic Guardian', 'mobile_number' => '9876543210',
        ]);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update([
            'status' => 'submitted', 'submitted_at_utc' => now('UTC'),
        ]);

        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertOk()
            ->assertJsonPath('data.employee.id', $employee->id)
            ->assertJsonPath('data.personal_information.father_name', 'Synthetic Guardian')
            ->assertJsonPath('data.submission.version', 1);
        $response = $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertOk();
        $this->assertStringNotContainsString('last_drawn_annual_ctc', $response->getContent());
        $this->assertStringNotContainsString('storage_key', $response->getContent());
        $this->getJson('/api/v1/onboarding/documents')->assertOk()->assertJsonPath('data', []);

        $manager = $this->owner('Manager');
        $this->authenticate($manager, 'Manager');
        $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertForbidden();
        $this->getJson('/api/v1/onboarding/documents')->assertOk()->assertJsonPath('data', []);

        $this->authenticate($employee);
        $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertForbidden();
        $this->getJson('/api/v1/onboarding/documents')->assertOk();

        $admin = $this->owner('Admin');
        $this->authenticate($admin, 'Admin');
        $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertOk()
            ->assertJsonPath('data.employee.id', $employee->id);
    }

    public function test_submission_snapshot_and_private_document_bytes_are_saved_to_database_and_reviewed_as_one_dossier(): void
    {
        Storage::fake('private');
        config(['employee-documents.storage_disk' => 'database']);
        $employee = $this->owner();
        $this->draft($employee);
        $employee->forceFill([
            'pre_onboarding_date' => '2026-11-29', 'employment_started_at' => '2026-12-02', 'employment_type' => 'full_time',
            'employment_category' => 'fresher', 'declared_experience_years' => null,
            'declared_experience_months' => null, 'previous_employer_count' => null,
        ])->save();
        $employee->personalDetails()->create([
            'father_name' => 'Synthetic Parent', 'mother_name' => 'Synthetic Parent Two',
            'date_of_birth' => '1998-04-15', 'gender' => 'female', 'personal_email' => 'personal@example.test',
            'mobile_number' => '9876543210', 'alternate_number' => '9123456780',
        ]);
        $this->cleanScanner();
        $document = $this->upload($employee);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(1, DB::table('employee_document_media_chunks')->where('employee_document_id', $document->id)->count());

        $address = $employee->addresses()->create([
            'address_type' => 'current', 'line_1' => '100 Synthetic Road', 'locality' => 'Central',
            'city' => 'Pune', 'district' => 'Pune', 'state' => 'Maharashtra', 'postal_code' => '411001', 'country_code' => 'IN',
            'effective_from' => '2026-11-29',
        ]);
        $address->forceFill(['proof_document_id' => $document->id, 'verification_status' => 'pending'])->save();
        $employee->addresses()->create([
            'address_type' => 'permanent', 'line_1' => '200 Synthetic Road', 'locality' => 'Central',
            'city' => 'Pune', 'district' => 'Pune', 'state' => 'Maharashtra', 'postal_code' => '411001',
            'country_code' => 'IN', 'effective_from' => '2026-11-29',
        ]);
        $employee->emergencyContacts()->create([
            'contact_name' => 'Synthetic Contact', 'relationship' => 'Sibling', 'phone_number' => '9988776655',
            'alternate_phone_number' => '8877665544', 'is_primary' => true, 'effective_from' => '2026-11-29',
        ]);
        $education = $employee->educationRecords()->create([
            'qualification' => 'BSc', 'course' => 'Computer Science', 'institution' => 'Synthetic University',
            'board_or_university' => 'Synthetic University Board', 'passing_year' => 2020, 'score_type' => 'percentage',
            'score_value' => 82.5, 'certificate_document_id' => $document->id,
        ]);
        $education->forceFill(['qualification_status' => 'completed'])->save();
        $employee->employmentHistory()->create([
            'company_name' => 'Synthetic Employer', 'company_address' => 'Pune', 'joined_on' => '2020-01-01',
            'left_on' => '2022-12-31', 'designation' => 'Intern', 'department' => 'Engineering',
            'reporting_manager_name' => 'Synthetic Manager', 'reporting_manager_email' => 'manager@example.test',
            'reporting_manager_phone' => '9000000000', 'currency' => 'INR',
        ]);

        $this->mock(OnboardingEmploymentClassificationService::class)
            ->shouldReceive('validateForSubmission')->once();
        $this->partialMock(EmployeeOnboardingService::class)
            ->shouldReceive('stage')->andReturnUsing(fn (User $user): string =>
                $user->id === $employee->user_id ? 'ready_for_review' : 'approved');
        app(EmployeeOnboardingService::class)->submit($employee->user);
        $this->assertDatabaseHas('employee_onboarding_submission_history', [
            'employee_id' => $employee->id, 'submission_version' => 1, 'status' => 'submitted',
        ]);

        $hr = $this->owner('HR');
        $this->authenticate($hr, 'HR');
        $details = $this->getJson('/api/v1/employees/'.$employee->id.'/onboarding/review-details')->assertOk()
            ->assertJsonPath('data.employee.department', $employee->designation->department->name)
            ->assertJsonPath('data.personal_information.father_name', 'Synthetic Parent')
            ->assertJsonPath('data.addresses.0.proof_document_id', $document->id)
            ->assertJsonPath('data.emergency_contacts.0.contact_name', 'Synthetic Contact')
            ->assertJsonPath('data.education_records.0.course', 'Computer Science')
            ->assertJsonPath('data.employment_history.0.reporting_manager_email', 'manager@example.test')
            ->assertJsonPath('data.documents.0.can_download', true)
            ->assertJsonPath('data.documents.0.can_review', true)
            ->assertJsonPath('data.submission_history.0.version', 1);
        $this->assertStringNotContainsString('storage_key', $details->getContent());
        $this->assertStringNotContainsString('payload_base64', $details->getContent());

        $download = $this->get('/api/v1/employees/'.$employee->id.'/documents/'.$document->id.'/download');
        $this->assertSame(200, $download->status(), $download->getContent());
        $this->assertStringContainsString('private', $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertSame([], Storage::disk('private')->allFiles());

        $this->postJson('/api/v1/employees/'.$employee->id.'/onboarding/review', [
            'decision' => 'correction_required', 'notes' => 'Please correct the address proof.',
        ])->assertOk();
        $this->assertDatabaseHas('employee_onboarding_submission_history', [
            'employee_id' => $employee->id, 'submission_version' => 1,
            'status' => 'correction_required', 'review_notes' => 'Please correct the address proof.',
        ]);
    }

    public function test_onboarding_submission_notifies_reviewers_without_exposing_profile_details(): void
    {
        $employee = $this->owner();
        $this->addCompleteProfileDetails($employee, '9876543210');
        $this->addCompleteEducationRecord($employee);
        $employee->forceFill(['employment_category' => 'fresher'])->save();
        $this->draft($employee);
        DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->update(['status' => 'in_progress']);
        $hr = $this->owner('HR');
        $admin = $this->owner('Admin');
        $this->authenticate($employee);
        $this->partialMock(EmployeeOnboardingService::class)
            ->shouldReceive('stage')->andReturnUsing(static fn (User $user): string =>
                $user->id === $employee->user_id ? 'ready_for_review' : 'approved');

        $this->postJson('/api/v1/onboarding/submit')->assertOk();

        $this->assertDatabaseHas('employee_onboarding_records', ['employee_id' => $employee->id, 'status' => 'submitted']);
        $notification = DB::table('notifications')->where('notifiable_id', $hr->user_id)
            ->where('category', 'onboarding')->where('reference_type', 'employee')->where('reference_id', $employee->id)->first();
        $this->assertNotNull($notification);
        $payload = json_decode($notification->data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('An employee submitted onboarding for review. Open Onboarding to review the form and documents.', $payload['body']);
        $this->assertSame('employees.provision', $payload['required_permission']);
        $this->assertStringNotContainsString('9876543210', $notification->data);

        $adminReviewNotification = DB::table('notifications')->where('notifiable_id', $admin->user_id)
            ->where('category', 'onboarding')->where('reference_type', 'employee')
            ->where('reference_id', $employee->id)->first();
        $this->assertNotNull($adminReviewNotification);
        $this->assertSame('onboarding.submitted', json_decode($adminReviewNotification->data, true, flags: JSON_THROW_ON_ERROR)['event_key']);

        // Existing submission notices remain visible now that Admin has the review workspace.
        $legacyId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $legacyId, 'type' => 'workflow', 'notifiable_type' => User::class,
            'notifiable_id' => $admin->user_id,
            'data' => json_encode(['title' => 'Onboarding ready for review', 'body' => 'Legacy alert',
                'event_key' => 'onboarding.submitted', 'required_permission' => 'employees.provision'], JSON_THROW_ON_ERROR),
            'category' => 'onboarding', 'reference_type' => 'employee', 'reference_id' => $employee->id,
            'channel' => 'in_app', 'delivery_status' => 'delivered', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $invitationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $invitationId, 'type' => 'workflow', 'notifiable_type' => User::class,
            'notifiable_id' => $admin->user_id,
            'data' => json_encode(['title' => 'Invitation issued', 'body' => 'An invitation was issued.',
                'event_key' => 'invitation.issued'], JSON_THROW_ON_ERROR),
            'category' => 'onboarding', 'reference_type' => 'employee', 'reference_id' => $employee->id,
            'channel' => 'in_app', 'delivery_status' => 'delivered', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->authenticate($admin, 'Admin');
        $notificationResponse = $this->getJson('/api/v1/notifications?per_page=50');
        $this->assertSame(200, $notificationResponse->status(), $notificationResponse->getContent());
        $adminNotifications = $notificationResponse->json('data');
        $adminNotificationIds = array_column($adminNotifications, 'id');
        $this->assertContains($legacyId, $adminNotificationIds);
        $this->assertContains($invitationId, $adminNotificationIds);
        $this->assertSame(3, $this->getJson('/api/v1/notifications/counts')->assertOk()->json('data.unread'));
    }

    private function assertRequirementStillBlocksOnboarding(Employee $employee): void
    {
        try {
            DB::transaction(fn () => app(EmployeeDocumentService::class)->assertRequirementsReady($employee->fresh()));
            $this->fail('A required latest-employer document must block onboarding until evidence or an HR-approved resolution exists.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('employment_documents', $exception->errors());
        }
    }

    private function createConfirmedLatestEmployer(Employee $employee): int
    {
        $id = $this->postJson('/api/v1/onboarding/employment-history', $this->employerPayload('Synthetic Latest Employer', '2020-01-01'))
            ->assertCreated()->json('data.id');
        $experience = $this->getJson('/api/v1/onboarding/employment-history')->assertOk()->json('data.experience');
        $this->putJson('/api/v1/onboarding/employment-history/latest-employer', [
            'record_id' => $id, 'snapshot_hash' => $experience['snapshot_hash'],
        ])->assertOk();

        return (int) $id;
    }

    private function uploadSalarySlip(Employee $employee, int $historyId, string $period, ?int $expectedId, string $marker)
    {
        return $this->postJson('/api/v1/employees/'.$employee->id.'/documents', [
            'document_type' => 'employment_salary_slip', 'employment_history_id' => $historyId,
            'expected_document_id' => $expectedId, 'employment_evidence_period' => $period,
            'file' => $this->file('synthetic-slip.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% {$marker}\n%%EOF\n"),
        ]);
    }

    private function employee(): Employee
    {
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'DEP-'.$suffix, 'name' => 'Synthetic Department '.$suffix]);
        $this->created['departments'][] = $department->id;
        $designation = $department->designations()->create(['code' => 'DSG-'.$suffix, 'name' => 'Synthetic Designation '.$suffix]);
        $this->created['designations'][] = $designation->id;
        $user = User::query()->create(['name' => 'Synthetic Employee', 'email' => $suffix.'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $this->created['users'][] = $user->id;
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'EMP-'.$suffix, 'employment_started_at' => '2019-01-01',
        ])->refresh();
        $this->created['employees'][] = $employee->id;

        return $employee;
    }

    public function test_admin_and_hr_can_edit_policies_upload_orientation_video_and_employee_can_reset_onboarding_password(): void
    {
        Storage::fake('private');
        $this->withCredentials();
        $this->withHeader('Origin', 'http://localhost');
        $this->withHeader('Referer', 'http://localhost/');
        $this->mock(DocumentMalwareScanner::class)->shouldReceive('assertClean')->twice()->andReturnNull();
        $admin = $this->owner('Admin');
        $this->authenticate($admin, 'Admin');

        $policyId = $this->post('/api/v1/onboarding/policies', [
            'policy_type' => 'employee_handbook', 'version' => 'edit-v1', 'title' => 'Initial Handbook',
            'mandatory' => true, 'file' => $this->file('handbook-v1.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% init\n%%EOF\n"),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->created['policy_documents'][] = $policyId;
        $this->postJson('/api/v1/onboarding/policies/'.$policyId.'/publish')->assertOk();

        $this->patchJson('/api/v1/onboarding/policies/'.$policyId, [
            'title' => 'Updated Handbook Title', 'mandatory' => true,
        ])->assertOk()->assertJsonPath('data.title', 'Updated Handbook Title');

        $replacedId = $this->post('/api/v1/onboarding/policies/'.$policyId.'/update', [
            'title' => 'Handbook Rev 2', 'mandatory' => true,
            'file' => $this->file('handbook-v2.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n% rev2\n%%EOF\n"),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.id');
        $this->created['policy_documents'][] = $replacedId;

        $this->getJson('/api/v1/onboarding/policies/manage')->assertOk();

        $videoBytes = pack('N', 24).'ftypmp42admin-uploaded-orientation';
        $videoId = $this->post('/api/v1/onboarding/orientation/manage', [
            'title' => 'HR Policy Walkthrough', 'provider' => 'private_file', 'duration_seconds' => 12, 'max_playback_rate' => 1,
            'file' => UploadedFile::fake()->createWithContent('orientation.mp4', $videoBytes),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->post('/api/v1/onboarding/orientation/manage/'.$videoId.'/update', [
            'title' => 'HR Policy Walkthrough (Edited)',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.title', 'HR Policy Walkthrough (Edited)');

        $employee = $this->owner();
        $this->draft($employee);
        $officeSuffix = bin2hex(random_bytes(6));
        $office = Office::query()->create([
            'code' => 'OFF-'.$officeSuffix,
            'name' => 'Onboarding test office '.$officeSuffix,
            'latitude' => 19.076,
            'longitude' => 72.8777,
            'geofence_radius_meters' => 250,
            'status' => 'active',
        ]);
        $this->created['offices'][] = $office->id;
        $employee->forceFill(['office_id' => $office->id])->save();
        $employee->user->forceFill(['password' => Hash::make('InitialPass!123')])->save();
        $this->app['auth']->forgetGuards();
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->postJson('/login', [
            'email' => $employee->user->email,
            'password' => 'InitialPass!123',
            'location' => [
                'latitude' => 19.076,
                'longitude' => 72.8777,
                'accuracy_meters' => 20,
                'captured_at' => now('UTC')->toIso8601String(),
            ],
        ])->assertOk();
        $this->withCookie(config('session.cookie'), app('session')->driver()->getId())
            ->withHeader('Origin', 'http://localhost')->withCredentials();

        // Non-admin/HR cannot upload orientation video
        $deniedOrientationUpload = $this->post('/api/v1/onboarding/orientation/manage', [
            'title' => 'Blocked', 'provider' => 'private_file', 'duration_seconds' => 5,
            'file' => UploadedFile::fake()->createWithContent('orientation.mp4', $videoBytes),
        ], ['Accept' => 'application/json']);
        $this->assertSame(403, $deniedOrientationUpload->status(), $deniedOrientationUpload->getContent());

        // Onboarding password reset works cleanly
        $this->postJson('/api/v1/onboarding/password', [
            'current_password' => 'InitialPass!123',
            'password' => 'RotatedStrong!1234',
            'password_confirmation' => 'RotatedStrong!1234',
        ])->assertOk();

        // Orientation video persists from DB & serves 206 byte ranges
        $this->get('/api/v1/onboarding/policies/'.$replacedId.'/content')->assertOk();
        $this->postJson('/api/v1/onboarding/policies/'.$replacedId.'/read', ['scroll_acknowledged' => true])->assertOk();
        $this->postJson('/api/v1/onboarding/policies/'.$replacedId.'/accept', ['scroll_acknowledged' => true])->assertOk();

        $this->getJson('/api/v1/onboarding/orientation')->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.duration_seconds', 12)
            ->assertJsonPath('data.max_playback_rate', 1);
        $this->get('/api/v1/onboarding/orientation/content', ['Range' => 'bytes=0-15'])->assertStatus(206);
    }
}
