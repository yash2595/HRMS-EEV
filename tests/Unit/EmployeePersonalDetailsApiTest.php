<?php

namespace Tests\Unit;

use App\Http\Controllers\Employees\EmployeePersonalDetailsController;
use App\Http\Requests\Employees\UpdateEmployeePersonalDetailsRequest;
use App\Http\Resources\Employees\EmployeePersonalDetailResource;
use App\Models\Employee;
use App\Models\EmployeePersonalDetail;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use Mockery;
use PHPUnit\Framework\TestCase;

class EmployeePersonalDetailsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Personal details unit tests must not open a database connection.'),
            'eev_workforce_test',
            '',
            ['driver' => 'mysql'],
        ));
        $resolver->setDefaultConnection('test');

        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Model::unsetConnectionResolver();

        parent::tearDown();
    }

    public function test_update_request_allows_only_the_approved_self_service_fields(): void
    {
        $request = new UpdateEmployeePersonalDetailsRequest;

        $this->assertSame([
            'personal_email',
            'mobile_number',
            'alternate_number',
        ], array_keys($request->rules()));
    }

    public function test_update_request_validates_and_accepts_approved_contact_fields(): void
    {
        $validator = $this->validatorFor([
            'personal_email' => 'employee@example.com',
            'mobile_number' => '+91 98765 43210',
        ]);

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
        $this->assertSame([
            'personal_email' => 'employee@example.com',
            'mobile_number' => '+91 98765 43210',
        ], $validator->validated());
    }

    public function test_update_request_rejects_unapproved_fields_and_empty_patches(): void
    {
        $unapprovedValidator = $this->validatorFor([
            'personal_email' => 'employee@example.com',
            'date_of_birth' => '1990-05-03',
        ]);
        $emptyValidator = $this->validatorFor([]);

        $this->assertFalse($unapprovedValidator->passes());
        $this->assertArrayHasKey('date_of_birth', $unapprovedValidator->errors()->toArray());
        $this->assertFalse($emptyValidator->passes());
        $this->assertArrayHasKey('profile', $emptyValidator->errors()->toArray());
    }

    public function test_update_request_rejects_invalid_email_and_overlong_phone_values(): void
    {
        $validator = $this->validatorFor([
            'personal_email' => 'not-an-email',
            'mobile_number' => str_repeat('1', 33),
        ]);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('personal_email', $validator->errors()->toArray());
        $this->assertArrayHasKey('mobile_number', $validator->errors()->toArray());
    }

    public function test_resource_returns_only_approved_profile_response_fields(): void
    {
        $personalDetails = new EmployeePersonalDetail;
        $personalDetails->setRawAttributes([
            'id' => 8,
            'employee_id' => 42,
            'father_name' => 'Parent One',
            'mother_name' => 'Parent Two',
            'date_of_birth' => '1990-05-03',
            'gender' => 'unspecified',
            'personal_email' => 'employee@example.com',
            'mobile_number' => '+91 98765 43210',
            'alternate_number' => null,
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);

        $resource = new EmployeePersonalDetailResource($personalDetails);
        $response = $resource->toArray(Request::create('/api/v1/employees/42/profile'));

        $this->assertSame([
            'father_name' => 'Parent One',
            'mother_name' => 'Parent Two',
            'date_of_birth' => '1990-05-03',
            'gender' => 'unspecified',
            'personal_email' => 'employee@example.com',
            'mobile_number' => '+91 98765 43210',
            'alternate_number' => null,
        ], $response);
    }

    public function test_controller_updates_through_the_employee_owned_relation(): void
    {
        $values = ['personal_email' => 'employee@example.com'];
        $personalDetails = new EmployeePersonalDetail;

        $relation = Mockery::mock(HasOne::class);
        $relation->shouldReceive('updateOrCreate')
            ->once()
            ->with([], $values)
            ->andReturn($personalDetails);

        $employee = $this->getMockBuilder(Employee::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['personalDetails'])
            ->getMock();
        $employee->expects($this->once())
            ->method('personalDetails')
            ->willReturn($relation);

        $request = Mockery::mock(UpdateEmployeePersonalDetailsRequest::class);
        $request->shouldReceive('validated')->once()->andReturn($values);

        $resource = (new EmployeePersonalDetailsController)->update($request, $employee);

        $this->assertInstanceOf(EmployeePersonalDetailResource::class, $resource);
        $this->assertSame($personalDetails, $resource->resource);
    }

    private function validatorFor(array $input): ValidatorContract
    {
        $request = UpdateEmployeePersonalDetailsRequest::create('/api/v1/employees/42/profile', 'PATCH', $input);
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $validator = $factory->make($input, $request->rules());

        $request->withValidator($validator);

        return $validator;
    }
}
