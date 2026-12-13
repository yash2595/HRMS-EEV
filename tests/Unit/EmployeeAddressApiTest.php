<?php

namespace Tests\Unit;

use App\Http\Controllers\Employees\EmployeeAddressController;
use App\Http\Requests\Employees\StoreEmployeeAddressRequest;
use App\Http\Requests\Employees\UpdateEmployeeAddressRequest;
use App\Http\Resources\Employees\EmployeeAddressResource;
use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Employees\EmployeeScopedAuthorization;
use Illuminate\Auth\Access\Gate;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use Mockery;
use PHPUnit\Framework\TestCase;

class EmployeeAddressApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Address unit tests must not open a database connection.'),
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

    public function test_store_and_update_requests_expose_only_address_content_fields(): void
    {
        $expectedFields = [
            'address_type',
            'line_1',
            'line_2',
            'locality',
            'city',
            'district',
            'state',
            'postal_code',
            'country_code',
        ];

        $this->assertSame($expectedFields, array_keys((new StoreEmployeeAddressRequest)->rules()));
        $this->assertSame($expectedFields, array_keys((new UpdateEmployeeAddressRequest)->rules()));
    }

    public function test_store_request_accepts_a_valid_address(): void
    {
        $validator = $this->validatorFor(StoreEmployeeAddressRequest::class, [
            'address_type' => 'current',
            'line_1' => '12 Example Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'country_code' => 'IN',
        ]);

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
    }

    public function test_address_requests_reject_lifecycle_internal_and_unapproved_fields(): void
    {
        $storeValidator = $this->validatorFor(StoreEmployeeAddressRequest::class, [
            'address_type' => 'current',
            'line_1' => '12 Example Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'effective_from' => '2020-01-01',
            'verification_status' => 'verified',
            'employee_id' => 42,
        ]);
        $updateValidator = $this->validatorFor(UpdateEmployeeAddressRequest::class, []);

        $this->assertFalse($storeValidator->passes());
        $this->assertArrayHasKey('effective_from', $storeValidator->errors()->toArray());
        $this->assertArrayHasKey('verification_status', $storeValidator->errors()->toArray());
        $this->assertArrayHasKey('employee_id', $storeValidator->errors()->toArray());
        $this->assertFalse($updateValidator->passes());
        $this->assertArrayHasKey('address', $updateValidator->errors()->toArray());
    }

    public function test_store_request_validates_required_fields_enum_lengths_and_country_code(): void
    {
        $validator = $this->validatorFor(StoreEmployeeAddressRequest::class, [
            'address_type' => 'office',
            'line_1' => str_repeat('a', 191),
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'country_code' => 'india',
        ]);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('address_type', $validator->errors()->toArray());
        $this->assertArrayHasKey('line_1', $validator->errors()->toArray());
        $this->assertArrayHasKey('country_code', $validator->errors()->toArray());
    }

    public function test_resource_returns_only_approved_address_response_fields(): void
    {
        $address = new EmployeeAddress;
        $address->setRawAttributes([
            'id' => 17,
            'employee_id' => 42,
            'address_type' => 'current',
            'line_1' => '12 Example Road',
            'line_2' => null,
            'locality' => 'Aundh',
            'city' => 'Pune',
            'district' => 'Pune',
            'state' => 'Maharashtra',
            'postal_code' => '411007',
            'country_code' => 'IN',
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'active_employee_id' => 42,
            'verification_status' => 'unverified',
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);

        $resource = new EmployeeAddressResource($address);

        $this->assertSame([
            'id' => 17,
            'proof_document_id' => null,
            'address_type' => 'current',
            'line_1' => '12 Example Road',
            'line_2' => null,
            'locality' => 'Aundh',
            'city' => 'Pune',
            'district' => 'Pune',
            'state' => 'Maharashtra',
            'postal_code' => '411007',
            'country_code' => 'IN',
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'verification_status' => 'unverified',
        ], $resource->toArray(Request::create('/api/v1/employees/42/addresses')));
    }

    public function test_store_uses_the_employee_relation_and_sets_the_start_date_on_the_server(): void
    {
        $attributes = [
            'address_type' => 'current',
            'line_1' => '12 Example Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
        ];
        $address = $this->getMockBuilder(EmployeeAddress::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['save'])
            ->getMock();
        $address->expects($this->once())->method('save')->willReturn(true);
        $relation = Mockery::mock(HasMany::class);
        $relation->shouldReceive('make')
            ->once()
            ->with(Mockery::on(static fn (array $values): bool => $values['line_1'] === '12 Example Road'
                && $values['effective_from'] === now()->toDateString()
                && $values['country_code'] === 'IN'))
            ->andReturn($address);

        $employee = $this->employeeMock($relation);
        $request = Mockery::mock(StoreEmployeeAddressRequest::class);
        $request->shouldReceive('validated')->once()->andReturn($attributes);

        $resource = (new EmployeeAddressController)->store($request, $employee);

        $this->assertInstanceOf(EmployeeAddressResource::class, $resource);
        $this->assertSame($address, $resource->resource);
        $this->assertSame('unverified', $address->verification_status);
    }

    public function test_update_scopes_the_record_to_the_employee_and_updates_unverified_content(): void
    {
        $actor = $this->activeUser(42);
        $this->installGate($actor);
        $address = $this->addressFixture(17, 42, 'unverified', null);
        $relation = Mockery::mock(HasMany::class);
        $relation->shouldReceive('whereKey')->twice()->with(17)->andReturnSelf();
        $relation->shouldReceive('firstOrFail')->once()->andReturn($address);
        $relation->shouldReceive('where')->once()->with('verification_status', 'unverified')->andReturnSelf();
        $relation->shouldReceive('whereNull')->once()->with('effective_to')->andReturnSelf();
        $relation->shouldReceive('update')
            ->once()
            ->with(Mockery::on(static fn (array $changes): bool => $changes['city'] === 'Mumbai'
                && array_key_exists('updated_at', $changes)))
            ->andReturn(1);

        $employee = $this->employeeMock($relation, 42, 42);
        $record = new EmployeeAddress;
        $record->setAttribute('id', 17);
        $request = Mockery::mock(UpdateEmployeeAddressRequest::class);
        $request->shouldReceive('validated')->once()->andReturn(['city' => 'Mumbai']);

        $resource = (new EmployeeAddressController)->update($request, $employee, $record);

        $this->assertSame('Mumbai', $address->city);
        $this->assertSame($address, $resource->resource);
    }

    public function test_destroy_closes_an_owned_unverified_address_without_deleting_it(): void
    {
        $actor = $this->activeUser(42);
        $this->installGate($actor);
        $address = $this->addressFixture(17, 42, 'unverified', null, now()->subDay()->toDateString());
        $relation = Mockery::mock(HasMany::class);
        $relation->shouldReceive('firstOrFail')->once()->andReturn($address);

        $employee = $this->employeeMock($relation, 42, 42);
        $record = new EmployeeAddress;
        $record->setAttribute('id', 17);
        $relation->shouldReceive('whereKey')->twice()->with(17)->andReturnSelf();
        $relation->shouldReceive('where')->once()->with('verification_status', 'unverified')->andReturnSelf();
        $relation->shouldReceive('whereNull')->once()->with('effective_to')->andReturnSelf();
        $relation->shouldReceive('update')
            ->once()
            ->with(Mockery::on(static fn (array $changes): bool => $changes['effective_to'] === now()->toDateString()
                && array_key_exists('updated_at', $changes)))
            ->andReturn(1);

        $response = (new EmployeeAddressController)->destroy($employee, $record);

        $this->assertSame(now()->toDateString(), $address->effective_to->toDateString());
        $this->assertSame(204, $response->getStatusCode());
    }

    private function validatorFor(string $requestClass, array $input): ValidatorContract
    {
        $request = $requestClass::create('/api/v1/employees/42/addresses', 'PATCH', $input);
        $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($input, $request->rules());
        $request->withValidator($validator);

        return $validator;
    }

    private function employeeMock(HasMany $relation, int $id = 42, int $userId = 42): Employee
    {
        $employee = $this->getMockBuilder(Employee::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addresses'])
            ->getMock();
        $employee->setAttribute('id', $id);
        $employee->setAttribute('user_id', $userId);
        $employee->setAttribute('status', 'active');
        $employee->setAttribute('archived_at', null);
        $employee->expects($this->once())->method('addresses')->willReturn($relation);

        return $employee;
    }

    private function addressFixture(
        int $id,
        int $employeeId,
        string $verificationStatus,
        ?string $effectiveTo,
        ?string $effectiveFrom = null,
    ): EmployeeAddress {
        $address = new EmployeeAddress;
        $address->setAttribute('id', $id);
        $address->setAttribute('employee_id', $employeeId);
        $address->setAttribute('verification_status', $verificationStatus);
        $address->setAttribute('effective_to', $effectiveTo);
        $address->setAttribute('effective_from', $effectiveFrom ?? now()->subMonth()->toDateString());
        $address->syncOriginal();

        return $address;
    }

    private function activeUser(int $id): User
    {
        $user = new User;
        $user->setAttribute('id', $id);
        $user->setAttribute('account_status', 'active');

        return $user;
    }

    private function installGate(User $actor): void
    {
        $container = new Container;
        $scope = $this->createStub(EmployeeScopedAuthorization::class);
        $scope->method('containsEmployee')->willReturn(true);
        $container->instance(EmployeePolicy::class, new EmployeePolicy($scope));
        $gate = new Gate($container, static fn () => $actor);
        $gate->policy(Employee::class, EmployeePolicy::class);
        $container->instance('gate', $gate);
        $container->instance(GateContract::class, $container['gate']);

        Facade::clearResolvedInstance('gate');
        Facade::setFacadeApplication($container);
    }
}
