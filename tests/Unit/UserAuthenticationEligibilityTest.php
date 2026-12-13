<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class UserAuthenticationEligibilityTest extends TestCase
{
    public function test_active_employee_account_can_authenticate(): void
    {
        $user = $this->user();
        $user->setRelation('employee', $this->employee());

        $this->assertTrue($user->canAuthenticate());
    }

    public function test_non_active_account_states_cannot_authenticate(): void
    {
        foreach (['pending', 'suspended', 'disabled'] as $status) {
            $user = $this->user(['account_status' => $status]);
            $user->setRelation('employee', $this->employee());

            $this->assertFalse($user->canAuthenticate(), "{$status} accounts must be denied.");
        }
    }

    public function test_password_change_and_expired_temporary_password_restrict_authentication(): void
    {
        $user = $this->user(['must_change_password' => true]);
        $user->setRelation('employee', $this->employee());
        $this->assertFalse($user->canAuthenticate());

        $expiredPasswordUser = $this->user([
            'temporary_password_expires_at' => CarbonImmutable::now('UTC')->subMinute(),
        ]);
        $expiredPasswordUser->setRelation('employee', $this->employee());
        $this->assertFalse($expiredPasswordUser->canAuthenticate());
    }

    public function test_unverified_accounts_are_denied_but_mfa_accounts_enter_the_challenge_pipeline(): void
    {
        $unverifiedUser = $this->user(['email_verified_at' => null]);
        $unverifiedUser->setRelation('employee', $this->employee());
        $this->assertFalse($unverifiedUser->canAuthenticate());

        $mfaUser = $this->user(['two_factor_confirmed_at' => CarbonImmutable::now('UTC')]);
        $mfaUser->setRelation('employee', $this->employee());
        $this->assertFalse($mfaUser->canAuthenticate());
        $this->assertTrue($mfaUser->canCompleteAuthentication());
    }

    public function test_deleted_or_unlinked_accounts_cannot_authenticate(): void
    {
        $deletedUser = $this->user(['deleted_at' => CarbonImmutable::now('UTC')]);
        $deletedUser->setRelation('employee', $this->employee());
        $this->assertFalse($deletedUser->canAuthenticate());

        $userWithoutEmployee = $this->user();
        $userWithoutEmployee->setRelation('employee', null);
        $this->assertFalse($userWithoutEmployee->canAuthenticate());
    }

    public function test_inactive_archived_or_ended_employees_cannot_authenticate(): void
    {
        foreach ([
            ['status' => 'inactive'],
            ['status' => 'suspended'],
            ['status' => 'archived', 'archived_at' => CarbonImmutable::now('UTC')],
            ['employment_ended_at' => CarbonImmutable::now('UTC')->toDateString()],
        ] as $employeeAttributes) {
            $user = $this->user();
            $user->setRelation('employee', $this->employee($employeeAttributes));

            $this->assertFalse($user->canAuthenticate());
        }
    }

    private function user(array $attributes = []): User
    {
        $user = new User;
        $user->forceFill(array_replace([
            'account_status' => 'active',
            'email_verified_at' => CarbonImmutable::now('UTC'),
            'must_change_password' => false,
            'two_factor_confirmed_at' => null,
            'temporary_password_expires_at' => null,
            'deleted_at' => null,
        ], $attributes));

        return $user;
    }

    private function employee(array $attributes = []): Employee
    {
        $employee = new Employee;
        $employee->forceFill(array_replace([
            'status' => 'active',
            'archived_at' => null,
            'employment_ended_at' => null,
        ], $attributes));

        return $employee;
    }
}
