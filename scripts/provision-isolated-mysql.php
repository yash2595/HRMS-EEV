<?php

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$expectedCa = realpath((getenv('LOCALAPPDATA') ?: '').DIRECTORY_SEPARATOR.'EEV-Workforce-MySQL-8.4.13.1'.DIRECTORY_SEPARATOR.'tls'.DIRECTORY_SEPARATOR.'ca.pem');

if (
    is_file(dirname(__DIR__).'/bootstrap/cache/config.php')
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || getenv('DB_DATABASE') !== ':memory:'
    || (getenv('DB_URL') !== false && getenv('DB_URL') !== '')
    || getenv('ORG_TEST_DB_HOST') !== '127.0.0.1'
    || getenv('ORG_TEST_DB_PORT') !== '13318'
    || getenv('ORG_TEST_DB_DATABASE') !== 'eev_workforce_test'
    || $expectedCa === false
    || realpath(getenv('ORG_TEST_DB_SSL_CA') ?: '') !== $expectedCa
    || ! getenv('EEV_TEST_ADMIN_PASSWORD')
) {
    throw new RuntimeException('Provisioning is restricted to the dedicated isolated local test instance.');
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config(['database.connections.isolated_bootstrap' => [
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'port' => '13318',
    'database' => 'eev_workforce_test',
    'username' => 'eev_test_admin',
    'password' => getenv('EEV_TEST_ADMIN_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
    'timezone' => '+00:00',
    'options' => [PDO::MYSQL_ATTR_SSL_CA => $expectedCa, PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true],
]]);

$connection = DB::connection('isolated_bootstrap');
$identity = $connection->selectOne('SELECT VERSION() version, DATABASE() schema_name, CURRENT_USER() account_name');

if (
    $identity->version !== '8.4.13'
    || $identity->schema_name !== 'eev_workforce_test'
    || $identity->account_name !== 'eev_test_admin@127.0.0.1'
) {
    throw new RuntimeException('The isolated MySQL server identity did not match the test contract.');
}

$cipher = $connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
if (empty($cipher->Value)) {
    throw new RuntimeException('The isolated bootstrap connection must use verified TLS.');
}

$migrationDirectory = dirname(__DIR__).'/database/migrations';
$roleDependentMigration = '2026_12_10_130000_sync_team_leader_rbac_workspaces.php';
$bootstrapMigrations = sys_get_temp_dir().DIRECTORY_SEPARATOR.'eev-migrations-'.bin2hex(random_bytes(8));

if (! mkdir($bootstrapMigrations, 0700)) {
    throw new RuntimeException('Could not prepare the isolated migration bootstrap directory.');
}

try {
    foreach (glob($migrationDirectory.'/*.php') ?: [] as $migrationFile) {
        if (strcmp(basename($migrationFile), $roleDependentMigration) >= 0) {
            continue;
        }

        if (! copy($migrationFile, $bootstrapMigrations.DIRECTORY_SEPARATOR.basename($migrationFile))) {
            throw new RuntimeException('Could not prepare the isolated migration bootstrap files.');
        }
    }

    $bootstrapExitCode = Artisan::call('migrate', [
        '--database' => 'isolated_bootstrap',
        '--path' => [$bootstrapMigrations],
        '--realpath' => true,
        '--force' => true,
    ]);
    if ($bootstrapExitCode !== 0) {
        throw new RuntimeException('Isolated prerequisite migrations did not complete.');
    }

    // The production migrations intentionally expect the standard RBAC roles
    // to exist first. Seed only those baseline roles before the role-dependent
    // migrations; the full DatabaseSeeder is not needed to bootstrap schema.
    $now = now('UTC');
    $connection->table('roles')->insertOrIgnore(array_map(static fn (string $name): array => [
        'name' => $name,
        'guard_name' => 'web',
        'created_at' => $now,
        'updated_at' => $now,
    ], ['Employee', 'Team Leader', 'Manager', 'HR', 'Admin']));
} finally {
    foreach (glob($bootstrapMigrations.DIRECTORY_SEPARATOR.'*') ?: [] as $migrationFile) {
        if (is_file($migrationFile)) {
            unlink($migrationFile);
        }
    }
    rmdir($bootstrapMigrations);
}

$exitCode = Artisan::call('migrate', ['--database' => 'isolated_bootstrap', '--force' => true]);
if ($exitCode !== 0) {
    throw new RuntimeException('Isolated migrations did not complete.');
}

if (getenv('EEV_TEST_EMPLOYMENT_MIGRATION_ROUNDTRIP') === '1') {
    // This bootstrap connection has already passed the dedicated loopback/TLS
    // identity guard. Test processes still receive only the restricted DML user.
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('isolated_bootstrap');
    try {
        $latestEmployerDocumentMigration = require dirname(__DIR__).'/database/migrations/2026_12_03_173954_add_latest_employer_document_requirements.php';
        $latestEmployerDocumentMigration->down();
        // Reverse dependent document FKs before exercising the older migration.
        $documentMigration = require dirname(__DIR__).'/database/migrations/2026_12_03_163103_add_employer_document_version_links.php';
        $documentMigration->down();
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_03_154744_add_employment_experience_confirmation_fields.php';
        $migration->down();
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'MIG-'.$suffix, 'name' => 'Synthetic migration fixture']);
        $designation = $department->designations()->create(['code' => 'MIG-'.$suffix, 'name' => 'Synthetic migration fixture']);
        $user = User::query()->create([
            'name' => 'Synthetic migration fixture', 'email' => $suffix.'@example.test',
            'password' => bin2hex(random_bytes(16)),
        ]);
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'MIG-'.$suffix, 'employment_started_at' => '2019-01-01',
        ]);
        $historyId = DB::table('employment_history')->insertGetId([
            'employee_id' => $employee->id, 'company_name' => 'Preserved synthetic employer', 'joined_on' => '2020-01-01',
        ]);
        $onboardingId = DB::table('employee_onboarding_records')->insertGetId([
            'employee_id' => $employee->id, 'created_by_user_id' => $user->id, 'status' => 'draft',
        ]);
        $migration->up();
        if (DB::table('employment_history')->where('id', $historyId)->value('experience_kind') !== null
            || DB::table('employee_onboarding_records')->where('id', $onboardingId)->value('employment_history_confirmed_hash') !== null) {
            throw new RuntimeException('Additive employment migration changed a historical classification/confirmation.');
        }
        DB::table('employment_history')->where('id', $historyId)->update(['experience_kind' => 'professional']);
        DB::table('employee_onboarding_records')->where('id', $onboardingId)->update([
            'latest_employment_history_id' => $historyId, 'employment_history_confirmed_hash' => str_repeat('a', 64),
        ]);
        // The fixture is expendable and never leaves this isolated test schema.
        $migration->down();
        $migration->up();
        $history = DB::table('employment_history')->where('id', $historyId)->first();
        if ($history === null || $history->company_name !== 'Preserved synthetic employer'
            || $history->experience_kind !== null
            || DB::table('employee_onboarding_records')->where('id', $onboardingId)->value('latest_employment_history_id') !== null) {
            throw new RuntimeException('Employment migration rollback/re-apply did not preserve the existing rows.');
        }
        $documentMigration->up();
        $latestEmployerDocumentMigration->up();
        DB::table('employee_onboarding_records')->where('id', $onboardingId)->delete();
        DB::table('employment_history')->where('id', $historyId)->delete();
        $employee->delete();
        $user->forceDelete();
        $designation->delete();
        $department->delete();
        echo 'Employment migration down/up/down/up: synthetic history preserved; new fields nullable.'.PHP_EOL;
    } finally {
        DB::setDefaultConnection($previousConnection);
    }
}

if (getenv('EEV_TEST_DOCUMENT_MIGRATION_ROUNDTRIP') === '1') {
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('isolated_bootstrap');
    try {
        $latestEmployerDocumentMigration = require dirname(__DIR__).'/database/migrations/2026_12_03_173954_add_latest_employer_document_requirements.php';
        $latestEmployerDocumentMigration->down();
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_03_163103_add_employer_document_version_links.php';
        $migration->down();
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'DOC-'.$suffix, 'name' => 'Synthetic document migration']);
        $designation = $department->designations()->create(['code' => 'DOC-'.$suffix, 'name' => 'Synthetic document migration']);
        $user = User::query()->create(['name' => 'Synthetic document migration', 'email' => $suffix.'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'DOC-'.$suffix, 'employment_started_at' => '2019-01-01',
        ]);
        $historyId = DB::table('employment_history')->insertGetId([
            'employee_id' => $employee->id, 'company_name' => 'Preserved document employer', 'joined_on' => '2020-01-01',
        ]);
        $attributes = [
            'employee_id' => $employee->id, 'document_type' => 'employment_proof', 'storage_key' => 'synthetic-migration-fixture',
            'original_filename' => 'document.pdf', 'size_bytes' => 1, 'uploaded_at_utc' => now('UTC'),
        ];
        $firstId = DB::table('employee_documents')->insertGetId($attributes);
        $migration->up();
        $legacy = DB::table('employee_documents')->where('id', $firstId)->first();
        if ($legacy->employment_history_id !== null || $legacy->supersedes_document_id !== null) {
            throw new RuntimeException('The employer-document migration must leave legacy links unassigned.');
        }
        DB::table('employee_documents')->where('id', $firstId)->update(['employment_history_id' => $historyId]);
        $secondId = DB::table('employee_documents')->insertGetId($attributes + [
            'employment_history_id' => $historyId, 'supersedes_document_id' => $firstId,
        ]);
        $migration->down();
        $migration->up();
        foreach ([$firstId, $secondId] as $documentId) {
            $document = DB::table('employee_documents')->where('id', $documentId)->first();
            if ($document === null || $document->employment_history_id !== null
                || $document->supersedes_document_id !== null || $document->storage_key !== $attributes['storage_key']) {
                throw new RuntimeException('Document migration down/up must preserve synthetic document rows and storage metadata.');
            }
        }
        DB::table('employee_documents')->whereIn('id', [$firstId, $secondId])->delete();
        $latestEmployerDocumentMigration->up();
        DB::table('employment_history')->where('id', $historyId)->delete();
        $employee->delete();
        $user->forceDelete();
        $designation->delete();
        $department->delete();
        echo 'Employer-document migration down/up/down/up: legacy rows and storage metadata preserved.'.PHP_EOL;
    } finally {
        DB::setDefaultConnection($previousConnection);
    }
}

if (getenv('EEV_TEST_K03_06C_MIGRATION_ROUNDTRIP') === '1') {
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('isolated_bootstrap');
    try {
        $migration = require dirname(__DIR__).'/database/migrations/2026_12_03_173954_add_latest_employer_document_requirements.php';
        $migration->down();
        $suffix = bin2hex(random_bytes(6));
        $department = Department::query()->create(['code' => 'K03C-'.$suffix, 'name' => 'Synthetic K03.06C migration']);
        $designation = $department->designations()->create(['code' => 'K03C-'.$suffix, 'name' => 'Synthetic K03.06C migration']);
        $user = User::query()->create(['name' => 'Synthetic K03.06C migration', 'email' => $suffix.'@example.test', 'password' => bin2hex(random_bytes(16))]);
        $employee = Employee::query()->create([
            'user_id' => $user->id, 'designation_id' => $designation->id,
            'employee_number' => 'K03C-'.$suffix, 'employment_started_at' => '2019-01-01',
        ]);
        $historyId = DB::table('employment_history')->insertGetId([
            'employee_id' => $employee->id, 'company_name' => 'Synthetic K03.06C employer', 'joined_on' => '2020-01-01',
        ]);
        $legacyId = DB::table('employee_documents')->insertGetId([
            'employee_id' => $employee->id, 'document_type' => 'employment_proof', 'storage_disk' => 'private',
            'storage_key' => 'synthetic-k03c-legacy', 'original_filename' => 'document.pdf',
            'size_bytes' => 1, 'uploaded_at_utc' => now('UTC'),
        ]);
        $migration->up();
        if (DB::table('employee_documents')->where('id', $legacyId)->value('employment_evidence_period') !== null) {
            throw new RuntimeException('K03.06C must leave legacy evidence periods unassigned.');
        }
        $baseSlip = [
            'employee_id' => $employee->id, 'document_type' => 'employment_salary_slip', 'storage_disk' => 'private',
            'original_filename' => 'document.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1,
            'sha256' => hash('sha256', 'synthetic salary document'), 'verification_status' => 'pending',
            'uploaded_at_utc' => now('UTC'), 'employment_history_id' => $historyId,
        ];
        $firstSlipId = DB::table('employee_documents')->insertGetId($baseSlip + [
            'storage_key' => 'employees/'.$employee->id.'/'.Str::uuid().'.pdf', 'employment_evidence_period' => '2022-12-01',
        ]);
        $secondSlipId = DB::table('employee_documents')->insertGetId($baseSlip + [
            'storage_key' => 'employees/'.$employee->id.'/'.Str::uuid().'.pdf', 'employment_evidence_period' => '2022-12-01',
            'supersedes_document_id' => $firstSlipId,
        ]);
        try {
            DB::table('employee_documents')->insert($baseSlip + [
                'storage_key' => 'employees/'.$employee->id.'/'.Str::uuid().'.pdf', 'employment_evidence_period' => '2023-01-01',
                'supersedes_document_id' => $secondSlipId,
            ]);
            throw new RuntimeException('A salary-slip version must not point across pay months.');
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1452) {
                throw $exception;
            }
        }
        DB::table('employee_employment_document_requirements')->insert([
            'employee_id' => $employee->id, 'employment_history_id' => $historyId,
            'requirement_code' => 'final_regular_salary_slip', 'applicability_status' => 'required',
            'onboarding_blocking' => true, 'resolution_status' => 'open', 'evidence_document_id' => $secondSlipId,
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $rollbackRefused = false;
        try {
            $migration->down();
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'Export and reconcile K03.06C evidence before rolling back this migration.') {
                throw $exception;
            }
            $rollbackRefused = true;
        }
        if (! $rollbackRefused) {
            throw new RuntimeException('K03.06C rollback must refuse to discard requirement or period data.');
        }
        DB::table('employee_employment_document_requirements')->where('employee_id', $employee->id)->delete();
        DB::table('employee_documents')->where('id', $secondSlipId)->delete();
        DB::table('employee_documents')->where('id', $firstSlipId)->delete();
        $migration->down();
        if (DB::table('employee_documents')->where('id', $legacyId)->value('storage_key') !== 'synthetic-k03c-legacy') {
            throw new RuntimeException('K03.06C rollback must preserve existing document rows and storage metadata.');
        }
        $migration->up();
        if (DB::table('employee_documents')->where('id', $legacyId)->value('employment_evidence_period') !== null) {
            throw new RuntimeException('K03.06C re-apply must preserve legacy rows without inventing a salary month.');
        }
        DB::table('employee_documents')->where('id', $legacyId)->delete();
        DB::table('employment_history')->where('id', $historyId)->delete();
        $employee->delete();
        $user->forceDelete();
        $designation->delete();
        $department->delete();
        echo 'K03.06C migration down/up/down/up: salary periods, same-month versions and rollback guards verified.'.PHP_EOL;
    } finally {
        DB::setDefaultConnection($previousConnection);
    }
}

echo 'MySQL '.$identity->version.': isolated schema migrated over verified TLS.'.PHP_EOL;
