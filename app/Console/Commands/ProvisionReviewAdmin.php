<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\AuthenticationSecurityAudit;
use App\Services\Employees\InitialOrganizationSetupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use Spatie\Permission\Models\Role;

class ProvisionReviewAdmin extends Command
{
    protected $signature = 'review:provision-initial-admin {--replace-existing : Soft-archive the untouched bootstrap identity before creating its authorized replacement}';

    protected $description = 'Create the one-time Admin identity in the isolated local review database.';

    public function handle(): int
    {
        if (! app()->environment('local') || ! config('app.review_initial_admin_setup')
            || config('database.default') !== 'mysql'
            || config('database.connections.mysql.host') !== '127.0.0.1'
            || (string) config('database.connections.mysql.port') !== '13319'
            || config('database.connections.mysql.database') !== 'eev_workforce_review'
            || config('database.connections.mysql.username') !== 'eev_review_app') {
            $this->error('Refusing to provision outside the isolated local review environment.');

            return self::FAILURE;
        }

        $password = getenv('EEV_REVIEW_ADMIN_PASSWORD');
        $email = strtolower(trim((string) (getenv('EEV_REVIEW_ADMIN_EMAIL') ?: 'review-admin@eev.test')));
        $name = trim((string) (getenv('EEV_REVIEW_ADMIN_NAME') ?: 'Review Administrator'));
        $replaceExisting = (bool) $this->option('replace-existing');
        if (! is_string($password) || strlen($password) < 32
            || (! $replaceExisting && ! str_ends_with($email, '@eev.test'))
            || ($replaceExisting && $email === 'review-admin@eev.test')
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false || $name === '') {
            $this->error('A strong process-local password and a valid review identity are required.');

            return self::FAILURE;
        }

        try {
            $this->assertReviewConnection();
        } catch (\Throwable $exception) {
            $message = $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : 'Review connection preflight failed at '.class_basename($exception).'.';
            $this->error($message);

            return self::FAILURE;
        }

        if (! $replaceExisting && (User::withTrashed()->exists() || Employee::query()->exists())) {
            $this->error('The review database already contains account records; no records were changed.');

            return self::FAILURE;
        }

        try {
            $user = DB::transaction(function () use ($email, $name, $password, $replaceExisting): User {
                $priorUser = null;
                $priorEmployee = null;
                if ($replaceExisting) {
                    $priorUser = User::withTrashed()->where('email', 'review-admin@eev.test')->lockForUpdate()->first();
                    $priorEmployee = $priorUser === null
                        ? null
                        : Employee::query()->where('user_id', $priorUser->getKey())->lockForUpdate()->first();
                    $activeAdminCount = DB::table('model_has_roles as assignments')
                        ->join('roles', 'roles.id', '=', 'assignments.role_id')
                        ->join('users', 'users.id', '=', 'assignments.model_id')
                        ->where('assignments.model_type', User::class)->where('roles.name', 'Admin')
                        ->where('users.account_status', 'active')->whereNull('users.deleted_at')->count();

                    if ($priorUser === null || $priorEmployee === null || $priorUser->trashed()
                        || $priorUser->account_status !== 'active' || ! $priorUser->hasRole('Admin')
                        || $priorEmployee->employee_number !== 'REV-ADMIN-0001'
                        || $priorEmployee->status !== 'active' || $priorEmployee->archived_at !== null
                        || $priorEmployee->office_id !== null
                        || DB::table('employee_office_assignments')->where('employee_id', $priorEmployee->getKey())->exists()
                        || User::withTrashed()->count() !== 1 || Employee::query()->count() !== 1
                        || $activeAdminCount !== 1
                        || User::withTrashed()->where('email', $email)->exists()) {
                        throw new \RuntimeException('The bootstrap identity is not eligible for safe replacement.');
                    }
                } elseif (User::withTrashed()->exists() || Employee::query()->exists()) {
                    throw new \RuntimeException('The review database already contains account records.');
                }

                $role = Role::query()->where('name', 'Admin')->where('guard_name', 'web')->firstOrFail();
                $department = Department::query()->firstOrCreate(
                    ['code' => 'REVIEW-ADMIN'],
                    ['name' => 'Administration', 'status' => 'active'],
                );
                $designation = Designation::query()->firstOrCreate(
                    ['code' => 'REVIEW-SYSADMIN'],
                    ['department_id' => $department->getKey(), 'name' => 'Portal Administrator', 'status' => 'active'],
                );

                $now = now('UTC');
                if ($priorUser !== null && $priorEmployee !== null) {
                    app(AuthenticationSecurityAudit::class)->record(
                        $priorUser,
                        'auth.initial_admin_replaced',
                        'Untouched review bootstrap identity soft-archived for its authorized replacement.',
                    );
                    $priorUser->tokens()->delete();
                    DB::table('sessions')->where('user_id', $priorUser->getKey())->delete();
                    $priorEmployee->forceFill(['status' => 'archived', 'archived_at' => $now])->save();
                    $priorUser->forceFill(['account_status' => 'disabled', 'email_verified_at' => null])->save();
                    $priorUser->syncRoles([]);
                    $priorUser->delete();
                }

                $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => $password]);
                $user->forceFill([
                    'account_status' => 'active',
                    'email_verified_at' => $now,
                    'must_change_password' => false,
                    'password_changed_at' => $now,
                ])->save();
                $employee = Employee::query()->create([
                    'user_id' => $user->getKey(),
                    'designation_id' => $designation->getKey(),
                    'office_id' => null,
                    'employee_number' => $replaceExisting ? 'REV-ADMIN-0002' : 'REV-ADMIN-0001',
                    'employment_started_at' => $now->toDateString(),
                ]);
                $user->assignRole($role);
                if (! $user->canCompleteAuthentication()
                    || ! app(InitialOrganizationSetupService::class)->mayStart($user)
                    || $user->getRoleNames()->count() !== 1) {
                    throw new \RuntimeException('The replacement Admin is not eligible for restricted organization setup.');
                }
                app(AuthenticationSecurityAudit::class)->record($user, 'auth.initial_admin_provisioned', (string) $employee->getKey());

                return $user;
            }, 3);
        } catch (\Throwable) {
            $this->error('Initial Admin provisioning failed safely; no credential values were written to output.');

            return self::FAILURE;
        } finally {
            unset($password);
        }

        $this->info('Initial Admin provisioned in the isolated review database.');
        $this->line('Login identity: '.$user->email);

        return self::SUCCESS;
    }

    private function assertReviewConnection(): void
    {
        $connection = DB::connection('mysql');
        $options = config('database.connections.mysql.options', []);
        $caAttribute = defined('PDO::MYSQL_ATTR_SSL_CA') ? PDO::MYSQL_ATTR_SSL_CA : null;
        $verifyAttribute = defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')
            ? PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT : null;
        if ($caAttribute === null || $verifyAttribute === null
            || ! is_file((string) ($options[$caAttribute] ?? ''))
            || ($options[$verifyAttribute] ?? false) !== true) {
            throw new \RuntimeException('Verified TLS configuration is required.');
        }

        $identity = $connection->selectOne(
            'SELECT DATABASE() AS schema_name, @@port AS port, @@version AS server_version, @@server_uuid AS server_uuid, @@require_secure_transport AS secure_transport, CURRENT_USER() AS account_name',
        );
        $cipher = $connection->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        if ($identity === null || $identity->schema_name !== 'eev_workforce_review'
            || (int) $identity->port !== 13319 || ! str_starts_with((string) $identity->server_version, '8.4.13')
            || $identity->server_uuid !== 'e7e9bab3-f05f-11f1-b8f1-38d57a7970e8'
            || (int) $identity->secure_transport !== 1
            || ! str_starts_with((string) $identity->account_name, 'eev_review_app@')
            || ! is_object($cipher) || trim((string) $cipher->Value) === '') {
            throw new \RuntimeException('The connected MySQL server is not the designated review instance.');
        }

        $migrationCount = (int) $connection->table('migrations')->count();
        $tableCount = (int) $connection->selectOne(
            "SELECT COUNT(*) AS aggregate FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
        )->aggregate;
        if ($migrationCount !== 68 || $tableCount !== 135) {
            throw new \RuntimeException('The expected migrated review schema was not found.');
        }

        foreach ($connection->select('SHOW GRANTS') as $grantRow) {
            $grant = (string) array_values((array) $grantRow)[0];
            if (preg_match('/^GRANT\s+USAGE\s+ON\s+\*\.\*/i', $grant) === 1) {
                continue;
            }
            if (preg_match('/^GRANT\s+(?:SELECT|INSERT|UPDATE|DELETE)(?:\s*,\s*(?:SELECT|INSERT|UPDATE|DELETE))*\s+ON\s+/i', $grant) !== 1
                || stripos($grant, 'eev_workforce_review') === false) {
                throw new \RuntimeException('The review app account must have only schema-scoped DML privileges.');
            }
        }
    }
}
