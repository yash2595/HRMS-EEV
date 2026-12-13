<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Services\Employees\EmployeeDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeDocumentController extends Controller
{
    public function onboardingInventory(Request $request, EmployeeDocumentService $service)
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $service->onboardingInventory($request->user(), (int) ($data['per_page'] ?? 30));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function reviewQueue(Request $request, EmployeeDocumentService $service)
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $service->reviewQueue($request->user(), (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->items(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, Employee $employee, EmployeeDocumentService $service)
    {
        Gate::authorize('upload', [EmployeeDocument::class, $employee]);
        if (array_diff(array_keys($request->all()), ['document_type', 'file', 'employment_history_id', 'expected_document_id', 'employment_evidence_period', '_token']) !== []) {
            throw ValidationException::withMessages(['document' => 'Provide only approved upload fields.']);
        }
        $requestedType = $request->input('document_type');
        $employment = is_string($requestedType) && array_key_exists($requestedType, config('employee-documents.employment_evidence'));
        $salarySlip = in_array($requestedType, [
            config('employee-documents.salary_slip_type'), config('employee-documents.current_salary_slip_type'),
        ], true);
        $data = $request->validate([
            'document_type' => ['required', 'string', 'max:64'],
            'file' => ['required', 'file', 'max:5120', 'mimes:pdf,png,jpg,jpeg'],
            'employment_history_id' => [Rule::requiredIf($employment), Rule::prohibitedIf(! $employment), 'integer', 'min:1'],
            'expected_document_id' => [Rule::when($employment, ['present'], ['prohibited']), 'nullable', 'integer', 'min:1'],
            'employment_evidence_period' => [Rule::requiredIf($salarySlip), Rule::prohibitedIf(! $salarySlip), 'date_format:Y-m-d'],
        ]);
        $document = $service->upload($request->user(), $employee, $data['document_type'], $request->file('file'),
            isset($data['employment_history_id']) ? (int) $data['employment_history_id'] : null,
            isset($data['expected_document_id']) ? (int) $data['expected_document_id'] : null,
            isset($data['employment_evidence_period']) ? (string) $data['employment_evidence_period'] : null);

        return response()->json(['data' => [
            'id' => $document->id, 'document_type' => $document->document_type,
            'verification_status' => $document->verification_status, 'uploaded_at_utc' => $document->uploaded_at_utc,
            'employment_history_id' => $document->employment_history_id, 'supersedes_document_id' => $document->supersedes_document_id,
            'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
        ]], $document->wasRecentlyCreated ? 201 : 200)->header('Cache-Control', 'no-store');
    }

    public function employmentIndex(Request $request, int $record, EmployeeDocumentService $service)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);

        return response()->json(['data' => $service->employmentDocuments($request->user(), $record, (int) ($data['page'] ?? 1))])
            ->header('Cache-Control', 'no-store');
    }

    public function assignEmployment(Request $request, int $record, int $document, EmployeeDocumentService $service)
    {
        if (array_diff(array_keys($request->all()), ['_token']) !== []) {
            throw ValidationException::withMessages(['document' => 'Assignment accepts only the employer/document IDs in the route.']);
        }
        $linked = $service->assignEmployment($request->user(), $record, $document);

        return response()->json(['data' => [
            'id' => $linked->id, 'document_type' => $linked->document_type,
            'employment_history_id' => $linked->employment_history_id,
            'supersedes_document_id' => $linked->supersedes_document_id,
            'verification_status' => $linked->verification_status,
        ]])->header('Cache-Control', 'no-store');
    }

    public function employmentRequirements(Request $request, int $record, EmployeeDocumentService $service)
    {
        return response()->json(['data' => $service->employmentRequirements($request->user(), $record)])
            ->header('Cache-Control', 'no-store');
    }

    public function hrEmploymentRequirements(Request $request, Employee $employee, int $record, EmployeeDocumentService $service)
    {
        return response()->json(['data' => $service->employmentRequirements($request->user(), $record, $employee)])
            ->header('Cache-Control', 'no-store');
    }

    public function requestRequirementException(Request $request, int $record, string $requirement, EmployeeDocumentService $service)
    {
        if (array_diff(array_keys($request->all()), ['reason_code', 'due_date', '_token']) !== []) {
            throw ValidationException::withMessages(['requirement' => 'Provide only the approved exception reason and due date.']);
        }

        return response()->json(['data' => $service->requestEmploymentRequirementException(
            $request->user(), $record, $requirement, $request->all())], 201)->header('Cache-Control', 'no-store');
    }

    public function manageEmploymentRequirement(Request $request, Employee $employee, int $record, string $requirement, EmployeeDocumentService $service)
    {
        if (array_diff(array_keys($request->all()), [
            'applicability_status', 'onboarding_blocking', 'resolution_status', 'due_date',
            'evidence_document_id', 'decision_reason_code', '_token',
        ]) !== []) {
            throw ValidationException::withMessages(['requirement' => 'Provide only approved requirement review fields.']);
        }

        return response()->json(['data' => $service->manageEmploymentRequirement(
            $request->user(), $employee, $record, $requirement, $request->all())])->header('Cache-Control', 'no-store');
    }

    public function review(Request $request, Employee $employee, EmployeeDocument $document, EmployeeDocumentService $service)
    {
        if (array_diff(array_keys($request->all()), ['verification_status', 'decision_reason_code', '_token']) !== []) {
            throw ValidationException::withMessages(['document' => 'Provide only the review decision and reason code.']);
        }
        $data = $request->validate([
            'verification_status' => ['required', Rule::in(['verified', 'rejected'])],
            'decision_reason_code' => ['required', 'string', 'in:hr_approved,incorrect_employer,missing_pages,illegible,document_unavailable'],
        ]);
        $document = $service->reviewDocument($request->user(), $employee, $document, $data['verification_status'], $data['decision_reason_code']);

        return response()->json(['data' => [
            'id' => $document->id, 'document_type' => $document->document_type,
            'verification_status' => $document->verification_status, 'reviewed_at_utc' => $document->reviewed_at_utc,
        ]])->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, Employee $employee, EmployeeDocument $document, EmployeeDocumentService $service)
    {
        $content = $service->download($request->user(), $employee, $document);

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="document-'.$document->id.'.'.pathinfo($document->storage_key, PATHINFO_EXTENSION).'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
