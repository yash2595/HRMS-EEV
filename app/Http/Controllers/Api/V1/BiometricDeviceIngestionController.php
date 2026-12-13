<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BiometricDevice;
use App\Models\BiometricIngestionBatch;
use App\Services\Biometrics\BiometricIngestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BiometricDeviceIngestionController extends Controller
{
    public function store(Request $request, BiometricIngestionService $ingestion): JsonResponse
    {
        $data = $request->validate([
            'records' => ['required', 'array', 'max:500'],
            'records.*' => ['required', 'array'],
            'checkpoint_before' => ['sometimes', 'nullable', 'string', 'max:512'],
            'checkpoint_after' => ['sometimes', 'nullable', 'string', 'max:512'],
        ]);
        Validator::make(['idempotency_key' => $request->header('Idempotency-Key')], [
            'idempotency_key' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();

        $device = $request->attributes->get('biometric.device');
        abort_unless($device instanceof BiometricDevice, 401);
        $batch = $ingestion->ingestAutomaticBatch(
            (int) $device->getKey(),
            (string) $request->header('Idempotency-Key'),
            $data['records'],
            $data['checkpoint_before'] ?? null,
            $data['checkpoint_after'] ?? null,
        );

        return response()->json(['data' => $this->batchData($batch)]);
    }

    private function batchData(BiometricIngestionBatch $batch): array
    {
        return $batch->only([
            'id', 'device_id', 'source', 'status', 'records_seen', 'records_accepted', 'records_unmapped',
            'records_duplicate', 'records_ambiguous', 'records_rejected', 'retry_count', 'last_error_code',
            'started_at', 'completed_at', 'created_at',
        ]);
    }
}
