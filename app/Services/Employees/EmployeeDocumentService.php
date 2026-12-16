<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class EmployeeDocumentService
{
    public function __construct(
        private readonly EmployeeDocumentValidator $validator,
        private readonly DocumentMalwareScanner $scanner,
        private readonly OrganizationAudit $audit,
        private readonly EmployeeDocumentMediaStore $mediaStore,
    ) {}

    public function upload(
        User $actor, Employee $employee, string $type, UploadedFile $file,
        ?int $employmentHistoryId = null, ?int $expectedDocumentId = null, ?string $employmentEvidencePeriod = null,
        bool $managedSalaryDocument = false, ?Closure $onStored = null,
    ): EmployeeDocument {
        Gate::forUser($actor)->authorize('upload', [EmployeeDocument::class, $employee]);
        if (! in_array($type, config('employee-documents.types'), true)) {
            throw ValidationException::withMessages(['document_type' => 'Select a supported document type.']);
        }
        $currentSalaryDocument = in_array($type, ['salary_slip', 'form16'], true);
        if ($currentSalaryDocument) {
            abort_unless($managedSalaryDocument, 403);
            Gate::forUser($actor)->authorize('uploadCurrentSalary', [EmployeeDocument::class, $employee]);
        }
        $salarySlip = $type === config('employee-documents.salary_slip_type');
        $salarySlipDocument = $salarySlip || $type === config('employee-documents.current_salary_slip_type');
        if (in_array($type, config('employee-documents.salary_evidence_types', []), true)) {
            Gate::forUser($actor)->authorize('uploadSalary', [EmployeeDocument::class, $employee]);
        }
        if ($salarySlipDocument) {
            $periodParts = $employmentEvidencePeriod === null ? [] : array_map('intval', explode('-', $employmentEvidencePeriod));
            if ($employmentEvidencePeriod === null || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $employmentEvidencePeriod)
                || count($periodParts) !== 3 || ! checkdate($periodParts[1], $periodParts[2], $periodParts[0])) {
                throw ValidationException::withMessages(['employment_evidence_period' => 'Choose the first day of the salary slip month.']);
            }
        } elseif ($employmentEvidencePeriod !== null) {
            throw ValidationException::withMessages(['employment_evidence_period' => 'A pay month is accepted only for a salary slip.']);
        }
        // Reject outer transactions: compensation must follow the actual database commit.
        if (DB::transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $employment = array_key_exists($type, config('employee-documents.employment_evidence', []));
        $context = null;
        if ($employment) {
            if ($employmentHistoryId === null) {
                throw ValidationException::withMessages(['employment_history_id' => 'Select the saved employer for this employment document.']);
            }
            $context = $this->employmentContext($actor, $employee, $employmentHistoryId);
            if ($salarySlip) {
                $periodEnd = CarbonImmutable::createFromFormat('!Y-m-d', $employmentEvidencePeriod)->endOfMonth()->toDateString();
                if ($periodEnd < $context['employment_joined_on']
                    || ($context['employment_left_on'] !== null && $employmentEvidencePeriod > $context['employment_left_on'])) {
                    throw ValidationException::withMessages(['employment_evidence_period' => 'The pay month must overlap this employer period.']);
                }
            }
            if (in_array($type, config('employee-documents.latest_employer_evidence_types', []), true)
                && (int) ($context['latest_employment_history_id'] ?? 0) !== $employmentHistoryId) {
                throw ValidationException::withMessages(['employment_history_id' => 'This evidence must be linked to the confirmed latest employer.']);
            }
        } elseif ($employmentHistoryId !== null || $expectedDocumentId !== null) {
            throw ValidationException::withMessages(['employment_history_id' => 'Employer/version references are only accepted for employment evidence.']);
        }
        if ($type === 'passport_photo') {
            app(OnboardingPersonalInformation::class)->assertEditable($actor, $employee);
        }
        $info = $this->validator->inspect($file, $type === 'passport_photo' ? ['png', 'jpg', 'jpeg'] : null);
        $sourcePath = $file->getRealPath();
        $sourceHash = is_string($sourcePath) ? hash_file('sha256', $sourcePath) : false;
        if (! is_string($sourcePath) || ! is_file($sourcePath) || ! is_readable($sourcePath)
            || ! is_string($sourceHash) || ! hash_equals($info['hash'], $sourceHash)) {
            throw new ServiceUnavailableHttpException(null, 'Document scanning is unavailable.');
        }
        $this->scanner->assertClean($sourcePath);

        $key = 'employees/'.$employee->id.'/'.Str::uuid().'.'.$info['extension'];
        $disk = Storage::disk('private');
        $storageDisk = (string) config('employee-documents.storage_disk', 'private');
        if (! in_array($storageDisk, ['private', 'database'], true)) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $committed = false;
        try {
            if ($storageDisk === 'private') {
                $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']);
                if ($stored !== $key) {
                    throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
                }
                $storedHash = hash_file('sha256', $disk->path($key));
                if (! is_string($storedHash) || ! hash_equals($info['hash'], $storedHash)) {
                    throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
                }
            }
            $document = DB::transaction(function () use ($actor, $employee, $type, $key, $info, $employment, $employmentHistoryId, $expectedDocumentId, $employmentEvidencePeriod, $salarySlip, $context, $currentSalaryDocument, $onStored, $sourcePath, $storageDisk): EmployeeDocument {
                $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
                $lockedActor = User::query()->lockForUpdate()->findOrFail($actor->id);
                Gate::forUser($lockedActor)->authorize('upload', [EmployeeDocument::class, $locked]);
                if ($currentSalaryDocument) {
                    Gate::forUser($lockedActor)->authorize('uploadCurrentSalary', [EmployeeDocument::class, $locked]);
                }
                if (in_array($type, config('employee-documents.salary_evidence_types', []), true)) {
                    Gate::forUser($lockedActor)->authorize('uploadSalary', [EmployeeDocument::class, $locked]);
                }
                if ($type === 'passport_photo') {
                    app(OnboardingPersonalInformation::class)->assertEditable($lockedActor, $locked);
                }
                $query = EmployeeDocument::query()->where('employee_id', $locked->id)->where('document_type', $type);
                if ($employment) {
                    $currentContext = $this->employmentContext($lockedActor, $locked, $employmentHistoryId);
                    if ($context !== $currentContext) {
                        throw new ConflictHttpException('The employer or onboarding context changed during upload. Reload before retrying.');
                    }
                    $query->where('employment_history_id', $employmentHistoryId);
                    if ($salarySlip) {
                        $query->where('employment_evidence_period', $employmentEvidencePeriod);
                    } else {
                        $query->whereNull('employment_evidence_period');
                    }
                    if (in_array($type, config('employee-documents.latest_employer_evidence_types', []), true)) {
                        app(OnboardingEmploymentHistoryService::class)->assertReadyForSubmission($locked);
                        if ((int) $currentContext['latest_employment_history_id'] !== $employmentHistoryId) {
                            throw new ConflictHttpException('The confirmed latest employer changed. Reload before uploading this evidence.');
                        }
                    }
                }
                $previous = $query->orderByDesc('id')->lockForUpdate()->first();
                if ($employment) {
                    if ($previous !== null && $previous->supersedes_document_id !== null
                        && $previous->supersedes_document_id >= $previous->id) {
                        throw new ConflictHttpException('The document version history needs review.');
                    }
                    $sameContent = $previous !== null && is_string($previous->sha256)
                        && hash_equals($previous->sha256, $info['hash']) && $previous->size_bytes === $info['bytes'];
                    $matchesHead = $expectedDocumentId === ($previous === null ? null : (int) $previous->id);
                    $retryOfCurrent = $sameContent && $previous->supersedes_document_id === $expectedDocumentId;
                    if (! $matchesHead && ! $retryOfCurrent) {
                        throw new ConflictHttpException('The current document version changed. Reload before uploading a replacement.');
                    }
                    if ($sameContent) {
                        if ($previous->verification_status === 'rejected') {
                            throw ValidationException::withMessages(['file' => 'Replace the rejected evidence with a corrected document.']);
                        }
                        $this->assertStoredIntegrity($locked, $previous);

                        return $previous;
                    }
                }
                $document = new EmployeeDocument;
                $attributes = [
                    'employee_id' => $locked->id, 'uploaded_by_user_id' => $actor->id,
                    'document_type' => $type, 'storage_disk' => $storageDisk, 'storage_key' => $key,
                    // Do not retain potentially sensitive client filenames.
                    'original_filename' => 'document.'.$info['extension'], 'mime_type' => $info['mime'],
                    'size_bytes' => $info['bytes'], 'sha256' => $info['hash'],
                    'verification_status' => 'pending', 'uploaded_at_utc' => now('UTC'),
                ];
                if ($employment) {
                    $attributes += [
                        'employment_history_id' => $employmentHistoryId,
                        'supersedes_document_id' => $previous?->id,
                        'employment_evidence_period' => $employmentEvidencePeriod,
                    ];
                }
                $document->forceFill($attributes)->save();
                if ($storageDisk === 'database') {
                    $this->mediaStore->store((int) $document->id, $sourcePath, (int) $info['bytes'], (string) $info['hash']);
                }
                $this->audit->record($actor, 'employee_document.uploaded', 'employee_document', $document->id, null, [
                    'employee_id' => $locked->id, 'document_type' => $type,
                    'previous_document_id' => $previous?->id, 'scan' => 'clean',
                    'employment_history_id' => $employmentHistoryId,
                    'employment_evidence_period' => $employmentEvidencePeriod,
                ]);
                $onStored?->__invoke($document, $locked, $lockedActor);

                return $document;
            });
            // An identical retry reuses the existing row; compensate its temporary blob.
            $committed = $document->storage_key === $key;

            // Master Drive copy (Admin-only, append-only, queued). No-op
            // while disabled; a Drive failure never blocks the upload.
            // ClamAV/storage flow above is unchanged.
            app(\App\Services\Drive\EmployeeDriveSyncService::class)->queueDocument($document, $actor);

            return $document;
        } catch (AuthorizationException|ValidationException|HttpException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        } finally {
            if (! $committed && $storageDisk === 'private') {
                try {
                    // A commit acknowledgement may be lost after the database commits.
                    $referenced = EmployeeDocument::query()->where('storage_disk', $storageDisk)->where('storage_key', $key)->exists();
                    if (! $referenced && ! $disk->delete($key)) {
                        Log::critical('Private document compensation requires reconciliation.', ['employee_id' => $employee->id]);
                    }
                } catch (\Throwable) {
                    Log::critical('Private document compensation requires reconciliation.', ['employee_id' => $employee->id]);
                }
            }
        }
    }

    /**
     * Linking metadata releases no content. Uploads and actual downloads remain scanned.
     * Verify the immutable stored blob so missing/tampered evidence cannot be attached.
     */
    public function assertAvailableForLink(User $actor, Employee $employee, EmployeeDocument $document): void
    {
        Gate::forUser($actor)->authorize('download', [$document, $employee]);
        $this->assertStoredIntegrity($employee, $document);
    }

    private function assertStoredIntegrity(Employee $employee, EmployeeDocument $document): void
    {
        [$path, $temporary] = $this->verifiedStoredPath($employee, $document);
        if ($temporary) {
            @unlink($path);
        }
    }

    /** @return array{string, bool} Path and whether the caller must remove it. */
    private function verifiedStoredPath(Employee $employee, EmployeeDocument $document): array
    {
        abort_unless(in_array($document->storage_disk, ['private', 'database'], true)
            && preg_match('#^employees/'.$employee->id.'/[a-f0-9-]{36}\.(pdf|png|jpe?g)$#D', $document->storage_key) === 1, 404);
        try {
            $temporary = $document->storage_disk === 'database';
            $disk = Storage::disk('private');
            if ($temporary) {
                $path = $this->mediaStore->materialize($document);
            } else {
                if (! $disk->exists($document->storage_key)) {
                    throw new ServiceUnavailableHttpException(null, 'Document is unavailable. Ask HR to reupload it.');
                }
                $path = $disk->path($document->storage_key);
            }
            if ($document->size_bytes < 1 || $document->size_bytes > config('employee-documents.max_bytes')
                || filesize($path) !== $document->size_bytes
                || ! is_string($document->sha256) || ! hash_equals($document->sha256, hash_file('sha256', $path))) {
                if ($temporary) {
                    @unlink($path);
                }
                throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
            }

            return [$path, $temporary];
        } catch (ServiceUnavailableHttpException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
    }

    private function assertStoredFileScansClean(Employee $employee, EmployeeDocument $document): void
    {
        [$path, $temporary] = $this->verifiedStoredPath($employee, $document);
        try {
            $this->scanner->assertCleanStoredFile($path, (string) $document->sha256);
        } finally {
            if ($temporary) {
                @unlink($path);
            }
        }
    }

    private function employmentContext(User $actor, Employee $employee, int $historyId): array
    {
        abort_unless($actor->canCompleteAuthentication(), 403);
        if ($employee->employment_category !== 'experienced') {
            throw ValidationException::withMessages(['employment_category' => 'Employment evidence requires an Experienced profile.']);
        }
        if ((int) $actor->id === (int) $employee->user_id) {
            app(OnboardingPersonalInformation::class)->assertEditable($actor, $employee);
        }
        $onboardingQuery = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->orderByDesc('submission_version');
        $historyQuery = $employee->employmentHistory()->whereKey($historyId);
        if (DB::transactionLevel() > 0) {
            $onboardingQuery->lockForUpdate();
            $historyQuery->lockForUpdate();
        }
        $onboarding = $onboardingQuery->first();
        abort_unless($onboarding !== null && in_array($onboarding->status, ['draft', 'in_progress', 'correction_required'], true), 403);
        $history = $historyQuery->firstOrFail();

        return [
            'onboarding_id' => (int) $onboarding->id,
            'latest_employment_history_id' => $onboarding->latest_employment_history_id === null
                ? null : (int) $onboarding->latest_employment_history_id,
            'employment_history_confirmed_hash' => $onboarding->employment_history_confirmed_hash,
            'history_hash' => hash('sha256', json_encode([
                'id' => (int) $history->id, 'company_name' => $history->company_name,
                'joined_on' => $history->getRawOriginal('joined_on'), 'left_on' => $history->getRawOriginal('left_on'),
                'experience_kind' => $history->experience_kind,
            ], JSON_THROW_ON_ERROR)),
            'employment_joined_on' => $history->getRawOriginal('joined_on'),
            'employment_left_on' => $history->getRawOriginal('left_on'),
        ];
    }

    public function assignEmployment(User $actor, int $historyId, int $documentId): EmployeeDocument
    {
        if (DB::transactionLevel() !== 0) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('upload', [EmployeeDocument::class, $employee]);
        $context = $this->employmentContext($actor, $employee, $historyId);
        $document = $employee->documents()->whereKey($documentId)->firstOrFail();
        Gate::forUser($actor)->authorize('download', [$document, $employee]);
        if (! array_key_exists($document->document_type, config('employee-documents.employment_evidence'))) {
            throw ValidationException::withMessages(['document' => 'Only existing employment evidence can be assigned to an employer.']);
        }
        if ($document->employment_history_id !== null) {
            if ($document->employment_history_id === $historyId) {
                return $document;
            }
            throw new ConflictHttpException('An assigned document cannot be moved to another employer.');
        }
        if ($document->verification_status !== 'pending') {
            throw new ConflictHttpException('Reviewed legacy evidence requires an authorized reconciliation workflow.');
        }
        $this->assertAvailableForLink($actor, $employee, $document);
        $this->assertStoredFileScansClean($employee, $document);

        try {
            return DB::transaction(function () use ($actor, $employee, $historyId, $document, $context): EmployeeDocument {
                $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
                $user = User::query()->lockForUpdate()->findOrFail($actor->id);
                Gate::forUser($user)->authorize('upload', [EmployeeDocument::class, $locked]);
                if ($context !== $this->employmentContext($user, $locked, $historyId)) {
                    throw new ConflictHttpException('The employer context changed. Reload before assigning evidence.');
                }
                $current = $locked->documents()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($user)->authorize('download', [$current, $locked]);
                if ($current->employment_history_id === $historyId) {
                    return $current;
                }
                if ($current->employment_history_id !== null || $current->verification_status !== 'pending'
                    || $current->document_type !== $document->document_type
                    || $current->storage_key !== $document->storage_key || $current->sha256 !== $document->sha256) {
                    throw new ConflictHttpException('The document changed or was reviewed. Reload before assigning evidence.');
                }
                $head = $locked->documents()->where('employment_history_id', $historyId)
                    ->where('document_type', $current->document_type)->lockForUpdate()->first();
                if ($head !== null) {
                    throw new ConflictHttpException('This employer already has this evidence type. Reconcile the legacy document before changing its version history.');
                }
                $this->assertStoredIntegrity($locked, $current);
                $current->forceFill(['employment_history_id' => $historyId])->save();
                $this->audit->record($user, 'employee_document.employer_assigned', 'employee_document', $current->id, null, [
                    'employee_id' => $locked->id, 'employment_history_id' => $historyId, 'scan' => 'clean',
                ]);

                return $current;
            }, 3);
        } catch (AuthorizationException|ValidationException|HttpException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Document assignment is unavailable.');
        }
    }

    public function employmentDocuments(User $actor, int $historyId, int $page = 1): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewEmploymentHistory', $employee);
        Gate::forUser($actor)->authorize('viewEmploymentDocuments', [EmployeeDocument::class, $employee]);
        $history = $employee->employmentHistory()->whereKey($historyId)->firstOrFail();
        $query = $history->documents()->where('employee_id', $employee->id);
        $headDocuments = $this->currentEmploymentDocumentHeads($employee, $historyId);
        $heads = [];
        foreach ($headDocuments as $head) {
            $heads[$this->documentScopeKey($head->document_type, $head->employment_evidence_period)] = (int) $head->id;
        }
        $coverage = [];
        $types = config('employee-documents.employment_evidence');
        foreach (array_unique(array_merge(...array_values($types))) as $item) {
            $coverage[$item] = ['uploaded_document_ids' => [], 'verified_document_ids' => []];
        }
        foreach ($headDocuments as $document) {
            if ($document->verification_status === 'rejected') {
                continue;
            }
            foreach ($types[$document->document_type] ?? [] as $item) {
                $coverage[$item]['uploaded_document_ids'][] = (int) $document->id;
                if ($document->verification_status === 'verified') {
                    $coverage[$item]['verified_document_ids'][] = (int) $document->id;
                }
            }
        }
        $documents = $query->orderByDesc('id')->paginate(20, ['*'], 'page', $page);

        return [
            'employment_history_id' => (int) $history->id,
            'documents' => $documents->getCollection()->map(fn (EmployeeDocument $document): array => [
                'id' => $document->id, 'document_type' => $document->document_type,
                'employment_history_id' => $document->employment_history_id,
                'supersedes_document_id' => $document->supersedes_document_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'verification_status' => $document->verification_status,
                'uploaded_at_utc' => $document->uploaded_at_utc,
                'is_current' => ($heads[$this->documentScopeKey($document->document_type, $document->employment_evidence_period)] ?? null) === (int) $document->id,
                'checklist_coverage' => $types[$document->document_type] ?? [],
            ])->all(),
            'coverage' => $coverage,
            'meta' => ['current_page' => $documents->currentPage(), 'last_page' => $documents->lastPage(), 'total' => $documents->total()],
        ];
    }

    public function employmentRequirements(User $actor, int $historyId, ?Employee $target = null): array
    {
        $employee = $target ?? Employee::query()->where('user_id', $actor->id)->firstOrFail();
        if ($target === null) {
            Gate::forUser($actor)->authorize('viewEmploymentHistory', $employee);
        }
        Gate::forUser($actor)->authorize('viewEmploymentRequirements', [EmployeeDocument::class, $employee]);

        return DB::transaction(function () use ($actor, $employee, $historyId): array {
            $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            Gate::forUser(User::query()->findOrFail($actor->id))
                ->authorize('viewEmploymentRequirements', [EmployeeDocument::class, $locked]);
            $this->assertConfirmedLatestEmployer($locked, $historyId);

            return $this->buildEmploymentRequirements($locked, $historyId);
        }, 3);
    }

    public function requestEmploymentRequirementException(User $actor, int $historyId, string $code, array $input): array
    {
        if (array_diff(array_keys($input), ['reason_code', 'due_date', '_token']) !== []) {
            throw ValidationException::withMessages(['requirement' => 'Provide only the approved exception reason and due date.']);
        }
        if (! array_key_exists($code, config('employee-documents.requirements', []))) {
            throw ValidationException::withMessages(['requirement' => 'Select a supported employment requirement.']);
        }
        $data = Validator::make($input, [
            'reason_code' => ['required', 'string', Rule::in(config('employee-documents.exception_reason_codes'))],
            'due_date' => ['nullable', 'date_format:Y-m-d', Rule::requiredIf(($input['reason_code'] ?? null) === 'pending_issuance')],
        ])->validate();
        if (($data['reason_code'] ?? null) === 'pending_issuance'
            && $data['due_date'] < now('UTC')->toDateString()) {
            throw ValidationException::withMessages(['due_date' => 'The expected issue date must be today or later.']);
        }
        if (($data['reason_code'] ?? null) !== 'pending_issuance' && ($data['due_date'] ?? null) !== null) {
            throw ValidationException::withMessages(['due_date' => 'A due date is only used when the document is pending issuance.']);
        }
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewEmploymentHistory', $employee);
        Gate::forUser($actor)->authorize('viewEmploymentRequirements', [EmployeeDocument::class, $employee]);

        return DB::transaction(function () use ($actor, $historyId, $code, $data): array {
            [$locked, $user] = $this->lockEligibleOwner($actor);
            $context = $this->employmentContext($user, $locked, $historyId);
            if ((int) ($context['latest_employment_history_id'] ?? 0) !== $historyId) {
                abort(404);
            }
            $this->assertConfirmedLatestEmployer($locked, $historyId);
            $existing = DB::table('employee_employment_document_requirements')
                ->where('employee_id', $locked->id)->where('employment_history_id', $historyId)
                ->where('requirement_code', $code)->lockForUpdate()->first();
            if ($existing !== null && in_array($existing->resolution_status, ['exception_approved'], true)) {
                throw new ConflictHttpException('This requirement already has an approved resolution.');
            }
            if ($existing?->applicability_status === 'not_applicable') {
                throw new ConflictHttpException('This requirement is not applicable to the confirmed employer.');
            }
            $now = now('UTC');
            $values = [
                'employee_id' => $locked->id,
                'employment_history_id' => $historyId,
                'requirement_code' => $code,
                'applicability_status' => $existing?->applicability_status ?? 'pending_review',
                'onboarding_blocking' => $existing?->onboarding_blocking ?? false,
                // A self-reported exception never clears an HR-approved onboarding block.
                // HR must separately approve a pending-issuance state.
                'resolution_status' => 'exception_requested',
                'due_date' => $data['due_date'] ?? null,
                'evidence_document_id' => $existing?->evidence_document_id,
                'decision_reason_code' => $data['reason_code'],
                'reviewed_by_user_id' => null,
                'reviewed_at_utc' => null,
                'updated_at' => $now,
            ];
            if ($existing === null) {
                $values['created_at'] = $now;
                DB::table('employee_employment_document_requirements')->insert($values);
            } else {
                DB::table('employee_employment_document_requirements')->where('id', $existing->id)->update($values);
            }
            $this->audit->record($user, 'employee_employment_requirement.exception_requested', 'employment_history', $historyId, null, [
                'employee_id' => $locked->id, 'requirement_code' => $code, 'reason_code' => $data['reason_code'],
            ]);

            return $this->buildEmploymentRequirement($locked, $historyId, $code);
        }, 3);
    }

    public function manageEmploymentRequirement(User $actor, Employee $employee, int $historyId, string $code, array $input): array
    {
        if (array_diff(array_keys($input), [
            'applicability_status', 'onboarding_blocking', 'resolution_status', 'due_date',
            'evidence_document_id', 'decision_reason_code', '_token',
        ]) !== []) {
            throw ValidationException::withMessages(['requirement' => 'Provide only approved requirement review fields.']);
        }
        if (! array_key_exists($code, config('employee-documents.requirements', []))) {
            throw ValidationException::withMessages(['requirement' => 'Select a supported employment requirement.']);
        }
        $data = Validator::make($input, [
            'applicability_status' => ['required', Rule::in(['pending_review', 'required', 'not_applicable'])],
            'onboarding_blocking' => ['required', 'boolean'],
            'resolution_status' => ['required', Rule::in(['open', 'pending_issuance', 'exception_approved', 'exception_rejected'])],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'evidence_document_id' => ['nullable', 'integer', 'min:1'],
            'decision_reason_code' => ['nullable', 'string', Rule::in(config('employee-documents.decision_reason_codes'))],
        ])->validate();
        if (in_array($data['applicability_status'], ['pending_review', 'not_applicable'], true) && $data['onboarding_blocking']) {
            throw ValidationException::withMessages(['onboarding_blocking' => 'A requirement cannot block onboarding before HR marks it required.']);
        }
        if ($data['applicability_status'] === 'not_applicable'
            && ($data['resolution_status'] !== 'open' || $data['evidence_document_id'] !== null)) {
            throw ValidationException::withMessages(['resolution_status' => 'A non-applicable requirement cannot have an open exception or linked evidence.']);
        }
        if ($data['resolution_status'] === 'pending_issuance' && $data['due_date'] === null) {
            throw ValidationException::withMessages(['due_date' => 'Set an expected issue date for pending documents.']);
        }
        if ($data['resolution_status'] === 'pending_issuance'
            && $data['due_date'] < now('UTC')->toDateString()) {
            throw ValidationException::withMessages(['due_date' => 'The expected issue date must be today or later.']);
        }
        if ($data['resolution_status'] !== 'pending_issuance' && $data['due_date'] !== null) {
            throw ValidationException::withMessages(['due_date' => 'A due date is only used when the document is pending issuance.']);
        }
        if (in_array($data['resolution_status'], ['pending_issuance', 'exception_approved', 'exception_rejected'], true)
            && $data['decision_reason_code'] === null) {
            throw ValidationException::withMessages(['decision_reason_code' => 'Select an approved review reason.']);
        }
        if ($data['resolution_status'] === 'exception_approved'
            && $data['applicability_status'] !== 'required') {
            throw ValidationException::withMessages(['applicability_status' => 'Approve an exception only for a requirement HR marked as required.']);
        }
        $this->assertReviewEvidenceShape($code, $data['evidence_document_id'] === null ? null : (int) $data['evidence_document_id']);

        return DB::transaction(function () use ($actor, $employee, $historyId, $code, $data): array {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($reviewer->canCompleteAuthentication(), 403);
            $locked = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($reviewer)->authorize('manageEmploymentRequirements', [EmployeeDocument::class, $locked]);
            abort_if((int) $reviewer->employee?->id === (int) $locked->id, 403);
            $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $locked->id)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            abort_if($onboarding === null || ! in_array($onboarding->status, ['draft', 'in_progress', 'submitted', 'correction_required'], true), 409);
            $this->assertConfirmedLatestEmployer($locked, $historyId);
            $history = $locked->employmentHistory()->whereKey($historyId)->firstOrFail();
            $this->assertRequirementEvidence($locked, $historyId, $code, $data['evidence_document_id'] === null ? null : (int) $data['evidence_document_id']);
            $existing = DB::table('employee_employment_document_requirements')
                ->where('employee_id', $locked->id)->where('employment_history_id', $historyId)
                ->where('requirement_code', $code)->lockForUpdate()->first();
            if (in_array($data['resolution_status'], ['pending_issuance', 'exception_approved', 'exception_rejected'], true)
                && $existing?->resolution_status !== 'exception_requested'
                && ! ($data['resolution_status'] === 'exception_approved' && $data['evidence_document_id'] !== null)) {
                throw new ConflictHttpException('Review an employee request or linked alternative before deciding this exception.');
            }
            $now = now('UTC');
            $values = [
                'employee_id' => $locked->id, 'employment_history_id' => $historyId, 'requirement_code' => $code,
                'applicability_status' => $data['applicability_status'],
                'onboarding_blocking' => $data['onboarding_blocking'],
                'resolution_status' => $data['resolution_status'], 'due_date' => $data['due_date'],
                'evidence_document_id' => $data['evidence_document_id'],
                'decision_reason_code' => $data['decision_reason_code'],
                'reviewed_by_user_id' => $reviewer->id, 'reviewed_at_utc' => $now, 'updated_at' => $now,
            ];
            if ($existing === null) {
                $values['created_at'] = $now;
                DB::table('employee_employment_document_requirements')->insert($values);
            } else {
                DB::table('employee_employment_document_requirements')->where('id', $existing->id)->update($values);
            }
            $this->audit->record($reviewer, 'employee_employment_requirement.reviewed', 'employment_history', $historyId, null, [
                'employee_id' => $locked->id, 'requirement_code' => $code,
                'applicability_status' => $data['applicability_status'],
                'onboarding_blocking' => $data['onboarding_blocking'], 'resolution_status' => $data['resolution_status'],
                'evidence_document_id' => $data['evidence_document_id'],
            ]);

            return $this->buildEmploymentRequirement($locked, $historyId, $code);
        }, 3);
    }

    public function reviewDocument(User $actor, Employee $employee, EmployeeDocument $document, string $status, string $reasonCode): EmployeeDocument
    {
        Gate::forUser($actor)->authorize('review', [$document, $employee]);
        if (! in_array($status, ['verified', 'rejected'], true)
            || ! in_array($reasonCode, ['hr_approved', 'incorrect_employer', 'missing_pages', 'illegible', 'document_unavailable'], true)) {
            throw ValidationException::withMessages(['verification_status' => 'Select an approved review decision.']);
        }
        $this->assertStoredFileScansClean($employee, $document);

        try {
            return DB::transaction(function () use ($actor, $employee, $document, $status, $reasonCode): EmployeeDocument {
                $lockedEmployee = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
                $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_unless($reviewer->canCompleteAuthentication(), 403);
                $current = $lockedEmployee->documents()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($reviewer)->authorize('review', [$current, $lockedEmployee]);
                $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $lockedEmployee->id)
                    ->orderByDesc('submission_version')->lockForUpdate()->first();
                abort_if($onboarding === null || ! in_array($onboarding->status, ['draft', 'in_progress', 'submitted', 'correction_required'], true), 409);
                $head = $lockedEmployee->documents()->where('employment_history_id', $current->employment_history_id)
                    ->where('document_type', $current->document_type);
                if ($current->employment_evidence_period === null) {
                    $head->whereNull('employment_evidence_period');
                } else {
                    $head->where('employment_evidence_period', $current->employment_evidence_period->toDateString());
                }
                $headDocument = $head->orderByDesc('id')->lockForUpdate()->first();
                if ($headDocument === null || (int) $headDocument->id !== (int) $current->id) {
                    throw new ConflictHttpException('Only the current evidence version can be reviewed.');
                }
                if ($current->verification_status !== 'pending') {
                    throw new ConflictHttpException('This evidence version has already been reviewed. Upload a replacement to change it.');
                }
                $this->assertStoredIntegrity($lockedEmployee, $current);
                $current->forceFill([
                    'verification_status' => $status,
                    'review_notes' => $reasonCode,
                    'reviewed_by_user_id' => $reviewer->id,
                    'reviewed_at_utc' => now('UTC'),
                ])->save();
                $this->audit->record($reviewer, 'employee_document.'.$status, 'employee_document', $current->id, null, [
                    'employee_id' => $lockedEmployee->id, 'employment_history_id' => $current->employment_history_id,
                    'document_type' => $current->document_type, 'employment_evidence_period' => $current->employment_evidence_period?->toDateString(),
                    'reason_code' => $reasonCode,
                ]);

                return $current;
            }, 3);
        } catch (AuthorizationException|ValidationException|HttpException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Document review is unavailable.');
        }
    }

    public function reviewQueue(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($actor), ['HR', 'Admin'], true), 403);
        $authorization = app(EmployeeScopedAuthorization::class);
        $employees = $authorization->employees($actor, 'employees.documents.review.all', ['organization'])->select('employees.id');
        $salaryEmployees = $authorization->employees($actor, 'employees.documents.salary.manage', ['organization'])->select('employees.id');
        $salaryTypes = config('employee-documents.salary_evidence_types', []);
        $actorEmployeeId = $authorization->activeEmployeeId($actor);
        $query = EmployeeDocument::query()->with(['employee:id,user_id,employee_number', 'employee.user:id,name'])
            ->whereIn('employee_id', $employees)->where('verification_status', 'pending')
            ->where(function ($scope) use ($salaryTypes, $salaryEmployees): void {
                $scope->whereNotIn('document_type', $salaryTypes)
                    ->orWhereIn('employee_id', $salaryEmployees);
            });
        if ($actorEmployeeId !== null) {
            $query->where('employee_id', '<>', $actorEmployeeId);
        }

        return $query->orderBy('uploaded_at_utc')->orderBy('id')
            ->paginate(min(max($perPage, 1), 100))
            ->through(static fn (EmployeeDocument $document): array => [
                'id' => (int) $document->id, 'employee_id' => (int) $document->employee_id,
                'employee_number' => $document->employee?->employee_number,
                'employee_name' => $document->employee?->user?->name,
                'document_type' => $document->document_type,
                'employment_history_id' => $document->employment_history_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'verification_status' => $document->verification_status,
                'uploaded_at_utc' => $document->uploaded_at_utc,
            ]);
    }

    public function onboardingInventory(User $actor, int $perPage = 30): LengthAwarePaginator
    {
        $employee = Employee::query()->where('user_id', $actor->getKey())->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);

        return EmployeeDocument::query()->where('employee_id', $employee->getKey())
            ->orderByDesc('uploaded_at_utc')->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100))
            ->through(static fn (EmployeeDocument $document): array => [
                'id' => (int) $document->id,
                'document_type' => $document->document_type,
                'verification_status' => $document->verification_status,
                'employment_history_id' => $document->employment_history_id === null ? null : (int) $document->employment_history_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'size_bytes' => (int) $document->size_bytes,
                'uploaded_at_utc' => $document->uploaded_at_utc,
            ]);
    }

    public function assertRequirementsReady(Employee $employee): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Employment-document readiness must be checked within the onboarding transaction.');
        }
        $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
            ->orderByDesc('submission_version')->lockForUpdate()->first();
        if ($onboarding === null || $onboarding->latest_employment_history_id === null) {
            return;
        }
        $blocking = DB::table('employee_employment_document_requirements')
            ->where('employee_id', $employee->id)
            ->where('employment_history_id', $onboarding->latest_employment_history_id)
            ->where('applicability_status', 'required')->where('onboarding_blocking', true)
            ->lockForUpdate()->get();
        if ($blocking->isEmpty()) {
            return;
        }
        $historyId = (int) $onboarding->latest_employment_history_id;
        $this->assertConfirmedLatestEmployer($employee, $historyId);
        $missing = [];
        foreach ($blocking as $requirement) {
            if ($requirement->resolution_status === 'exception_approved') {
                continue;
            }
            if ($requirement->resolution_status === 'pending_issuance'
                && $requirement->reviewed_by_user_id !== null && $requirement->reviewed_at_utc !== null
                && $requirement->due_date >= now('UTC')->toDateString()) {
                continue;
            }
            if ($this->requirementSatisfied($employee, $historyId, $requirement)) {
                continue;
            }
            $missing[] = $requirement->requirement_code;
        }
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'employment_documents' => 'Complete the HR-required latest-employer evidence or receive an approved exception.',
            ]);
        }
    }

    private function assertConfirmedLatestEmployer(Employee $employee, int $historyId): object
    {
        abort_unless($employee->employment_category === 'experienced', 422);
        $query = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)->orderByDesc('submission_version');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $onboarding = $query->first();
        abort_if($onboarding === null || (int) $onboarding->latest_employment_history_id !== $historyId, 404);
        $employee->employmentHistory()->whereKey($historyId)->firstOrFail();
        app(OnboardingEmploymentHistoryService::class)->assertReadyForSubmission($employee);

        return $onboarding;
    }

    private function lockEligibleOwner(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
        $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        abort_unless($user->canCompleteAuthentication(), 403);

        return [$employee, $user];
    }

    private function currentEmploymentDocumentHeads(Employee $employee, int $historyId)
    {
        $headIds = DB::table('employee_documents')->where('employee_id', $employee->id)
            ->where('employment_history_id', $historyId)
            ->selectRaw('MAX(id) AS head_id')
            ->groupBy('document_type', 'employment_evidence_period')->pluck('head_id');

        return EmployeeDocument::query()->whereIn('id', $headIds)->get();
    }

    private function documentScopeKey(string $type, mixed $period): string
    {
        $periodValue = $period instanceof \DateTimeInterface ? $period->format('Y-m-d') : (string) ($period ?? '');

        return $type.'|'.$periodValue;
    }

    private function buildEmploymentRequirements(Employee $employee, int $historyId): array
    {
        $history = $employee->employmentHistory()->whereKey($historyId)->firstOrFail();
        $rows = DB::table('employee_employment_document_requirements')->where('employee_id', $employee->id)
            ->where('employment_history_id', $historyId)->get()->keyBy('requirement_code');
        $currentDocuments = $this->currentEmploymentDocumentHeads($employee, $historyId);
        $currentById = $currentDocuments->keyBy('id');
        $salarySlips = $currentDocuments->where('document_type', config('employee-documents.salary_slip_type'))
            ->sortByDesc(static fn (EmployeeDocument $document) => $document->employment_evidence_period?->toDateString() ?? '');
        $items = [];
        foreach (config('employee-documents.requirements') as $code => $definition) {
            $row = $rows->get($code);
            $documentTypes = $definition['document_types'];
            if ($code === 'salary_slips_last_three') {
                $documents = $salarySlips;
            } elseif ($code === 'final_regular_salary_slip') {
                $selected = $row?->evidence_document_id === null ? null : $currentById->get((int) $row->evidence_document_id);
                $documents = $selected === null ? collect() : collect([$selected]);
            } elseif ($row?->evidence_document_id !== null) {
                $selected = $currentById->get((int) $row->evidence_document_id);
                $documents = $selected === null ? collect() : collect([$selected]);
            } else {
                $documents = $currentDocuments->whereIn('document_type', $documentTypes);
            }
            $uploaded = $documents->where('verification_status', '!=', 'rejected')->values();
            $verified = $documents->where('verification_status', 'verified')->values();
            $applicability = $row?->applicability_status ?? 'pending_review';
            $resolution = $row?->resolution_status ?? 'open';
            $requiredCount = $code === 'salary_slips_last_three' ? 3 : ($documentTypes === [] ? 0 : 1);
            $isSatisfied = $code === 'salary_slips_last_three'
                ? $verified->count() >= 3
                : ($code === 'professional_reference_contact'
                    ? ($row?->reviewed_at_utc !== null && $row?->decision_reason_code === 'hr_approved'
                        && ($history->reporting_manager_email !== null || $history->reporting_manager_phone !== null))
                    : $verified->isNotEmpty());
            $status = match (true) {
                $applicability === 'not_applicable' => 'not_applicable',
                $resolution === 'exception_approved' => 'exception_approved',
                $resolution === 'exception_requested' => 'exception_requested',
                $resolution === 'exception_rejected' => 'exception_rejected',
                $resolution === 'pending_issuance' => 'pending_issuance',
                $applicability === 'pending_review' => 'pending_review',
                $isSatisfied => 'satisfied',
                $uploaded->isNotEmpty() => 'awaiting_verification',
                default => 'missing',
            };
            $items[] = [
                'requirement_code' => $code, 'title' => $definition['title'],
                'applicability_status' => $applicability, 'onboarding_blocking' => (bool) ($row?->onboarding_blocking ?? false),
                'resolution_status' => $resolution, 'status' => $status, 'required_count' => $requiredCount,
                'uploaded_document_ids' => $uploaded->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                'verified_document_ids' => $verified->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
                'salary_periods' => $code === 'salary_slips_last_three'
                    ? $salarySlips->map(static fn (EmployeeDocument $document): array => [
                        'document_id' => (int) $document->id,
                        'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                        'verification_status' => $document->verification_status,
                    ])->values()->all() : [],
                'evidence_document_id' => $row?->evidence_document_id === null ? null : (int) $row->evidence_document_id,
                'due_date' => $row?->due_date,
                'decision_reason_code' => $row?->decision_reason_code,
                'reviewed_at_utc' => $row?->reviewed_at_utc,
                'reference_contact_available' => $code === 'professional_reference_contact'
                    ? ($history->reporting_manager_email !== null || $history->reporting_manager_phone !== null) : null,
            ];
        }

        return ['employment_history_id' => $historyId, 'requirements' => $items];
    }

    private function buildEmploymentRequirement(Employee $employee, int $historyId, string $code): array
    {
        $all = $this->buildEmploymentRequirements($employee, $historyId);
        foreach ($all['requirements'] as $requirement) {
            if ($requirement['requirement_code'] === $code) {
                return $requirement;
            }
        }

        throw new \LogicException('The configured employment requirement was not returned.');
    }

    private function assertReviewEvidenceShape(string $code, ?int $documentId): void
    {
        if ($documentId !== null && in_array($code, ['salary_slips_last_three', 'professional_reference_contact'], true)) {
            throw ValidationException::withMessages(['evidence_document_id' => 'This requirement is supported by a document set or existing reference contact, not one selected file.']);
        }
    }

    private function assertRequirementEvidence(Employee $employee, int $historyId, string $code, ?int $documentId): void
    {
        if ($documentId === null) {
            return;
        }
        $document = $employee->documents()->whereKey($documentId)->where('employment_history_id', $historyId)->firstOrFail();
        $types = config('employee-documents.requirements.'.$code.'.document_types', []);
        if ($code === 'final_regular_salary_slip') {
            $types = [config('employee-documents.salary_slip_type')];
        }
        if (! in_array($document->document_type, $types, true)) {
            throw ValidationException::withMessages(['evidence_document_id' => 'The selected document type does not satisfy this requirement.']);
        }
        if ($document->verification_status !== 'verified') {
            throw ValidationException::withMessages(['evidence_document_id' => 'Only HR-verified evidence can be attached to a requirement.']);
        }
        $current = $this->currentEmploymentDocumentHeads($employee, $historyId)
            ->first(fn (EmployeeDocument $candidate): bool => (int) $candidate->id === (int) $document->id);
        if ($current === null) {
            throw new ConflictHttpException('Select the current verified document version.');
        }
    }

    private function requirementSatisfied(Employee $employee, int $historyId, object $requirement): bool
    {
        $documents = $this->currentEmploymentDocumentHeads($employee, $historyId);
        if ($requirement->requirement_code === 'salary_slips_last_three') {
            return $documents->where('document_type', config('employee-documents.salary_slip_type'))
                ->where('verification_status', 'verified')->pluck('employment_evidence_period')->unique()->count() >= 3;
        }
        if ($requirement->requirement_code === 'professional_reference_contact') {
            $history = $employee->employmentHistory()->whereKey($historyId)->firstOrFail();

            return $requirement->resolution_status === 'exception_approved'
                || ($requirement->reviewed_at_utc !== null && $requirement->decision_reason_code === 'hr_approved'
                    && ($history->reporting_manager_email !== null || $history->reporting_manager_phone !== null));
        }
        if ($requirement->evidence_document_id !== null) {
            return $documents->contains(fn (EmployeeDocument $document): bool => (int) $document->id === (int) $requirement->evidence_document_id
                && $document->verification_status === 'verified');
        }
        $types = config('employee-documents.requirements.'.$requirement->requirement_code.'.document_types', []);
        if ($requirement->requirement_code === 'final_regular_salary_slip') {
            return false;
        }

        return $documents->contains(fn (EmployeeDocument $document): bool => in_array($document->document_type, $types, true)
            && $document->verification_status === 'verified');
    }

    public function download(User $actor, Employee $employee, EmployeeDocument $document): string
    {
        Gate::forUser($actor)->authorize('download', [$document, $employee]);
        [$path, $temporary] = $this->verifiedStoredPath($employee, $document);
        try {
            $this->scanner->assertCleanStoredFile($path, (string) $document->sha256);
            $content = file_get_contents($path);
            if (strlen($content) !== $document->size_bytes || ! is_string($document->sha256)
                || ! hash_equals($document->sha256, hash('sha256', $content))) {
                throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
            }
            DB::transaction(function () use ($actor, $employee, $document): void {
                $locked = Employee::query()->lockForUpdate()->findOrFail($employee->id);
                $lockedActor = User::query()->lockForUpdate()->findOrFail($actor->id);
                $current = EmployeeDocument::query()->lockForUpdate()->findOrFail($document->id);
                Gate::forUser($lockedActor)->authorize('download', [$current, $locked]);
                abort_unless($current->storage_disk === $document->storage_disk
                    && $current->storage_key === $document->storage_key && $current->sha256 === $document->sha256, 409);
                $this->audit->record($lockedActor, 'employee_document.downloaded', 'employee_document', $document->id, null, ['employee_id' => $employee->id]);
            });

            return $content;
        } catch (AuthorizationException|HttpException|ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        } finally {
            if ($temporary) {
                @unlink($path);
            }
        }
    }
}
