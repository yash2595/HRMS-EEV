<?php

namespace Tests\Unit;

use App\Http\Requests\Employees\StoreEmployeeEmploymentHistoryRequest;
use App\Http\Requests\Employees\UpdateEmployeeEmploymentHistoryRequest;
use App\Http\Resources\Employees\EmployeeEmploymentHistoryResource;
use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Employees\EmployeeScopedAuthorization;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use PHPUnit\Framework\TestCase;

class EmployeeEmploymentHistoryApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Employment history unit tests must not open a database connection.'),
            'eev_workforce_test',
            '',
            ['driver' => 'mysql'],
        ));
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();

        parent::tearDown();
    }

    public function test_store_accepts_previous_employment_with_nullable_end_date(): void
    {
        $validator = $this->validatorFor(StoreEmployeeEmploymentHistoryRequest::class, [
            'company_name' => 'Example Company',
            'joined_on' => '2020-01-01',
            'left_on' => null,
            'reporting_manager_email' => 'manager@example.test',
        ]);

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
    }

    public function test_store_rejects_missing_required_fields_invalid_dates_and_reverse_ranges(): void
    {
        $cases = [
            [[], ['company_name', 'joined_on']],
            [['company_name' => 'Example', 'joined_on' => '2020-02-30'], ['joined_on']],
            [['company_name' => 'Example', 'joined_on' => '2020-01-01T12:00:00Z'], ['joined_on']],
            [['company_name' => 'Example', 'joined_on' => '0999-12-31'], ['joined_on']],
            [['company_name' => 'Example', 'joined_on' => '2020-01-02', 'left_on' => '2020-01-01'], ['left_on']],
        ];

        foreach ($cases as [$input, $errors]) {
            $validator = $this->validatorFor(StoreEmployeeEmploymentHistoryRequest::class, $input);
            $this->assertFalse($validator->passes());

            foreach ($errors as $field) {
                $this->assertArrayHasKey($field, $validator->errors()->toArray());
            }
        }
    }

    public function test_requests_reject_salary_currency_owner_lifecycle_and_document_fields(): void
    {
        $protected = [
            'last_drawn_annual_ctc' => 1000000,
            'last_drawn_monthly_ctc' => 80000,
            'last_drawn_in_hand_salary' => 70000,
            'currency' => 'USD',
            'employee_id' => 99,
            'id' => 8,
            'created_at' => '2020-01-01',
            'document_id' => 94,
        ];

        foreach ([StoreEmployeeEmploymentHistoryRequest::class, UpdateEmployeeEmploymentHistoryRequest::class] as $requestClass) {
            $validator = $this->validatorFor($requestClass, $protected + [
                'company_name' => 'Example',
                'joined_on' => '2020-01-01',
            ]);
            $this->assertFalse($validator->passes());

            foreach (array_keys($protected) as $field) {
                $this->assertArrayHasKey($field, $validator->errors()->toArray());
            }
        }
    }

    public function test_validation_enforces_schema_lengths_and_email_format(): void
    {
        $input = [
            'company_name' => str_repeat('a', 191),
            'company_address' => str_repeat('a', 256),
            'joined_on' => '2020-01-01',
            'designation' => str_repeat('a', 161),
            'department' => str_repeat('a', 161),
            'reporting_manager_name' => str_repeat('a', 161),
            'reporting_manager_email' => 'invalid-email',
            'reporting_manager_phone' => str_repeat('1', 33),
        ];
        $validator = $this->validatorFor(StoreEmployeeEmploymentHistoryRequest::class, $input);

        $this->assertFalse($validator->passes());

        foreach (array_diff(array_keys($input), ['joined_on']) as $field) {
            $this->assertArrayHasKey($field, $validator->errors()->toArray());
        }
    }

    public function test_update_accepts_partial_fields_and_rejects_empty_or_null_required_values(): void
    {
        $validator = $this->validatorFor(UpdateEmployeeEmploymentHistoryRequest::class, ['left_on' => null]);
        $this->assertTrue($validator->passes());

        foreach ([[], ['company_name' => null], ['joined_on' => null]] as $input) {
            $this->assertFalse($this->validatorFor(UpdateEmployeeEmploymentHistoryRequest::class, $input)->passes());
        }
    }

    public function test_policy_restricts_history_to_active_owner_and_child_ownership(): void
    {
        $actor = new User;
        $actor->forceFill(['id' => 42, 'account_status' => 'active']);
        $employee = new Employee;
        $employee->forceFill(['id' => 7, 'user_id' => 42, 'status' => 'active', 'archived_at' => null]);
        $record = new EmployeeEmploymentHistory;
        $record->forceFill(['employee_id' => 7]);
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('containsEmployee')->willReturn(true);
        $policy = new EmployeePolicy($scope);

        $this->assertTrue($policy->viewEmploymentHistory($actor, $employee));
        $this->assertTrue($policy->createEmploymentHistory($actor, $employee));
        $this->assertTrue($policy->updateEmploymentHistory($actor, $employee, $record));

        $record->employee_id = 8;
        $this->assertFalse($policy->updateEmploymentHistory($actor, $employee, $record));
        $this->assertFalse($policy->viewEmploymentHistory(null, $employee));
        $this->assertFalse($policy->createEmploymentHistory(null, $employee));
        $actor->id = 43;
        $this->assertFalse($policy->viewEmploymentHistory($actor, $employee));
        $actor->id = 42;
        $actor->account_status = 'disabled';
        $this->assertFalse($policy->createEmploymentHistory($actor, $employee));
        $actor->account_status = 'active';
        $actor->deleted_at = '2026-12-01';
        $this->assertFalse($policy->viewEmploymentHistory($actor, $employee));
        $actor->deleted_at = null;
        $employee->status = 'archived';
        $this->assertFalse($policy->viewEmploymentHistory($actor, $employee));
    }

    public function test_resource_formats_dates_and_read_only_salary_without_owner_or_timestamps(): void
    {
        $record = new EmployeeEmploymentHistory;
        $record->setRawAttributes([
            'id' => 8,
            'employee_id' => 42,
            'company_name' => 'Example',
            'joined_on' => '2020-01-01',
            'left_on' => null,
            'last_drawn_annual_ctc' => '1000000.00',
            'last_drawn_monthly_ctc' => '80000.00',
            'last_drawn_in_hand_salary' => '70000.00',
            'currency' => 'INR',
            'created_at' => '2026-12-01 00:00:00',
        ]);
        $data = (new EmployeeEmploymentHistoryResource($record))->toArray(Request::create('/'));

        $this->assertSame('2020-01-01', $data['joined_on']);
        $this->assertNull($data['left_on']);
        $this->assertSame('1000000.00', $data['last_drawn_annual_ctc']);
        $this->assertSame('INR', $data['currency']);
        $this->assertArrayNotHasKey('employee_id', $data);
        $this->assertArrayNotHasKey('created_at', $data);
    }

    private function validatorFor(string $requestClass, array $input): ValidatorContract
    {
        $request = $requestClass::create('/api/v1/employees/42/employment-history', 'PATCH', $input);
        $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($input, $request->rules());
        $request->withValidator($validator);

        return $validator;
    }
}
