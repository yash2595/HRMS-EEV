<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Employees\SalaryDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SalaryDocumentController extends Controller
{
    public function index(Request $request, string $employee, SalaryDocumentService $documents): JsonResponse
    {
        return response()->json(['data' => $documents->index($this->actor($request), (int) $employee)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function uploadSlip(Request $request, string $employee, SalaryDocumentService $documents): JsonResponse
    {
        $data = $request->validate([
            'period_year' => ['required', 'integer', 'min:2000', 'max:2200'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'], 'file' => ['required', 'file', 'max:5120', 'mimes:pdf,png,jpg,jpeg'],
        ]);

        return response()->json(['data' => $documents->uploadSlip(
            $this->actor($request), (int) $employee, (int) $data['period_year'], (int) $data['period_month'], $request->file('file'),
        )], 201)->header('Cache-Control', 'private, no-store');
    }

    public function uploadForm16(Request $request, string $employee, SalaryDocumentService $documents): JsonResponse
    {
        $data = $request->validate([
            'assessment_year' => ['required', 'string', 'size:9', 'regex:/^\d{4}-\d{4}$/'],
            'file' => ['required', 'file', 'max:5120', 'mimes:pdf,png,jpg,jpeg'],
        ]);

        return response()->json(['data' => $documents->uploadForm16(
            $this->actor($request), (int) $employee, $data['assessment_year'], $request->file('file'),
        )], 201)->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $employee, string $kind, string $document, SalaryDocumentService $documents): Response
    {
        abort_unless(in_array($kind, ['slip', 'form16'], true), 404);
        $result = $documents->download($this->actor($request), (int) $employee, $kind, (int) $document);

        return response($result['content'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="salary-document-'.$document.'.'.$result['extension'].'"',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
