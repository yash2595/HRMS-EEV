<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Services\Biometrics\AdmsDeviceSecretService;
use App\Services\Biometrics\BiometricIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdmsController extends Controller
{
    public function handshake(Request $request): Response
    {
        try {
            return $this->receiveHandshake($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS handshake failed.', $exception);
        }
    }

    private function receiveHandshake(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }
        if (($unauthorized = $this->authorizeDevice($request, $device)) !== null) {
            return $unauthorized;
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        $body = implode("\r\n", [
            "GET OPTION FROM: {$device->serial_number}",
            'Stamp='.$this->latestAdmsStamp($device),
            'OpStamp=0',
            'PhotoStamp=0',
            'ErrorDelay=30',
            'Delay=10',
            'TransTimes=00:00;14:05',
            'TransInterval=1',
            'TransFlag=TransData AttLog OpLog',
            'TimeZone=330',
            'Realtime=1',
            'Encrypt=0',
            'OK',
        ])."\r\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function cdata(Request $request, BiometricIngestionService $ingestion): Response
    {
        try {
            return $this->receiveCdata($request, $ingestion);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS attendance payload was not acknowledged.', $exception);
        }
    }

    private function receiveCdata(Request $request, BiometricIngestionService $ingestion): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }
        if (($unauthorized = $this->authorizeDevice($request, $device)) !== null) {
            return $unauthorized;
        }

        $now = CarbonImmutable::now('UTC');
        $device->forceFill(['last_seen_at' => $now])->save();

        $table = strtoupper(trim((string) $request->query('table', 'ATTLOG')));
        if ($table !== 'ATTLOG') {
            return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return $this->ingestAttendancePayload($request, $device, $ingestion, $sn, $table, $now);
    }

    public function getrequest(Request $request): Response
    {
        try {
            return $this->receiveGetRequest($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS command poll failed.', $exception);
        }
    }

    private function receiveGetRequest(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }
        if (($unauthorized = $this->authorizeDevice($request, $device)) !== null) {
            return $unauthorized;
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function devicecmd(Request $request): Response
    {
        try {
            return $this->receiveDeviceCommandResult($request);
        } catch (Throwable $exception) {
            return $this->protocolFailure('ADMS command result was not acknowledged.', $exception);
        }
    }

    private function receiveDeviceCommandResult(Request $request): Response
    {
        $sn = trim((string) $request->query('SN', ''));
        $device = $this->findActiveDevice($sn);
        if ($device === null) {
            return $this->unknownDeviceResponse();
        }
        if (($unauthorized = $this->authorizeDevice($request, $device)) !== null) {
            return $unauthorized;
        }

        $device->forceFill(['last_seen_at' => CarbonImmutable::now('UTC')])->save();

        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function ingestAttendancePayload(Request $request, BiometricDevice $device, BiometricIngestionService $ingestion, string $serialNumber, string $table, CarbonImmutable $now): Response
    {
        $rawBody = (string) $request->getContent();
        $lines = preg_split('/\r\n|\r|\n/', $rawBody) ?: [];
        $records = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $parts = explode("\t", $line);
            $pin = trim((string) ($parts[0] ?? ''));
            $timestamp = trim((string) ($parts[1] ?? ''));
            $statusCode = trim((string) ($parts[2] ?? ''));
            $eventType = match ($statusCode) {
                '0', '4' => 'check_in',
                '1', '5' => 'check_out',
                '2' => 'break_out',
                '3' => 'break_in',
                default => '',
            };

            $records[] = [
                'source_record_id' => $pin !== '' && $timestamp !== ''
                    ? substr("adms:{$pin}:{$timestamp}:{$statusCode}", 0, 191)
                    : null,
                'employee_identifier' => $pin,
                'timestamp' => $timestamp,
                'timezone' => $device->source_timezone ?: config('app.business_timezone', 'Asia/Kolkata'),
                'event_type' => $eventType,
            ];
        }

        if ($records === []) {
            return response("OK: 0\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $chunks = array_chunk($records, 500);
        $lastChunkIndex = count($chunks) - 1;
        $stamp = $request->query('Stamp');
        $checkpointAfter = is_string($stamp) && preg_match('/\A\d{1,20}\z/', $stamp) === 1
            ? 'adms:'.$stamp
            : null;

        foreach ($chunks as $chunkIndex => $chunk) {
            $idempotencyKey = hash('sha256', "{$serialNumber}|{$table}|{$chunkIndex}|{$rawBody}");
            $ingestion->ingestAutomaticBatch(
                (int) $device->getKey(),
                $idempotencyKey,
                $chunk,
                null,
                $chunkIndex === $lastChunkIndex ? $checkpointAfter : null,
            );
        }

        $device->forceFill(['last_synced_at' => $now])->save();

        return response('OK: '.count($records)."\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function latestAdmsStamp(BiometricDevice $device): string
    {
        $stamp = BiometricIngestionBatch::query()
            ->where('device_id', $device->getKey())
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->where('checkpoint_after', 'like', 'adms:%')
            ->selectRaw('MAX(CAST(SUBSTRING(checkpoint_after, 6) AS DECIMAL(20, 0))) AS latest_stamp')
            ->value('latest_stamp');

        if (is_int($stamp) && $stamp >= 0) {
            return (string) $stamp;
        }

        return is_string($stamp) && ctype_digit($stamp) ? $stamp : '0';
    }

    /**
     * H3 gate (Dec 2026): serial number alone no longer authenticates an
     * iclock request. Returns null when the request is authenticated, or a
     * 401 plain-text response otherwise. Unknown devices still get 404
     * first (so the two failure modes stay distinguishable in logs), and
     * no secret material is ever reflected in a response.
     */
    private function authorizeDevice(Request $request, BiometricDevice $device): ?Response
    {
        if (! (bool) config('adms.require_device_secret', true)) {
            return null;
        }

        $secrets = app(AdmsDeviceSecretService::class);
        if ($secrets->verify($device, $request)) {
            return null;
        }

        Log::warning('ADMS request rejected: device authentication failed.', [
            'device_id' => $device->getKey(),
            'reason' => $secrets->hasSecret($device) ? 'invalid_signature' : 'device_secret_required',
        ]);

        $reason = $secrets->hasSecret($device) ? 'invalid_signature' : 'device_secret_required';

        return response("UNAUTHORIZED: {$reason}\n", 401, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function unknownDeviceResponse(): Response
    {
        return response("UNKNOWN DEVICE\n", 404, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function protocolFailure(string $message, Throwable $exception): Response
    {
        Log::warning($message, ['exception_type' => $exception::class]);

        return response("ERROR\n", 500, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function findActiveDevice(string $serialNumber): ?BiometricDevice
    {
        if ($serialNumber === '' || strlen($serialNumber) > 128) {
            return null;
        }

        $devices = BiometricDevice::query()
            ->where('serial_number', $serialNumber)
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->limit(2)
            ->get();

        return $devices->count() === 1 ? $devices->first() : null;
    }
}
