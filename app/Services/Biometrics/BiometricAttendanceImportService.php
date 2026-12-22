<?php

namespace App\Services\Biometrics;

use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Models\User;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class BiometricAttendanceImportService
{
    private const PREVIEW_TTL_MINUTES = 20;

    public function __construct(
        private readonly BiometricAttendanceFileParser $parser,
        private readonly BiometricAuthorizationService $authorization,
        private readonly BiometricIngestionService $ingestion,
        private readonly BiometricTimestampNormalizer $timestamps,
    ) {}

    /** @return array{batch_id: int, preview_key: string, expires_at: string, rows_seen: int, rows_valid: int, rows_invalid: int, preview_rows: list<array{row_number: int, timestamp: ?string, timezone: ?string, event_type: ?string, employee_identifier_present: bool, error_code: ?string}>, preview_truncated: bool, row_errors: list<array{row_number: int, error_code: string}>, row_errors_truncated: bool} */
    public function preview(User $actor, int $deviceId, UploadedFile $file): array
    {
        $device = $this->authorizedDevice($actor, $deviceId);
        $records = $this->normalizeRows($this->parser->parse($file));
        $errors = [];
        $previewRows = [];

        foreach ($records as $offset => $record) {
            $errorCode = $this->rowError($record, $device, $actor);
            $rowNumber = (int) ($record['__file_row_number'] ?? $offset + 2);
            $previewRows[] = [
                'row_number' => $rowNumber,
                'timestamp' => is_string($record['timestamp'] ?? null) ? $record['timestamp'] : null,
                'timezone' => is_string($record['timezone'] ?? null) ? $record['timezone'] : $device->source_timezone,
                'event_type' => is_string($record['event_type'] ?? null) ? $record['event_type'] : null,
                'employee_identifier_present' => is_string($record['employee_identifier'] ?? null) && $record['employee_identifier'] !== '',
                'missing_clock_out' => ($record['__missing_clock_out'] ?? false) === true,
                'missing_clock_in' => ($record['__missing_clock_in'] ?? false) === true,
                'warning_code' => ($record['__missing_clock_out'] ?? false) === true
                    ? 'missing_clock_out'
                    : (($record['__missing_clock_in'] ?? false) === true ? 'missing_clock_in' : null),
                'error_code' => $errorCode,
            ];
            if ($errorCode !== null) {
                $errors[] = [
                    'row_number' => $rowNumber,
                    'error_code' => $errorCode,
                ];
            }
        }

        $previewKey = bin2hex(random_bytes(32));
        $batch = $this->ingestion->queueManualPreview($actor, $deviceId, $previewKey, $records);
        $expiresAt = $batch->created_at->addMinutes(self::PREVIEW_TTL_MINUTES);

        return [
            'batch_id' => (int) $batch->getKey(),
            'preview_key' => $previewKey,
            'expires_at' => $expiresAt->toISOString(),
            'rows_seen' => count($records),
            'source_rows_seen' => count(array_unique(array_map(static fn (array $r): int => (int) ($r['__file_row_number'] ?? 0), $records))),
            'employees_seen' => count(array_unique(array_filter(array_map(static fn (array $r): ?string => is_string($r['employee_identifier'] ?? null) && $r['employee_identifier'] !== '' ? $r['employee_identifier'] : null, $records)))),
            'punch_records' => count($records),
            'single_punch_rows' => count(array_filter($records, static fn (array $r): bool => ($r['__missing_clock_out'] ?? false) === true)),
            'missing_clock_out_rows' => count(array_filter($records, static fn (array $r): bool => ($r['__missing_clock_out'] ?? false) === true)),
            'missing_clock_in_rows' => count(array_filter($records, static fn (array $r): bool => ($r['__missing_clock_in'] ?? false) === true)),
            'rows_valid' => count($records) - count($errors),
            'rows_invalid' => count($errors),
            'preview_rows' => array_slice($previewRows, 0, 20),
            'preview_truncated' => count($previewRows) > 20,
            'row_errors' => array_slice($errors, 0, 100),
            'row_errors_truncated' => count($errors) > 100,
        ];
    }

    public function confirm(User $actor, int $deviceId, string $previewKey, UploadedFile $file): BiometricIngestionBatch
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $previewKey) !== 1) {
            throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required.']);
        }

        $this->authorizedDevice($actor, $deviceId);
        $records = $this->normalizeRows($this->parser->parse($file));

        return $this->ingestion->confirmManualPreview($actor, $deviceId, $previewKey, $records);
    }

    private function authorizedDevice(User $actor, int $deviceId): BiometricDevice
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return $device;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function normalizeRows(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach (['timezone', 'event_type', 'source_record_id'] as $optionalField) {
                if (isset($row[$optionalField]) && is_string($row[$optionalField]) && trim($row[$optionalField]) === '') {
                    $row[$optionalField] = null;
                }
            }
        }
        unset($row);

        return $rows;
    }

    /** @param array<string, mixed> $record */
    private function rowError(array $record, BiometricDevice $device, User $actor): ?string
    {
        if (isset($record['__file_error'])) {
            return is_string($record['__file_error']) ? $record['__file_error'] : 'invalid_file_row';
        }

        $identifier = $record['employee_identifier'] ?? null;
        if (! is_string($identifier) || $identifier === '' || strlen($identifier) > 128
            || trim($identifier) !== $identifier || preg_match('/\A[ -~]+\z/', $identifier) !== 1) {
            return 'invalid_employee_identifier';
        }

        $timestamp = $record['timestamp'] ?? null;
        if (! is_string($timestamp) || $timestamp === '' || strlen($timestamp) > 64
            || preg_match('/\A[ -~]+\z/', $timestamp) !== 1) {
            return 'invalid_timestamp_value';
        }

        $timezone = $record['timezone'] ?? $device->source_timezone;
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return 'invalid_timezone_value';
        }

        $sourceId = $record['source_record_id'] ?? null;
        if ($sourceId !== null && (! is_string($sourceId) || $sourceId === '' || strlen($sourceId) > 191
            || trim($sourceId) !== $sourceId || preg_match('/\A[ -~]+\z/', $sourceId) !== 1)) {
            return 'invalid_source_record_identifier';
        }

        $eventType = $record['event_type'] ?? null;
        if ($eventType !== null && (! is_string($eventType) || $eventType === '' || strlen($eventType) > 32
            || trim($eventType) !== $eventType || preg_match('/\A[ -~]+\z/', $eventType) !== 1)) {
            return 'invalid_event_type';
        }

        try {
            $this->timestamps->normalize($timestamp, $timezone);
        } catch (InvalidArgumentException) {
            return 'invalid_source_timestamp';
        }

        // Dry-run the confirm checks (batch A2): unknown employee ID,
        // outside the actor's scope and future punches are invalid at
        // preview time, so rows_valid is the confirm-accepted count.
        return $this->ingestion->previewRecordError($actor, $device, $record);
    }
}
