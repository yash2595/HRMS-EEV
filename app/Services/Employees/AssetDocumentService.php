<?php

namespace App\Services\Employees;

use App\Models\User;
use App\Support\RequestMemo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Supporting documents for assets (invoice, warranty card, handover
 * photo...). Reuses the employee-document pattern: strict PDF/PNG/JPEG
 * validation (EmployeeDocumentValidator: type/size/content) and
 * durable DB media chunks so
 * files survive ephemeral filesystems.
 *
 * Permission scope: upload/withdraw need assets.manage (Admin/HR);
 * list/download need assets.manage or assets.view.all, or the employee
 * the asset is currently issued to (assets.view.own).
 */
class AssetDocumentService
{
    private const CHUNK_BYTES = 524288;

    public function __construct(
        private readonly EmployeeScopedAuthorization $scope,
        private readonly OrganizationAudit $audit,
        private readonly EmployeeDocumentValidator $validator,
    ) {}

    /** @return list<array<string, mixed>> */
    public function index(User $actor, int $assetId): array
    {
        $this->assertAssetExists($assetId);
        $this->assertCanView($actor, $assetId);

        return DB::table('asset_documents')->where('asset_id', $assetId)->where('status', 'available')
            ->orderByDesc('id')->limit(100)
            ->get(['id', 'asset_id', 'title', 'document_kind', 'original_filename', 'mime_type', 'size_bytes', 'uploaded_at_utc'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    /** @return array<string, mixed> */
    public function upload(User $actor, int $assetId, string $title, string $kind, UploadedFile $file): array
    {
        abort_unless($this->scope->hasPermission($actor, 'assets.manage'), 403);
        $this->assertAssetExists($assetId);
        $info = $this->validator->inspect($file);
        $sourcePath = tempnam(sys_get_temp_dir(), 'eev-upload-');
        if ($sourcePath === false || file_put_contents($sourcePath, $info['content']) !== $info['bytes']) {
            throw new ServiceUnavailableHttpException(null, 'Document upload is unavailable.');
        }

        $id = DB::transaction(function () use ($actor, $assetId, $title, $kind, $file, $info, $sourcePath): int {
            abort_if(DB::table('assets')->where('id', $assetId)->lockForUpdate()->first() === null, 404);
            $documentId = DB::table('asset_documents')->insertGetId([
                'asset_id' => $assetId, 'uploaded_by_user_id' => $actor->id,
                'title' => trim($title), 'document_kind' => $kind,
                'original_filename' => 'asset-document.'.$info['extension'],
                'mime_type' => $info['mime'], 'size_bytes' => $info['bytes'], 'sha256' => $info['hash'],
                'status' => 'available', 'uploaded_at_utc' => now('UTC'),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->storeChunks($documentId, $sourcePath, $info['bytes'], $info['hash']);
            $this->audit->record($actor, 'asset.document.uploaded', 'asset_document', $documentId, null,
                ['asset_id' => $assetId, 'document_kind' => $kind, 'validation' => 'type_size_content']);

            return $documentId;
        }, 3);

        @unlink($sourcePath);

        return $this->record($id);
    }

    /** @return array{content: string, extension: string, mime_type: string} */
    public function download(User $actor, int $assetId, int $documentId): array
    {
        $this->assertAssetExists($assetId);
        $this->assertCanView($actor, $assetId);
        $row = DB::table('asset_documents')->where('id', $documentId)->where('asset_id', $assetId)
            ->where('status', 'available')->first();
        abort_if($row === null, 404);
        $path = $this->materialize($row);
        try {
            if (! hash_equals((string) $row->sha256, (string) hash_file('sha256', $path))) {
                throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
            }
            $content = file_get_contents($path);
        } finally {
            @unlink($path);
        }
        if ($content === false) {
            throw new ServiceUnavailableHttpException(null, 'Document is unavailable.');
        }
        $this->audit->record($actor, 'asset.document.downloaded', 'asset_document', $documentId, null,
            ['asset_id' => $assetId]);

        return ['content' => $content, 'extension' => pathinfo((string) $row->original_filename, PATHINFO_EXTENSION),
            'mime_type' => (string) $row->mime_type];
    }

    private function assertAssetExists(int $assetId): void
    {
        abort_unless(RequestMemo::hasTable('asset_documents'), 503, 'Asset documents are not available yet.');
        abort_if(DB::table('assets')->where('id', $assetId)->first(['id']) === null, 404);
    }

    private function assertCanView(User $actor, int $assetId): void
    {
        if ($this->scope->hasPermission($actor, 'assets.manage') || $this->scope->hasPermission($actor, 'assets.view.all')) {
            return;
        }
        $employeeId = $this->scope->activeEmployeeId($actor);
        $assigned = $employeeId !== null
            && $this->scope->hasPermission($actor, 'assets.view.own')
            && DB::table('asset_assignments')->where('asset_id', $assetId)->where('employee_id', $employeeId)
                ->where('status', 'issued')->exists();
        abort_unless($assigned, 404);
    }

    private function storeChunks(int $documentId, string $sourcePath, int $expectedBytes, string $expectedHash): void
    {
        $source = @fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $index = 0;
        try {
            $batch = [];
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
                }
                if ($chunk === '') {
                    if (feof($source) && $bytes > 0) {
                        break;
                    }
                    throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                $batch[] = ['asset_document_id' => $documentId, 'chunk_index' => $index++,
                    'payload_base64' => base64_encode($chunk)];
                if (count($batch) >= 4) {
                    DB::table('asset_document_media_chunks')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                DB::table('asset_document_media_chunks')->insert($batch);
            }
        } finally {
            fclose($source);
        }
        if ($bytes !== $expectedBytes || ! hash_equals($expectedHash, hash_final($hash))) {
            throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
        }
    }

    private function materialize(object $row): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eev-asset-doc-');
        if ($path === false) {
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $output = @fopen($path, 'wb');
        if ($output === false) {
            @unlink($path);
            throw new ServiceUnavailableHttpException(null, 'Document storage is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $next = 0;
        try {
            do {
                $rows = DB::table('asset_document_media_chunks')->where('asset_document_id', $row->id)
                    ->where('chunk_index', '>=', $next)->orderBy('chunk_index')->limit(8)->get();
                foreach ($rows as $chunkRow) {
                    if ((int) $chunkRow->chunk_index !== $next++) {
                        throw new ServiceUnavailableHttpException(null, 'Document storage is incomplete. Ask HR to reupload it.');
                    }
                    $chunk = base64_decode((string) $chunkRow->payload_base64, true);
                    if ($chunk === false || $chunk === '' || fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
                    }
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                }
            } while ($rows->count() === 8);
            if ($next === 0 || $bytes !== (int) $row->size_bytes || ! hash_equals((string) $row->sha256, hash_final($hash))) {
                throw new ServiceUnavailableHttpException(null, 'Document is unavailable. Ask HR to reupload it.');
            }
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($path);
            throw $exception;
        }
        fclose($output);

        return $path;
    }

    /** @return array<string, mixed> */
    private function record(int $id): array
    {
        $row = DB::table('asset_documents')->where('id', $id)->first(
            ['id', 'asset_id', 'title', 'document_kind', 'original_filename', 'mime_type', 'size_bytes', 'status', 'uploaded_at_utc']);
        abort_if($row === null, 404);

        return (array) $row;
    }
}
