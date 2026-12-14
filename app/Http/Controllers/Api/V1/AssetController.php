<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\AssetDocumentService;
use App\Services\Employees\AssetManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssetController extends Controller
{
    public function index(Request $request, AssetManagementService $assets): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($assets->index($this->actor($request), isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            (int) ($data['per_page'] ?? 30)));
    }

    public function store(Request $request, AssetManagementService $assets): JsonResponse
    {
        $data = $request->validate([
            'asset_tag' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:assets,asset_tag'],
            'asset_type' => ['required', 'string', 'max:80'], 'name' => ['required', 'string', 'max:160'],
            'office_id' => ['nullable', 'integer', 'min:1'], 'manufacturer' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'], 'serial_number' => ['nullable', 'string', 'max:120'],
            'purchased_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['prohibited'],
        ]);

        return response()->json(['data' => $assets->register($this->actor($request), $data)], 201);
    }

    public function issue(Request $request, string $asset, AssetManagementService $assets): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'condition_at_issue' => ['nullable', 'string', 'max:80'], 'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['prohibited'],
        ]);

        return response()->json(['data' => $assets->issue($this->actor($request), (int) $asset, $data)], 201);
    }

    public function transfer(Request $request, string $assignment, AssetManagementService $assets): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'min:1'], 'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'condition_at_return' => ['nullable', 'string', 'max:80'], 'condition_at_issue' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $assets->transfer($this->actor($request), (int) $assignment, $data)], 201);
    }

    public function return(Request $request, string $assignment, AssetManagementService $assets): JsonResponse
    {
        $data = $request->validate([
            'returned_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'condition_at_return' => ['nullable', 'string', 'max:80'],
            'status' => ['required', Rule::in(['returned', 'lost', 'cleared'])],
            'employee_exit_record_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $assets->return($this->actor($request), (int) $assignment, $data)]);
    }

    public function documents(Request $request, string $asset, AssetDocumentService $documents): JsonResponse
    {
        return response()->json(['data' => $documents->index($this->actor($request), (int) $asset)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function uploadDocument(Request $request, string $asset, AssetDocumentService $documents): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:190'],
            'document_kind' => ['sometimes', Rule::in(['supporting', 'invoice', 'warranty', 'handover', 'condition_photo', 'other'])],
            'file' => ['required', 'file', 'max:5120'],
        ]);

        return response()->json(['data' => $documents->upload(
            $this->actor($request), (int) $asset, $data['title'], $data['document_kind'] ?? 'supporting', $request->file('file'),
        )], 201)->header('Cache-Control', 'private, no-store');
    }

    public function downloadDocument(Request $request, string $asset, string $document, AssetDocumentService $documents): \Symfony\Component\HttpFoundation\Response
    {
        $result = $documents->download($this->actor($request), (int) $asset, (int) $document);

        return response($result['content'], 200, [
            'Content-Type' => $result['mime_type'],
            'Content-Disposition' => 'attachment; filename="asset-document-'.(int) $document.'.'.$result['extension'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
