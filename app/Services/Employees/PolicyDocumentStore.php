<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin policy reference documents (Dec 2026, Admin Policy Settings).
 *
 * Reference only — rules NEVER come from parsing these files. A document
 * is stored as a file on the `local` disk under `policy-documents/` and
 * its metadata is recorded as a JSON list in `system_settings`
 * (`policy.documents`): filename, title, linked policy group, uploader,
 * upload time, size and SHA-256. No new tables.
 *
 * Why not the existing onboarding policy-document system
 * (`policy_documents` + `policy_media_chunks` + PolicyMediaStore)? That
 * system is the employee-facing acceptance flow: a document there has a
 * policy type/version, a mandatory flag, and read/accept tracking per
 * employee. An admin-only reference copy fits none of that — forcing one
 * would entangle reference docs with onboarding acceptance. This store
 * is deliberately separate and smaller.
 */
class PolicyDocumentStore
{
    /** Policy groups a reference document can be linked to. */
    public const GROUPS = [
        'office_time' => 'Office Time',
        'leave' => 'Leave',
        'grace_periods' => 'Grace Periods',
        'breaks' => 'Breaks',
        'idle_tracking' => 'Idle & Tracking',
        'attendance_overtime' => 'Attendance & Overtime',
    ];

    public const DOCUMENTS_KEY = 'policy.documents';

    public const DIRECTORY = 'policy-documents';

    public const MAX_DOCUMENT_BYTES = 10 * 1024 * 1024;

    /** Extensions accepted for reference documents (never parsed). */
    public const DOCUMENT_EXTENSIONS = ['pdf', 'doc', 'docx', 'txt'];

    /** @return array<int, array<string, mixed>> Newest first. */
    public function documents(): array
    {
        if (! RequestMemo::hasTable('system_settings')) {
            return [];
        }
        $raw = DB::table('system_settings')->where('setting_key', self::DOCUMENTS_KEY)->value('setting_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || ! isset($decoded['documents']) || ! is_array($decoded['documents'])) {
            return [];
        }
        $documents = array_values(array_filter($decoded['documents'], 'is_array'));
        usort($documents, static fn (array $a, array $b): int => strcmp((string) ($b['uploaded_at_utc'] ?? ''), (string) ($a['uploaded_at_utc'] ?? '')));

        return $documents;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->documents() as $document) {
            if ((string) ($document['id'] ?? '') === $id) {
                return $document;
            }
        }

        return null;
    }

    /**
     * Store an uploaded reference document. The file is never parsed —
     * only its bytes, hash and metadata are kept.
     *
     * @return array<string, mixed> The stored metadata record.
     */
    public function add(User $actor, UploadedFile $file, string $group, ?string $title, OrganizationAudit $audit): array
    {
        if (! array_key_exists($group, self::GROUPS)) {
            throw ValidationException::withMessages(['policy_group' => 'Policy group must be one of: '.implode(', ', array_keys(self::GROUPS)).'.']);
        }
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, self::DOCUMENT_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => 'Only PDF, Word (.doc/.docx) and plain-text reference documents are accepted.']);
        }
        if ($file->getSize() === false || $file->getSize() > self::MAX_DOCUMENT_BYTES) {
            throw ValidationException::withMessages(['file' => 'Reference documents must be 10 MB or smaller.']);
        }

        $id = (string) Str::uuid();
        $safeBase = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'policy-document';
        $storagePath = self::DIRECTORY."/{$id}_{$safeBase}.{$extension}";
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || Storage::disk('local')->put($storagePath, $contents) === false) {
            throw ValidationException::withMessages(['file' => 'The reference document could not be stored.']);
        }

        $now = CarbonImmutable::now('UTC');
        $record = [
            'id' => $id,
            'filename' => "{$safeBase}.{$extension}",
            'original_filename' => (string) $file->getClientOriginalName(),
            'title' => $title !== null && trim($title) !== '' ? trim($title) : null,
            'policy_group' => $group,
            'mime_type' => (string) ($file->getMimeType() ?? ''),
            'size_bytes' => $file->getSize(),
            'sha256' => hash('sha256', $contents),
            'storage_path' => $storagePath,
            'uploaded_by_user_id' => (int) $actor->getKey(),
            'uploaded_at_utc' => $now->toIso8601String(),
        ];

        DB::transaction(function () use ($actor, $record, $audit): void {
            $documents = $this->documents();
            $documents[] = $record;
            $this->writeDocuments($actor, $documents);
            $audit->record($actor, 'policy.document.uploaded', 'system_setting', null,
                null, ['document' => $record]);
        }, 3);

        return $record;
    }

    /** @return array<string, mixed> The deleted metadata record. */
    public function remove(User $actor, string $id, OrganizationAudit $audit): array
    {
        $document = $this->find($id);
        if ($document === null) {
            throw ValidationException::withMessages(['document' => 'Reference document not found.']);
        }

        DB::transaction(function () use ($actor, $document, $audit): void {
            $remaining = array_values(array_filter(
                $this->documents(),
                static fn (array $item): bool => (string) ($item['id'] ?? '') !== (string) ($document['id'] ?? ''),
            ));
            $this->writeDocuments($actor, $remaining);
            Storage::disk('local')->delete((string) $document['storage_path']);
            $audit->record($actor, 'policy.document.deleted', 'system_setting', null,
                ['document' => $document], null);
        }, 3);

        return $document;
    }

    /** Absolute path of a stored document file, or null when it is missing. */
    public function filePath(array $document): ?string
    {
        $path = Storage::disk('local')->path((string) ($document['storage_path'] ?? ''));
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        return $path;
    }

    /** @param array<int, array<string, mixed>> $documents */
    private function writeDocuments(User $actor, array $documents): void
    {
        $now = CarbonImmutable::now('UTC');
        $values = ['category' => 'policy', 'setting_value' => json_encode(['documents' => array_values($documents)], JSON_THROW_ON_ERROR),
            'external_secret_reference' => null, 'description' => 'Admin-uploaded policy reference documents (reference only; rules are never parsed from them).',
            'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
        $row = DB::table('system_settings')->where('setting_key', self::DOCUMENTS_KEY)->lockForUpdate()->first();
        if ($row === null) {
            DB::table('system_settings')->insert($values + ['setting_key' => self::DOCUMENTS_KEY, 'created_at' => $now]);
        } else {
            DB::table('system_settings')->where('id', $row->id)->update($values);
        }
    }
}
