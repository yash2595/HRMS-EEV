<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeOnboardingSubmissionHistoryMigrationTest extends TestCase
{
    private const TABLE = 'employee_onboarding_submission_history';

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TABLE);
        parent::tearDown();
    }

    public function test_it_skips_creation_when_a_previous_startup_already_created_the_table(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('existing_schema_marker');
        });

        $migration = require base_path('database/migrations/2026_12_08_160000_create_employee_onboarding_submission_history.php');
        $migration->up();

        $this->assertTrue(Schema::hasTable(self::TABLE));
        $this->assertTrue(Schema::hasColumn(self::TABLE, 'existing_schema_marker'));
        $this->assertFalse(Schema::hasColumn(self::TABLE, 'employee_id'));
    }
}
