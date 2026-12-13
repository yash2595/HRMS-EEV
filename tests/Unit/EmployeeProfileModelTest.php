<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeEducationRecord;
use App\Models\EmployeeEmergencyContact;
use App\Models\EmployeeEmploymentHistory;
use App\Models\EmployeePersonalDetail;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\MySqlConnection;
use LogicException;
use PHPUnit\Framework\TestCase;

class EmployeeProfileModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ConnectionResolver;
        $resolver->addConnection('test', new MySqlConnection(
            static fn () => throw new LogicException('Model metadata tests must not open a database connection.'),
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

    public function test_profile_models_map_to_the_existing_tables_with_default_keys_and_timestamps(): void
    {
        $expectedTables = [
            [new EmployeePersonalDetail, 'employee_personal_details'],
            [new EmployeeAddress, 'employee_addresses'],
            [new EmployeeEmergencyContact, 'employee_emergency_contacts'],
            [new EmployeeEducationRecord, 'educational_records'],
            [new EmployeeEmploymentHistory, 'employment_history'],
        ];

        foreach ($expectedTables as [$model, $table]) {
            $this->assertSame($table, $model->getTable());
            $this->assertSame('id', $model->getKeyName());
            $this->assertTrue($model->usesTimestamps());
            $this->assertFalse(method_exists($model, 'getDeletedAtColumn'));
        }
    }

    public function test_employee_exposes_one_to_one_personal_details_and_employee_owned_collections(): void
    {
        $employee = new Employee;
        $relations = [
            ['personalDetails', HasOne::class, EmployeePersonalDetail::class],
            ['addresses', HasMany::class, EmployeeAddress::class],
            ['emergencyContacts', HasMany::class, EmployeeEmergencyContact::class],
            ['educationRecords', HasMany::class, EmployeeEducationRecord::class],
            ['employmentHistory', HasMany::class, EmployeeEmploymentHistory::class],
        ];

        foreach ($relations as [$method, $relationType, $relatedType]) {
            $relation = $employee->{$method}();

            $this->assertInstanceOf($relationType, $relation);
            $this->assertInstanceOf($relatedType, $relation->getRelated());
            $this->assertSame('employee_id', $relation->getForeignKeyName());
        }
    }

    public function test_each_profile_model_belongs_to_employee(): void
    {
        $profileModels = [
            new EmployeePersonalDetail,
            new EmployeeAddress,
            new EmployeeEmergencyContact,
            new EmployeeEducationRecord,
            new EmployeeEmploymentHistory,
        ];

        foreach ($profileModels as $model) {
            $relation = $model->employee();

            $this->assertInstanceOf(BelongsTo::class, $relation);
            $this->assertInstanceOf(Employee::class, $relation->getRelated());
            $this->assertSame('employee_id', $relation->getForeignKeyName());
        }
    }

    public function test_profile_models_cast_dates_booleans_and_decimal_values(): void
    {
        $expectedCasts = [
            [new EmployeePersonalDetail, ['date_of_birth' => 'immutable_date']],
            [new EmployeeAddress, [
                'effective_from' => 'immutable_date',
                'effective_to' => 'immutable_date',
            ]],
            [new EmployeeEmergencyContact, [
                'is_primary' => 'boolean',
                'effective_from' => 'immutable_date',
                'effective_to' => 'immutable_date',
            ]],
            [new EmployeeEducationRecord, [
                'passing_year' => 'integer',
                'score_value' => 'decimal:3',
            ]],
            [new EmployeeEmploymentHistory, [
                'joined_on' => 'immutable_date',
                'left_on' => 'immutable_date',
                'last_drawn_annual_ctc' => 'decimal:2',
                'last_drawn_monthly_ctc' => 'decimal:2',
                'last_drawn_in_hand_salary' => 'decimal:2',
            ]],
        ];

        foreach ($expectedCasts as [$model, $casts]) {
            foreach ($casts as $attribute => $cast) {
                $this->assertSame($cast, $model->getCasts()[$attribute] ?? null);
            }
        }
    }

    public function test_profile_models_guard_owner_generated_and_review_controlled_attributes(): void
    {
        $guardedAttributes = [
            [new EmployeePersonalDetail, ['id', 'employee_id']],
            [new EmployeeAddress, ['id', 'employee_id', 'active_employee_id', 'verification_status']],
            [new EmployeeEmergencyContact, ['id', 'employee_id', 'active_primary_employee_id']],
            [new EmployeeEducationRecord, ['id', 'employee_id', 'certificate_document_id', 'verification_status']],
            [new EmployeeEmploymentHistory, ['id', 'employee_id']],
        ];

        foreach ($guardedAttributes as [$model, $attributes]) {
            foreach ($attributes as $attribute) {
                $this->assertFalse($model->isFillable($attribute), $model::class.' must guard '.$attribute);
            }
        }
    }

    public function test_profile_models_allow_only_the_defined_domain_attributes_for_mass_assignment(): void
    {
        $expectedFillable = [
            [new EmployeePersonalDetail, [
                'father_name',
                'mother_name',
                'date_of_birth',
                'gender',
                'personal_email',
                'mobile_number',
                'alternate_number',
            ]],
            [new EmployeeAddress, [
                'address_type',
                'line_1',
                'line_2',
                'locality',
                'city',
                'district',
                'state',
                'postal_code',
                'country_code',
                'effective_from',
                'effective_to',
            ]],
            [new EmployeeEmergencyContact, [
                'contact_name',
                'relationship',
                'phone_number',
                'alternate_phone_number',
                'is_primary',
                'effective_from',
                'effective_to',
            ]],
            [new EmployeeEducationRecord, [
                'qualification',
                'course',
                'institution',
                'board_or_university',
                'passing_year',
                'score_type',
                'score_value',
            ]],
            [new EmployeeEmploymentHistory, [
                'company_name',
                'company_address',
                'joined_on',
                'left_on',
                'designation',
                'department',
                'reporting_manager_name',
                'reporting_manager_email',
                'reporting_manager_phone',
                'last_drawn_annual_ctc',
                'last_drawn_monthly_ctc',
                'last_drawn_in_hand_salary',
                'currency',
                'experience_kind',
            ]],
        ];

        foreach ($expectedFillable as [$model, $attributes]) {
            $this->assertSame($attributes, $model->getFillable());
        }
    }
}
