<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use App\Services\Biometrics\BiometricIngestionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AdmsProtocolTest extends TestCase
{
    /** Plaintext secret used by the signed devices in this file. Never a real secret. */
    private const DEVICE_SECRET = 'test-device-secret-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('serial_number', 120)->nullable();
            $table->text('api_secret_encrypted')->nullable();
            $table->dateTime('api_secret_rotated_at', 6)->nullable();
            $table->string('source_timezone', 64);
            $table->string('status', 20);
            $table->dateTime('last_seen_at', 6)->nullable();
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('biometric_ingestion_batches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->string('status', 32);
            $table->string('checkpoint_after', 512)->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('biometric_ingestion_batches');
        Schema::dropIfExists('biometric_devices');

        parent::tearDown();
    }

    public function test_handshake_returns_the_highest_durably_saved_adms_stamp(): void
    {
        $device = $this->activeDevice();
        DB::table('biometric_ingestion_batches')->insert([
            ['device_id' => $device->id, 'status' => 'completed', 'checkpoint_after' => 'adms:42'],
            ['device_id' => $device->id, 'status' => 'completed_with_errors', 'checkpoint_after' => 'adms:105'],
            ['device_id' => $device->id, 'status' => 'completed', 'checkpoint_after' => 'agent:999'],
            ['device_id' => $device->id, 'status' => 'failed', 'checkpoint_after' => 'adms:120'],
        ]);

        $query = 'SN=DEMO-K45-001&options=all';
        $response = $this->get('/iclock/cdata?'.$query, $this->signedGetHeaders($query));

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertSeeText('GET OPTION FROM: DEMO-K45-001')
            ->assertSeeText('Stamp=105');
    }

    public function test_unknown_device_is_not_acknowledged_by_heartbeat_or_command_result_routes(): void
    {
        $this->get('/iclock/getrequest?SN=UNKNOWN-DEVICE')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');

        $this->post('/iclock/devicecmd?SN=UNKNOWN-DEVICE')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');
    }

    public function test_duplicate_active_serial_numbers_fail_closed_instead_of_selecting_an_arbitrary_device(): void
    {
        $this->activeDevice();
        $this->activeDevice();

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertNotFound()
            ->assertSeeText('UNKNOWN DEVICE');
    }

    public function test_attlog_malformed_rows_are_forwarded_for_audited_rejection_and_stamp_is_saved_after_processing(): void
    {
        $device = $this->activeDevice();
        $payload = "1001\t2026-12-10 09:00:00\t0\t1\r\n\tbad\t\r\n";

        $ingestion = $this->mock(BiometricIngestionService::class);
        $ingestion->shouldReceive('ingestAutomaticBatch')
            ->once()
            ->withArgs(function (int $deviceId, string $key, array $records, ?string $before, ?string $after) use ($device, $payload): bool {
                $this->assertSame((int) $device->id, $deviceId);
                $this->assertSame(2, count($records));
                $this->assertSame('1001', $records[0]['employee_identifier']);
                $this->assertSame('', $records[1]['employee_identifier']);
                $this->assertSame('', $records[1]['event_type']);
                $this->assertNull($before);
                $this->assertSame('adms:77', $after);

                return hash_equals(hash('sha256', 'DEMO-K45-001|ATTLOG|0|'.$payload), $key);
            });

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=77', [], [], [], array_merge([
            'CONTENT_TYPE' => 'text/plain',
        ], $this->signedPostHeaders($payload)), $payload)
            ->assertOk()
            ->assertSeeText('OK: 2');
    }

    public function test_failed_persistence_returns_a_retryable_plain_text_error_without_leaking_exception_details(): void
    {
        $this->activeDevice();
        $this->mock(BiometricIngestionService::class)
            ->shouldReceive('ingestAutomaticBatch')
            ->once()
            ->andThrow(new RuntimeException('private employee payload must not be returned'));

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG&Stamp=77', [], [], [], array_merge([
            'CONTENT_TYPE' => 'text/plain',
        ], $this->signedPostHeaders("1001\t2026-12-10 09:00:00\t0\t1\r\n")), "1001\t2026-12-10 09:00:00\t0\t1\r\n")
            ->assertStatus(500)
            ->assertSeeText('ERROR')
            ->assertDontSeeText('private employee payload');
    }

    public function test_aspx_protocol_paths_are_supported_through_the_same_handlers(): void
    {
        $this->activeDevice();

        $this->get('/iclock/cdata.aspx?SN=DEMO-K45-001', $this->signedGetHeaders('SN=DEMO-K45-001'))
            ->assertOk()
            ->assertSeeText('GET OPTION FROM: DEMO-K45-001');

        $this->call('POST', '/iclock/cdata.aspx?SN=DEMO-K45-001&table=ATTLOG', [], [], [], array_merge([
            'CONTENT_TYPE' => 'text/plain',
        ], $this->signedPostHeaders('')), '')
            ->assertOk()
            ->assertSeeText('OK: 0');

        $this->get('/iclock/getrequest.aspx?SN=DEMO-K45-001', $this->signedGetHeaders('SN=DEMO-K45-001'))->assertOk();
        $this->post('/iclock/devicecmd.aspx?SN=DEMO-K45-001', [], $this->signedPostHeaders(''))->assertOk();
    }

    public function test_each_adms_endpoint_has_a_request_rate_limit(): void
    {
        foreach (['adms.handshake', 'adms.cdata', 'adms.getrequest', 'adms.devicecmd', 'adms.handshake.aspx', 'adms.cdata.aspx', 'adms.getrequest.aspx', 'adms.devicecmd.aspx'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);

            $this->assertNotNull($route);
            $this->assertContains('throttle:300,1', $route->gatherMiddleware());
        }
    }

    // -- H3: serial number alone no longer authenticates -------------------

    public function test_known_serial_without_a_secret_is_rejected(): void
    {
        $this->activeDevice(withSecret: false);

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertUnauthorized()
            ->assertSeeText('device_secret_required');

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
        ], "1001\t2026-12-10 09:00:00\t0\t1\r\n")
            ->assertUnauthorized()
            ->assertSeeText('device_secret_required');
    }

    public function test_known_serial_with_a_secret_but_no_signature_is_rejected(): void
    {
        $this->activeDevice();

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertUnauthorized()
            ->assertSeeText('invalid_signature');
    }

    public function test_wrong_hmac_is_rejected(): void
    {
        $this->activeDevice();
        $payload = "1001\t2026-12-10 09:00:00\t0\t1\r\n";

        $this->call('POST', '/iclock/cdata?SN=DEMO-K45-001&table=ATTLOG', [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_X-ADMS-Signature' => hash_hmac('sha256', $payload, 'wrong-secret'),
        ], $payload)
            ->assertUnauthorized()
            ->assertSeeText('invalid_signature');
    }

    public function test_bearer_secret_is_accepted(): void
    {
        $this->activeDevice();

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all', [
            'Authorization' => 'Bearer '.self::DEVICE_SECRET,
        ])->assertOk()->assertSeeText('GET OPTION FROM: DEMO-K45-001');
    }

    public function test_ip_allowlist_accepts_a_device_without_a_secret(): void
    {
        config(['adms.ip_allowlist' => ['127.0.0.1']]);
        $this->activeDevice(withSecret: false);

        // The test client connects from 127.0.0.1, which is allowlisted.
        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertOk()
            ->assertSeeText('GET OPTION FROM: DEMO-K45-001');
    }

    public function test_enforcement_off_restores_legacy_serial_only_auth(): void
    {
        config(['adms.require_device_secret' => false]);
        $this->activeDevice(withSecret: false);

        $this->get('/iclock/cdata?SN=DEMO-K45-001&options=all')
            ->assertOk()
            ->assertSeeText('GET OPTION FROM: DEMO-K45-001');
    }

    /** @return array{HTTP_X-ADMS-Signature: string} */
    private function signedGetHeaders(string $queryString, string $secret = self::DEVICE_SECRET): array
    {
        return ['HTTP_X-ADMS-Signature' => hash_hmac('sha256', $queryString, $secret)];
    }

    /** @return array{HTTP_X-ADMS-Signature: string} */
    private function signedPostHeaders(string $payload, string $secret = self::DEVICE_SECRET): array
    {
        return ['HTTP_X-ADMS-Signature' => hash_hmac('sha256', $payload, $secret)];
    }

    private function activeDevice(bool $withSecret = true): BiometricDevice
    {
        return BiometricDevice::query()->forceCreate([
            'serial_number' => 'DEMO-K45-001',
            'api_secret_encrypted' => $withSecret ? Crypt::encryptString(self::DEVICE_SECRET) : null,
            'api_secret_rotated_at' => $withSecret ? now('UTC') : null,
            'source_timezone' => 'Asia/Kolkata',
            'status' => 'active',
            'archived_at' => null,
        ]);
    }
}
