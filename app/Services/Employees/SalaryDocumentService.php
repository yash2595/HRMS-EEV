<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SalaryDocumentService
{
    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly EmployeeDocumentService $documents,
        private readonly OrganizationAudit $audit,
    ) {}

    public function uploadSlip(User $actor, int $employeeId, int $year, int $month, UploadedFile $file): array
    {
        $employee = $this->uploadableEmployee($actor, $employeeId);
        $period = sprintf('%04d-%02d-01', $year, $month);
        if (DB::table('salary_slips')->where('employee_id', $employeeId)->where('period_year', $year)->where('period_month', $month)->exists()) {
            throw new ConflictHttpException('A salary slip already exists for that month. Use the approved correction process.');
        }
        $id = null;
        $this->documents->upload($actor, $employee, config('employee-documents.current_salary_slip_type'),
            $file, employmentEvidencePeriod: $period, managedSalaryDocument: true,
            onStored: function (EmployeeDocument $document, Employee $locked, User $lockedActor) use ($year, $month, &$id): void {
                if (DB::table('salary_slips')->where('employee_id', $locked->id)->where('period_year', $year)->where('period_month', $month)->exists()) {
                    throw new ConflictHttpException('A salary slip was added for that month while this upload was being processed.');
                }
                $monthStart = sprintf('%04d-%02d-01', $year, $month);
                $monthEnd = CarbonImmutable::createFromFormat('!Y-m-d', $monthStart, 'UTC')->endOfMonth()->toDateString();
                $salary = DB::table('employee_salary_records')->where('employee_id', $locked->id)
                    ->whereIn('status', ['active', 'superseded'])->where('effective_from', '<=', $monthEnd)
                    ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $monthStart))
                    ->orderByDesc('effective_from')->first(['id']);
                $id = DB::table('salary_slips')->insertGetId([
                    'employee_id' => $locked->id, 'employee_salary_record_id' => $salary?->id,
                    'uploaded_by_user_id' => $lockedActor->id, 'period_year' => $year, 'period_month' => $month,
                    'storage_disk' => $document->storage_disk, 'storage_key' => $document->storage_key,
                    'original_filename' => $document->original_filename, 'mime_type' => $document->mime_type,
                    'size_bytes' => $document->size_bytes, 'sha256' => $document->sha256,
                    'status' => 'available', 'uploaded_at_utc' => $document->uploaded_at_utc,
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($lockedActor, 'salary.slip.uploaded', 'salary_slip', $id, null,
                    ['employee_id' => $locked->id, 'period_year' => $year, 'period_month' => $month, 'document_id' => $document->id]);
            });

        app(WorkflowEventNotifier::class)->notifyEmployee($employeeId, 'salary.slip_uploaded', 'salary',
            'salary_slip', (int) $id, 'Salary slip available',
            sprintf('Your salary slip for %04d-%02d is now available to download from your salary page.', $year, $month),
            'salary-slip-'.$id);

        return $this->slip($id);
    }

    public function uploadForm16(User $actor, int $employeeId, string $assessmentYear, UploadedFile $file): array
    {
        $employee = $this->uploadableEmployee($actor, $employeeId);
        if (DB::table('form16_documents')->where('employee_id', $employeeId)->where('assessment_year', $assessmentYear)->exists()) {
            throw new ConflictHttpException('A tax certificate already exists for that assessment year. Use the approved correction process.');
        }
        $id = null;
        $this->documents->upload($actor, $employee, 'form16', $file, managedSalaryDocument: true,
            onStored: function (EmployeeDocument $document, Employee $locked, User $lockedActor) use ($assessmentYear, &$id): void {
                if (DB::table('form16_documents')->where('employee_id', $locked->id)->where('assessment_year', $assessmentYear)->exists()) {
                    throw new ConflictHttpException('A tax certificate was added for that assessment year while this upload was being processed.');
                }
                $id = DB::table('form16_documents')->insertGetId([
                    'employee_id' => $locked->id, 'uploaded_by_user_id' => $lockedActor->id,
                    'assessment_year' => $assessmentYear, 'storage_disk' => $document->storage_disk,
                    'storage_key' => $document->storage_key, 'original_filename' => $document->original_filename,
                    'size_bytes' => $document->size_bytes, 'sha256' => $document->sha256, 'status' => 'available',
                    'uploaded_at_utc' => $document->uploaded_at_utc, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->record($lockedActor, 'salary.form16.uploaded', 'form16_document', $id, null,
                    ['employee_id' => $locked->id, 'assessment_year' => $assessmentYear, 'document_id' => $document->id]);
            });

        return $this->form16($id);
    }

    public function index(User $actor, int $employeeId): array
    {
        $this->viewableEmployee($actor, $employeeId);

        return [
            'salary_slips' => DB::table('salary_slips')->where('employee_id', $employeeId)->where('status', 'available')
                ->orderByDesc('period_year')->orderByDesc('period_month')->limit(120)
                ->get(['id', 'period_year', 'period_month', 'employee_salary_record_id', 'mime_type', 'size_bytes', 'uploaded_at_utc'])
                ->map(fn (object $row): array => (array) $row)->all(),
            'form16_documents' => DB::table('form16_documents')->where('employee_id', $employeeId)->where('status', 'available')
                ->orderByDesc('assessment_year')->limit(30)->get(['id', 'assessment_year', 'size_bytes', 'uploaded_at_utc'])
                ->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    public function download(User $actor, int $employeeId, string $kind, int $id): array
    {
        $this->viewableEmployee($actor, $employeeId);
        $table = $kind === 'slip' ? 'salary_slips' : 'form16_documents';
        $row = DB::table($table)->where('id', $id)->where('employee_id', $employeeId)->where('status', 'available')->first();
        abort_if($row === null, 404);
        $document = EmployeeDocument::query()->where('employee_id', $employeeId)->where('storage_disk', $row->storage_disk)
            ->where('storage_key', $row->storage_key)->where('verification_status', '!=', 'rejected')->first();
        abort_if($document === null, 404);
        $employee = Employee::query()->findOrFail($employeeId);

        return ['content' => $this->documents->download($actor, $employee, $document), 'extension' => pathinfo($document->storage_key, PATHINFO_EXTENSION)];
    }

    private function uploadableEmployee(User $actor, int $employeeId): Employee
    {
        $employee = Employee::query()->whereKey($employeeId)->active()->whereNull('employment_ended_at')->first();
        abort_if($employee === null, 404);
        abort_unless($this->scope->containsEmployee($actor, 'employees.documents.salary.manage', $employeeId, ['organization'])
            && $this->scope->hasPermission($actor, 'employees.documents.upload.all'), 403);

        return $employee;
    }

    private function viewableEmployee(User $actor, int $employeeId): void
    {
        if ((int) $this->scope->activeEmployeeId($actor) === $employeeId) {
            abort_unless($this->scope->containsEmployee($actor, 'salary.records.view.own', $employeeId, ['self']), 403);

            return;
        }
        abort_unless($this->scope->containsEmployee($actor, 'salary.records.view.all', $employeeId, ['organization'])
            && $this->scope->hasPermission($actor, 'employees.documents.salary.manage'), 404);
    }

    private function slip(int $id): array
    {
        $row = DB::table('salary_slips')->where('id', $id)->first(['id', 'employee_id', 'period_year', 'period_month',
            'employee_salary_record_id', 'mime_type', 'size_bytes', 'status', 'uploaded_at_utc']);
        abort_if($row === null, 404);

        return (array) $row;
    }

    private function form16(int $id): array
    {
        $row = DB::table('form16_documents')->where('id', $id)->first(['id', 'employee_id', 'assessment_year', 'size_bytes', 'status', 'uploaded_at_utc']);
        abort_if($row === null, 404);

        return (array) $row;
    }
}
