<?php

namespace Tests\Unit;

use App\Http\Controllers\Employees\EmployeeEducationRecordController;
use App\Http\Requests\Employees\StoreEmployeeEducationRecordRequest;
use App\Http\Requests\Employees\UpdateEmployeeEducationRecordRequest;
use App\Http\Resources\Employees\EmployeeEducationRecordResource;
use App\Models\Employee;
use App\Models\EmployeeEducationRecord;
use App\Services\Employees\EmployeeEducationRecordService;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use LogicException;
use Mockery;
use PHPUnit\Framework\TestCase;

class EmployeeEducationRecordApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Education record unit tests must not open a database connection.'),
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

    public function test_requests_allow_only_academic_fields(): void
    {
        $this->assertSame([
            'qualification',
            'course',
            'institution',
            'board_or_university',
            'passing_year',
            'score_type',
            'score_value',
        ], array_keys((new StoreEmployeeEducationRecordRequest)->rules()));
    }

    public function test_store_request_accepts_valid_academic_details(): void
    {
        $validator = $this->validatorFor([
            'qualification' => 'Bachelor of Science',
            'course' => 'Computer Science',
            'institution' => 'Example University',
            'board_or_university' => 'Example University',
            'passing_year' => 2022,
            'score_type' => 'percentage',
            'score_value' => '87.500',
        ]);

        $this->assertTrue($validator->passes(), json_encode($validator->errors()->toArray()));
    }

    public function test_requests_reject_document_status_owner_fields_and_unpaired_scores(): void
    {
        $validator = $this->validatorFor([
            'qualification' => 'Bachelor of Science',
            'institution' => 'Example University',
            'certificate_document_id' => 94,
            'verification_status' => 'verified',
            'employee_id' => 42,
            'score_type' => 'cgpa',
        ]);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('certificate_document_id', $validator->errors()->toArray());
        $this->assertArrayHasKey('verification_status', $validator->errors()->toArray());
        $this->assertArrayHasKey('employee_id', $validator->errors()->toArray());
        $this->assertArrayHasKey('score_value', $validator->errors()->toArray());
    }

    public function test_update_request_requires_score_type_and_value_as_a_pair(): void
    {
        $input = [
            'score_value' => 9.5,
        ];
        $request = UpdateEmployeeEducationRecordRequest::create('/api/v1/employees/42/education-records/8', 'PATCH', $input);
        $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($input, $request->rules());
        $request->withValidator($validator);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('score_value', $validator->errors()->toArray());
    }

    public function test_validation_enforces_schema_bounds_and_percentage_limit(): void
    {
        $validator = $this->validatorFor([
            'qualification' => str_repeat('q', 161),
            'institution' => str_repeat('i', 191),
            'passing_year' => 65536,
            'score_type' => 'percentage',
            'score_value' => '100.001',
        ]);

        $this->assertFalse($validator->passes());
        $this->assertArrayHasKey('qualification', $validator->errors()->toArray());
        $this->assertArrayHasKey('institution', $validator->errors()->toArray());
        $this->assertArrayHasKey('passing_year', $validator->errors()->toArray());
        $this->assertArrayHasKey('score_value', $validator->errors()->toArray());
    }

    public function test_resource_excludes_document_and_owner_identifiers(): void
    {
        $record = new EmployeeEducationRecord;
        $record->setRawAttributes([
            'id' => 8,
            'employee_id' => 42,
            'certificate_document_id' => 94,
            'qualification' => 'Bachelor of Science',
            'course' => 'Computer Science',
            'institution' => 'Example University',
            'board_or_university' => 'Example University',
            'passing_year' => 2022,
            'score_type' => 'percentage',
            'score_value' => '87.500',
            'verification_status' => 'pending',
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);

        $resource = new EmployeeEducationRecordResource($record);

        $this->assertSame([
            'id' => 8,
            'qualification' => 'Bachelor of Science',
            'course' => 'Computer Science',
            'institution' => 'Example University',
            'board_or_university' => 'Example University',
            'passing_year' => 2022,
            'score_type' => 'percentage',
            'score_value' => '87.500',
            'score_max' => null,
            'specialization' => null,
            'qualification_status' => null,
            'verification_status' => 'pending',
        ], $resource->toArray(Request::create('/api/v1/employees/42/education-records')));
        $this->assertArrayNotHasKey('employee_id', $resource->toArray(Request::create('/api/v1/employees/42/education-records')));
        $this->assertArrayNotHasKey('certificate_document_id', $resource->toArray(Request::create('/api/v1/employees/42/education-records')));
        $this->assertArrayNotHasKey('marksheet_document_id', $resource->toArray(Request::create('/api/v1/employees/42/education-records')));
    }

    public function test_controller_delegates_creation_to_the_lifecycle_service(): void
    {
        $employee = new Employee;
        $employee->setAttribute('id', 42);
        $attributes = [
            'qualification' => 'Bachelor of Science',
            'institution' => 'Example University',
        ];
        $record = new EmployeeEducationRecord;
        $service = Mockery::mock(EmployeeEducationRecordService::class);
        $service->shouldReceive('create')->once()->with($employee, $attributes)->andReturn($record);
        $request = Mockery::mock(StoreEmployeeEducationRecordRequest::class);
        $request->shouldReceive('validated')->once()->andReturn($attributes);

        $resource = (new EmployeeEducationRecordController)->store($request, $employee, $service);

        $this->assertInstanceOf(EmployeeEducationRecordResource::class, $resource);
        $this->assertSame($record, $resource->resource);
    }

    private function validatorFor(array $input): ValidatorContract
    {
        $request = StoreEmployeeEducationRecordRequest::create('/api/v1/employees/42/education-records', 'POST', $input);
        $validator = (new Factory(new Translator(new ArrayLoader, 'en')))->make($input, $request->rules());
        $request->withValidator($validator);

        return $validator;
    }
}
