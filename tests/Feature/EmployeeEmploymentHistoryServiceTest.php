<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\Employees\EmployeeEmploymentHistoryService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class EmployeeEmploymentHistoryServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Minimal fixtures on the guarded in-memory connection; no project migrations or external database.
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('employment_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees');
            $table->string('company_name', 190);
            $table->string('company_address', 255)->nullable();
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->string('designation', 160)->nullable();
            $table->string('department', 160)->nullable();
            $table->string('reporting_manager_name', 160)->nullable();
            $table->string('reporting_manager_email', 254)->nullable();
            $table->string('reporting_manager_phone', 32)->nullable();
            $table->decimal('last_drawn_annual_ctc', 14, 2)->nullable();
            $table->decimal('last_drawn_monthly_ctc', 14, 2)->nullable();
            $table->decimal('last_drawn_in_hand_salary', 14, 2)->nullable();
            $table->char('currency', 3)->default('INR');
            $table->timestamps();
        });
    }

    public function test_create_assigns_parent_and_filters_salary_even_for_direct_service_calls(): void
    {
        $employee = $this->employee();
        $record = (new EmployeeEmploymentHistoryService)->create($employee, [
            'company_name' => 'Example',
            'joined_on' => '2020-01-01',
            'employee_id' => 999,
            'last_drawn_annual_ctc' => 1000000,
            'currency' => 'USD',
        ]);

        $this->assertSame($employee->id, $record->employee_id);
        $this->assertSame('INR', $record->currency);
        $this->assertNull($record->fresh()->last_drawn_annual_ctc);
        $this->assertDatabaseCount('employment_history', 1);
    }

    public function test_partial_date_patch_is_checked_against_stored_dates_and_rolls_back(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEmploymentHistoryService;
        $record = $service->create($employee, [
            'company_name' => 'Example', 'joined_on' => '2020-01-01', 'left_on' => '2020-12-31',
        ]);

        foreach ([['left_on' => '2019-12-31'], ['joined_on' => '2021-01-01']] as $attributes) {
            try {
                $service->update($employee, $record, $attributes + ['company_name' => 'Invalid change']);
                $this->fail('A reversed persisted date pair must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('left_on', $exception->errors());
            }

            $this->assertSame('Example', $record->fresh()->company_name);
            $this->assertSame(0, DB::transactionLevel());
        }
    }

    public function test_update_uses_latest_record_and_preserves_read_only_salary(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEmploymentHistoryService;
        $record = $service->create($employee, ['company_name' => 'Example', 'joined_on' => '2020-01-01']);
        DB::table('employment_history')->where('id', $record->id)->update([
            'joined_on' => '2022-01-01', 'last_drawn_annual_ctc' => 500000, 'currency' => 'USD',
        ]);

        try {
            $service->update($employee, $record, ['left_on' => '2021-01-01']);
            $this->fail('The stale model must not allow a date range that is invalid for the current record.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('left_on', $exception->errors());
        }

        $updated = $service->update($employee, $record, [
            'designation' => 'Engineer', 'last_drawn_annual_ctc' => 1, 'currency' => 'INR',
        ]);
        $this->assertSame('Engineer', $updated->designation);
        $this->assertSame('500000.00', $updated->last_drawn_annual_ctc);
        $this->assertSame('USD', $updated->currency);
    }

    public function test_valid_date_pair_can_be_changed_together_and_end_date_can_be_cleared(): void
    {
        $employee = $this->employee();
        $service = new EmployeeEmploymentHistoryService;
        $record = $service->create($employee, [
            'company_name' => 'Example', 'joined_on' => '2020-01-01', 'left_on' => '2020-12-31',
        ]);
        $updated = $service->update($employee, $record, ['joined_on' => '2021-01-01', 'left_on' => '2021-01-01']);
        $this->assertSame('2021-01-01', $updated->joined_on->toDateString());
        $this->assertSame('2021-01-01', $updated->left_on->toDateString());
        $this->assertNull($service->update($employee, $record, ['left_on' => null])->left_on);
    }

    public function test_update_cannot_use_another_employees_child_record(): void
    {
        $employee = $this->employee();
        $otherEmployee = $this->employee();
        $service = new EmployeeEmploymentHistoryService;
        $record = $service->create($otherEmployee, ['company_name' => 'Example', 'joined_on' => '2020-01-01']);

        $this->expectException(ModelNotFoundException::class);
        $service->update($employee, $record, ['company_name' => 'Unauthorized']);
    }

    public function test_create_rechecks_employee_lifecycle_after_initial_model_was_loaded(): void
    {
        $employee = $this->employee();
        DB::table('employees')->where('id', $employee->id)->update(['status' => 'archived']);

        $this->expectException(ConflictHttpException::class);
        (new EmployeeEmploymentHistoryService)->create($employee, ['company_name' => 'Example', 'joined_on' => '2020-01-01']);
    }

    private function employee(): Employee
    {
        $employee = new Employee;
        $employee->forceFill(['status' => 'active']);
        $employee->save();

        return $employee;
    }
}
