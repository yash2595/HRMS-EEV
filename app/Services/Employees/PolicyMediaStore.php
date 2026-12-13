<?php

namespace App\Services\Employees;

use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PolicyMediaStore
{
    private const CHUNK_BYTES = 524288;

    public function store(int $policyId, string $sourcePath, int $expectedBytes, string $expectedHash): void
    {
        $source = @fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new ServiceUnavailableHttpException(null, 'Policy PDF upload is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $index = 0;
        try {
            $batch = [];
            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new ServiceUnavailableHttpException(null, 'Policy PDF upload is unavailable.');
                }
                if ($chunk === '') {
                    if (feof($source) && $bytes > 0) {
                        break;
                    }
                    throw new ServiceUnavailableHttpException(null, 'Policy PDF upload is unavailable.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
                $batch[] = [
                    'policy_document_id' => $policyId,
                    'chunk_index' => $index++,
                    'payload_base64' => base64_encode($chunk),
                ];
                if (count($batch) >= 4) {
                    DB::table('policy_media_chunks')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                DB::table('policy_media_chunks')->insert($batch);
            }
        } finally {
            fclose($source);
        }
        if ($bytes !== $expectedBytes || ! hash_equals($expectedHash, hash_final($hash))) {
            throw new ServiceUnavailableHttpException(null, 'Policy PDF integrity verification failed.');
        }
    }

    public function materialize(object $policy): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eev-policy-');
        if ($path === false) {
            throw new ServiceUnavailableHttpException(null, 'Policy PDF storage is unavailable.');
        }
        $output = @fopen($path, 'wb');
        if ($output === false) {
            @unlink($path);
            throw new ServiceUnavailableHttpException(null, 'Policy PDF storage is unavailable.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $next = 0;
        try {
            do {
                $rows = DB::table('policy_media_chunks')->where('policy_document_id', $policy->id)
                    ->where('chunk_index', '>=', $next)->orderBy('chunk_index')->limit(8)->get();
                foreach ($rows as $row) {
                    if ((int) $row->chunk_index !== $next++) {
                        throw new ServiceUnavailableHttpException(null, 'Policy PDF is incomplete. Ask HR to reupload it.');
                    }
                    $chunk = base64_decode((string) $row->payload_base64, true);
                    if ($chunk === false || $chunk === '' || fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new ServiceUnavailableHttpException(null, 'Policy PDF integrity verification failed.');
                    }
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                }
            } while ($rows->count() === 8);
            if ($next === 0 || $bytes !== (int) $policy->size_bytes
                || ! hash_equals((string) $policy->sha256, hash_final($hash))) {
                throw new ServiceUnavailableHttpException(null, 'Policy PDF is unavailable. Ask HR to reupload it.');
            }
            fclose($output);

            return $path;
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($path);
            throw $exception;
        }
    }

    public function assertAvailable(object $policy): void
    {
        $path = $this->materialize($policy);
        @unlink($path);
    }
}
