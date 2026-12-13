<?php

namespace Tests\Unit;

use App\Services\Employees\PolicyMediaStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

class PolicyMediaStoreTest extends TestCase
{
    public function test_pdf_survives_source_removal_and_rejects_changed_database_chunks(): void
    {
        Schema::create('policy_documents', fn (Blueprint $table) => $table->id());
        $migration = require __DIR__.'/../../database/migrations/2026_12_08_150000_create_policy_media_chunks.php';
        $migration->up();
        DB::table('policy_documents')->insert(['id' => 1]);

        $bytes = "%PDF-1.4\n".str_repeat('Policy text ', 100000)."\n%%EOF";
        $source = tempnam(sys_get_temp_dir(), 'policy-upload-');
        $this->assertNotFalse($source);
        file_put_contents($source, $bytes);
        $hash = hash('sha256', $bytes);
        $store = app(PolicyMediaStore::class);
        try {
            $store->store(1, $source, strlen($bytes), $hash);
            unlink($source);
            $policy = (object) ['id' => 1, 'size_bytes' => strlen($bytes), 'sha256' => $hash];
            $copy = $store->materialize($policy);
            try {
                $this->assertSame($bytes, file_get_contents($copy));
            } finally {
                unlink($copy);
            }
            DB::table('policy_media_chunks')->where('policy_document_id', 1)->where('chunk_index', 1)
                ->update(['payload_base64' => base64_encode('tampered')]);
            $this->expectException(ServiceUnavailableHttpException::class);
            $store->materialize($policy);
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }
}
