<?php

namespace App\Services\Drive;

use App\Jobs\SyncEmployeeDriveItem;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeDriveFolder;
use App\Models\EmployeeDriveSyncItem;
use App\Models\TcrMonthlySubmission;
use App\Models\User;
use App\Services\Attendance\TcrMonthlyService;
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
 *   "<EmployeeCode> - <Full Name>"/{Documents,Attendance,TCR,Orientation,Tasks}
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
            $code = 'EEV-'.$employee->getKey();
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

    public function queueFolderProvisioning(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        return $this->queue($employee, 'folder', 'employee', (int) $employee->getKey(),
            'folder:'.$employee->getKey(), null, null, null, $actor);
    }

    /**
     * Details snapshot. Append-only + idempotent: the dedupe key carries
     * the content hash, so an unchanged profile queues nothing and a
     * changed profile adds a NEW versioned snapshot file (old remains).
     */
    public function queueSnapshot(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $data = $this->snapshotData($employee);
            unset($data['generated_at_utc']);
            $hash = substr(hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), 0, 16);
            $fileName = 'employee-details-'.CarbonImmutable::now('UTC')->format('Ymd-His').'-'.$hash.'.json';

            return $this->queue($employee, 'snapshot', 'employee', (int) $employee->getKey(),
                'snapshot:'.$employee->getKey().':'.$hash, null, $fileName, 'application/json', $actor);
        } catch (\Throwable $exception) {
            Log::warning('drive_sync.snapshot_queue_failed', [
                'employee_id' => $employee->getKey(), 'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function queueDocument(EmployeeDocument $document, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        $employee = $document->employee;
        if (! $employee instanceof Employee) {
            return null;
        }

        return $this->queue($employee, 'document', 'employee_document', (int) $document->getKey(),
            'document:'.$document->getKey(), 'Documents', null, null, $actor);
    }

    /**
     * Queue the submitted month's Excel + PDF copies into TCR/.
     * With $newVersion, an already-synced month is copied again as a new
     * versioned file (append-only); the previous copy remains.
     */
    public function queueTcrSubmission(TcrMonthlySubmission $submission, ?User $actor = null, bool $newVersion = false): void
    {
        $employee = $submission->employee;
        if (! $employee instanceof Employee) {
            return;
        }
        foreach (['xlsx', 'pdf'] as $format) {
            $base = 'tcr:'.$submission->getKey().':'.$format;
            if ($newVersion && Schema::hasTable('employee_drive_sync_items')) {
                $version = EmployeeDriveSyncItem::query()
                    ->where('dedupe_key', 'like', $base.'%')->count() + 1;
                $this->queue($employee, 'tcr_'.$format, 'tcr_monthly_submission', (int) $submission->getKey(),
                    $base.':v'.$version, 'TCR', null, null, $actor, adoptExisting: false);
            } else {
                $this->queue($employee, 'tcr_'.$format, 'tcr_monthly_submission', (int) $submission->getKey(),
                    $base, 'TCR', null, null, $actor);
            }
        }
    }

    public function queueOrientationAcknowledgement(Employee $employee, ?User $actor = null): ?EmployeeDriveSyncItem
    {
        if (! $this->enabled() || ! Schema::hasTable('orientation_completion_records')) {
            return null;
        }
        $record = DB::table('orientation_completion_records')
            ->where('employee_id', $employee->getKey())
            ->whereNotNull('acknowledged_at_utc')
            ->orderByDesc('acknowledged_at_utc')->orderByDesc('id')->first();
        if ($record === null) {
            return null;
        }

        return $this->queue($employee, 'orientation', 'orientation_completion_record', (int) $record->id,
            'orientation:'.$record->id, 'Orientation',
            'orientation-acknowledgement.json', 'application/json', $actor);
    }

    /**
     * Onboarding/activation + backfill entry point: folder + snapshot,
     * and optionally every existing document / submitted TCR /
     * orientation acknowledgement (drive-sync:backfill for employees
     * who existed before the feature was enabled). Idempotent.
     */
    public function provisionEmployee(Employee $employee, ?User $actor = null, bool $includeExisting = false): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->queueFolderProvisioning($employee, $actor);
        $this->queueSnapshot($employee, $actor);
        if (! $includeExisting) {
            return;
        }
        if (Schema::hasTable('employee_documents')) {
            EmployeeDocument::query()->where('employee_id', $employee->getKey())
                ->orderBy('id')->each(fn (EmployeeDocument $document) => $this->queueDocument($document, $actor));
        }
        if (Schema::hasTable('tcr_monthly_submissions')) {
            TcrMonthlySubmission::query()->where('employee_id', $employee->getKey())
                ->whereIn('status', ['submitted', 'locked'])->orderBy('id')
                ->each(fn (TcrMonthlySubmission $submission) => $this->queueTcrSubmission($submission, $actor));
        }
        $this->queueOrientationAcknowledgement($employee, $actor);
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

        $item->forceFill(['attempts' => (int) $item->attempts + 1, 'status' => 'pending'])->save();
        try {
            if ($this->settings->masterFolderId() === null) {
                throw new DriveSyncException('Master Drive folder is not set. Set it in Admin settings (Master Drive).');
            }
            if ($item->kind === 'folder') {
                $folder = $this->ensureEmployeeFolder($employee, $item->queued_by_user_id);
                $item->forceFill([
                    'drive_file_id' => $folder->drive_folder_id,
                    'drive_file_link' => $folder->drive_folder_link,
                    'file_name' => $folder->folder_name,
                ]);
            } else {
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
            }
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
     * Create (or reuse) the employee folder + subfolders in the current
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
        $subfolderNames = (array) config('google-drive.subfolders', ['Documents', 'Attendance', 'TCR', 'Orientation', 'Tasks']);
        $knownSubfolders = is_array($row->subfolders) ? $row->subfolders : [];
        $sameMaster = $row->exists && $row->master_folder_id === $masterId;
        if ($sameMaster && is_string($row->drive_folder_id) && $row->drive_folder_id !== ''
            && collect($subfolderNames)->every(fn (string $name): bool => ! empty($knownSubfolders[$name]['id']))) {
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
            foreach ($subfolderNames as $name) {
                if (empty($subfolders[$name]['id'])) {
                    $subfolders[$name] = $this->drive->ensureFolder($name, $folder['id']);
                }
            }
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
     * Restricted sharing only: the Master Drive admin email (writer).
     * Never public. Existing shares are never removed (append-only).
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
        $this->drive->share((string) $row->drive_folder_id, $email, null, 'writer');
        $this->audit($actorUserId, 'drive.folder.shared', null, [
            'employee_id' => (int) $row->employee_id, 'shared_with' => $email, 'role' => 'writer',
        ], (int) $row->employee_id);
    }

    private function subfolderId(EmployeeDriveFolder $folder, ?string $subfolder): string
    {
        if ($subfolder === null || $subfolder === '') {
            return (string) $folder->drive_folder_id;
        }
        $subfolders = is_array($folder->subfolders) ? $folder->subfolders : [];
        $id = $subfolders[$subfolder]['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new DriveSyncException('Drive subfolder "'.$subfolder.'" is missing for employee '.$folder->employee_id.'.');
        }

        return $id;
    }

    /** @return array{0: string, 1: string, 2: string} file name, mime, contents */
    private function buildContents(EmployeeDriveSyncItem $item, Employee $employee): array
    {
        return match ($item->kind) {
            'document' => $this->documentContents($item),
            'snapshot' => [$item->file_name ?: 'employee-details.json', 'application/json',
                json_encode($this->snapshotData($employee), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            'tcr_xlsx', 'tcr_pdf' => $this->tcrContents($item, $employee),
            'orientation' => $this->orientationContents($item, $employee),
            default => throw new DriveSyncException('Unknown Drive sync kind: '.$item->kind),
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
    private function tcrContents(EmployeeDriveSyncItem $item, Employee $employee): array
    {
        $submission = TcrMonthlySubmission::query()->find($item->reference_id);
        if ($submission === null) {
            throw new DriveSyncException('TCR monthly submission '.$item->reference_id.' no longer exists.');
        }
        $actor = $employee->user;
        if (! $actor instanceof User) {
            throw new DriveSyncException('Employee account is missing; cannot generate the TCR export.');
        }
        $format = $item->kind === 'tcr_pdf' ? 'pdf' : 'xlsx';
        $file = app(TcrMonthlyService::class)->export($actor, (string) $submission->month, $format, null);

        return [$item->file_name ?: $file['filename'], $file['mime'], $file['contents']];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function orientationContents(EmployeeDriveSyncItem $item, Employee $employee): array
    {
        $record = Schema::hasTable('orientation_completion_records')
            ? DB::table('orientation_completion_records')->where('id', $item->reference_id)->first()
            : null;
        if ($record === null) {
            throw new DriveSyncException('Orientation completion record '.$item->reference_id.' no longer exists.');
        }
        $payload = [
            'employee_number' => $employee->getAttribute('employee_number'),
            'full_name' => $employee->user?->name,
            'content_version' => $record->content_version ?? null,
            'completed_at_utc' => $record->completed_at_utc ?? null,
            'acknowledged_at_utc' => $record->acknowledged_at_utc ?? null,
            'acknowledged_by_user_id' => $record->acknowledged_by_user_id ?? null,
        ];

        return ['orientation-acknowledgement.json', 'application/json',
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    /**
     * Employee details snapshot: explicit allowlist only. Passwords,
     * tokens, secrets, bank/payroll details and storage keys are never
     * included.
     *
     * @return array<string, mixed>
     */
    public function snapshotData(Employee $employee): array
    {
        $user = $employee->user()->first() ?? $employee->user;
        $personal = Schema::hasTable('employee_personal_details') ? $employee->personalDetails()->first() : null;
        $designation = Schema::hasTable('designations') ? $employee->designation()->first() : null;
        $department = $designation !== null && Schema::hasTable('departments') ? $designation->department()->first() : null;
        $office = Schema::hasTable('offices') ? $employee->office()->first() : null;
        $documents = Schema::hasTable('employee_documents')
            ? EmployeeDocument::query()->where('employee_id', $employee->getKey())->orderBy('id')->get()
                ->map(static fn (EmployeeDocument $document): array => [
                    'document_type' => $document->document_type,
                    'verification_status' => $document->verification_status,
                    'uploaded_at_utc' => $document->uploaded_at_utc?->toIso8601String(),
                    'size_bytes' => (int) $document->size_bytes,
                ])->all()
            : [];

        return [
            'generated_at_utc' => CarbonImmutable::now('UTC')->toIso8601String(),
            'employee' => [
                'employee_number' => $employee->getAttribute('employee_number'),
                'full_name' => $user?->name,
                'official_email' => $user?->email,
                'account_status' => $user?->getAttribute('account_status'),
                'status' => $employee->getAttribute('status'),
                'employment_type' => $employee->getAttribute('employment_type'),
                'employment_started_at' => $this->dateString($employee->getAttribute('employment_started_at')),
                'employment_ended_at' => $this->dateString($employee->getAttribute('employment_ended_at')),
            ],
            'designation' => $designation === null ? null : [
                'name' => $designation->name, 'code' => $designation->code,
            ],
            'department' => $department === null ? null : [
                'name' => $department->name, 'code' => $department->code,
            ],
            'office' => $office === null ? null : [
                'name' => $office->name, 'code' => $office->code,
                'city' => $office->city ?? null, 'state' => $office->state ?? null,
            ],
            'personal' => $personal === null ? null : [
                'father_name' => $personal->father_name,
                'mother_name' => $personal->mother_name,
                'date_of_birth' => $this->dateString($personal->date_of_birth),
                'gender' => $personal->gender,
                'personal_email' => $personal->personal_email,
                'mobile_number' => $personal->mobile_number,
                'alternate_number' => $personal->alternate_number,
            ],
            'documents' => $documents,
        ];
    }

    private function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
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
        $this->provisionEmployee($employee, $actor);
        $items = EmployeeDriveSyncItem::query()
            ->where('employee_id', $employee->getKey())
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

    public function oauthCallback(User $actor, string $code, string $state): void
    {
        abort_unless($this->isAdmin($actor), 403);
        $expectedActor = Cache::pull('drive-oauth-state.'.$state);
        if ((int) $expectedActor !== (int) $actor->getKey()) {
            throw new DriveSyncException('Google sign-in session expired or invalid. Start Connect again from Admin settings.');
        }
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
            $connectedEmail = is_string($email) ? mb_strtolower($email) : null;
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
