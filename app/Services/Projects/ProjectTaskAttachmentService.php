<?php

namespace App\Services\Projects;

use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Employees\DocumentMalwareScanner;
use App\Services\Employees\EmployeeDocumentValidator;
use App\Services\Employees\OrganizationAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class ProjectTaskAttachmentService
{
    public function __construct(
        private readonly EmployeeDocumentValidator $validator,
        private readonly DocumentMalwareScanner $scanner,
        private readonly OrganizationAudit $audit,
    ) {}

    /** @return array<string, mixed> */
    public function upload(User $actor, int $projectId, int $taskId, UploadedFile $file): array
    {
        $task = $this->task($actor, $projectId, $taskId);
        abort_unless(Gate::forUser($actor)->allows('manage', $task)
            || Gate::forUser($actor)->allows('progress', $task), 403);
        abort_if($task->project?->status !== 'active', 409);
        $meta = $this->validator->inspect($file);
        $path = $file->getRealPath();
        if (! is_string($path)) {
            throw ValidationException::withMessages(['file' => 'Unable to read uploaded document.']);
        }
        $this->scanner->assertClean($path);
        $bytes = file_get_contents($path);
        if ($bytes === false || hash('sha256', $bytes) !== $meta['hash']) {
            throw ValidationException::withMessages(['file' => 'Uploaded document changed during validation.']);
        }
        $disk = Storage::disk('private');
        $key = 'project-tasks/'.$taskId.'/'.bin2hex(random_bytes(16)).'.'.$meta['extension'];
        if (! $disk->put($key, $bytes)) {
            throw new ServiceUnavailableHttpException(null, 'Private document storage is unavailable.');
        }

        try {
            return DB::transaction(function () use ($actor, $taskId, $file, $meta, $key): array {
                $locked = ProjectTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
                abort_if($locked->status === 'completed' || $locked->status === 'cancelled', 409);
                $now = CarbonImmutable::now('UTC');
                $id = DB::table('project_task_attachments')->insertGetId([
                    'project_task_id' => $taskId, 'uploaded_by_user_id' => $actor->getKey(),
                    'storage_disk' => 'private', 'storage_key' => $key,
                    'original_filename' => $file->getClientOriginalName(), 'mime_type' => $meta['mime'],
                    'file_size_bytes' => $meta['bytes'], 'file_sha256' => $meta['hash'],
                    'status' => 'available', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit->record($actor, 'projects.task.attachment.uploaded', 'project_task_attachment', $id,
                    null, ['project_task_id' => $taskId, 'file_sha256' => $meta['hash']]);

                return (array) DB::table('project_task_attachments')->where('id', $id)
                    ->first(['id', 'project_task_id', 'original_filename', 'mime_type', 'file_size_bytes', 'status', 'created_at']);
            }, 3);
        } catch (\Throwable $error) {
            $disk->delete($key);
            throw $error;
        }
    }

    public function download(User $actor, int $projectId, int $taskId, int $attachmentId): Response
    {
        $this->task($actor, $projectId, $taskId);
        $attachment = DB::table('project_task_attachments')->where('id', $attachmentId)
            ->where('project_task_id', $taskId)->where('status', 'available')->first();
        abort_if($attachment === null, 404);
        if ($attachment->storage_disk !== 'private'
            || preg_match('~\Aproject-tasks/'.$taskId.'/[0-9a-f]{32}\.(pdf|png|jpe?g)\z~D', $attachment->storage_key) !== 1) {
            throw new ServiceUnavailableHttpException(null, 'Private document storage is unavailable.');
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($attachment->storage_key)) {
            throw new ServiceUnavailableHttpException(null, 'Private document storage is unavailable.');
        }
        $this->scanner->assertCleanStoredFile($disk->path($attachment->storage_key), $attachment->file_sha256);
        $bytes = $disk->get($attachment->storage_key);
        if (hash('sha256', $bytes) !== $attachment->file_sha256) {
            throw new ServiceUnavailableHttpException(null, 'Private document storage is unavailable.');
        }

        return response($bytes, 200, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', $attachment->original_filename).'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function task(User $actor, int $projectId, int $taskId): ProjectTask
    {
        $task = ProjectTask::query()->where('project_id', $projectId)->whereKey($taskId)
            ->with('project')->firstOrFail();
        Gate::forUser($actor)->authorize('view', $task);

        return $task;
    }
}
