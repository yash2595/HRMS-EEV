<?php

namespace App\Services\Biometrics;

use App\Models\BiometricAttendancePunch;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\BiometricIngestionBatch;
use App\Models\BiometricIngestionRecord;
use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use App\Services\Employees\EmployeeOfficeAssignmentResolver;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class BiometricIngestionService
{
    private const MAX_RECORDS_PER_BATCH = 2000;

    private const MAX_RETRIES = 5;

    private const FILE_ROW_ERRORS = [
        'unexpected_column_count',
        'invalid_text_encoding',
        'formula_cell_not_supported',
        'invalid_cell_reference',
        'text_only_cells_required',
    ];

    public function __construct(
        private readonly BiometricAuthorizationService $authorization,
        private readonly BiometricTimestampNormalizer $timestamps,
        private readonly EmployeeOfficeAssignmentResolver $officeAssignments,
        private readonly BiometricAttendanceSessionSyncService $attendanceSync,
    ) {}

    public function ingestManualBatch(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        return $this->ingest('manual_import', $deviceId, $idempotencyKey, $records, $actor, null, null);
    }

    /** @param list<array<string, mixed>> $records Parsed rows from the guarded attendance file parser. */
    public function confirmManualPreview(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        return $this->ingest('manual_import', $deviceId, $idempotencyKey, $records, $actor, null, null, true, true);
    }

    public function queueManualPreview(User $actor, int $deviceId, string $idempotencyKey, array $records): BiometricIngestionBatch
    {
        Validator::make(['idempotency_key' => $idempotencyKey], [
            'idempotency_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();
        if (! array_is_list($records) || count($records) > self::MAX_RECORDS_PER_BATCH) {
            throw ValidationException::withMessages(['records' => 'A batch must be a list of no more than 2000 records.']);
        }

        $requestFingerprint = $this->requestFingerprint('manual_import', $records, null, null);

        return DB::transaction(function () use ($actor, $deviceId, $idempotencyKey, $records, $requestFingerprint): BiometricIngestionBatch {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $this->assertDeviceReady($device);
            $currentActor = $this->authorization->activeActor($actor);
            $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
            if (BiometricIngestionBatch::query()->where('device_id', $device->id)->where('idempotency_key', $idempotencyKey)->exists()) {
                throw ValidationException::withMessages(['preview_key' => 'The import preview key is already in use.']);
            }

            try {
                return BiometricIngestionBatch::query()->create([
                    'device_id' => $device->id,
                    'issued_by_user_id' => $currentActor->id,
                    'source' => 'manual_import',
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $requestFingerprint,
                    'status' => 'queued',
                    'records_seen' => count($records),
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['preview_key' => 'The import preview key is already in use.']);
            }
        }, 3);
    }

    public function isFuturePunch(CarbonImmutable $occurredAtUtc): bool
    {
        $skewSeconds = max(0, (int) config('biometric.future_punch_skew_seconds', 0));

        return $occurredAtUtc->greaterThan(CarbonImmutable::now('UTC')->addSeconds($skewSeconds));
    }

    /**
     * Import-preview dry run for one parsed row (batch A2): exactly the
     * checks confirm would apply — shape, timestamp, future punch,
     * employee resolution (device mapping or HRMS employee code) and
     * the actor's employee scope — without writing anything. Returns
     * the safe error code, or null when the row would be accepted, so
     * preview rows_valid matches confirm reality.
     *
     * @param  array<string, mixed>  $record
     */
    public function previewRecordError(User $actor, BiometricDevice $device, array $record): ?string
    {
        unset($record['__file_row_number'], $record['__file_error'], $record['__missing_clock_out'], $record['__missing_clock_in']);
        $data = $this->validatedEventFields($record, $device);
        if ($data['error'] !== null) {
            return $data['error'];
        }

        try {
            $occurredAt = CarbonImmutable::instance(
                $this->timestamps->normalize($data['original_timestamp'], $data['source_timezone']));
        } catch (\InvalidArgumentException) {
            return 'invalid_source_timestamp';
        }

        if ($this->isFuturePunch($occurredAt)) {
            return 'future_punch';
        }

        [$employee, , $mappingError] = $this->resolveMapping(
            $device, $data['external_employee_identifier'], $data['source_timezone'], $occurredAt, true);
        if ($mappingError !== null) {
            return $mappingError;
        }
        if ($employee === null) {
            return 'unknown_employee_identifier';
        }

        try {
            $this->authorization->assertEmployeeScope($actor, 'attendance.import', $device, $employee, $occurredAt);
        } catch (AuthorizationException) {
            return 'outside_authorized_scope';
        }

        return null;
    }

    public function batches(User $actor, int $deviceId, int $perPage = 20): LengthAwarePaginator
    {
        $device = BiometricDevice::query()->whereKey($deviceId)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return BiometricIngestionBatch::query()->where('device_id', $device->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    public function batch(User $actor, int $batchId): BiometricIngestionBatch
    {
        // Eager-load constraints receive the relation (HasMany), not the query builder.
        $batch = BiometricIngestionBatch::query()->with(['records' => fn (HasMany $records) => $records->orderBy('row_number')])
            ->whereKey($batchId)->firstOrFail();
        $device = BiometricDevice::query()->whereKey($batch->device_id)->firstOrFail();
        $currentActor = $this->authorization->activeActor($actor);
        $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);

        return $batch;
    }

    /** Process an agent batch; HTTP callers must pass through biometric device authentication middleware. */
    public function ingestAutomaticBatch(int $deviceId, string $idempotencyKey, array $records, ?string $checkpointBefore = null, ?string $checkpointAfter = null): BiometricIngestionBatch
    {
        Validator::make([
            'checkpoint_before' => $checkpointBefore,
            'checkpoint_after' => $checkpointAfter,
        ], [
            'checkpoint_before' => ['nullable', 'string', 'max:512', 'regex:/\A[ -~]+\z/'],
            'checkpoint_after' => ['nullable', 'string', 'max:512', 'regex:/\A[ -~]+\z/'],
        ])->validate();

        return $this->ingest('automatic_sync', $deviceId, $idempotencyKey, $records, null, $checkpointBefore, $checkpointAfter);
    }

    private function ingest(string $source, int $deviceId, string $idempotencyKey, array $records, ?User $actor, ?string $checkpointBefore, ?string $checkpointAfter, bool $parsedUpload = false, bool $requireQueuedPreview = false): BiometricIngestionBatch
    {
        Validator::make(['idempotency_key' => $idempotencyKey], [
            'idempotency_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        if (! array_is_list($records) || count($records) > self::MAX_RECORDS_PER_BATCH) {
            throw ValidationException::withMessages(['records' => 'A batch must be a list of no more than 2000 records.']);
        }

        $requestFingerprint = $this->requestFingerprint($source, $records, $checkpointBefore, $checkpointAfter);
        [$batchId, $shouldProcess] = $this->beginBatch(
            $source,
            $deviceId,
            $idempotencyKey,
            $requestFingerprint,
            count($records),
            $actor,
            $checkpointBefore,
            $checkpointAfter,
            $requireQueuedPreview,
        );

        if (! $shouldProcess) {
            return BiometricIngestionBatch::query()->findOrFail($batchId);
        }

        try {
            DB::transaction(function () use ($batchId, $deviceId, $source, $records, $actor, $parsedUpload): void {
                $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
                $batch = BiometricIngestionBatch::query()->whereKey($batchId)->lockForUpdate()->firstOrFail();

                if ($batch->status !== 'processing') {
                    return;
                }
                if ($device->status !== 'active' || $device->archived_at !== null || ! $this->officeIsActive($device->office_id)) {
                    throw new AuthorizationException('The biometric device is unavailable.');
                }

                $currentActor = null;
                if ($source === 'manual_import') {
                    $currentActor = $this->authorization->activeActor($actor);
                    $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
                }

                $counts = [
                    'accepted' => 0,
                    'unmapped' => 0,
                    'duplicate' => 0,
                    'ambiguous_duplicate' => 0,
                    'rejected' => 0,
                ];

                // Punch pairing is order-sensitive (1st=in, 2nd=out, ...),
                // so process chronologically even if a device/file batch
                // arrives shuffled. Original row numbers are preserved.
                foreach ($this->chronologicalOrder($records, $device) as [$offset, $input]) {
                    $this->processRecord($batch, $device, $input, $offset + 1, $currentActor, $counts, $parsedUpload, $source);
                }

                $now = CarbonImmutable::now('UTC');
                $batch->records_seen = count($records);
                $batch->records_accepted = $counts['accepted'];
                $batch->records_unmapped = $counts['unmapped'];
                $batch->records_duplicate = $counts['duplicate'];
                $batch->records_ambiguous = $counts['ambiguous_duplicate'];
                $batch->records_rejected = $counts['rejected'];
                $batch->status = $counts['rejected'] > 0 ? 'completed_with_errors' : 'completed';
                $batch->last_error_code = $counts['rejected'] > 0 ? 'records_rejected' : null;
                $batch->completed_at = $now;
                $batch->retry_after = null;
                $batch->save();

                if ($source === 'automatic_sync') {
                    $device->last_seen_at = $now;
                    $device->last_synced_at = $now;
                    $device->save();
                }
            }, 3);
        } catch (Throwable $exception) {
            $this->markBatchFailed($batchId, $this->safeFailureCode($exception));

            if ($exception instanceof AuthorizationException) {
                throw $exception;
            }
            if (app()->environment('testing')) {
                throw $exception;
            }

            return BiometricIngestionBatch::query()->findOrFail($batchId);
        }

        return BiometricIngestionBatch::query()->findOrFail($batchId);
    }

    private function beginBatch(
        string $source,
        int $deviceId,
        string $idempotencyKey,
        string $requestFingerprint,
        int $recordCount,
        ?User $actor,
        ?string $checkpointBefore,
        ?string $checkpointAfter,
        bool $requireQueuedPreview,
    ): array {
        return DB::transaction(function () use ($source, $deviceId, $idempotencyKey, $requestFingerprint, $recordCount, $actor, $checkpointBefore, $checkpointAfter, $requireQueuedPreview): array {
            $device = BiometricDevice::query()->whereKey($deviceId)->lockForUpdate()->firstOrFail();
            $this->assertDeviceReady($device);

            $currentActor = null;
            if ($source === 'manual_import') {
                $currentActor = $this->authorization->activeActor($actor);
                $this->authorization->assertDeviceScope($currentActor, 'attendance.import', $device);
            }

            $batch = BiometricIngestionBatch::query()
                ->where('device_id', $device->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($batch !== null) {
                if ($batch->source !== $source || ! hash_equals($batch->request_fingerprint, $requestFingerprint)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for a different request.']);
                }
                if ($source === 'manual_import' && (int) $batch->issued_by_user_id !== (int) $currentActor->id) {
                    throw new AuthorizationException('The batch is outside the acting account scope.');
                }
                if ($requireQueuedPreview && $batch->status === 'queued' && $batch->source !== 'manual_import') {
                    throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required before confirmation.']);
                }
                if ($batch->status === 'queued' && $batch->source === 'manual_import'
                    && $batch->created_at->lessThan(CarbonImmutable::now('UTC')->subMinutes(20))) {
                    $expiredAt = CarbonImmutable::now('UTC');
                    $batch->status = 'cancelled';
                    $batch->started_at = $expiredAt;
                    $batch->completed_at = $expiredAt;
                    $batch->last_error_code = 'preview_expired';
                    $batch->save();

                    return [$batch->id, false];
                }
                if (in_array($batch->status, ['completed', 'completed_with_errors', 'processing', 'cancelled'], true)) {
                    return [$batch->id, false];
                }
                if ($batch->status === 'failed') {
                    if ($batch->retry_count >= self::MAX_RETRIES || ($batch->retry_after !== null && $batch->retry_after->isFuture())) {
                        return [$batch->id, false];
                    }

                    $batch->status = 'processing';
                    $batch->started_at = CarbonImmutable::now('UTC');
                    $batch->completed_at = null;
                    $batch->retry_after = null;
                    $batch->last_error_code = null;
                    $batch->save();

                    return [$batch->id, true];
                }

                $batch->status = 'processing';
                $batch->started_at = CarbonImmutable::now('UTC');
                $batch->save();

                return [$batch->id, true];
            }

            if ($requireQueuedPreview) {
                throw ValidationException::withMessages(['preview_key' => 'A valid import preview is required before confirmation.']);
            }

            try {
                $batch = BiometricIngestionBatch::query()->create([
                    'device_id' => $device->id,
                    'issued_by_user_id' => $currentActor?->id,
                    'source' => $source,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $requestFingerprint,
                    'status' => 'processing',
                    'records_seen' => $recordCount,
                    'checkpoint_before' => $checkpointBefore,
                    'checkpoint_after' => $checkpointAfter,
                    'started_at' => CarbonImmutable::now('UTC'),
                ]);
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '23000') {
                    throw $exception;
                }

                throw ValidationException::withMessages(['idempotency_key' => 'A batch with this key is already being processed.']);
            }

            return [$batch->id, true];
        }, 3);
    }

    /**
     * @param  list<mixed>  $records
     * @return list<array{0: int, 1: mixed}> [original offset, record] in punch-time order;
     *                                       records with no parseable timestamp keep
     *                                       their relative order at the end
     */
    private function chronologicalOrder(array $records, BiometricDevice $device): array
    {
        $keyed = [];
        foreach ($records as $offset => $input) {
            $sortKey = null;
            if (is_array($input) && is_string($input['timestamp'] ?? null)) {
                try {
                    $timezone = is_string($input['timezone'] ?? null) ? $input['timezone'] : (string) $device->source_timezone;
                    $sortKey = $this->timestamps->normalize($input['timestamp'], $timezone)->format('Y-m-d H:i:s.u');
                } catch (\InvalidArgumentException) {
                    $sortKey = null;
                }
            }
            $keyed[] = [$offset, $input, $sortKey];
        }

        // usort is stable: equal timestamps keep submission order.
        usort($keyed, static function (array $a, array $b): int {
            if ($a[2] === null || $b[2] === null) {
                return ($a[2] === null) <=> ($b[2] === null);
            }

            return strcmp($a[2], $b[2]);
        });

        return array_map(static fn (array $row): array => [$row[0], $row[1]], $keyed);
    }

    private function processRecord(BiometricIngestionBatch $batch, BiometricDevice $device, mixed $input, int $rowNumber, ?User $actor, array &$counts, bool $parsedUpload = false, string $source = 'automatic_sync'): void
    {
        $fileError = null;
        if ($parsedUpload && is_array($input)) {
            $sourceRow = filter_var($input['__file_row_number'] ?? null, FILTER_VALIDATE_INT);
            if ($sourceRow !== false && $sourceRow !== null && $sourceRow >= 2 && $sourceRow <= 1_048_576) {
                $rowNumber = $sourceRow;
            }
            $candidateError = $input['__file_error'] ?? null;
            if (is_string($candidateError) && in_array($candidateError, self::FILE_ROW_ERRORS, true)) {
                $fileError = $candidateError;
            }
            unset($input['__file_row_number'], $input['__file_error'], $input['__missing_clock_out'], $input['__missing_clock_in']);
        }
        $data = $fileError === null
            ? $this->validatedEventFields($input, $device)
            : [
                'source_record_id' => null,
                'external_employee_identifier' => null,
                'original_timestamp' => null,
                'source_timezone' => null,
                'source_event_type' => null,
                'error' => $fileError,
            ];
        $result = 'rejected';
        $safeError = $data['error'];
        $occurredAt = null;
        $employee = null;
        $mapping = null;
        $duplicateOfRecordId = null;
        $possibleDuplicatePunch = null;
        $fingerprint = null;

        if ($safeError === null) {
            try {
                $occurredAt = CarbonImmutable::instance($this->timestamps->normalize($data['original_timestamp'], $data['source_timezone']));
                $fingerprint = hash('sha256', implode("\0", [
                    $data['external_employee_identifier'],
                    $data['original_timestamp'],
                    $data['source_timezone'],
                    $data['source_event_type'] ?? '',
                ]));
            } catch (\InvalidArgumentException $exception) {
                $safeError = 'invalid_source_timestamp';
            }
        }

        // Future punch reject (batch A2): a punch ahead of server time
        // (configurable skew, default zero) is rejected, never stored
        // as a punch and never opens/closes a session.
        if ($safeError === null && $occurredAt !== null && $this->isFuturePunch($occurredAt)) {
            $safeError = 'future_punch';
        }

        if ($safeError === null && $data['source_record_id'] !== null) {
            $existing = BiometricAttendancePunch::query()->with('ingestionRecord')
                ->where('device_id', $device->id)->where('source_record_id', $data['source_record_id'])
                ->lockForUpdate()->first();

            if ($existing !== null) {
                if (hash_equals((string) $existing->ingestionRecord?->event_fingerprint, (string) $fingerprint)) {
                    $result = 'duplicate';
                    $duplicateOfRecordId = $existing->ingestion_record_id;
                } else {
                    $safeError = 'source_identifier_conflict';
                }
            }
        }

        if ($safeError === null && $result !== 'duplicate') {
            [$employee, $mapping, $mappingError] = $this->resolveMapping($device, $data['external_employee_identifier'], $data['source_timezone'], $occurredAt, $source === 'manual_import');
            if ($mappingError !== null) {
                $safeError = $mappingError;
            } elseif ($employee === null) { // mapping may be null for manual employee-code import
                $result = 'unmapped';
            } elseif ($actor !== null) {
                try {
                    $this->authorization->assertEmployeeScope($actor, 'attendance.import', $device, $employee, $occurredAt);
                    $result = 'accepted';
                } catch (AuthorizationException) {
                    $employee = null;
                    $mapping = null;
                    $safeError = 'outside_authorized_scope';
                }
            } else {
                $result = 'accepted';
            }

            if ($safeError === null && $data['source_record_id'] === null) {
                $possibleDuplicatePunch = BiometricAttendancePunch::query()
                    ->join('biometric_ingestion_records', 'biometric_ingestion_records.id', '=', 'biometric_attendance_punches.ingestion_record_id')
                    ->where('biometric_attendance_punches.device_id', $device->id)
                    ->whereNull('biometric_attendance_punches.source_record_id')
                    ->where('biometric_ingestion_records.event_fingerprint', $fingerprint)
                    ->orderBy('biometric_attendance_punches.id')
                    ->lockForUpdate()
                    ->select('biometric_attendance_punches.*')
                    ->first();

                if ($possibleDuplicatePunch !== null) {
                    $result = 'ambiguous_duplicate';
                    $duplicateOfRecordId = $possibleDuplicatePunch->ingestion_record_id;
                }
            }
        }

        if ($safeError !== null) {
            $result = 'rejected';
            $employee = null;
            $mapping = null;
        }

        $record = BiometricIngestionRecord::query()->create([
            'batch_id' => $batch->id,
            'device_id' => $device->id,
            'row_number' => $rowNumber,
            'source_record_id' => $data['source_record_id'],
            'external_employee_identifier' => $data['external_employee_identifier'],
            'original_timestamp' => $data['original_timestamp'],
            'source_timezone' => $data['source_timezone'],
            'occurred_at_utc' => $occurredAt?->format('Y-m-d H:i:s.u'),
            'source_event_type' => $data['source_event_type'],
            'event_fingerprint' => $fingerprint,
            'employee_id' => $employee?->id,
            'mapping_id' => $mapping?->id,
            'result' => $result,
            'duplicate_of_record_id' => $duplicateOfRecordId,
            'safe_error_code' => $safeError,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        if (in_array($result, ['accepted', 'unmapped', 'ambiguous_duplicate'], true)) {
            $punch = BiometricAttendancePunch::query()->forceCreate([
                'ingestion_record_id' => $record->id,
                'device_id' => $device->id,
                'employee_id' => $employee?->id,
                'mapping_id' => $mapping?->id,
                'source_record_id' => $data['source_record_id'],
                'occurred_at_utc' => $occurredAt?->format('Y-m-d H:i:s.u'),
                'classification' => $result,
                'possible_duplicate_of_punch_id' => $possibleDuplicatePunch?->id,
                'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            if ($result === 'accepted' && $employee !== null && $occurredAt !== null) {
                $this->attendanceSync->syncAcceptedPunch(
                    $punch,
                    $device,
                    $employee,
                    $occurredAt,
                    $data['source_event_type'],
                    $source === 'manual_import',
                );
            } elseif ($result === 'ambiguous_duplicate' && $employee !== null && $occurredAt !== null) {
                $this->attendanceSync->refreshAfterSourceChange($employee, $occurredAt);
            }
        }

        $counts[$result]++;
    }

    private function validatedEventFields(mixed $input, BiometricDevice $device): array
    {
        $empty = [
            'source_record_id' => null,
            'external_employee_identifier' => null,
            'original_timestamp' => null,
            'source_timezone' => null,
            'source_event_type' => null,
            'error' => 'invalid_record_shape',
        ];

        if (! is_array($input)) {
            return $empty;
        }

        $allowed = ['source_record_id', 'employee_identifier', 'timestamp', 'timezone', 'event_type'];
        $unknownFields = array_diff(array_keys($input), $allowed);
        $data = [
            'source_record_id' => $this->validAsciiField($input['source_record_id'] ?? null, 191, false),
            'external_employee_identifier' => $this->validAsciiField($input['employee_identifier'] ?? null, 128, true),
            'original_timestamp' => $this->validTextField($input['timestamp'] ?? null, 64, true),
            'source_timezone' => $this->validTextField($input['timezone'] ?? $device->source_timezone, 64, true),
            'source_event_type' => $this->validAsciiField($input['event_type'] ?? null, 32, false),
            'error' => null,
        ];

        if ($unknownFields !== []) {
            $data['error'] = 'unexpected_record_fields';
        } elseif ($data['external_employee_identifier'] === null) {
            $data['error'] = 'invalid_employee_identifier';
        } elseif ($data['original_timestamp'] === null) {
            $data['error'] = 'invalid_timestamp_value';
        } elseif ($data['source_timezone'] === null) {
            $data['error'] = 'invalid_timezone_value';
        } elseif (isset($input['source_record_id']) && $input['source_record_id'] !== null && $data['source_record_id'] === null) {
            $data['error'] = 'invalid_source_record_identifier';
        } elseif (isset($input['event_type']) && $input['event_type'] !== null && $data['source_event_type'] === null) {
            $data['error'] = 'invalid_event_type';
        }

        return $data;
    }

    private function validAsciiField(mixed $value, int $maxLength, bool $required): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value) || $value === '' || strlen($value) > $maxLength
            || trim($value) !== $value || preg_match('/\A[ -~]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function validTextField(mixed $value, int $maxLength, bool $required): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value) || $value === '' || strlen($value) > $maxLength
            || preg_match('/\A[\x20-\x7E]+\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function resolveMapping(BiometricDevice $device, string $externalIdentifier, string $sourceTimezone, CarbonImmutable $occurredAt, bool $allowEmployeeNumber = false): array
    {
        $mappings = BiometricDeviceEmployeeMapping::query()
            ->with('employee.designation')
            ->where('device_id', $device->id)
            ->whereRaw('LOWER(external_employee_identifier) = ?', [mb_strtolower(trim($externalIdentifier))])
            ->where('status', '!=', 'cancelled')
            ->where('effective_from', '<=', $occurredAt->format('Y-m-d H:i:s.u'))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $occurredAt->format('Y-m-d H:i:s.u')))
            ->orderBy('id')->limit(2)->get();

        if ($mappings->count() > 1) {
            return [null, null, 'conflicting_employee_mappings'];
        }
        if ($mappings->isEmpty()) {
            // Manager Excel files normally carry the HRMS employee code
            // (e.g. EEV-003), not a device mapping id. For manual import
            // only, resolve that code directly (office + employment-date
            // checks below still apply, and the actor's scope is checked
            // by the caller). Automatic device sync never falls back.
            if ($allowEmployeeNumber) {
                $byNumber = Employee::query()->with('designation')
                    ->whereRaw('LOWER(employee_number) = ?', [mb_strtolower(trim($externalIdentifier))])
                    ->orderBy('id')->limit(2)->get();
                if ($byNumber->count() > 1) {
                    return [null, null, 'conflicting_employee_mappings'];
                }
                if ($byNumber->count() === 1) {
                    $employee = $byNumber->first();
                    if ($this->officeAssignments->officeIdAt($employee, $occurredAt) !== (int) $device->office_id) {
                        return [null, null, 'mapping_employee_scope_conflict'];
                    }
                    $sourceDate = $occurredAt->setTimezone(new DateTimeZone($sourceTimezone))->toDateString();
                    if ($sourceDate < $employee->employment_started_at->toDateString()
                        || ($employee->employment_ended_at !== null && $sourceDate > $employee->employment_ended_at->toDateString())
                        || ($employee->archived_at !== null && $occurredAt->greaterThan($employee->archived_at))) {
                        return [null, null, null];
                    }

                    return [$employee, null, null];
                }
            }

            return [null, null, null];
        }

        $mapping = $mappings->first();
        $employee = $mapping->employee;
        if ($employee === null || $this->officeAssignments->officeIdAt($employee, $occurredAt) !== (int) $device->office_id) {
            return [null, null, 'mapping_employee_scope_conflict'];
        }

        $sourceDate = $occurredAt->setTimezone(new DateTimeZone($sourceTimezone))->toDateString();
        if ($sourceDate < $employee->employment_started_at->toDateString()
            || ($employee->employment_ended_at !== null && $sourceDate > $employee->employment_ended_at->toDateString())
            || ($employee->archived_at !== null && $occurredAt->greaterThan($employee->archived_at))) {
            return [null, null, null];
        }

        return [$employee, $mapping, null];
    }

    private function requestFingerprint(string $source, array $records, ?string $checkpointBefore, ?string $checkpointAfter): string
    {
        try {
            $encoded = json_encode([$source, $records, $checkpointBefore, $checkpointAfter], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            throw ValidationException::withMessages(['records' => 'The batch payload is invalid.']);
        }

        if (strlen($encoded) > 1048576) {
            throw ValidationException::withMessages(['records' => 'The batch payload exceeds the supported size.']);
        }

        return hash('sha256', $encoded);
    }

    private function safeFailureCode(Throwable $exception): string
    {
        if ($exception instanceof QueryException) {
            $sqlState = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $exception->getCode()));

            return $sqlState === '' ? 'database_operation_failed' : 'database_'.$sqlState;
        }
        if ($exception instanceof AuthorizationException) {
            return 'authorization_revoked';
        }

        $classParts = explode('\\', $exception::class);
        $class = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', end($classParts)));

        return 'failure_'.$class;
    }

    private function markBatchFailed(int $batchId, string $safeErrorCode): void
    {
        try {
            DB::transaction(function () use ($batchId, $safeErrorCode): void {
                $batch = BiometricIngestionBatch::query()->whereKey($batchId)->lockForUpdate()->first();
                if ($batch === null || $batch->status !== 'processing') {
                    return;
                }

                $attempt = min((int) $batch->retry_count + 1, self::MAX_RETRIES);
                $delaySeconds = min(60 * (2 ** max(0, $attempt - 1)), 3600);
                $batch->status = 'failed';
                $batch->retry_count = $attempt;
                $batch->retry_after = CarbonImmutable::now('UTC')->addSeconds($delaySeconds);
                $batch->completed_at = CarbonImmutable::now('UTC');
                $batch->last_error_code = $safeErrorCode;
                $batch->save();
            }, 3);
        } catch (Throwable) {
            // The original failure is returned through the batch state when the database is available.
        }
    }

    private function assertDeviceReady(BiometricDevice $device): void
    {
        if ($device->status !== 'active' || $device->archived_at !== null || ! $this->officeIsActive($device->office_id)) {
            throw ValidationException::withMessages(['device' => 'An active biometric device and office are required.']);
        }
    }

    private function officeIsActive(int $officeId): bool
    {
        return Office::query()->whereKey($officeId)->where('status', 'active')->exists();
    }
}
