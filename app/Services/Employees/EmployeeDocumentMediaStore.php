<?php

namespace App\Services\Employees;

use App\Models\EmployeeDocument;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Keeps onboarding evidence durable in the configured database, outside Render's ephemeral filesystem. */
class EmployeeDocumentMediaStore
{
    private const CHUNK_BYTES = 524288;

    public function store(int $documentId, string $sourcePath, int $expectedBytes, string $expectedHash): void
    {
        $source = @fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new ServiceUnavailableHttpException(null, 'Document database storage is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $index = 0;
        try {
            $batch = [];
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new ServiceUnavailableHttpException(null, 'Document database storage is unavailable.');
                }
                if ($chunk === '') {
                    if (feof($source) && $bytes > 0) {
                        break;
                    }
                    throw new ServiceUnavailableHttpException(null, 'Document database storage is unavailable.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                $batch[] = [
                    'employee_document_id' => $documentId,
                    'chunk_index' => $index++,
                    'payload_base64' => base64_encode($chunk),
                ];
                if (count($batch) >= 4) {
                    DB::table('employee_document_media_chunks')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                DB::table('employee_document_media_chunks')->insert($batch);
            }
        } finally {
            fclose($source);
        }
        if ($bytes !== $expectedBytes || ! hash_equals($expectedHash, hash_final($hash))) {
            throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
        }
    }

    public function materialize(EmployeeDocument $document): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eev-document-');
        if ($path === false) {
            throw new ServiceUnavailableHttpException(null, 'Document database storage is unavailable.');
        }
        $output = @fopen($path, 'wb');
        if ($output === false) {
            @unlink($path);
            throw new ServiceUnavailableHttpException(null, 'Document database storage is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $next = 0;
        try {
            do {
                $rows = DB::table('employee_document_media_chunks')
                    ->where('employee_document_id', $document->id)
                    ->where('chunk_index', '>=', $next)->orderBy('chunk_index')->limit(8)->get();
                foreach ($rows as $row) {
                    if ((int) $row->chunk_index !== $next++) {
                        throw new ServiceUnavailableHttpException(null, 'Document database storage is incomplete. Ask HR to reupload it.');
                    }
                    $chunk = base64_decode((string) $row->payload_base64, true);
                    if ($chunk === false || $chunk === '' || fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new ServiceUnavailableHttpException(null, 'Document integrity verification failed.');
                    }
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                }
            } while ($rows->count() === 8);
            if ($next === 0 || $bytes !== (int) $document->size_bytes
                || ! is_string($document->sha256) || ! hash_equals($document->sha256, hash_final($hash))) {
                throw new ServiceUnavailableHttpException(null, 'Document is unavailable. Ask HR to reupload it.');
            }
            fclose($output);

            return $path;
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($path);
            throw $exception;
        }
    }
}
