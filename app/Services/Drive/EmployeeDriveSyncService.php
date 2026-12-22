<?php

namespace App\Services\Drive;

use App\Jobs\SyncEmployeeDriveItem;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeDriveFolder;
use App\Models\EmployeeDriveSyncItem;
use App\Models\User;
use App\Services\Employees\AuditHashChain;
use App\Services\Employees\EmployeeDocumentMediaStore;
use App\Services\Employees\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Employee Google Drive folder sync (Yash spec 2026-12-16).
 *
 * One folder per employee inside the Admin-configured master folder:
 *   "<EmployeeCode> - <Full Name>"/  (files directly inside, no subfolders)
 *
 * Yash spec 2026-12-21: ONLY employee documents and the accepted-policy
 * acknowledgement are saved. No employee-details snapshot, no TCR, no
 * attendance, no tasks, no orientation file, and no empty subfolders.
 * The employee folder itself is created lazily on the first document /
 * policy acceptance, never on its own.
 *
 * Hard rules:
 *  - ACCESS ONLY ADMIN: master link/mail, folder links and sync status
 *    are visible to Admin only (UI + API). HR/Manager/TL/Employee see
 *    nothing Drive-related.
 *  - APPEND-ONLY: HRMS only adds Drive folders/files. It never deletes,
 *    trashes, moves or overwrites; a re-upload is a new versioned file
 *    and the old file remains. Deleting in HRMS never deletes the copy.
 *  - The HRMS database/private storage remains the source of truth.
 *    Every copy is a queued, retryable, idempotent sync item; a Drive
 *    failure never blocks onboarding, upload, TCR submit or orientation.
 *  - Off by default until Admin enables it in Master Drive settings.
 */
class EmployeeDriveSyncService
{
    public function __construct(
        private readonly DriveClient $drive,
        private readonly DriveSettings $settings,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->enabled();
    }

    public function isConfigured(): bool
    {
        return $this->settings->isConfigured();
    }

    public function isAdmin(User $actor): bool
    {
        return app(WorkspaceContext::class)->activeRoleName($actor) === 'Admin';
    }

    /** "<EmployeeCode> - <Full Name>", sanitised for Drive. */
    public function folderNameFor(Employee $employee): string
    {
        $code = trim((string) ($employee->getAttribute('employee_number') ?? ''));
        if ($code === '') {
            $code = 'E2V-'.$employee->getKey();
        }
        $name = trim((string) ($employee->user?->name ?? ''));
        if ($name === '') {
            $name = 'Employee '.$employee->getKey();
        }
        $folder = $code.' - '.$name;
        $folder = preg_replace('/[\/\\\\\x00-\x1F\x7F]+/u', ' ', $folder) ?? $folder;
        $folder = preg_replace('/\s+/u', ' ', $folder) ?? $folder;

        return mb_substr(trim($folder), 0, 200);
    }

    // ------------------------------------------------------------------
    // Queueing (all no-ops while disabled; never throw to the caller)
    // ------------------------------------------------------------------

    /**
     * No standalone folder provisioning (Yash 2026-12-21): an empty
     * employee folder must never be created. The folder is created
     * lazily when the first document / policy acceptance syncs.
     */
    public function queueFolderProvisioning(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        return null;
    }

    /** Disabled (Yash 2026-12-21): no employee-details snapshot in Drive. */
    public function queueSnapshot(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        return null;
    }

    public function queueDocument(EmployeeDocument $document, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        $employee = $document->employee;
        if (! $employee instanceof Employee) {
            return null;
        }

        return $this->queue($employee, 'document', 'employee_document', (int) $document->getKey(),
            'document:'.$document->getKey(), null, null, null, $actor);
    }

    /** Disabled (Yash 2026-12-21): no TCR copies in Drive. */
    public function queueTcrSubmission(mixed $submission, ?User $actor = null, bool $newVersion = false): void
    {
    }

    /** Disabled (Yash 2026-12-21): no orientation file in Drive. */
    public function queueOrientationAcknowledgement(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        return null;
    }

    /**
     * Accepted-policy acknowledgement: one small JSON proof per policy
     * the employee accepted (policy title/type/version/hash + when it
     * was accepted). This is the ONLY policy artefact saved to Drive.
     */
    public function queuePolicyAcceptance(Employee $employee, int $acceptanceId, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        if (! $this->enabled() || ! Schema::hasTable('employee_policy_acceptances')) {
            return null;
        }
        $exists = DB::table('employee_policy_acceptances')
            ->where('id', $acceptanceId)->where('employee_id', $employee->getKey())->exists();
        if (! $exists) {
            return null;
        }

        return $this->queue($employee, 'policy_acceptance', 'employee_policy_acceptance', $acceptanceId,
            'policy-acceptance:'.$acceptanceId, null, null, 'application/json', $actor);
    }

    /** Queue every policy acceptance the employee has already made. */
    public function queuePolicyAcceptances(Employee $employee, ?User $actor = null): void
    {
        if (! $this->enabled() || ! Schema::hasTable('employee_policy_acceptances')) {
            return;
        }
        DB::table('employee_policy_acceptances')->where('employee_id', $employee->getKey())
            ->orderBy('id')->pluck('id')
            ->each(fn ($id) => $this->queuePolicyAcceptance($employee, (int) $id, $actor));
    }

    /**
     * Backfill entry point (drive-sync:backfill / Admin provision):
     * existing employee documents + accepted-policy acknowledgements
     * only. Without $includeExisting nothing is queued at all — no
     * empty folder, no snapshot. Idempotent.
     */
    public function provisionEmployee(Employee $employee, ?User $actor = null, bool $includeExisting = false): void
    {
        if (! $this->enabled() || ! $includeExisting) {
            return;
        }
        if (Schema::hasTable('employee_documents')) {
            EmployeeDocument::query()->where('employee_id', $employee->getKey())
                ->orderBy('id')->each(fn (EmployeeDocument $document) => $this->queueDocument($document, $actor));
        }
        $this->queuePolicyAcceptances($employee, $actor);
    }

    private function queue(
        Employee $employee, string $kind, string $referenceType, int $referenceId,
        string $dedupeKey, ?string $subfolder, ?string $fileName, ?string $mimeType,
        ?User $actor, bool $adoptExisting = true,
    ): ?EmployeeDriveSyncItem {
        if (! $this->enabled()) {
            return null;
        }
        try {
            if (! Schema::hasTable('employee_drive_sync_items')) {
                return null; // migration not run yet: stay inert, never break the caller
            }
            $item = EmployeeDriveSyncItem::query()->where('dedupe_key', $dedupeKey)->first()
                ?? new EmployeeDriveSyncItem;
            $item->forceFill(['dedupe_key' => $dedupeKey]);
            $alreadySynced = $item->exists && $item->status === 'synced';
            if ($alreadySynced && $kind === 'folder') {
                // Master changed: new saves must provision a folder in the
                // new master (old master's folders stay untouched).
                $folderRow = EmployeeDriveFolder::query()
                    ->where('employee_id', $employee->getKey())->first();
                if ($folderRow === null || $folderRow->master_folder_id !== $this->settings->masterFolderId()) {
                    $alreadySynced = false;
                }
            }
            $item->forceFill([
                'employee_id' => $employee->getKey(),
                'kind' => $kind,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'target_subfolder' => $subfolder,
                'file_name' => $fileName ?? $item->file_name,
                'mime_type' => $mimeType ?? $item->mime_type,
                'adopt_existing' => $item->exists ? $item->adopt_existing : $adoptExisting,
                'queued_by_user_id' => $actor?->getKey() ?? $item->queued_by_user_id,
            ]);
            if (! $alreadySynced) {
                $item->status = 'pending';
                $item->last_error = null;
            }
            $item->save();

            if ($kind === 'document') {
                $this->mirrorDocumentStatus($item);
            }
            if (! $alreadySynced) {
                $this->dispatch($item);
            }

            return $item->fresh();
        } catch (\Throwable $exception) {
            // Sync queueing must never block onboarding/upload/submit.
            Log::warning('drive_sync.queue_failed', [
                'employee_id' => $employee->getKey(), 'kind' => $kind,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function dispatch(EmployeeDriveSyncItem $item): void
    {
        try {
            SyncEmployeeDriveItem::dispatch((int) $item->getKey());
        } catch (\Throwable $exception) {
            // With the sync queue driver the job runs inline and a Drive
            // failure surfaces here; the item row already carries the
            // exact error/status, and the caller must not be blocked.
            Log::warning('drive_sync.dispatch_failed', [
                'item_id' => $item->getKey(), 'error' => $exception->getMessage(),
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Processing (queued job) — append-only, integrity-verified
    // ------------------------------------------------------------------

    /**
     * Process one sync item. Throws DriveSyncException on failure after
     * recording attempts + exact error, so the queue can retry with
     * backoff; the final attempt leaves status=failed for Admin.
     * Never deletes/trashes/moves/overwrites any Drive file.
     */
    public function processItem(int $itemId): void
    {
        $item = EmployeeDriveSyncItem::query()->find($itemId);
        if ($item === null || $item->status === 'synced') {
            return;
        }
        if (! $this->enabled()) {
            $item->forceFill(['status' => 'skipped',
                'last_error' => 'Drive auto-save is disabled in Admin settings (Master Drive).'])->save();
            $this->mirrorDocumentStatus($item);

            return;
        }
        $employee = Employee::query()->with('user')->find($item->employee_id);
        if ($employee === null) {
            $item->forceFill(['status' => 'failed', 'last_error' => 'Employee no longer exists.'])->save();

            return;
        }

        if (! in_array($item->kind, ['document', 'policy_acceptance'], true)) {
            // Yash 2026-12-21: only documents + accepted-policy
            // acknowledgement sync. Anything queued by an older build
            // (snapshot/TCR/orientation/folder) is skipped, never saved.
            $item->forceFill(['status' => 'skipped',
                'last_error' => 'Only employee documents and accepted-policy acknowledgement are saved to Master Drive.'])->save();
            $this->mirrorDocumentStatus($item);

            return;
        }
        $item->forceFill(['attempts' => (int) $item->attempts + 1, 'status' => 'pending'])->save();
        try {
            if ($this->settings->masterFolderId() === null) {
                throw new DriveSyncException('Master Drive folder is not set. Set it in Admin settings (Master Drive).');
            }
            $folder = $this->ensureEmployeeFolder($employee, $item->queued_by_user_id);
            [$fileName, $mimeType, $contents] = $this->buildContents($item, $employee);
            $parentId = $this->subfolderId($folder, $item->target_subfolder);
            $result = $this->appendOnlyUpload($item, $parentId, $fileName, $mimeType, $contents);
            $item->forceFill([
                'file_name' => $result['file_name'], 'mime_type' => $mimeType,
                'drive_file_id' => $result['id'], 'drive_file_link' => $result['link'],
                'size_bytes' => $result['size_bytes'], 'checksum_md5' => $result['md5'],
                'note' => $result['note'],
            ]);
            $item->forceFill([
                'status' => 'synced', 'last_error' => null,
                'synced_at_utc' => CarbonImmutable::now('UTC'),
            ])->save();
            $this->mirrorDocumentStatus($item);
            $this->audit($item->queued_by_user_id, 'drive.sync.succeeded', $item, [
                'kind' => $item->kind, 'employee_id' => (int) $item->employee_id,
                'file_name' => $item->file_name, 'drive_file_id' => $item->drive_file_id,
                'size_bytes' => $item->size_bytes, 'checksum_md5' => $item->checksum_md5,
                'attempts' => (int) $item->attempts, 'note' => $item->note,
            ]);
        } catch (\Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 2000);
            $exhausted = (int) $item->attempts >= (int) config('google-drive.max_attempts', 5);
            $item->forceFill([
                'status' => $exhausted ? 'failed' : 'pending',
                'last_error' => $message,
            ])->save();
            $this->mirrorDocumentStatus($item);
            $this->audit($item->queued_by_user_id, 'drive.sync.failed', $item, [
                'kind' => $item->kind, 'employee_id' => (int) $item->employee_id,
                'attempts' => (int) $item->attempts, 'exhausted' => $exhausted, 'error' => $message,
            ]);
            throw $exception instanceof DriveSyncException
                ? $exception : new DriveSyncException($message, 0, $exception);
        }
    }

    /**
     * Append-only upload with integrity verification:
     *  - same-name file exists + adopt_existing (lost-response retry):
     *    adopt it when size/MD5 match; on mismatch it is a partial —
     *    keep it, report it, upload a new versioned file.
     *  - same-name file exists + new version requested: upload a new
     *    versioned file; the old file remains untouched.
     *  - after every upload, verify Drive size + MD5 against the source;
     *    a corrupt/partial upload is kept and reported, and a new
     *    versioned copy is uploaded. Nothing is ever deleted/overwritten.
     *
     * @return array{id: string, link: string, file_name: string, size_bytes: ?int, md5: ?string, note: ?string}
     */
    private function appendOnlyUpload(
        EmployeeDriveSyncItem $item, string $parentId,
        string $fileName, string $mimeType, string $contents,
    ): array {
        $expectedSize = strlen($contents);
        $expectedMd5 = md5($contents);
        $notes = [];

        $existing = $this->drive->findFileByName($fileName, $parentId);
        if ($existing !== null && $item->adopt_existing) {
            if ($existing['size_bytes'] === $expectedSize && $existing['md5'] === $expectedMd5) {
                return ['id' => $existing['id'], 'link' => $existing['link'], 'file_name' => $fileName,
                    'size_bytes' => $existing['size_bytes'], 'md5' => $existing['md5'],
                    'note' => 'Adopted existing Drive file on retry (no duplicate created).'];
            }
            $notes[] = 'Existing Drive file "'.$fileName.'" ('.$existing['id'].') did not match '
                .'(size '.var_export($existing['size_bytes'], true).' vs '.$expectedSize.'); '
                .'kept as-is (append-only) and uploaded a new versioned copy.';
            $this->audit($item->queued_by_user_id, 'drive.sync.partial_detected', $item, [
                'file_name' => $fileName, 'drive_file_id' => $existing['id'],
                'expected_size' => $expectedSize, 'found_size' => $existing['size_bytes'],
            ]);
            $fileName = $this->versionedName($fileName, $item);
        } elseif ($existing !== null) {
            $fileName = $this->versionedName($fileName, $item);
            $notes[] = 'Saved as new versioned file; previous version kept (append-only).';
        }

        // Persist the chosen name before uploading so a retry adopts
        // this exact file instead of creating another version.
        $item->forceFill(['file_name' => $fileName, 'adopt_existing' => true])->save();

        $uploaded = $this->drive->uploadFile($parentId, $fileName, $mimeType, $contents);
        $meta = $this->drive->getFileMetadata($uploaded['id']);
        if ($meta['size_bytes'] === $expectedSize && $meta['md5'] === $expectedMd5) {
            return ['id' => $uploaded['id'], 'link' => $uploaded['link'], 'file_name' => $fileName,
                'size_bytes' => $meta['size_bytes'], 'md5' => $meta['md5'],
                'note' => $notes === [] ? null : implode(' ', $notes)];
        }

        // Partial/corrupt upload: keep it (append-only), report to Admin
        // via note + audit, and add a fresh versioned copy.
        $notes[] = 'Uploaded file "'.$fileName.'" ('.$uploaded['id'].') failed integrity verification '
            .'(size '.var_export($meta['size_bytes'], true).' vs '.$expectedSize.'); '
            .'kept as-is (append-only) and uploaded a new versioned copy.';
        $this->audit($item->queued_by_user_id, 'drive.sync.partial_detected', $item, [
            'file_name' => $fileName, 'drive_file_id' => $uploaded['id'],
            'expected_size' => $expectedSize, 'found_size' => $meta['size_bytes'],
            'expected_md5' => $expectedMd5, 'found_md5' => $meta['md5'],
        ]);
        $retryName = $this->versionedName($fileName, $item);
        $item->forceFill(['file_name' => $retryName, 'adopt_existing' => true])->save();
        $second = $this->drive->uploadFile($parentId, $retryName, $mimeType, $contents);
        $secondMeta = $this->drive->getFileMetadata($second['id']);
        if ($secondMeta['size_bytes'] !== $expectedSize || $secondMeta['md5'] !== $expectedMd5) {
            throw new DriveSyncException(
                'Drive upload integrity verification failed twice for "'.$fileName
                .'" (expected '.$expectedSize.' bytes, MD5 '.$expectedMd5.'). '
                .'Partial files were kept in Drive (append-only) for Admin review.'
            );
        }

        return ['id' => $second['id'], 'link' => $second['link'], 'file_name' => $retryName,
            'size_bytes' => $secondMeta['size_bytes'], 'md5' => $secondMeta['md5'],
            'note' => implode(' ', $notes)];
    }

    private function versionedName(string $fileName, EmployeeDriveSyncItem $item): string
    {
        $stamp = CarbonImmutable::now('UTC')->format('Ymd-His');
        $suffix = '-v'.$stamp.'-'.$item->getKey();
        $dot = strrpos($fileName, '.');

        return $dot === false
            ? $fileName.$suffix
            : substr($fileName, 0, $dot).$suffix.substr($fileName, $dot);
    }

    /**
     * Create (or reuse) the employee folder in the current
     * master folder. Idempotent; existing folders are never deleted,
     * moved or renamed. If Admin changed the master folder, a NEW folder
     * is created in the new master for new saves (old master untouched)
     * and the row points at the new folder.
     */
    public function ensureEmployeeFolder(Employee $employee, ?int $actorUserId = null): EmployeeDriveFolder
    {
        $masterId = $this->settings->masterFolderId();
        if ($masterId === null) {
            throw new DriveSyncException('Master Drive folder is not set. Set it in Admin settings (Master Drive).');
        }
        $row = EmployeeDriveFolder::query()->where('employee_id', $employee->getKey())->first()
            ?? new EmployeeDriveFolder;
        $row->forceFill(['employee_id' => $employee->getKey()]);
        // No subfolders (Yash 2026-12-21): documents and the accepted-
        // policy acknowledgement sit directly in the employee folder.
        // Subfolders an older build created are left untouched in Drive
        // (append-only); they are simply never created again.
        $knownSubfolders = is_array($row->subfolders) ? $row->subfolders : [];
        $sameMaster = $row->exists && $row->master_folder_id === $masterId;
        if ($sameMaster && is_string($row->drive_folder_id) && $row->drive_folder_id !== '') {
            return $row;
        }

        $isNewFolder = ! $sameMaster || empty($row->drive_folder_id);
        $row->forceFill([
            'folder_name' => $isNewFolder ? $this->folderNameFor($employee) : $row->folder_name,
            'master_folder_id' => $masterId,
            'attempts' => (int) $row->attempts + 1,
            'status' => 'pending',
        ])->save();

        try {
            $folder = ! $isNewFolder
                ? ['id' => $row->drive_folder_id, 'link' => (string) $row->drive_folder_link]
                : $this->drive->ensureFolder($row->folder_name, $masterId);
            $subfolders = $isNewFolder ? [] : $knownSubfolders;
            $row->forceFill([
                'drive_folder_id' => $folder['id'],
                'drive_folder_link' => $folder['link'],
                'subfolders' => $subfolders,
                'status' => 'synced',
                'last_error' => null,
                'synced_at_utc' => CarbonImmutable::now('UTC'),
            ])->save();

            if ($isNewFolder) {
                $this->audit($actorUserId, 'drive.folder.created', null, [
                    'employee_id' => (int) $employee->getKey(),
                    'folder_name' => $row->folder_name,
                    'drive_folder_id' => $folder['id'],
                    'master_folder_id' => $masterId,
                ], (int) $employee->getKey());
                $this->shareEmployeeFolder($row, $actorUserId);
            }

            return $row->fresh();
        } catch (\Throwable $exception) {
            $row->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($exception->getMessage(), 0, 2000),
            ])->save();
            throw $exception;
        }
    }

    /**
     * Restricted sharing only: the Master Drive admin email (reader).
     * Least privilege (2026-12-18 security audit): HRMS writes via the
     * service/OAuth account; the master admin only views/downloads, so
     * that login cannot edit or delete employee records. Never public.
     * Existing shares are never removed (append-only) — folders shared
     * as writer by older builds keep that share until Admin downgrades
     * them manually in Drive (see deploy notes).
     */
    private function shareEmployeeFolder(EmployeeDriveFolder $row, ?int $actorUserId): void
    {
        $email = $this->settings->masterAdminEmail();
        if ($email === null) {
            return;
        }
        // When connected via OAuth as the master account itself, the
        // folder is already owned by that account; sharing is a no-op
        // that Google may reject, so skip it.
        if ($this->settings->oauthConnectedEmail() !== null
            && mb_strtolower($this->settings->oauthConnectedEmail()) === $email) {
            return;
        }
        $this->drive->share((string) $row->drive_folder_id, $email, null, 'reader');
        $this->audit($actorUserId, 'drive.folder.shared', null, [
            'employee_id' => (int) $row->employee_id, 'shared_with' => $email, 'role' => 'reader',
        ], (int) $row->employee_id);
    }

    private function subfolderId(EmployeeDriveFolder $folder, ?string $subfolder): string
    {
        if ($subfolder === null || $subfolder === '') {
            return (string) $folder->drive_folder_id;
        }
        $subfolders = is_array($folder->subfolders) ? $folder->subfolders : [];
        $id = $subfolders[$subfolder]['id'] ?? null;
        // Older queued items may name a subfolder that was never
        // created (no subfolders are created any more): save directly
        // in the employee folder instead of failing.
        return is_string($id) && $id !== '' ? $id : (string) $folder->drive_folder_id;
    }

    /** @return array{0: string, 1: string, 2: string} file name, mime, contents */
    private function buildContents(EmployeeDriveSyncItem $item, Employee $employee): array
    {
        return match ($item->kind) {
            'document' => $this->documentContents($item),
            'policy_acceptance' => $this->policyAcceptanceContents($item, $employee),
            default => throw new DriveSyncException('Drive sync kind is not saved to Master Drive: '.$item->kind),
        };
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function documentContents(EmployeeDriveSyncItem $item): array
    {
        $document = EmployeeDocument::query()->find($item->reference_id);
        if ($document === null) {
            throw new DriveSyncException('Employee document '.$item->reference_id.' no longer exists in HRMS. Its Drive copy (if any) is kept.');
        }
        if ($document->storage_disk === 'database') {
            $path = app(EmployeeDocumentMediaStore::class)->materialize($document);
            try {
                $contents = (string) file_get_contents($path);
            } finally {
                @unlink($path);
            }
        } else {
            $contents = Storage::disk('private')->get((string) $document->storage_key);
            if (! is_string($contents)) {
                throw new DriveSyncException('Stored document file is missing for document '.$document->getKey().'.');
            }
        }
        $extension = pathinfo((string) $document->original_filename, PATHINFO_EXTENSION);
        $fileName = $item->file_name
            ?: $document->document_type.'-'.$document->getKey().($extension !== '' ? '.'.$extension : '');

        return [$fileName, (string) ($document->mime_type ?: 'application/octet-stream'), $contents];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function policyAcceptanceContents(EmployeeDriveSyncItem $item, Employee $employee): array
    {
        $record = Schema::hasTable('employee_policy_acceptances')
            ? DB::table('employee_policy_acceptances')->where('id', $item->reference_id)
                ->where('employee_id', $employee->getKey())->first()
            : null;
        if ($record === null) {
            throw new DriveSyncException('Policy acceptance '.$item->reference_id.' no longer exists.');
        }
        $policy = Schema::hasTable('policy_documents')
            ? DB::table('policy_documents')->where('id', $record->policy_document_id)->first()
            : null;
        $evidence = is_string($record->evidence ?? null) ? json_decode($record->evidence, true) : null;
        $payload = [
            'employee_number' => $employee->getAttribute('employee_number'),
            'full_name' => $employee->user?->name,
            'policy_title' => $policy->title ?? null,
            'policy_type' => $policy->policy_type ?? null,
            'policy_version' => $policy->version ?? null,
            'policy_sha256' => $policy->sha256 ?? null,
            'accepted_at_utc' => $record->accepted_at_utc ?? null,
            'evidence' => is_array($evidence) ? $evidence : null,
        ];
        $slug = Str::slug((string) ($policy->policy_type ?? 'policy')).'-'.Str::slug((string) ($policy->version ?? ''));
        $fileName = $item->file_name ?: 'accepted-policy-'.trim($slug, '-').'-'.$record->id.'.json';

        return [$fileName, 'application/json',
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }

    private function mirrorDocumentStatus(EmployeeDriveSyncItem $item): void
    {
        if ($item->kind !== 'document' || ! Schema::hasColumn('employee_documents', 'drive_sync_status')) {
            return;
        }
        DB::table('employee_documents')->where('id', $item->reference_id)->update([
            'drive_sync_status' => $item->status,
            'drive_file_id' => $item->drive_file_id,
            'drive_file_link' => $item->drive_file_link,
            'drive_sync_error' => $item->last_error,
            'drive_size_bytes' => $item->size_bytes,
            'drive_checksum_md5' => $item->checksum_md5,
            'drive_synced_at_utc' => $item->synced_at_utc,
        ]);
    }

    /** @param array<string, mixed> $after */
    private function audit(?int $actorUserId, string $action, ?EmployeeDriveSyncItem $item, array $after, ?int $employeeId = null): void
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return;
            }
            AuditHashChain::insertChained([
                'actor_user_id' => $actorUserId,
                'actor_role' => $actorUserId === null ? 'system' : null,
                'action' => $action,
                'entity_type' => $item !== null ? 'employee_drive_sync_item' : 'employee',
                'entity_id' => $item !== null ? (int) $item->getKey() : $employeeId,
                'before_state' => null,
                'after_state' => json_encode($after, JSON_THROW_ON_ERROR),
                'ip_address' => null,
                'occurred_at_utc' => CarbonImmutable::now('UTC'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('drive_sync.audit_failed', ['action' => $action, 'error' => $exception->getMessage()]);
        }
    }

    // ------------------------------------------------------------------
    // Admin-only visibility / actions
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function statusForAdmin(User $actor, Employee $employee): array
    {
        abort_unless($this->isAdmin($actor), 403);

        $folder = Schema::hasTable('employee_drive_folders')
            ? EmployeeDriveFolder::query()->where('employee_id', $employee->getKey())->first() : null;
        $items = Schema::hasTable('employee_drive_sync_items')
            ? EmployeeDriveSyncItem::query()->where('employee_id', $employee->getKey())
                ->orderByDesc('updated_at')->orderByDesc('id')->limit(100)->get() : collect();

        return [
            'enabled' => $this->enabled(),
            'configured' => $this->isConfigured(),
            'employee_id' => (int) $employee->getKey(),
            'folder_name' => $folder?->folder_name ?? $this->folderNameFor($employee),
            'folder_status' => $folder?->status ?? 'not_provisioned',
            'folder_link' => $folder?->drive_folder_link,
            'folder_last_error' => $folder?->last_error,
            'master_folder_link' => $this->settings->masterFolderLink(),
            'master_admin_email' => $this->settings->masterAdminEmail(),
            'counts' => [
                'pending' => $items->where('status', 'pending')->count(),
                'synced' => $items->where('status', 'synced')->count(),
                'failed' => $items->where('status', 'failed')->count(),
                'skipped' => $items->where('status', 'skipped')->count(),
            ],
            'items' => $items->map(static fn (EmployeeDriveSyncItem $item): array => [
                'id' => (int) $item->getKey(),
                'kind' => $item->kind,
                'reference_type' => $item->reference_type,
                'reference_id' => $item->reference_id,
                'target_subfolder' => $item->target_subfolder,
                'file_name' => $item->file_name,
                'status' => $item->status,
                'attempts' => (int) $item->attempts,
                'last_error' => $item->last_error,
                'note' => $item->note,
                'drive_file_id' => $item->drive_file_id,
                'drive_file_link' => $item->drive_file_link,
                'size_bytes' => $item->size_bytes,
                'checksum_md5' => $item->checksum_md5,
                'synced_at_utc' => $item->synced_at_utc?->toIso8601String(),
                'updated_at' => $item->updated_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function adminOverview(User $actor): array
    {
        abort_unless($this->isAdmin($actor), 403);
        $counts = ['pending' => 0, 'synced' => 0, 'failed' => 0, 'skipped' => 0];
        $folders = 0;
        if (Schema::hasTable('employee_drive_sync_items')) {
            foreach (EmployeeDriveSyncItem::query()->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
                if (array_key_exists($row->status, $counts)) {
                    $counts[$row->status] = (int) $row->total;
                }
            }
        }
        if (Schema::hasTable('employee_drive_folders')) {
            $folders = EmployeeDriveFolder::query()->whereNotNull('drive_folder_id')->count();
        }

        return array_merge($this->settings->adminPayload(), [
            'employee_folders' => $folders,
            'counts' => $counts,
        ]);
    }

    /** Requeue every non-synced item for one employee (Admin only). */
    public function retryEmployee(User $actor, Employee $employee): int
    {
        abort_unless($this->isAdmin($actor), 403);
        if (! $this->enabled()) {
            return 0;
        }
        $this->provisionEmployee($employee, $actor, includeExisting: true);
        $items = EmployeeDriveSyncItem::query()
            ->where('employee_id', $employee->getKey())
            ->whereIn('kind', ['document', 'policy_acceptance'])
            ->whereIn('status', ['pending', 'failed', 'skipped'])->get();
        foreach ($items as $item) {
            $item->forceFill(['status' => 'pending', 'attempts' => 0, 'last_error' => null,
                'queued_by_user_id' => $actor->getKey()])->save();
            $this->mirrorDocumentStatus($item);
            $this->dispatch($item);
        }

        return $items->count();
    }

    /**
     * Exact connection test for the Admin UI. Read-only: creates,
     * deletes and overwrites nothing in Drive.
     *
     * @return array{ok: bool, checked_at_utc: string, checks: list<array{name: string, ok: bool, detail: string}>}
     */
    public function testConnection(User $actor): array
    {
        abort_unless($this->isAdmin($actor), 403);
        $checks = [];
        $add = static function (string $name, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $email = $this->settings->masterAdminEmail();
        $add('Master Drive admin email', $email !== null,
            $email !== null ? $email : 'Not set. Enter the Master Drive admin email and save.');
        $masterId = $this->settings->masterFolderId();
        $add('Master folder', $masterId !== null,
            $masterId !== null ? 'Folder ID '.$masterId : 'Not set. Paste the master Drive folder link and save.');
        $mode = $this->settings->connectionMode();
        $add('Google connection', $mode !== 'not_connected', match ($mode) {
            'oauth' => 'Connected via Google sign-in'.($this->settings->oauthConnectedEmail() !== null
                ? ' as '.$this->settings->oauthConnectedEmail() : '').'.',
            'service_account' => 'Service account'.($this->settings->serviceAccountEmail() !== null
                ? ' '.$this->settings->serviceAccountEmail() : '')
                .' — make sure the master folder is shared with this email as Editor.',
            'fake' => 'Fake/test driver (no real Drive).',
            default => 'Not connected. Use "Connect Google Drive" or configure a service account.',
        });
        if ($mode === 'oauth') {
            $connectedEmail = $this->settings->oauthConnectedEmail();
            $matches = $connectedEmail !== null && $email !== null
                && mb_strtolower($connectedEmail) === $email;
            $add('Connected account', $matches, $matches
                ? 'Connected account matches the Master Drive admin email.'
                : 'Connected account ('.($connectedEmail ?? 'unknown').') does not match the Master Drive '
                    .'admin email ('.($email ?? 'not set').'). Disconnect and connect again with the '
                    .'Master Drive admin account before enabling auto-save.');
        }

        if ($masterId !== null && $mode !== 'not_connected') {
            try {
                $meta = $this->drive->getFileMetadata($masterId);
                $isFolder = $meta['mime_type'] === 'application/vnd.google-apps.folder';
                $add('Master folder access', $isFolder,
                    $isFolder
                        ? 'Folder "'.($meta['name'] ?? $masterId).'" is reachable.'
                            .($meta['can_add_children'] === false
                                ? ' WARNING: this account cannot add files to it — share it as Editor.'
                                : ' Write access is verified on the first auto-save.')
                        : 'That link is not a folder (type: '.($meta['mime_type'] ?? 'unknown').'). Paste a folder link.');
            } catch (\Throwable $exception) {
                $add('Master folder access', false, $exception->getMessage());
            }
        }

        $result = [
            'ok' => collect($checks)->every(fn (array $check): bool => $check['ok']),
            'checked_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            'checks' => $checks,
        ];
        $this->audit((int) $actor->getKey(), 'drive.connection.tested', null, [
            'ok' => $result['ok'],
            'checks' => array_map(static fn (array $c): string => $c['name'].':'.($c['ok'] ? 'ok' : 'failed'), $checks),
        ]);

        return $result;
    }

    // ------------------------------------------------------------------
    // OAuth connect flow (preferred; no keys in chat)
    // ------------------------------------------------------------------

    public function oauthConnectUrl(User $actor): string
    {
        abort_unless($this->isAdmin($actor), 403);
        if (! $this->settings->oauthClientConfigured()) {
            throw new DriveSyncException(
                'Google sign-in is not set up on the server yet (GOOGLE_DRIVE_OAUTH_CLIENT_ID/SECRET). '
                .'Ask the developer to add the OAuth client, or use the service-account option.'
            );
        }
        $state = Str::random(48);
        Cache::put('drive-oauth-state.'.$state, (int) $actor->getKey(), 600);

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => (string) config('google-drive.oauth_client_id'),
            'redirect_uri' => $this->oauthRedirectUri(),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/userinfo.email',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'login_hint' => $this->settings->masterAdminEmail() ?? '',
            'state' => $state,
        ]);
    }

    /**
     * OAuth return WITHOUT a portal session (2026-12-21 fix): Sir opened
     * the connect link from mail in a browser where he was not logged
     * into the portal, so the old auth-guarded callback returned a raw
     * 401 "Unauthenticated" white page and Drive never connected.
     * The single-use state token (random 48, 10-minute expiry, bound to
     * the Admin who started Connect, pulled on first use) IS the proof;
     * the connected Google account must still exactly match the saved
     * Master Drive admin email before anything is stored.
     */
    public function oauthCallbackFromState(string $code, string $state): void
    {
        $actorId = $state !== '' ? Cache::pull('drive-oauth-state.'.$state) : null;
        $actor = is_numeric($actorId) ? User::query()->find((int) $actorId) : null;
        if (! $actor instanceof User || ! $this->isAdmin($actor)) {
            throw new DriveSyncException(
                'This Google sign-in link has expired or was already used. '
                .'Open the portal, go to Admin settings > Master Drive, and click Connect again, '
                .'then finish Google sign-in within 10 minutes.'
            );
        }
        $this->completeOauthCallback($actor, $code);
    }

    public function oauthCallback(User $actor, string $code, string $state): void
    {
        abort_unless($this->isAdmin($actor), 403);
        $expectedActor = Cache::pull('drive-oauth-state.'.$state);
        if ((int) $expectedActor !== (int) $actor->getKey()) {
            throw new DriveSyncException('Google sign-in session expired or invalid. Start Connect again from Admin settings.');
        }
        $this->completeOauthCallback($actor, $code);
    }

    private function completeOauthCallback(User $actor, string $code): void
    {
        $response = Http::asForm()->timeout(30)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => (string) config('google-drive.oauth_client_id'),
            'client_secret' => (string) config('google-drive.oauth_client_secret'),
            'redirect_uri' => $this->oauthRedirectUri(),
        ]);
        if (! $response->successful()) {
            $message = $response->json('error_description') ?? $response->json('error');
            throw new DriveSyncException('Google sign-in failed (HTTP '.$response->status().')'
                .(is_string($message) ? ': '.mb_substr($message, 0, 300) : ''));
        }
        $refreshToken = $response->json('refresh_token');
        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new DriveSyncException(
                'Google did not return a refresh token. Remove HRMS access at myaccount.google.com/permissions for the Master Drive account, then Connect again.'
            );
        }
        $connectedEmail = null;
        $accessToken = $response->json('access_token');
        if (is_string($accessToken) && $accessToken !== '') {
            $info = Http::withToken($accessToken)->timeout(30)
                ->get('https://www.googleapis.com/oauth2/v3/userinfo');
            $email = $info->json('email');
            $connectedEmail = is_string($email) && trim($email) !== ''
                ? mb_strtolower(trim($email)) : null;
        }
        // Security (2026-12-18): employee records must only ever sync
        // through the Master Drive admin account itself. Reject — and
        // store nothing — if Google signed in a different account, if
        // the account email could not be verified, or if no master
        // email is saved yet to verify against.
        $masterEmail = $this->settings->masterAdminEmail();
        if ($masterEmail === null) {
            throw new DriveSyncException(
                'Save the Master Drive admin email in Admin settings first, then Connect Google Drive '
                .'and sign in with that same account. Nothing was connected.'
            );
        }
        if ($connectedEmail === null || $connectedEmail !== $masterEmail) {
            throw new DriveSyncException(
                'The Google account you signed in with ('.($connectedEmail ?? 'unknown').') does not match '
                .'the Master Drive admin email ('.$masterEmail.'). Nothing was connected. '
                .'Connect again and sign in with the Master Drive admin account.'
            );
        }
        $this->settings->storeOauthConnection($actor, $refreshToken, $connectedEmail);
    }

    private function oauthRedirectUri(): string
    {
        $configured = trim((string) config('google-drive.oauth_redirect_uri', ''));
        if ($configured !== '') {
            return $configured;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/admin/drive-sync/oauth/callback';
    }
}
