<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Admin holiday-calendar upload: structured CSV/XLSX import, import
 * preview, status filter, cancel and single create, plus the 403s.
 * Minimal SQLite schema, same pattern as AdminPolicySettingsTest.
 */
class HolidayCalendarImportTest extends TestCase
{
    private const ADMIN_PERMISSIONS = ['hr.configuration.manage', 'hr.manage', 'holidays.manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMinimalSchema();
    }

    public function test_valid_csv_import_imports_rows_and_audits_each(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin@example.test', 'EEV-HOL-01');
        $this->authenticate($admin['user'], 'Admin');
        $officeId = $this->makeOffice('HQ', 'Head Office');

        $csv = "date,name,type,office\n"
            ."2026-01-26,Republic Day,public,\n"
            ."2026-03-03,Holi,optional,HQ\n"
            ."2026-08-15,Independence Day,,\n";

        $response = $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.parsed_count', 3)
            ->assertJsonPath('data.imported_count', 3)
            ->assertJsonPath('data.skipped_count', 0);
        self::assertSame(3, DB::table('holidays')->count());
        self::assertSame(1, DB::table('holidays')->where('holiday_date', '2026-03-03')->where('office_id', $officeId)->count());
        self::assertSame('optional', DB::table('holidays')->where('holiday_date', '2026-03-03')->value('holiday_type'));
        self::assertSame('public', DB::table('holidays')->where('holiday_date', '2026-08-15')->value('holiday_type'));
        self::assertSame(3, DB::table('audit_logs')->where('action', 'hr.holiday.imported')->count());
    }

    public function test_xlsx_import_accepts_native_excel_dates_and_string_dates(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin2@example.test', 'EEV-HOL-02');
        $this->authenticate($admin['user'], 'Admin');

        $file = $this->makeXlsx([
            ['date', 'name', 'type', 'office'],
            [ExcelDate::PHPToExcel(new \DateTimeImmutable('2026-01-26')), 'Republic Day', 'public', ''],
            ['2026-08-15', 'Independence Day', 'public', ''],
        ]);

        $this->postJson('/api/v1/hr/holidays/import', ['file' => $file])
            ->assertCreated()
            ->assertJsonPath('data.parsed_count', 2)
            ->assertJsonPath('data.imported_count', 2);

        self::assertSame(['2026-01-26', '2026-08-15'],
            DB::table('holidays')->orderBy('holiday_date')->pluck('holiday_date')->all());
    }

    public function test_invalid_rows_reject_whole_file_with_per_row_errors_and_zero_written(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin3@example.test', 'EEV-HOL-03');
        $this->authenticate($admin['user'], 'Admin');

        $csv = "date,name,type,office\n"
            ."2026-01-26,Republic Day,public,\n"
            ."26-13-2026,Bad Date,public,\n"
            ."2026-03-03,,public,\n"
            ."2026-08-15,Bad Type,festive,\n"
            ."2026-10-02,Unknown Office,public,NOWHERE\n";

        $response = $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ]);

        $response->assertStatus(422);
        $errors = $response->json('errors');
        self::assertArrayHasKey('rows.3', $errors);
        self::assertArrayHasKey('rows.4', $errors);
        self::assertArrayHasKey('rows.5', $errors);
        self::assertArrayHasKey('rows.6', $errors);
        // Laravel renders validation keys flat ("rows.3"), not nested.
        self::assertStringContainsString('26-13-2026', $errors['rows.3'][0]);
        self::assertSame(0, DB::table('holidays')->count());
        self::assertSame(0, DB::table('audit_logs')->where('action', 'hr.holiday.imported')->count());
    }

    public function test_within_file_duplicate_date_and_scope_rejects_whole_file(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin4@example.test', 'EEV-HOL-04');
        $this->authenticate($admin['user'], 'Admin');

        $csv = "date,name\n2026-01-26,Republic Day\n2026-01-26,Republic Day Again\n";

        $response = $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ]);
        $response->assertStatus(422);
        $errors = $response->json('errors');
        // Laravel renders validation keys flat ("rows.3"), not nested.
        self::assertSame('Duplicate holiday for 2026-01-26 and this office in the file.', $errors['rows.3'][0]);

        self::assertSame(0, DB::table('holidays')->count());
    }

    public function test_reimport_same_file_skips_all_as_duplicates(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin5@example.test', 'EEV-HOL-05');
        $this->authenticate($admin['user'], 'Admin');

        $csv = "date,name,type\n2026-01-26,Republic Day,public\n2026-08-15,Independence Day,public\n";
        $file = fn () => UploadedFile::fake()->createWithContent('holidays.csv', $csv);

        $this->postJson('/api/v1/hr/holidays/import', ['file' => $file()])->assertCreated()
            ->assertJsonPath('data.imported_count', 2);

        $this->postJson('/api/v1/hr/holidays/import', ['file' => $file()])->assertCreated()
            ->assertJsonPath('data.parsed_count', 2)
            ->assertJsonPath('data.imported_count', 0)
            ->assertJsonPath('data.skipped_count', 2);

        self::assertSame(2, DB::table('holidays')->count());
    }

    public function test_same_date_different_office_imports_but_same_scope_dedupes(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin6@example.test', 'EEV-HOL-06');
        $this->authenticate($admin['user'], 'Admin');
        $officeId = $this->makeOffice('HQ', 'Head Office');

        // Same date, global + HQ office: both import (different scopes).
        $csv = "date,name,office\n2026-01-26,Republic Day,\n2026-01-26,Republic Day HQ,HQ\n";
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertCreated()->assertJsonPath('data.imported_count', 2);

        // Same date, same office again — matched by NAME, case-insensitively:
        // skipped, not an error, and nothing new is written.
        $csv2 = "date,name,office\n2026-01-26,Republic Day HQ,head office\n";
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv2),
        ])->assertCreated()
            ->assertJsonPath('data.imported_count', 0)
            ->assertJsonPath('data.skipped_count', 1);

        self::assertSame(2, DB::table('holidays')->count());
        self::assertSame(1, DB::table('holidays')->where('holiday_date', '2026-01-26')->where('office_id', $officeId)->count());
    }

    public function test_top_level_office_and_type_params_are_defaults_for_blank_rows(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin7@example.test', 'EEV-HOL-07');
        $this->authenticate($admin['user'], 'Admin');
        $officeId = $this->makeOffice('BR', 'Branch Office');

        $csv = "date,name\n2026-01-26,Republic Day\n";
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
            'office_id' => $officeId,
            'holiday_type' => 'optional',
        ])->assertCreated()->assertJsonPath('data.imported_count', 1);

        $row = DB::table('holidays')->first();
        self::assertSame($officeId, (int) $row->office_id);
        self::assertSame('optional', $row->holiday_type);
    }

    public function test_preview_reports_ok_duplicate_and_invalid_without_writing(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin8@example.test', 'EEV-HOL-08');
        $this->authenticate($admin['user'], 'Admin');
        DB::table('holidays')->insert([
            'office_id' => null, 'name' => 'Republic Day', 'holiday_date' => '2026-01-26',
            'holiday_type' => 'public', 'status' => 'active', 'created_by_user_id' => $admin['user']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $csv = "date,name,type\n2026-01-26,Republic Day,public\n2026-08-15,Independence Day,public\nbad-date,Broken Row,public\n";

        $response = $this->postJson('/api/v1/hr/holidays/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ]);

        $response->assertOk()
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.valid_count', 1)
            ->assertJsonPath('data.duplicate_count', 1)
            ->assertJsonPath('data.invalid_count', 1)
            ->assertJsonPath('data.rows.0.status', 'duplicate')
            ->assertJsonPath('data.rows.1.status', 'ok')
            ->assertJsonPath('data.rows.2.status', 'invalid');
        self::assertNotEmpty($response->json('data.rows.2.errors'));
        self::assertSame(1, DB::table('holidays')->count());
        self::assertSame(0, DB::table('audit_logs')->count());
    }

    public function test_preview_rejects_non_calendar_files(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin9@example.test', 'EEV-HOL-09');
        $this->authenticate($admin['user'], 'Admin');

        $this->postJson('/api/v1/hr/holidays/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', "2026-01-26 Republic Day\n"),
        ])->assertStatus(422);
    }

    public function test_single_create_cancel_and_status_filter(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin10@example.test', 'EEV-HOL-10');
        $this->authenticate($admin['user'], 'Admin');

        $created = $this->postJson('/api/v1/hr/holidays', [
            'name' => 'Republic Day', 'holiday_date' => '2026-01-26', 'holiday_type' => 'public',
        ])->assertCreated()->json('data');
        self::assertSame('active', $created['status']);

        // A second active holiday stays active so the filter can tell them apart.
        $this->postJson('/api/v1/hr/holidays', [
            'name' => 'Independence Day', 'holiday_date' => '2026-08-15', 'holiday_type' => 'public',
        ])->assertCreated();

        $this->postJson("/api/v1/hr/holidays/{$created['id']}/cancel", [
            'reason' => 'Declared a working day by management.',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $cancelled = $this->getJson('/api/v1/hr/holidays?from=2026-01-01&to=2026-12-31&status=cancelled')
            ->assertOk()->json('data');
        self::assertSame(['2026-01-26'], array_column($cancelled, 'holiday_date'));

        $active = $this->getJson('/api/v1/hr/holidays?from=2026-01-01&to=2026-12-31&status=active')
            ->assertOk()->json('data');
        self::assertSame(['2026-08-15'], array_column($active, 'holiday_date'));

        $all = $this->getJson('/api/v1/hr/holidays?from=2026-01-01&to=2026-12-31')
            ->assertOk()->json('data');
        self::assertCount(2, $all);
    }

    public function test_admin_with_only_hr_configuration_manage_can_preview_and_import(): void
    {
        // Regression (rehearsal 2026-12-13): the real Admin holds
        // hr.configuration.manage (which authorizes list/create/cancel)
        // but NOT hr.manage/holidays.manage, so import + preview 403'd
        // while the rest of holiday management worked. The import must
        // accept the same permission as the rest of the feature.
        $admin = $this->makeUser('Admin', ['hr.configuration.manage'], 'hol-admin-cfg@example.test', 'EEV-HOL-12');
        $this->authenticate($admin['user'], 'Admin');

        $csv = "date,name,type,office\n2026-01-26,Republic Day,public,\n";
        $this->postJson('/api/v1/hr/holidays/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertOk()->assertJsonPath('data.valid_count', 1);
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertCreated()->assertJsonPath('data.imported_count', 1);
        self::assertSame(1, DB::table('holidays')->count());
    }

    public function test_non_admin_gets_403_on_import_preview_and_store(): void
    {
        $employee = $this->makeUser('Employee', ['attendance.history.view-own'], 'hol-emp@example.test', 'EEV-HOL-11');
        $this->authenticate($employee['user'], 'Employee');

        $csv = "date,name\n2026-01-26,Republic Day\n";
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertForbidden();
        $this->postJson('/api/v1/hr/holidays/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertForbidden();
        $this->postJson('/api/v1/hr/holidays', [
            'name' => 'Republic Day', 'holiday_date' => '2026-01-26', 'holiday_type' => 'public',
        ])->assertForbidden();
        self::assertSame(0, DB::table('holidays')->count());
    }

    public function test_cancelled_holiday_is_reactivated_by_reimport_and_single_create(): void
    {
        // Regression: the (scope,date) unique index spans cancelled rows,
        // so a cancelled holiday used to dead-end — import skipped it as a
        // "duplicate" (day stayed a working day) and single create 409'd
        // with "edit or cancel" advice that a cancelled row cannot follow.
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin13@example.test', 'EEV-HOL-13');
        $this->authenticate($admin['user'], 'Admin');
        DB::table('holidays')->insert([
            'office_id' => null, 'name' => 'Old Name', 'holiday_date' => '2026-01-26',
            'holiday_type' => 'company', 'status' => 'cancelled', 'created_by_user_id' => $admin['user']->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $csv = "date,name,type\n2026-01-26,Republic Day,public\n";
        // Preview must say ok (will reactivate), not duplicate.
        $this->postJson('/api/v1/hr/holidays/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertOk()->assertJsonPath('data.valid_count', 1)->assertJsonPath('data.duplicate_count', 0);

        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', $csv),
        ])->assertCreated()->assertJsonPath('data.imported_count', 1)->assertJsonPath('data.skipped_count', 0);
        self::assertSame(1, DB::table('holidays')->count());
        $row = DB::table('holidays')->first();
        self::assertSame('active', $row->status);
        self::assertSame('Republic Day', $row->name);
        self::assertSame('public', $row->holiday_type);

        // Cancel again, then single-create the same date: reactivates, no 409.
        $this->postJson("/api/v1/hr/holidays/{$row->id}/cancel", ['reason' => 'Working day declared again.'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson('/api/v1/hr/holidays', [
            'name' => 'Republic Day', 'holiday_date' => '2026-01-26', 'holiday_type' => 'public',
        ])->assertCreated()->assertJsonPath('data.status', 'active');
        self::assertSame(1, DB::table('holidays')->count());
        self::assertSame('active', DB::table('holidays')->value('status'));
    }

    public function test_header_only_and_missing_column_files_reject_with_zero_written(): void
    {
        $admin = $this->makeUser('Admin', self::ADMIN_PERMISSIONS, 'hol-admin14@example.test', 'EEV-HOL-14');
        $this->authenticate($admin['user'], 'Admin');

        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', "date,name,type,office\n"),
        ])->assertStatus(422);
        $this->postJson('/api/v1/hr/holidays/import', [
            'file' => UploadedFile::fake()->createWithContent('holidays.csv', "day,title\n2026-01-26,Republic Day\n"),
        ])->assertStatus(422);
        self::assertSame(0, DB::table('holidays')->count());
    }

    private function makeUser(string $roleName, array $permissions, string $email, string $employeeNumber): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissions as $permissionName) {
            $permission = Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => $email,
            'account_status' => 'active',
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);
        $employeeId = (int) DB::table('employees')->insertGetId([
            'user_id' => $user->id,
            'employee_number' => $employeeNumber,
            'status' => 'active',
            'designation_id' => null,
        ]);
        DB::table('employee_onboarding_records')->insert(['employee_id' => $employeeId, 'status' => 'approved']);

        return ['user' => $user, 'employee_id' => $employeeId];
    }

    private function authenticate(User $user, string $roleName): void
    {
        Auth::forgetGuards();
        $this->selectWorkspaceForTest($user, $roleName);
        Sanctum::actingAs($user->fresh(), [], 'web');
    }

    private function makeOffice(string $code, string $name, string $status = 'active'): int
    {
        return (int) DB::table('offices')->insertGetId([
            'code' => $code, 'name' => $name, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param list<list<mixed>> $rows */
    private function makeXlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $colIndex => $value) {
                $sheet->setCellValue([$colIndex + 1, $rowIndex + 1], $value);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'hol').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile(
            $path, 'holidays.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null, true,
        );
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('account_status')->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->rememberToken();
            $table->boolean('initial_setup_required')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('designation_id')->nullable();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('employee_number')->unique();
            $table->string('status')->default('active');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('employment_ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employee_onboarding_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        Schema::create('system_access_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->string('session_fingerprint')->nullable();
            $table->string('web_session_id')->nullable();
            $table->timestamp('logged_in_at_utc')->nullable();
            $table->timestamp('logged_out_at_utc')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('status')->default('active');
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('holidays', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('name', 160);
            $table->date('holiday_date');
            $table->string('holiday_type')->default('company');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role')->nullable();
            $table->string('action');
            $table->string('entity_type')->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('before_state')->nullable();
            $table->text('after_state')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('occurred_at_utc')->nullable();
            $table->timestamps();
        });
    }
}
