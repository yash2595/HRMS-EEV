<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingPolicyService
{
    private const TYPES = [
        'offer_letter', 'nda', 'privacy_policy', 'employee_handbook', 'code_of_conduct',
        'leave_policy', 'attendance_tcr_policy', 'it_asset_usage_policy', 'disciplinary_policy', 'company_policy',
    ];

    public function __construct(
        private readonly EmployeeDocumentValidator $validator,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly WorkspaceContext $workspace,
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly OrganizationAudit $audit,
        private readonly PolicyMediaStore $mediaStore,
    ) {}

    public function current(User $actor, ?Request $request = null): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->orderBy('policy_type')->orderBy('version')->get();
        $accepted = DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
            ->whereIn('policy_document_id', $policies->pluck('id'))->pluck('policy_document_id')->map(fn ($id): int => (int) $id)->all();

        return ['policies' => $policies->map(fn (object $policy): array => [
            'id' => (int) $policy->id, 'policy_type' => $policy->policy_type, 'version' => $policy->version,
            'title' => $policy->title, 'media_type' => $policy->media_type ?? 'pdf',
            'original_filename' => $policy->original_filename, 'size_bytes' => (int) ($policy->size_bytes ?? 0),
            'sha256' => $policy->sha256, 'mandatory' => (bool) $policy->mandatory,
            'accepted' => in_array((int) $policy->id, $accepted, true),
            'read_completed' => $this->hasReadCompleted($request, (int) $employee->id, (int) $policy->id, (string) $policy->sha256),
            'content_url' => route('api.v1.onboarding.policies.content', ['policy' => $policy->id]),
        ])->all()];
    }

    public function manageList(User $actor): array
    {
        return $this->manage($actor);
    }

    public function manage(User $actor): array
    {
        $this->assertPolicyManager($actor);
        $policies = DB::table('policy_documents')
            ->orderByRaw("CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return ['policies' => $policies->map(fn (object $policy): array => [
            'id' => (int) $policy->id, 'policy_type' => $policy->policy_type, 'version' => $policy->version,
            'title' => $policy->title, 'media_type' => $policy->media_type ?? 'pdf',
            'original_filename' => $policy->original_filename, 'size_bytes' => (int) ($policy->size_bytes ?? 0),
            'sha256' => $policy->sha256,
            'mandatory' => (bool) $policy->mandatory, 'status' => $policy->status,
            'effective_from_utc' => $policy->effective_from_utc,
            'retired_at_utc' => $policy->retired_at_utc,
            'content_url' => route('api.v1.onboarding.policies.manage-content', ['policy' => $policy->id]),
        ])->all()];
    }

    public function managementContent(User $actor, int $policyId): array
    {
        $this->assertPolicyManager($actor);
        $policy = DB::table('policy_documents')->where('id', $policyId)->first();
        if ($policy === null) {
            throw new NotFoundHttpException;
        }

        return $this->contentDetails($policy);
    }

    public function assertCanManage(User $actor): void
    {
        $this->assertPolicyManager($actor);
    }

    public function contentBytes(User $actor, int $policyId, int $maxBytes): ?string
    {
        $file = $this->streamContent($actor, $policyId);
        try {
            $size = @filesize($file['path']);
            if (! is_int($size) || $size < 1 || $size > $maxBytes) {
                return null;
            }
            $bytes = @file_get_contents($file['path']);

            return is_string($bytes) ? $bytes : null;
        } finally {
            if ($file['temporary']) {
                @unlink($file['path']);
            }
        }
    }

    /** @return array{path: string, media_type: string, filename: string} */
    public function streamContent(User $actor, int $policyId): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $policy = $this->currentPublishedPolicy($policyId);

        return $this->contentDetails($policy);
    }

    public function rememberContentOpened(User $actor, int $policyId, Request $request): void
    {
        if (! $request->hasSession()) {
            throw new ServiceUnavailableHttpException(null, 'The authenticated onboarding session is unavailable.');
        }
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $policy = $this->currentPublishedPolicy($policyId);
        $key = $this->readSessionKey((int) $employee->id, $policyId, (string) $policy->sha256);
        $existing = $request->session()->get($key);
        // Re-opening (MP4 range requests fetch content repeatedly) must
        // never downgrade a completed read back to unread.
        if (is_array($existing) && ($existing['read_completed'] ?? false) === true) {
            return;
        }
        $request->session()->put($key, [
            'opened_at_utc' => CarbonImmutable::now('UTC')->toISOString(), 'read_completed' => false,
        ]);
    }

    /** @return array{policy_id: int, read_completed: bool, read_at_utc: string} */
    public function recordRead(User $actor, int $policyId, array $input, Request $request): array
    {
        if (! $request->hasSession()) {
            throw new ServiceUnavailableHttpException(null, 'The authenticated onboarding session is unavailable.');
        }
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $policy = $this->currentPublishedPolicy($policyId);
        $acknowledgement = ($policy->media_type ?? 'pdf') === 'mp4' ? 'video_completed' : 'scroll_acknowledged';
        if (count($input) !== 1 || ! array_key_exists($acknowledgement, $input)) {
            throw ValidationException::withMessages(['policy' => 'Provide only the required policy viewing acknowledgement.']);
        }
        Validator::make($input, [$acknowledgement => ['required', 'accepted']])->validate();
        $key = $this->readSessionKey((int) $employee->id, $policyId, (string) $policy->sha256);
        $state = $request->session()->get($key);
        if (! is_array($state) || ! isset($state['opened_at_utc'])) {
            throw ValidationException::withMessages(['policy' => 'Open this policy in the current onboarding session before marking it read.']);
        }
        if (($state['read_completed'] ?? false) === true) {
            return ['policy_id' => $policyId, 'read_completed' => true, 'read_at_utc' => (string) $state['read_at_utc']];
        }

        $readAt = CarbonImmutable::now('UTC');
        $state['read_completed'] = true;
        $state['read_at_utc'] = $readAt->toISOString();
        $request->session()->put($key, $state);
        $this->audit->record($actor, 'onboarding.policy_read_completed', 'policy_document', $policyId, null, [
            'policy_type' => $policy->policy_type, 'version' => $policy->version, 'policy_sha256' => $policy->sha256,
            'evidence' => $acknowledgement === 'video_completed'
                ? 'authenticated_client_video_completion_acknowledgement' : 'authenticated_client_scroll_acknowledgement',
        ]);

        return ['policy_id' => $policyId, 'read_completed' => true, 'read_at_utc' => $readAt->toISOString()];
    }

    /** @return array{policy_id: int, accepted: bool, accepted_at_utc: string} */
    public function accept(User $actor, int $policyId, array $input, Request $request): array
    {
        if (array_diff(array_keys($input), ['scroll_acknowledged']) !== []) {
            throw ValidationException::withMessages(['policy' => 'Provide only the scroll acknowledgement.']);
        }
        Validator::make($input, ['scroll_acknowledged' => ['required', 'accepted']])->validate();

        if (! $request->hasSession()) {
            throw new ServiceUnavailableHttpException(null, 'The authenticated onboarding session is unavailable.');
        }

        $acceptanceId = null;
        $result = DB::transaction(function () use ($actor, $policyId, $request, &$acceptanceId): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            // Two legitimate acceptors: a candidate still in onboarding
            // (editable record), and an already-active employee accepting
            // a newly published mandatory policy after onboarding ended.
            // Anyone else (exited/archived/not yet active) stays blocked.
            Gate::forUser($user)->authorize('updateProfile', $employee);
            $onboardingRecord = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
                ->orderByDesc('submission_version')->lockForUpdate()->first();
            $inOnboarding = $onboardingRecord !== null
                && in_array($onboardingRecord->status, ['draft', 'in_progress', 'correction_required'], true);
            $activeEmployee = $employee->status === 'active' && $employee->archived_at === null
                && $user->account_status === 'active';
            abort_unless($inOnboarding || $activeEmployee, 403);
            $policy = DB::table('policy_documents')->where('id', $policyId)->lockForUpdate()->first();
            if ($policy === null || $policy->status !== 'published' || $policy->effective_from_utc === null
                || CarbonImmutable::parse($policy->effective_from_utc, 'UTC')->greaterThan(CarbonImmutable::now('UTC'))
                || ($policy->retired_at_utc !== null && CarbonImmutable::parse($policy->retired_at_utc, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC')))) {
                throw new NotFoundHttpException;
            }
            $existing = DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
                ->where('policy_document_id', $policyId)->lockForUpdate()->first();
            if ($existing !== null) {
                $acceptanceId = (int) $existing->id;

                return ['policy_id' => $policyId, 'accepted' => true, 'accepted_at_utc' => (string) $existing->accepted_at_utc];
            }
            $this->assertContentAvailable($policy);
            $currentPolicies = $this->publishedPolicies();
            if ($currentPolicies->isEmpty()) {
                throw ValidationException::withMessages(['policy' => 'No current policy documents are available to accept.']);
            }
            // Onboarding candidates read every current policy before any
            // acceptance. An active employee accepting one newly published
            // policy only has to read that policy — the rest were accepted
            // during onboarding and must not block this acceptance.
            $mustRead = $inOnboarding ? $currentPolicies
                : $currentPolicies->filter(fn (object $row): bool => (int) $row->id === $policyId);
            foreach ($mustRead as $currentPolicy) {
                $readState = $request->session()->get($this->readSessionKey(
                    (int) $employee->id, (int) $currentPolicy->id, (string) $currentPolicy->sha256,
                ));
                if (! is_array($readState) || ($readState['read_completed'] ?? false) !== true) {
                    throw ValidationException::withMessages(['policy' => $inOnboarding
                        ? 'Read every current policy before accepting any policy.'
                        : 'Open and read this policy fully before accepting it.']);
                }
            }
            $now = CarbonImmutable::now('UTC');
            $acceptanceId = (int) DB::table('employee_policy_acceptances')->insertGetId([
                'employee_id' => $employee->id, 'policy_document_id' => $policyId,
                'scrolled_to_end_at_utc' => $now, 'accepted_at_utc' => $now,
                'evidence' => json_encode([
                    'source' => $inOnboarding ? 'authenticated_onboarding_client' : 'authenticated_active_employee_client',
                    'media_type' => $policy->media_type ?? 'pdf',
                    'policy_sha256' => $policy->sha256,
                    'scroll_acknowledged' => true,
                    'limitation' => 'Client acknowledgement records the action; it does not prove comprehension or guarantee physical scrolling.',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($user, 'onboarding.policy_accepted', 'employee', (int) $employee->id, null, [
                'policy_document_id' => $policyId, 'policy_type' => $policy->policy_type, 'version' => $policy->version,
                'policy_sha256' => $policy->sha256,
            ]);
            $notifier = app(WorkflowEventNotifier::class);
            $notifier->notifyHr('employees.onboarding.review', 'onboarding.policy_accepted', 'onboarding',
                'policy_document', $policyId, 'Policy accepted',
                $notifier->employeeName((int) $employee->id).' accepted "'.($policy->title ?? $policy->policy_type).'" ('.$policy->version.').',
                'policy-accepted-'.$employee->id.'-'.$policyId, (int) $user->id);

            return ['policy_id' => $policyId, 'accepted' => true, 'accepted_at_utc' => $now->toISOString()];
        }, 3);
        // Master Drive (Yash 2026-12-21): save ONLY the accepted-policy
        // acknowledgement (plus employee documents elsewhere). Queued
        // after commit so the sync job can read the acceptance row;
        // queueing never throws and never blocks acceptance.
        if ($acceptanceId !== null) {
            $employee = Employee::query()->where('user_id', $actor->id)->first();
            if ($employee instanceof Employee) {
                app(\App\Services\Drive\EmployeeDriveSyncService::class)
                    ->queuePolicyAcceptance($employee, $acceptanceId, $actor);
            }
        }

        return $result;
    }

    public function upload(User $actor, array $input, UploadedFile $file): array
    {
        $this->assertPolicyManager($actor);
        $data = Validator::make($input, [
            'policy_type' => ['required', 'string', Rule::in(self::TYPES)],
            'version' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D'],
            'title' => ['required', 'string', 'max:190'],
            'mandatory' => ['required', 'boolean'],
        ])->validate();
        $info = $this->validator->inspectPolicyMedia($file);
        $sourcePath = $file->getRealPath();
        $sourceHash = is_string($sourcePath) ? hash_file('sha256', $sourcePath) : false;
        if (! is_string($sourcePath) || ! is_file($sourcePath) || ! is_readable($sourcePath)
            || ! is_string($sourceHash) || ! hash_equals($info['hash'], $sourceHash)) {
            throw new ServiceUnavailableHttpException(null, 'Document upload is unavailable.');
        }
        // Type/size/content validation in inspectPolicyMedia() above is
        // the upload gate; no malware scanner is used.

        $key = 'onboarding/policies/'.Str::uuid().'.'.$info['extension'];
        $disk = Storage::disk('private');
        $databaseBacked = $info['media_type'] === 'pdf';
        $stored = false;
        try {
            if (! $databaseBacked) {
                $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
                if (! $stored) {
                    throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
                }
                $path = $disk->path($key);
                $storedHash = hash_file('sha256', $path);
                if (! is_string($storedHash) || ! hash_equals($info['hash'], $storedHash)) {
                    throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
                }
            }
            $policyId = DB::transaction(function () use ($actor, $data, $key, $info, $databaseBacked, $sourcePath): int {
                $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertPolicyManager($user);
                if (DB::table('policy_documents')->where('policy_type', $data['policy_type'])
                    ->where('version', $data['version'])->exists()) {
                    throw new ConflictHttpException('This policy version already exists. Upload a new version identifier.');
                }
                $id = DB::table('policy_documents')->insertGetId([
                    'policy_type' => $data['policy_type'], 'version' => $data['version'], 'title' => trim($data['title']),
                    'media_type' => $info['media_type'], 'original_filename' => $info['original_filename'],
                    'size_bytes' => $info['bytes'], 'storage_disk' => $databaseBacked ? 'database' : 'private', 'storage_key' => $key, 'sha256' => $info['hash'],
                    'mandatory' => (bool) $data['mandatory'], 'status' => 'draft', 'published_by_user_id' => null,
                    'effective_from_utc' => null, 'retired_at_utc' => null, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                if ($databaseBacked) {
                    $this->mediaStore->store((int) $id, $sourcePath, (int) $info['bytes'], (string) $info['hash']);
                }
                $this->audit->record($user, 'onboarding.policy_uploaded', 'policy_document', (int) $id, null, [
                    'policy_type' => $data['policy_type'], 'version' => $data['version'], 'media_type' => $info['media_type'],
                    'size_bytes' => $info['bytes'], 'sha256' => $info['hash'],
                ]);

                return (int) $id;
            }, 3);

            return ['id' => $policyId, 'status' => 'draft', 'policy_type' => $data['policy_type'],
                'version' => $data['version'], 'media_type' => $info['media_type'], 'size_bytes' => $info['bytes']];
        } catch (\Throwable $exception) {
            if ($stored) {
                try {
                    $disk->delete($key);
                } catch (\Throwable) {
                    // A failed compensation is reconciled operationally without logging private paths.
                }
            }
            if ($exception instanceof ValidationException || $exception instanceof HttpException) {
                throw $exception;
            }
            throw new ServiceUnavailableHttpException(null, 'Policy document upload could not be completed.');
        }
    }

    public function publish(User $actor, int $policyId): array
    {
        return DB::transaction(function () use ($actor, $policyId): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertPolicyManager($user);
            $target = DB::table('policy_documents')->where('id', $policyId)->first();
            if ($target === null) {
                throw new NotFoundHttpException;
            }
            // Lock published rows of the SAME policy_type plus the target
            // row so concurrent publishes of one type replace its prior
            // active version atomically. Other policy types stay published:
            // publishing a new NDA must never retire the handbook.
            DB::table('policy_documents')->where('status', 'published')
                ->where('policy_type', $target->policy_type)->orderBy('id')->lockForUpdate()->get(['id']);
            $policy = DB::table('policy_documents')->where('id', $policyId)->lockForUpdate()->first();
            if ($policy === null || $policy->status !== 'draft') {
                throw ValidationException::withMessages(['policy' => 'Only an unpublished draft can be published.']);
            }
            $this->assertContentAvailable($policy);
            $now = CarbonImmutable::now('UTC');
            DB::table('policy_documents')->where('status', 'published')
                ->where('policy_type', $policy->policy_type)->where('id', '!=', $policyId)
                ->update(['status' => 'retired', 'retired_at_utc' => $now, 'updated_at' => $now]);
            DB::table('policy_documents')->where('id', $policyId)->update([
                'status' => 'published', 'published_by_user_id' => $user->id,
                'effective_from_utc' => $now, 'retired_at_utc' => null, 'updated_at' => $now,
            ]);
            $this->audit->record($user, 'onboarding.policy_published', 'policy_document', $policyId, null, [
                'policy_type' => $policy->policy_type, 'version' => $policy->version, 'sha256' => $policy->sha256,
            ]);

            return ['id' => $policyId, 'status' => 'published', 'effective_from_utc' => $now->toISOString()];
        }, 3);
    }

    public function update(User $actor, int $policyId, array $input, ?UploadedFile $file = null): array
    {
        $this->assertPolicyManager($actor);
        $data = Validator::make($input, [
            'title' => ['sometimes', 'required', 'string', 'max:190'],
            'mandatory' => ['sometimes', 'required', 'boolean'],
            'version' => ['sometimes', 'required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/D'],
        ])->validate();

        if ($file !== null) {
            $existing = DB::table('policy_documents')->where('id', $policyId)->first();
            if ($existing === null) {
                throw new NotFoundHttpException;
            }
            $nextVersion = $data['version'] ?? $this->nextVersionString((string) $existing->policy_type, (string) $existing->version);
            $uploaded = $this->upload($actor, [
                'policy_type' => (string) $existing->policy_type,
                'version' => $nextVersion,
                'title' => trim((string) ($data['title'] ?? $existing->title)),
                'mandatory' => array_key_exists('mandatory', $data) ? (bool) $data['mandatory'] : (bool) $existing->mandatory,
            ], $file);

            if ($existing->status === 'published') {
                return $this->publish($actor, (int) $uploaded['id']);
            }

            return $uploaded;
        }

        if ($data === []) {
            throw ValidationException::withMessages(['policy' => 'Provide updated title, mandatory flag, or a replacement PDF file.']);
        }

        return DB::transaction(function () use ($actor, $policyId, $data): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertPolicyManager($user);
            $policy = DB::table('policy_documents')->where('id', $policyId)->lockForUpdate()->first();
            if ($policy === null) {
                throw new NotFoundHttpException;
            }
            $updates = ['updated_at' => CarbonImmutable::now('UTC')];
            if (array_key_exists('title', $data)) {
                $updates['title'] = trim((string) $data['title']);
            }
            if (array_key_exists('mandatory', $data)) {
                $updates['mandatory'] = (bool) $data['mandatory'];
            }
            if (array_key_exists('version', $data) && $data['version'] !== $policy->version) {
                if (DB::table('policy_documents')
                    ->where('policy_type', $policy->policy_type)
                    ->where('version', $data['version'])
                    ->where('id', '!=', $policyId)
                    ->exists()) {
                    throw new ConflictHttpException('This policy version already exists. Choose a different version identifier.');
                }
                $updates['version'] = $data['version'];
            }
            DB::table('policy_documents')->where('id', $policyId)->update($updates);
            $updated = DB::table('policy_documents')->where('id', $policyId)->first();
            $this->audit->record($user, 'onboarding.policy_updated', 'policy_document', $policyId, null, [
                'policy_type' => $policy->policy_type, 'version' => $policy->version, 'fields' => array_keys($data),
            ]);

            return [
                'id' => (int) $updated->id,
                'policy_type' => $updated->policy_type,
                'version' => $updated->version,
                'title' => $updated->title,
                'mandatory' => (bool) $updated->mandatory,
                'status' => $updated->status,
            ];
        }, 3);
    }

    private function nextVersionString(string $policyType, string $currentVersion): string
    {
        $base = preg_replace('/-rev\d+$/', '', $currentVersion) ?: $currentVersion;
        for ($i = 2; $i <= 500; $i += 1) {
            $candidate = substr($base, 0, 22).'-rev'.$i;
            if (! DB::table('policy_documents')->where('policy_type', $policyType)->where('version', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'v'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
    }

    private function currentPublishedPolicy(int $id): object
    {
        $now = CarbonImmutable::now('UTC');
        $policy = DB::table('policy_documents')->where('id', $id)->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))->first();
        if ($policy === null) {
            throw new NotFoundHttpException;
        }

        return $policy;
    }

    private function publishedPolicies(): Collection
    {
        $now = CarbonImmutable::now('UTC');

        return DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->orderBy('id')->get(['id', 'policy_type', 'version', 'sha256']);
    }

    private function readSessionKey(int $employeeId, int $policyId, string $sha256): string
    {
        return 'onboarding.policy_read.'.$employeeId.'.'.$policyId.'.'.strtolower($sha256);
    }

    private function hasReadCompleted(?Request $request, int $employeeId, int $policyId, string $sha256): bool
    {
        if ($request === null || ! $request->hasSession()) {
            return false;
        }
        $state = $request->session()->get($this->readSessionKey($employeeId, $policyId, $sha256));

        return is_array($state) && ($state['read_completed'] ?? false) === true;
    }

    /** @return array{path: string, media_type: string, filename: string, temporary: bool} */
    private function contentDetails(object $policy): array
    {
        $mediaType = $policy->media_type ?? 'pdf';
        if (! in_array($mediaType, ['pdf', 'mp4'], true)) {
            throw new NotFoundHttpException;
        }

        $databaseBacked = $mediaType === 'pdf' && $policy->storage_disk === 'database';

        return ['path' => $databaseBacked ? $this->mediaStore->materialize($policy) : $this->verifiedPath($policy),
            'temporary' => $databaseBacked, 'media_type' => $mediaType,
            'filename' => $policy->original_filename ?: 'company-policy.'.$mediaType];
    }

    private function assertContentAvailable(object $policy): void
    {
        if (($policy->media_type ?? 'pdf') === 'pdf' && $policy->storage_disk === 'database') {
            $this->mediaStore->assertAvailable($policy);
            return;
        }
        $this->verifiedPath($policy);
    }

    private function verifiedPath(object $policy): string
    {
        $mediaType = $policy->media_type ?? 'pdf';
        if ($policy->storage_disk !== 'private'
            || ! in_array($mediaType, ['pdf', 'mp4'], true)
            || preg_match('#^onboarding/policies/[a-f0-9-]{36}\.'.preg_quote($mediaType, '#').'$#D', $policy->storage_key) !== 1) {
            throw new NotFoundHttpException;
        }
        try {
            $disk = Storage::disk('private');
            if (! $disk->exists($policy->storage_key)) {
                throw new ServiceUnavailableHttpException(null, 'Policy PDF is unavailable. Ask HR to reupload it.');
            }
            $path = $disk->path($policy->storage_key);
            if (! is_file($path) || ! is_string($policy->sha256)
                || ! hash_equals($policy->sha256, hash_file('sha256', $path))) {
                throw new ServiceUnavailableHttpException(null, 'Policy document integrity verification failed.');
            }

            return $path;
        } catch (NotFoundHttpException|ServiceUnavailableHttpException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new ServiceUnavailableHttpException(null, 'Policy document storage is unavailable.');
        }
    }

    private function assertPolicyManager(User $actor): void
    {
        abort_unless(in_array($this->workspace->activeRoleName($actor), ['HR', 'Admin'], true)
            && $this->authorization->hasPermission($actor, 'employees.provision'), 403);
    }
}
