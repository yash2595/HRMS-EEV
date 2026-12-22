<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Support\HashingGuard;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class BootstrapAdminCommand extends Command
{
    protected $signature = 'eev:bootstrap-admin';

    protected $description = 'Idempotently seed roles and bootstrap an initial Admin account from environment variables.';

    public function handle(): int
    {
        // QA D3 (2026-12-17): fail with the exact fix, not a bare
        // "Argon2 hashing not supported" halfway through bootstrap.
        if (($problem = HashingGuard::problem()) !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $email = strtolower(trim((string) env('EEV_BOOTSTRAP_ADMIN_EMAIL', '')));
        $password = (string) env('EEV_BOOTSTRAP_ADMIN_PASSWORD', '');
        $name = trim((string) env('EEV_BOOTSTRAP_ADMIN_NAME', 'Portal Administrator'));

        $adminRole = Role::query()->where('name', 'Admin')->where('guard_name', 'web')->first();
        if (Role::query()->count() < 5 || $adminRole === null || $adminRole->permissions()->count() < 50) {
            Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        if ($email !== '' && ($existingUser = User::query()->where('email', $email)->first()) !== null) {
            if (! $existingUser->hasRole('Admin')) {
                $existingUser->assignRole(Role::findByName('Admin', 'web'));
            }
            $this->info("Admin user {$email} verified.");

            return self::SUCCESS;
        }

        if ($email === '' || $password === '') {
            $this->info('Roles verified. No EEV_BOOTSTRAP_ADMIN_EMAIL/PASSWORD configured.');

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now('UTC');

        $dept = Department::query()->firstOrCreate(
            ['code' => 'ENG'],
            ['name' => 'Engineering', 'status' => 'active'],
        );

        $desig = Designation::query()->firstOrCreate(
            ['code' => 'ADMIN'],
            ['department_id' => $dept->id, 'name' => 'Portal Administrator', 'status' => 'active'],
        );

        $office = Office::query()->whereIn('code', ['E2V-HQ', 'EEV-HQ'])->first()
            ?? Office::query()->create([
                'code' => 'E2V-HQ',
                'name' => 'E2V Headquarters',
                'address_line_1' => 'C56A/25, C Block, Phase 2, Industrial Area',
                'city' => 'Noida',
                'state' => 'Uttar Pradesh',
                'postal_code' => '201309',
                'country_code' => 'IN',
                'latitude' => 28.614679,
                'longitude' => 77.366101,
                'geofence_radius_meters' => 250,
                'status' => 'active',
            ]);

        $user = User::query()->create([
            'name' => $name !== '' ? $name : 'Portal Administrator',
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        $user->forceFill([
            'account_status' => 'active',
            'email_verified_at' => $now,
            'must_change_password' => false,
            'password_changed_at' => $now,
        ])->save();
        $user->assignRole(Role::findByName('Admin', 'web'));

        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'designation_id' => $desig->id,
            'office_id' => $office->id,
            'employee_number' => 'EEV-001',
            'employment_started_at' => $now->toDateString(),
            'status' => 'active',
        ]);

        DB::table('employee_office_assignments')->insert([
            'employee_id' => $employee->id,
            'office_id' => $office->id,
            'assigned_by_user_id' => $user->id,
            'effective_from_utc' => $now,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('employee_onboarding_records')->insert([
            'employee_id' => $employee->id,
            'created_by_user_id' => $user->id,
            'submission_version' => 1,
            'status' => 'approved',
            'submitted_at_utc' => $now,
            'reviewed_by_user_id' => $user->id,
            'reviewed_at_utc' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Default easy TimePro device so attendance Excel upload works
        // immediately on a fresh deploy (Manager/TL upload panel).
        $device = \App\Models\BiometricDevice::query()->firstOrCreate(
            ['office_id' => $office->id, 'code' => 'EASY-TIMEPRO-001'],
            [
                'registered_by_user_id' => $user->id,
                'name' => 'easy TimePro Attendance',
                'manufacturer' => 'ZKTeco',
                'model' => 'easy TimePro',
                'source_timezone' => 'Asia/Kolkata',
                'status' => 'active',
            ],
        );
        app(\App\Services\Biometrics\BiometricMappingService::class)->autoMapDevice($user, $device);

        $this->info("Bootstrapped Admin user {$email}.");

        return self::SUCCESS;
    }
}
