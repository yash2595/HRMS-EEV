<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DefaultNoidaOfficeGeofenceMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('offices');
        Schema::create('offices', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('address_line_1')->nullable();
            $table->string('city')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('geofence_radius_meters')->nullable();
            $table->string('status')->default('active');
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->dateTime('occurred_at_utc')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('offices');
        parent::tearDown();
    }

    public function test_it_corrects_only_the_known_noida_defaults_and_can_safely_roll_back(): void
    {
        DB::table('offices')->insert([
            [
                'code' => 'EEV-HQ', 'address_line_1' => 'C56A/25, C Block, Phase 2, Industrial Area',
                'city' => 'Noida', 'latitude' => 28.5355, 'longitude' => 77.3910,
                'geofence_radius_meters' => 250, 'status' => 'active',
            ],
            [
                'code' => 'EEV-NOIDA-001', 'address_line_1' => 'C56A/25, C Block, Phase 2, Industrial Area',
                'city' => 'Noida', 'latitude' => null, 'longitude' => null,
                'geofence_radius_meters' => null, 'status' => 'active',
            ],
            [
                'code' => 'OTHER', 'address_line_1' => 'C56A/25, C Block, Phase 2, Industrial Area',
                'city' => 'Noida', 'latitude' => null, 'longitude' => null,
                'geofence_radius_meters' => null, 'status' => 'active',
            ],
        ]);

        $migration = require base_path('database/migrations/2026_12_08_140000_correct_default_noida_office_geofences.php');
        Log::spy();
        $migration->up();
        Log::shouldHaveReceived('notice')->with('office.geofence_default_correction_applied', ['corrected_offices' => 2])->once();

        $headquarters = DB::table('offices')->where('code', 'EEV-HQ')->first();
        $this->assertEqualsWithDelta(28.614679, (float) $headquarters->latitude, 0.0000001);
        $this->assertEqualsWithDelta(77.366101, (float) $headquarters->longitude, 0.0000001);
        $this->assertSame(250, (int) $headquarters->geofence_radius_meters);

        $noidaOffice = DB::table('offices')->where('code', 'EEV-NOIDA-001')->first();
        $this->assertEqualsWithDelta(28.614679, (float) $noidaOffice->latitude, 0.0000001);
        $this->assertEqualsWithDelta(77.366101, (float) $noidaOffice->longitude, 0.0000001);
        $this->assertSame(100, (int) $noidaOffice->geofence_radius_meters);
        $this->assertNull(DB::table('offices')->where('code', 'OTHER')->value('latitude'));
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'office.geofence_default_corrected')->count());

        $migration->down();

        $headquarters = DB::table('offices')->where('code', 'EEV-HQ')->first();
        $this->assertEqualsWithDelta(28.5355, (float) $headquarters->latitude, 0.0000001);
        $this->assertEqualsWithDelta(77.3910, (float) $headquarters->longitude, 0.0000001);
        $this->assertNull(DB::table('offices')->where('code', 'EEV-NOIDA-001')->value('latitude'));
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'office.geofence_default_correction_rolled_back')->count());
    }
}
