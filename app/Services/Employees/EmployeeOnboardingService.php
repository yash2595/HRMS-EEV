<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeOnboardingService
{
    public function record(User $user): ?object
    {
        return DB::table('employee_onboarding_records')
            ->where('employee_id', $user->employee?->id)
            ->orderByDesc('submission_version')->first();
    }

    public function stage(User $user): string
    {
        if ($user->employee?->id === null) {
            return 'not_required';
        }
        $cacheKey = 'onboarding.stage.'.$user->getKey();
        $cacheTtl = app()->isProduction() ? 300 : 30;
        if (! app()->environment('testing')) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached)) {
                return $cached;
            }
        }
        $record = $this->record($user);
        if ($record === null) {
            if (! app()->environment('testing')) {
                Cache::put($cacheKey, 'not_required', $cacheTtl);
            }

            return 'not_required';
        }
        if (in_array($record->status, ['approved', 'completed'], true)) {
            if (! app()->environment('testing')) {
                Cache::put($cacheKey, 'approved', $cacheTtl);
            }

            return 'approved';
        }
        if ($user->email_verified_at === null || $user->must_change_password) {
            return 'password_setup';
        }
        if ($record->status === 'submitted') {
            return 'hr_review';
        }
        if ($record->status === 'rejected') {
            return 'rejected';
        }
        if (in_array($record->status, ['draft', 'correction_required'], true)) {
            return 'profile_pending';
        }
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($q) => $q->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->pluck('id');
        // Missing published requirements fail closed until HR configures content.
        if ($policies->isEmpty() || DB::table('employee_policy_acceptances')
            ->where('employee_id', $record->employee_id)->whereIn('policy_document_id', $policies)->count() !== $policies->count()) {
            return 'policies_pending';
        }
        $orientationService = app(OnboardingOrientationService::class);
        $requirements = $orientationService->activeRequirements();
        $version = $requirements['version'];
        $duration = $requirements['duration'];
        if ($version === '' || $duration < 1
            || ! DB::table('employee_orientation_video_progress')->where('employee_id', $record->employee_id)
                ->where('content_version', $version)->where('duration_seconds', $duration)
                ->where('tracking_state', 'server_tracked')
                ->where('watched_seconds', '>=', $duration)->whereNotNull('completed_at_utc')->exists()
            || ! $orientationService->isMediaAvailable()) {
            return 'orientation_pending';
        }

        return 'ready_for_review';
    }

    public function resetPassword(User $actor, string $currentPassword, string $newPassword): void
    {
        Validator::make(
            ['current_password' => $currentPassword, 'password' => $newPassword],
            [
                'current_password' => ['required', 'string'],
                'password' => ['required', 'string', 'max:255', Password::min(12)->mixedCase()->letters()->numbers()->symbols()],
            ],
        )->validate();

        DB::transaction(function () use ($actor, $currentPassword, $newPassword): void {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($user);
            if (! Hash::check($currentPassword, $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'must_change_password' => false,
                'temporary_password_expires_at' => null,
                'password_changed_at' => CarbonImmutable::now('UTC'),
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();
            app(OrganizationAudit::class)->record($user, 'onboarding.password_reset', 'user', (int) $user->id);
        }, 3);
    }

    public function profileSubmitted(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if (! in_array($record->status, ['draft', 'correction_required'], true)) {
                throw ValidationException::withMessages(['stage' => 'Profile submission is not available at this stage.']);
            }
            app(OnboardingEmploymentClassificationService::class)->validateForProfileSubmission($actor);
            $details = $actor->employee->personalDetails;
            if ($details === null || ! $details->mobile_number) {
                throw ValidationException::withMessages(['profile' => 'Complete the required profile details first.']);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)
                ->update(['status' => 'in_progress', 'updated_at' => now('UTC')]);
        }, 'onboarding.profile_submitted');
    }

    public function submit(User $actor): void
    {
        $this->mutate($actor, function (object $record) use ($actor): void {
            if ($this->stage($actor) !== 'ready_for_review') {
                throw ValidationException::withMessages(['stage' => 'Complete the required onboarding stages first.']);
            }
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            app(OnboardingEmploymentClassificationService::class)->validateForSubmission($actor);
            $educationIds = $employee->educationRecords()->lockForUpdate()->pluck('id');
            if ($educationIds->isEmpty()) {
                throw ValidationException::withMessages(['education' => 'Add at least one complete education record before submission.']);
            }
            foreach ($educationIds as $educationId) {
                app(OnboardingEducationService::class)->validateForSubmission($actor, (int) $educationId);
            }
            app(EmployeeDocumentService::class)->assertRequirementsReady($employee);
            $this->assertProfileRequirementsComplete($actor, $employee);
            $submittedAt = now('UTC');
            $version = $record->submitted_at_utc === null
                ? max(1, (int) $record->submission_version)
                : max((int) $record->submission_version, (int) DB::table('employee_onboarding_submission_history')
                    ->where('employee_id', $employee->id)->max('submission_version')) + 1;
            $snapshot = $this->captureSubmissionSnapshot($employee);
            DB::table('employee_onboarding_submission_history')->insert([
                'employee_id' => $employee->id,
                'employee_onboarding_record_id' => $record->id,
                'submission_version' => $version,
                'status' => 'submitted',
                'submitted_at_utc' => $submittedAt,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'submission_version' => $version,
                'status' => 'submitted', 'submitted_at_utc' => $submittedAt,
                'reviewed_by_user_id' => null, 'reviewed_at_utc' => null, 'review_notes' => null,
                'updated_at' => $submittedAt,
            ]);
            $record->submission_version = $version;
            $this->notifyReviewers($actor, (int) $actor->employee->id, $record, $submittedAt);
        }, 'onboarding.submitted');
    }

    public function review(User $actor, int $employeeId, string $decision, ?string $notes): void
    {
        Validator::make(['decision' => $decision, 'notes' => $notes], [
            'decision' => ['required', Rule::in(['approved', 'correction_required', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:2000', 'required_unless:decision,approved'],
        ])->validate();
        DB::transaction(function () use ($actor, $employeeId, $decision, $notes): void {
            $reviewer = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($reviewer);
            Gate::forUser($reviewer)->authorize('provision', Employee::class);
            abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
            abort_if((int) $reviewer->employee?->id === $employeeId, 403);
            abort_unless(app(EmployeeScopedAuthorization::class)->containsEmployee(
                $reviewer, 'employees.provision', $employeeId, ['organization']), 404);
            $target = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $targetUser = User::query()->whereKey($target->user_id)->lockForUpdate()->firstOrFail();
            abort_unless($targetUser->canCompleteAuthentication(), 422);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            if ($record === null || $record->status !== 'submitted') {
                throw ValidationException::withMessages(['stage' => 'Only submitted onboarding can be reviewed.']);
            }
            // Recheck live requirements before approving; newly published content cannot be bypassed.
            if ($decision === 'approved') {
                DB::table('employee_onboarding_records')->where('id', $record->id)->update(['status' => 'in_progress']);
                if ($this->stage($target->user) !== 'ready_for_review') {
                    throw ValidationException::withMessages(['stage' => 'Current onboarding requirements are incomplete.']);
                }
                app(OnboardingEmploymentClassificationService::class)->validateForReview($target);
                app(OnboardingEducationService::class)->validateForReview($reviewer, $target);
                app(EmployeeDocumentService::class)->assertRequirementsReady($target);
                $this->assertProfileRequirementsComplete($targetUser, $target);
            }
            DB::table('employee_onboarding_records')->where('id', $record->id)->update([
                'status' => $decision, 'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at_utc' => now('UTC'), 'review_notes' => $notes, 'updated_at' => now('UTC'),
            ]);
            DB::table('employee_onboarding_submission_history')
                ->where('employee_id', $employeeId)->where('submission_version', $record->submission_version)
                ->where('status', 'submitted')->update([
                    'status' => $decision, 'reviewed_by_user_id' => $reviewer->id,
                    'reviewed_at_utc' => now('UTC'), 'review_notes' => $notes, 'updated_at' => now('UTC'),
                ]);
            app(OrganizationAudit::class)->record($reviewer, 'onboarding.'.$decision, 'employee', $employeeId);
            if (in_array($decision, ['correction_required', 'rejected'], true)) {
                app(NotificationPublisher::class)->publish(
                    (int) $targetUser->id, 'onboarding.'.$decision, 'onboarding', 'employee', $employeeId,
                    'Onboarding review update', 'Your onboarding was reviewed. Sign in to see the requested next steps.',
                    'onboarding-'.$record->submission_version.'-'.$decision,
                );
            }
        }, 3);
    }

    public function reviewQueue(User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $reviewer = User::query()->findOrFail($actor->id);
        $this->assertEligible($reviewer);
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        $employeeIds = app(EmployeeScopedAuthorization::class)
            ->employees($reviewer, 'employees.provision', ['organization'])->select('employees.id');

        return DB::table('employee_onboarding_records as onboarding')
            ->join('employees', 'employees.id', '=', 'onboarding.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->whereIn('employees.id', $employeeIds)
            ->where('employees.user_id', '<>', $reviewer->id)
            ->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('onboarding.status', 'submitted')
            ->whereRaw('onboarding.submission_version = (SELECT MAX(current_records.submission_version) FROM employee_onboarding_records AS current_records WHERE current_records.employee_id = onboarding.employee_id)')
            ->orderBy('onboarding.submitted_at_utc')->orderBy('employees.id')
            ->select([
                'employees.id as employee_id', 'employees.employee_number', 'users.name as employee_name',
                'onboarding.submission_version', 'onboarding.submitted_at_utc',
            ])
            ->paginate(min(max($perPage, 1), 100));
    }

    public function reviewDetails(User $actor, int $employeeId): array
    {
        $reviewer = User::query()->with('employee')->findOrFail($actor->getKey());
        $this->assertEligible($reviewer);
        Gate::forUser($reviewer)->authorize('provision', Employee::class);
        abort_unless(in_array(app(WorkspaceContext::class)->activeRoleName($reviewer), ['HR', 'Admin'], true), 403);
        abort_if((int) $reviewer->employee?->id === $employeeId, 403);
        abort_unless(app(EmployeeScopedAuthorization::class)->containsEmployee(
            $reviewer, 'employees.provision', $employeeId, ['organization'],
        ), 404);

        $employee = Employee::query()->with([
            'user:id,name,email,account_status,deleted_at',
            'designation:id,name,department_id', 'designation.department:id,name',
            'office:id,name,city,state', 'teamMemberships.team:id,name',
            'reportingRelationships.reportsTo.user:id,name', 'personalDetails', 'addresses',
            'emergencyContacts', 'educationRecords', 'employmentHistory', 'documents',
        ])->whereKey($employeeId)->firstOrFail();
        abort_if($employee->archived_at !== null || $employee->status !== 'active'
            || $employee->user === null || $employee->user->account_status !== 'active'
            || $employee->user->deleted_at !== null, 404);

        $onboarding = DB::table('employee_onboarding_records')->where('employee_id', $employeeId)
            ->orderByDesc('submission_version')->first();
        // A successful review changes the live status immediately. Keep the scoped dossier
        // readable to HR/Admin after that transition so the completed decision doesn't turn
        // into a misleading "details unavailable" error in clients with a still-open panel.
        abort_unless($onboarding !== null && in_array($onboarding->status, [
            'submitted', 'approved', 'correction_required', 'rejected',
        ], true), 404);

        $submissionHistory = DB::table('employee_onboarding_submission_history as history')
            ->leftJoin('users as reviewer_users', 'reviewer_users.id', '=', 'history.reviewed_by_user_id')
            ->where('history.employee_id', $employeeId)
            ->orderByDesc('history.submission_version')
            ->get([
                'history.submission_version', 'history.status', 'history.submitted_at_utc',
                'history.reviewed_at_utc', 'history.review_notes', 'reviewer_users.name as reviewer_name',
            ]);
        $snapshotJson = DB::table('employee_onboarding_submission_history')->where('employee_id', $employeeId)
            ->where('submission_version', (int) $onboarding->submission_version)->value('snapshot');
        $snapshot = is_string($snapshotJson) ? json_decode($snapshotJson, true) : null;
        $snapshot = is_array($snapshot) ? $snapshot : $this->captureSubmissionSnapshot($employee);

        $liveDocuments = $employee->documents->keyBy('id');
        $documents = collect($snapshot['documents'] ?? [])->filter(
            static fn (mixed $item): bool => is_array($item),
        )->map(function (array $item) use ($liveDocuments, $reviewer, $employee): ?array {
            $documentId = (int) ($item['id'] ?? 0);
            if ($documentId < 1) {
                return null;
            }
            $document = $liveDocuments->get($documentId);
            if ($document === null) {
                $documentType = (string) ($item['document_type'] ?? '');
                if (in_array($documentType, config('employee-documents.salary_evidence_types', []), true)
                    && ! Gate::forUser($reviewer)->allows('viewSalaryDocuments', $employee)) {
                    return null;
                }

                return $item + ['can_download' => false, 'can_review' => false, 'file_unavailable' => true];
            }
            $canDownload = Gate::forUser($reviewer)->allows('download', [$document, $employee]);
            $canReview = Gate::forUser($reviewer)->allows('review', [$document, $employee]);
            if (! $canDownload && ! $canReview) {
                return null;
            }

            return [
                'id' => (int) $document->id,
                'document_type' => $document->document_type,
                'verification_status' => $document->verification_status,
                'mime_type' => $document->mime_type,
                'employment_history_id' => $document->employment_history_id === null ? null : (int) $document->employment_history_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'size_bytes' => (int) $document->size_bytes,
                'uploaded_at_utc' => $document->uploaded_at_utc,
                'can_download' => $canDownload,
                'can_review' => $document->verification_status === 'pending' && $canReview,
                'file_unavailable' => false,
            ];
        })->filter()->values()->all();

        $reviewHistory = $submissionHistory->map(static fn ($row): array => [
            'version' => (int) $row->submission_version,
            'status' => $row->status,
            'submitted_at_utc' => $row->submitted_at_utc,
            'reviewed_at_utc' => $row->reviewed_at_utc,
            'reviewer_name' => $row->reviewer_name,
            'review_notes' => $row->review_notes,
        ])->values()->all();

        return array_merge($snapshot, [
            'submission' => [
                'version' => (int) $onboarding->submission_version,
                'submitted_at_utc' => $onboarding->submitted_at_utc,
                'status' => $onboarding->status,
                'reviewed_at_utc' => $onboarding->reviewed_at_utc,
                'review_notes' => $onboarding->review_notes,
            ],
            'documents' => $documents,
            'submission_history' => $reviewHistory,
        ]);
    }

    /** Capture the complete non-payroll onboarding form as an immutable database snapshot. */
    private function captureSubmissionSnapshot(Employee $employee): array
    {
        $employee->loadMissing([
            'user:id,name,email', 'designation:id,name,department_id', 'designation.department:id,name',
            'office:id,name,city,state', 'teamMemberships.team:id,name',
            'reportingRelationships.reportsTo.user:id,name', 'personalDetails', 'addresses',
            'emergencyContacts', 'educationRecords', 'employmentHistory', 'documents',
        ]);
        $now = now('UTC');
        $teams = $employee->teamMemberships->filter(static fn ($membership): bool => $membership->status !== 'cancelled'
            && $membership->effective_from !== null && $membership->effective_from <= $now
            && ($membership->effective_to === null || $membership->effective_to > $now))
            ->map(static fn ($membership): array => [
                'id' => (int) $membership->team_id, 'name' => $membership->team?->name,
                'membership_type' => $membership->membership_type,
            ])->values()->all();
        $managers = $employee->reportingRelationships->filter(static fn ($relationship): bool => $relationship->status !== 'cancelled'
            && $relationship->effective_from !== null && $relationship->effective_from <= $now
            && ($relationship->effective_to === null || $relationship->effective_to > $now))
            ->map(static fn ($relationship): array => [
                'employee_id' => (int) $relationship->reports_to_employee_id,
                'employee_number' => $relationship->reportsTo?->employee_number,
                'name' => $relationship->reportsTo?->user?->name,
                'relationship_type' => $relationship->relationship_type,
            ])->values()->all();

        $policyAcceptances = DB::table('employee_policy_acceptances as acceptance')
            ->join('policy_documents as policy', 'policy.id', '=', 'acceptance.policy_document_id')
            ->where('acceptance.employee_id', $employee->id)
            ->orderBy('policy.policy_type')->orderBy('policy.version')
            ->get([
                'policy.policy_type', 'policy.version', 'policy.title', 'policy.mandatory',
                'acceptance.scrolled_to_end_at_utc', 'acceptance.accepted_at_utc',
            ])->map(static fn ($row): array => [
                'policy_type' => $row->policy_type, 'version' => $row->version, 'title' => $row->title,
                'mandatory' => (bool) $row->mandatory, 'scrolled_to_end_at_utc' => $row->scrolled_to_end_at_utc,
                'accepted_at_utc' => $row->accepted_at_utc,
            ])->all();
        $orientation = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
            ->orderByDesc('updated_at')->first([
                'content_version', 'duration_seconds', 'watched_seconds', 'last_position_seconds',
                'completed_at_utc', 'tracking_state', 'last_watched_at_utc',
            ]);

        return [
            'employee' => [
                'id' => (int) $employee->id, 'employee_number' => $employee->employee_number,
                'name' => $employee->user?->name, 'official_email' => $employee->user?->email,
                'joining_date' => $employee->employment_started_at?->toDateString(),
                'pre_onboarding_date' => $employee->pre_onboarding_date?->toDateString(),
                'employment_ended_at' => $employee->employment_ended_at?->toDateString(),
                'employment_type' => $employee->employment_type,
                'employment_category' => $employee->employment_category,
                'status' => $employee->status,
                'department' => $employee->designation?->department?->name,
                'designation' => $employee->designation?->name,
                'office' => $employee->office?->name,
                'office_city' => $employee->office?->city,
                'office_state' => $employee->office?->state,
                'teams' => $teams, 'reporting_managers' => $managers,
                'declared_experience_years' => $employee->declared_experience_years,
                'declared_experience_months' => $employee->declared_experience_months,
                'previous_employer_count' => $employee->previous_employer_count,
            ],
            'personal_information' => $employee->personalDetails?->only([
                'father_name', 'mother_name', 'date_of_birth', 'gender', 'personal_email', 'mobile_number', 'alternate_number',
            ]),
            'addresses' => $employee->addresses->map(static fn ($address): array => $address->only([
                'id', 'address_type', 'line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code',
                'country_code', 'proof_document_id', 'verification_status', 'effective_from', 'effective_to',
            ]))->values()->all(),
            'emergency_contacts' => $employee->emergencyContacts->map(static fn ($contact): array => $contact->only([
                'id', 'contact_name', 'relationship', 'phone_number', 'alternate_phone_number', 'is_primary',
                'effective_from', 'effective_to',
            ]))->values()->all(),
            'education_records' => $employee->educationRecords->map(static fn ($record): array => $record->only([
                'id', 'qualification', 'course', 'institution', 'board_or_university', 'passing_year', 'score_type',
                'score_value', 'score_max', 'specialization', 'qualification_status', 'verification_status',
                'certificate_document_id', 'marksheet_document_id',
            ]))->values()->all(),
            'employment_history' => $employee->employmentHistory->map(static fn ($record): array => $record->only([
                'id', 'company_name', 'company_address', 'joined_on', 'left_on', 'designation', 'department',
                'reporting_manager_name', 'reporting_manager_email', 'reporting_manager_phone',
                'experience_kind', 'onboarding_sort_order',
            ]))->values()->all(),
            'documents' => $employee->documents->map(static fn ($document): array => [
                'id' => (int) $document->id, 'document_type' => $document->document_type,
                'verification_status' => $document->verification_status, 'mime_type' => $document->mime_type,
                'employment_history_id' => $document->employment_history_id === null ? null : (int) $document->employment_history_id,
                'employment_evidence_period' => $document->employment_evidence_period?->toDateString(),
                'size_bytes' => (int) $document->size_bytes, 'uploaded_at_utc' => $document->uploaded_at_utc,
            ])->values()->all(),
            'policy_acceptances' => $policyAcceptances,
            'orientation' => $orientation === null ? null : (array) $orientation,
        ];
    }

    private function notifyReviewers(User $employeeUser, int $employeeId, object $record, \DateTimeInterface $submittedAt): void
    {
        $reviewerIds = User::query()->where('users.account_status', 'active')->whereNull('users.deleted_at')
            ->where('users.id', '<>', $employeeUser->id)
            ->whereHas('roles', static fn ($roles) => $roles
                ->whereIn('name', ['HR', 'Admin'])->where('guard_name', 'web')
                ->whereHas('permissions', static fn ($permissions) => $permissions->where('name', 'employees.provision')))
            ->orderBy('users.id')->pluck('users.id');
        $publisher = app(NotificationPublisher::class);
        $occurrence = 'onboarding-'.$record->submission_version.'-'.$submittedAt->format('YmdHis.u');

        foreach ($reviewerIds as $reviewerId) {
            $publisher->publish(
                (int) $reviewerId, 'onboarding.submitted', 'onboarding', 'employee', $employeeId,
                'Onboarding ready for review', 'An employee submitted onboarding for review. Open Onboarding to review the form and documents.',
                $occurrence, 'employees.provision',
            );
        }
    }

    /** Enforce every field displayed as required before an onboarding submission is recorded. */
    private function assertProfileRequirementsComplete(User $actor, Employee $employee): void
    {
        $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $details = $employee->personalDetails()->first();
        $requiredPersonal = [
            'full_name' => $user->name,
            'father_name' => $details?->father_name,
            'mother_name' => $details?->mother_name,
            'date_of_birth' => $details?->date_of_birth,
            'gender' => $details?->gender,
            'personal_email' => $details?->personal_email,
            'mobile_number' => $details?->mobile_number,
            // Personal alternate number is optional (Yash, 2026-12-21).
        ];
        foreach ($requiredPersonal as $field => $value) {
            if ($value === null || trim((string) $value) === '') {
                throw ValidationException::withMessages([$field => 'Complete this required personal information field before continuing.']);
            }
        }
        if (filter_var($details->personal_email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['personal_email' => 'Enter a valid personal email address.']);
        }

        $addresses = $employee->addresses()->whereNull('effective_to')->get()->keyBy('address_type');
        foreach (['current', 'permanent'] as $type) {
            $address = $addresses->get($type);
            if ($address === null) {
                throw ValidationException::withMessages(['addresses' => 'Save both current and permanent addresses before continuing.']);
            }
            foreach (['line_1', 'line_2', 'locality', 'city', 'district', 'state', 'postal_code', 'country_code'] as $field) {
                $value = $address->getAttribute($field);
                if ($value === null || trim((string) $value) === '') {
                    throw ValidationException::withMessages([
                        'addresses' => 'Complete every required field in both current and permanent addresses before continuing.',
                    ]);
                }
            }
        }

        $hasEmergencyContact = $employee->emergencyContacts()->whereNull('effective_to')
            ->where('is_primary', true)
            ->whereNotNull('contact_name')->where('contact_name', '<>', '')
            ->whereNotNull('relationship')->where('relationship', '<>', '')
            ->whereNotNull('phone_number')->where('phone_number', '<>', '')
            // Emergency alternate number is compulsory too (Yash, 2026-12-21).
            ->whereNotNull('alternate_phone_number')->where('alternate_phone_number', '<>', '')->exists();
        if (! $hasEmergencyContact) {
            throw ValidationException::withMessages(['emergency_contacts' => 'Save one emergency contact (name, relationship, phone number and alternate phone number — both numbers are required) before continuing.']);
        }

        // All onboarding documents are compulsory (2026-12-17): profile
        // photo, KYC set, address proof for both addresses, resume and
        // bank proof. Rejected uploads never satisfy a requirement.
        $uploadedTypes = $employee->documents()
            ->where('verification_status', '!=', 'rejected')
            ->pluck('document_type')->unique()->all();
        $missingDocuments = [];
        foreach ([
            'passport_photo' => 'profile photograph',
            'masked_aadhaar' => 'masked Aadhaar card',
            'pan_card' => 'PAN card',
            'domicile_certificate' => 'domicile certificate',
            'resume' => 'resume',
            'bank_account_proof' => 'bank account proof',
        ] as $type => $label) {
            if (! in_array($type, $uploadedTypes, true)) {
                $missingDocuments[] = $label;
            }
        }
        if (array_intersect($uploadedTypes, ['driving_licence', 'passport_identity', 'voter_identity', 'voter_id_application_screenshot']) === []) {
            $missingDocuments[] = 'driving licence / passport / voter ID (any one)';
        }
        foreach (['current', 'permanent'] as $type) {
            $proofId = $addresses->get($type)?->proof_document_id;
            $proofOk = $proofId !== null && $employee->documents()->whereKey($proofId)
                ->where('document_type', 'address_proof')
                ->where('verification_status', '!=', 'rejected')->exists();
            if (! $proofOk) {
                $missingDocuments[] = $type.' address proof';
            }
        }
        if ($missingDocuments !== []) {
            throw ValidationException::withMessages([
                'documents' => 'Upload every required onboarding document before submission. Missing: '.implode(', ', $missingDocuments).'.',
            ]);
        }

        if (! $employee->educationRecords()->exists()) {
            throw ValidationException::withMessages(['education' => 'Add at least one complete education record before continuing.']);
        }
    }

    private function mutate(User $actor, \Closure $operation, string $action): void
    {
        DB::transaction(function () use ($actor, $operation, $action): void {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($current);
            $record = DB::table('employee_onboarding_records')->where('employee_id', $employee->getKey())
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            abort_if($record === null, 404);
            $operation($record);
            app(OrganizationAudit::class)->record($current, $action, 'employee', (int) $record->employee_id);
        }, 3);
    }

    private function assertEligible(User $actor): void
    {
        abort_unless($actor->canAuthenticate() || app(MfaSessionVerifier::class)->currentSessionMatches($actor), 403);
    }
}
