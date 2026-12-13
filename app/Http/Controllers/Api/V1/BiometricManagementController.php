<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricDeviceEmployeeMapping;
use App\Models\BiometricIngestionBatch;
use App\Models\BiometricIngestionRecord;
use App\Models\User;
use App\Services\Biometrics\AdmsDeviceSecretService;
use App\Services\Biometrics\BiometricAttendanceImportService;
use App\Services\Biometrics\BiometricDeviceCredentialService;
use App\Services\Biometrics\BiometricDeviceService;
use App\Services\Biometrics\BiometricIngestionService;
use App\Services\Biometrics\BiometricMappingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class BiometricManagementController extends Controller
{
    public function indexDevices(Request $request, BiometricDeviceService $devices): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $devices->devices($this->user($request), (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(fn (BiometricDevice $device): array => $this->deviceData($device), $page->items()),
            'meta' => $this->paginationMeta($page),
        ]);
    }

    public function storeDevice(Request $request, BiometricDeviceService $devices): JsonResponse
    {
        $device = $devices->register($this->user($request), $request->only([
            'office_id', 'code', 'name', 'manufacturer', 'model', 'serial_number', 'source_timezone',
        ]));

        // H3: the ADMS shared secret is shown ONCE here, at registration.
        // It is never stored in plaintext and never returned again — use
        // issueAdmsSecret to rotate it (which also shows it once).
        $response = ['data' => $this->deviceData($device)];
        $plaintext = $device->getAttribute('adms_secret_plaintext');
        if (is_string($plaintext) && $plaintext !== '') {
            $response['data']['adms_secret'] = $plaintext;
            $response['data']['adms_secret_warning'] = 'Store this secret now. It is shown once and cannot be retrieved again.';
        }

        return response()->json($response, 201);
    }

    public function issueAdmsSecret(Request $request, int $device, AdmsDeviceSecretService $secrets): JsonResponse
    {
        $issued = $secrets->issue($this->user($request), $device);

        return response()->json(['data' => [
            'device_id' => $device,
            'adms_secret' => $issued['secret'],
            'configured_at' => $issued['configured_at'],
            'warning' => 'Store this secret now. It is shown once and cannot be retrieved again.',
        ]], 201)->header('Cache-Control', 'no-store');
    }

    public function showDevice(Request $request, int $device, BiometricDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $this->deviceData($devices->device($this->user($request), $device))]);
    }

    public function deviceHistory(Request $request, int $device, BiometricDeviceService $devices): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $devices->history($this->user($request), $device, (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(fn (object $event): array => $this->auditEventData($event), $page->items()),
            'meta' => $this->paginationMeta($page),
        ]);
    }

    public function updateDevice(Request $request, int $device, BiometricDeviceService $devices): JsonResponse
    {
        $updated = $devices->updateConfiguration($this->user($request), $device, $request->only([
            'name', 'manufacturer', 'model', 'serial_number', 'source_timezone', 'status',
        ]));

        return response()->json(['data' => $this->deviceData($updated)]);
    }

    public function archiveDevice(Request $request, int $device, BiometricDeviceService $devices): JsonResponse
    {
        return response()->json(['data' => $this->deviceData($devices->archive($this->user($request), $device))]);
    }

    public function rotateCredential(Request $request, int $device, BiometricDeviceCredentialService $credentials): JsonResponse
    {
        $credential = $credentials->rotate($this->user($request), $device);

        return response()->json(['data' => $credential], 201)->header('Cache-Control', 'no-store');
    }

    public function revokeCredentials(Request $request, int $device, BiometricDeviceCredentialService $credentials): JsonResponse
    {
        return response()->json(['data' => [
            'revoked_count' => $credentials->revoke($this->user($request), $device),
        ]]);
    }

    public function mappingHistory(Request $request, int $device, BiometricMappingService $mappings): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $mappings->history($this->user($request), $device, (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(fn ($mapping): array => $this->mappingData($mapping), $page->items()),
            'meta' => $this->paginationMeta($page),
        ]);
    }

    public function assignMapping(Request $request, int $device, BiometricMappingService $mappings): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'],
            'external_employee_identifier' => ['required', 'string', 'max:128'],
            'effective_from' => ['required', 'date_format:Y-m-d\\TH:i:s\\Z'],
            'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d\\TH:i:s\\Z', 'after:effective_from'],
        ]);
        $record = $mappings->assign(
            $this->user($request),
            $device,
            (int) $data['employee_id'],
            $data['external_employee_identifier'],
            str_replace('T', ' ', substr($data['effective_from'], 0, 19)),
            isset($data['effective_to']) ? str_replace('T', ' ', substr($data['effective_to'], 0, 19)) : null,
        );

        return response()->json(['data' => $this->mappingData($record)], 201);
    }

    public function cancelMapping(Request $request, int $mapping, BiometricMappingService $mappings): JsonResponse
    {
        return response()->json(['data' => $this->mappingData($mappings->cancelScheduled($this->user($request), $mapping))]);
    }

    public function previewImport(Request $request, int $device, BiometricAttendanceImportService $imports): JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,xlsx']]);
        $file = $data['file'];
        abort_unless($file instanceof UploadedFile, 422);

        return response()->json(['data' => $imports->preview($this->user($request), $device, $file)], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function confirmImport(Request $request, int $device, BiometricAttendanceImportService $imports): JsonResponse
    {
        $data = $request->validate([
            'preview_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,xlsx'],
        ]);
        $file = $data['file'];
        abort_unless($file instanceof UploadedFile, 422);
        $batch = $imports->confirm($this->user($request), $device, $data['preview_key'], $file);

        if ($batch->status === 'cancelled' && $batch->last_error_code === 'preview_expired') {
            return response()->json(['message' => 'This import preview has expired. Create a new preview.'], 410);
        }

        return response()->json(['data' => $this->batchData($batch)]);
    }

    public function indexBatches(Request $request, int $device, BiometricIngestionService $ingestion): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $ingestion->batches($this->user($request), $device, (int) ($filters['per_page'] ?? 20));

        return response()->json([
            'data' => array_map(fn (BiometricIngestionBatch $batch): array => $this->batchData($batch), $page->items()),
            'meta' => $this->paginationMeta($page),
        ]);
    }

    public function showBatch(Request $request, int $batch, BiometricIngestionService $ingestion): JsonResponse
    {
        $record = $ingestion->batch($this->user($request), $batch);

        return response()->json([
            'data' => $this->batchData($record),
            'records' => $record->records->map(fn (BiometricIngestionRecord $row): array => $this->ingestionRecordData($row))->all(),
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function deviceData(BiometricDevice $device): array
    {
        $data = $device->only([
            'id', 'office_id', 'code', 'name', 'manufacturer', 'model', 'serial_number', 'source_timezone',
            'status', 'last_seen_at', 'last_synced_at', 'archived_at', 'created_at', 'updated_at',
        ]);
        // H3: only whether a secret is configured — never the secret itself.
        $data['adms_secret_configured'] = is_string($device->api_secret_encrypted) && $device->api_secret_encrypted !== '';

        return $data;
    }

    private function mappingData(BiometricDeviceEmployeeMapping $mapping): array
    {
        return $mapping->only([
            'id', 'device_id', 'employee_id', 'assigned_by_user_id', 'external_employee_identifier',
            'effective_from', 'effective_to', 'status', 'created_at', 'updated_at',
        ]);
    }

    private function batchData(BiometricIngestionBatch $batch): array
    {
        return $batch->only([
            'id', 'device_id', 'issued_by_user_id', 'source', 'status', 'records_seen', 'records_accepted',
            'records_unmapped', 'records_duplicate', 'records_ambiguous', 'records_rejected', 'retry_count',
            'last_error_code', 'started_at', 'completed_at', 'created_at', 'updated_at',
        ]);
    }

    private function ingestionRecordData(BiometricIngestionRecord $record): array
    {
        return $record->only(['id', 'row_number', 'occurred_at_utc', 'source_event_type', 'result', 'safe_error_code', 'created_at']);
    }

    private function auditEventData(object $event): array
    {
        $before = is_string($event->before_state) ? json_decode($event->before_state, true) : null;
        $after = is_string($event->after_state) ? json_decode($event->after_state, true) : null;

        return [
            'id' => (int) $event->id,
            'actor_user_id' => $event->actor_user_id === null ? null : (int) $event->actor_user_id,
            'action' => (string) $event->action,
            'before' => is_array($before) ? $before : null,
            'after' => is_array($after) ? $after : null,
            'occurred_at_utc' => (string) $event->occurred_at_utc,
        ];
    }

    private function paginationMeta($page): array
    {
        return ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
