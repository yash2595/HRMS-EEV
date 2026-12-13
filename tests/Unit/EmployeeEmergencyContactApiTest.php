<?php

namespace Tests\Unit;

use App\Http\Controllers\Employees\EmployeeEmergencyContactController;
use App\Http\Requests\Employees\StoreEmployeeEmergencyContactRequest;
use App\Http\Requests\Employees\UpdateEmployeeEmergencyContactRequest;
use App\Http\Resources\Employees\EmployeeEmergencyContactResource;
use App\Models\Employee;
use App\Models\EmployeeEmergencyContact;
use App\Services\Employees\EmployeeEmergencyContactService;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use Mockery;
use PHPUnit\Framework\TestCase;

class EmployeeEmergencyContactApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Emergency contact unit tests must not open a database connection.'),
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
        Facade::clearResolvedInstance('gate');
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    public function test_requests_allow_only_contact_details_and_primary_selection(): void
    {
        $expectedFields = [
            'contact_name',
            'relationship',
            'phone_number',
            'alternate_phone_number',
            'is_primary',
        ];

        $this->assertSame($expectedFields, array_keys((new StoreEmployeeEmergencyContactRequest)->rules()));
        $this->assertSame($expectedFields, array_keys((new UpdateEmployeeEmergencyContactRequest)->rules()));
    }

    public function test_store_request_accepts_a_valid_contact(): void
    {
        $validator = $this->validatorFor(StoreEmployeeEmergencyContactRequest::class, [
            'contact_name' => 'Asha Kumar',
            'relationship' => 'sister',
            'phone_number' => '+91 98765 43210',
            'is_primary' => true,
        ]);

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
    }

    public function test_requests_reject_lifecycle_and_owner_fields_and_empty_updates(): void
    {
        $storeValidator = $this->validatorFor(StoreEmployeeEmergencyContactRequest::class, [
            'contact_name' => 'Asha Kumar',
            'relationship' => 'sister',
            'phone_number' => '+91 98765 43210',
            'effective_from' => '2020-01-01',
            'effective_to' => '2020-12-31',
            'employee_id' => 42,
            'active_primary_employee_id' => 42,
        ]);
        $updateValidator = $this->validatorFor(UpdateEmployeeEmergencyContactRequest::class, []);

        $this->assertFalse($storeValidator->passes());
        $this->assertArrayHasKey('effective_from', $storeValidator->errors()->toArray());
        $this->assertArrayHasKey('effective_to', $storeValidator->errors()->toArray());
        $this->assertArrayHasKey('employee_id', $storeValidator->errors()->toArray());
        $this->assertArrayHasKey('active_primary_employee_id', $storeValidator->errors()->toArray());
        $this->assertFalse($updateValidator->passes());
        $this->assertArrayHasKey('emergency_contact', $updateValidator->errors()->toArray());
    }

    public function test_contact_request_validates_required_fields_lengths_and_primary_boolean(): void
    {
        $validator = $this->validatorFor(StoreEmployeeEmergencyContactRequest::class, [
            'contact_name' => str_repeat('a', 161),
            'relationship' => str_repeat('b', 81),
            'phone_number' => str_repeat('1', 33),
            'alternate_phone_number' => str_repeat('2', 33),
            'is_primary' => 'yes',
        ]);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('contact_name', $validator->errors()->toArray());
        $this->assertArrayHasKey('relationship', $validator->errors()->toArray());
        $this->assertArrayHasKey('phone_number', $validator->errors()->toArray());
        $this->assertArrayHasKey('alternate_phone_number', $validator->errors()->toArray());
        $this->assertArrayHasKey('is_primary', $validator->errors()->toArray());
    }

    public function test_resource_returns_only_approved_emergency_contact_fields(): void
    {
        $contact = new EmployeeEmergencyContact;
        $contact->setRawAttributes([
            'id' => 29,
            'employee_id' => 42,
            'contact_name' => 'Asha Kumar',
            'relationship' => 'sister',
            'phone_number' => '+91 98765 43210',
            'alternate_phone_number' => null,
            'is_primary' => true,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'active_primary_employee_id' => 42,
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);

        $resource = new EmployeeEmergencyContactResource($contact);

        $this->assertSame([
            'id' => 29,
            'contact_name' => 'Asha Kumar',
            'relationship' => 'sister',
            'phone_number' => '+91 98765 43210',
            'alternate_phone_number' => null,
            'is_primary' => true,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
        ], $resource->toArray(Request::create('/api/v1/employees/42/emergency-contacts')));
    }

    public function test_controller_delegates_contact_creation_to_the_lifecycle_service(): void
    {
        $employee = new Employee;
        $employee->setAttribute('id', 42);
        $attributes = [
            'contact_name' => 'Asha Kumar',
            'relationship' => 'sister',
            'phone_number' => '+91 98765 43210',
            'is_primary' => true,
        ];
        $contact = new EmployeeEmergencyContact;
        $service = Mockery::mock(EmployeeEmergencyContactService::class);
        $service->shouldReceive('create')->once()->with($employee, $attributes)->andReturn($contact);
        $request = Mockery::mock(StoreEmployeeEmergencyContactRequest::class);
        $request->shouldReceive('validated')->once()->andReturn($attributes);

        $resource = (new EmployeeEmergencyContactController)->store($request, $employee, $service);

        $this->assertInstanceOf(EmployeeEmergencyContactResource::class, $resource);
        $this->assertSame($contact, $resource->resource);
    }

    private function validatorFor(string $requestClass, array $input): ValidatorContract
    {
        $request = $requestClass::create('/api/v1/employees/42/emergency-contacts', 'PATCH', $input);
        $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($input, $request->rules());
        $request->withValidator($validator);

        return $validator;
    }
}
