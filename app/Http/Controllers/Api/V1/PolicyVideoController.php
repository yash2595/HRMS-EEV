<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PolicyVideo;
use App\Models\PolicyVideoProgress;
use App\Models\User;
use App\Services\Employees\OrganizationAudit;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * E2V Policy Videos (Yash, 2026-12-17): chapter-wise 2–3 minute HR
 * policy videos on the employee dashboard.
 *
 * - Any authenticated workspace user can list chapters, stream an
 *   uploaded chapter video and save their own watch progress
 *   (watched % / completed / resume position).
 * - Only Admin/HR (active workspace role, so a switched Employee
 *   workspace cannot edit) can publish a chapter video: either upload
 *   a file (MP4/WebM, private disk, same pattern as the orientation
 *   video) or set an https YouTube-unlisted / hosted-MP4 link.
 * - Only the LATEST video is kept (Yash correction, 2026-12-17):
 *   replacing deletes the old uploaded file from disk, removing
 *   deletes the file and the chapter returns to "coming soon". No
 *   old-file history is retained and there is no restore; only an
 *   audit-log entry (who/when) records each action.
 * - Progress saves are idempotent upserts: replaying the same payload
 *   leaves exactly one row, and watched/percent/completed never move
 *   backwards.
 */
class PolicyVideoController extends Controller
{
    public function __construct(private readonly OrganizationAudit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $canManage = $this->canManage($actor);
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'filter' => ['sometimes', Rule::in(['all', 'available', 'coming_soon', 'not_started', 'in_progress', 'completed'])],
        ]);

        $videos = PolicyVideo::query()
            ->where('is_active', true)
            ->with('updatedBy:id,name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $progressByVideo = PolicyVideoProgress::query()
            ->where('user_id', $actor->getKey())
            ->whereIn('policy_video_id', $videos->modelKeys())
            ->get()
            ->keyBy('policy_video_id');

        $rows = $videos->map(fn (PolicyVideo $video): array => $this->present(
            $video, $progressByVideo->get($video->getKey()), $canManage,
        ));
        $available = $rows->whereNotNull('video_url')->count();

        $query = mb_strtolower(trim((string) ($data['q'] ?? '')));
        if ($query !== '') {
            $rows = $rows->filter(static fn (array $row): bool => str_contains(
                mb_strtolower($row['episode_code'].' '.$row['title'].' '.(string) $row['description']),
                $query,
            ));
        }
        $filter = $data['filter'] ?? 'all';
        if ($filter !== 'all') {
            $rows = $rows->filter(static fn (array $row): bool => match ($filter) {
                'available' => $row['video_url'] !== null,
                'coming_soon' => $row['video_url'] === null,
                'completed' => ($row['progress']['completed'] ?? false) === true,
                'in_progress' => ($row['progress']['percent'] ?? 0) > 0
                    && ($row['progress']['completed'] ?? false) !== true,
                'not_started' => ($row['progress']['percent'] ?? 0) === 0
                    && ($row['progress']['completed'] ?? false) !== true,
                default => true,
            });
        }

        return response()->json([
            'data' => $rows->values(),
            'meta' => [
                'can_manage' => $canManage,
                'total' => $videos->count(),
                'available' => $available,
                'completed' => $progressByVideo->where('completed', true)->count(),
                'max_upload_mb' => $this->maxUploadMb(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Admin/HR only: set a chapter link, or clear it (null = remove current video). */
    public function update(Request $request, string $video): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($this->canManage($actor), 403, 'Only Admin or HR can set policy video links.');

        $data = $request->validate([
            'video_url' => ['sometimes', 'nullable', 'string', 'max:2048', $this->videoUrlRule()],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:3600'],
        ]);

        $policyVideo = $this->findChapter($video);

        if (array_key_exists('video_url', $data)) {
            $url = trim((string) ($data['video_url'] ?? ''));
            if ($url === '') {
                $this->removeCurrent($actor, $request, $policyVideo);
            } elseif (! $policyVideo->isUpload() && $policyVideo->video_url === $url) {
                // Same link re-saved: no new version, nothing deleted.
                if (array_key_exists('duration_seconds', $data)) {
                    $policyVideo->duration_seconds = $data['duration_seconds'];
                    $policyVideo->save();
                }
            } else {
                $before = $this->auditState($policyVideo);
                $oldDisk = $policyVideo->storage_disk;
                $oldKey = $policyVideo->storage_key;
                DB::transaction(function () use ($actor, $request, $policyVideo, $url, $data, $before): void {
                    $policyVideo->forceFill([
                        'video_url' => $url,
                        'source_type' => 'link',
                        'storage_disk' => null,
                        'storage_key' => null,
                        'original_filename' => null,
                        'mime' => null,
                        'size_bytes' => null,
                        'sha256' => null,
                        'version' => (int) $policyVideo->version + 1,
                        'uploaded_at' => now(),
                        'updated_by_user_id' => (int) $actor->getKey(),
                        'duration_seconds' => array_key_exists('duration_seconds', $data)
                            ? $data['duration_seconds'] : $policyVideo->duration_seconds,
                    ])->save();
                    $this->audit->record($actor, 'policy_video.link_published', 'policy_video',
                        (int) $policyVideo->getKey(), $before, $this->auditState($policyVideo), $request->ip());
                });
                // Latest only: the replaced uploaded file is deleted.
                $this->deleteStoredFile($oldDisk, $oldKey);
            }
        } elseif (array_key_exists('duration_seconds', $data)) {
            $policyVideo->duration_seconds = $data['duration_seconds'];
            $policyVideo->save();
        }

        return response()->json(['data' => $this->presentFresh($actor, $policyVideo)]);
    }

    /** Admin/HR only: upload/replace the chapter video file. Old file is deleted. */
    public function upload(Request $request, string $video): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($this->canManage($actor), 403, 'Only Admin or HR can upload policy videos.');

        $maxMb = $this->maxUploadMb();
        $request->validate([
            'file' => ['required', 'file', 'max:'.($maxMb * 1024)],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:3600'],
        ], [
            'file.max' => "The policy video must not be larger than {$maxMb} MB.",
        ]);

        $policyVideo = $this->findChapter($video);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        [$extension, $mime] = $this->validateVideoFile($file);

        $diskName = (string) config('policy_videos.disk', 'private');
        $directory = trim((string) config('policy_videos.directory', 'policy-videos'), '/');
        // Safe server-generated filename; the client name is display-only.
        $key = $directory.'/'.$policyVideo->slug.'/'.str_replace('-', '', (string) Str::uuid()).'.'.$extension;
        $disk = Storage::disk($diskName);
        if ($disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) !== $key) {
            throw new ServiceUnavailableHttpException(null, 'Policy video storage is unavailable.');
        }
        $sha256 = hash_file('sha256', $disk->path($key));
        if (! is_string($sha256) || strlen($sha256) !== 64) {
            $disk->delete($key);
            throw new ServiceUnavailableHttpException(null, 'Policy video checksum failed.');
        }

        $before = $this->auditState($policyVideo);
        $oldDisk = $policyVideo->storage_disk;
        $oldKey = $policyVideo->storage_key;
        try {
            DB::transaction(function () use ($actor, $request, $policyVideo, $file, $diskName, $key, $mime, $sha256, $before): void {
                $policyVideo->forceFill([
                    'video_url' => null,
                    'source_type' => 'upload',
                    'storage_disk' => $diskName,
                    'storage_key' => $key,
                    'original_filename' => $this->safeOriginalFilename($file),
                    'mime' => $mime,
                    'size_bytes' => (int) $file->getSize(),
                    'sha256' => $sha256,
                    'version' => (int) $policyVideo->version + 1,
                    'uploaded_at' => now(),
                    'updated_by_user_id' => (int) $actor->getKey(),
                    'duration_seconds' => $request->filled('duration_seconds')
                        ? (int) $request->input('duration_seconds') : $policyVideo->duration_seconds,
                ])->save();
                $this->audit->record($actor, 'policy_video.uploaded', 'policy_video',
                    (int) $policyVideo->getKey(), $before, $this->auditState($policyVideo), $request->ip());
            });
        } catch (\Throwable $exception) {
            $disk->delete($key);
            throw $exception;
        }
        // Latest only: replaced file deleted from disk, no history kept.
        if ($oldKey !== $key) {
            $this->deleteStoredFile($oldDisk, $oldKey);
        }

        return response()->json(['data' => $this->presentFresh($actor, $policyVideo)], 201);
    }

    /** Admin/HR only: remove the current video (file deleted, coming soon). */
    public function remove(Request $request, string $video): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($this->canManage($actor), 403, 'Only Admin or HR can remove policy videos.');

        $policyVideo = $this->findChapter($video);
        $this->removeCurrent($actor, $request, $policyVideo);

        return response()->json(['data' => $this->presentFresh($actor, $policyVideo)]);
    }

    /** Authenticated streaming of the current uploaded chapter video (range-aware). */
    public function content(Request $request, string $video): StreamedResponse
    {
        $this->actor($request);
        $policyVideo = $this->findChapter($video);
        abort_unless($policyVideo->isUpload(), 404, 'This chapter has no uploaded video.');

        $disk = Storage::disk((string) ($policyVideo->storage_disk ?: config('policy_videos.disk', 'private')));
        abort_unless($disk->exists((string) $policyVideo->storage_key), 404, 'This chapter video file is unavailable.');
        $path = $disk->path((string) $policyVideo->storage_key);

        return $this->streamVideo($request, $path, $policyVideo);
    }

    /** Idempotent per-user progress upsert (resume + watched % + completed). */
    public function saveProgress(Request $request, string $video): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate([
            'watched_seconds' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'last_position_seconds' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:86400'],
            'percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'completed' => ['sometimes', 'boolean'],
        ]);

        $policyVideo = $this->findChapter($video);

        $progress = PolicyVideoProgress::query()->firstOrNew([
            'user_id' => (int) $actor->getKey(),
            'policy_video_id' => (int) $policyVideo->getKey(),
        ]);

        $duration = $data['duration_seconds']
            ?? $progress->duration_seconds
            ?? $policyVideo->duration_seconds;
        $watched = max(
            (int) ($progress->watched_seconds ?? 0),
            (int) ($data['watched_seconds'] ?? $data['last_position_seconds'] ?? 0),
        );
        $percent = (int) ($progress->percent ?? 0);
        if (isset($data['percent'])) {
            $percent = max($percent, (int) $data['percent']);
        }
        if ($duration !== null && (int) $duration > 0) {
            $percent = max($percent, (int) floor(min($watched, (int) $duration) * 100 / (int) $duration));
        }
        $completed = (bool) ($progress->completed ?? false)
            || (bool) ($data['completed'] ?? false)
            || $percent >= 95;
        if ($completed) {
            $percent = max($percent, 95);
        }

        $progress->fill([
            'watched_seconds' => $watched,
            // Resume position follows the latest report (rewinding to
            // re-watch a part is legitimate); totals above never regress.
            'last_position_seconds' => (int) ($data['last_position_seconds'] ?? $progress->last_position_seconds ?? 0),
            'duration_seconds' => $duration === null ? null : (int) $duration,
            'percent' => min(100, $percent),
            'completed' => $completed,
            'completed_at' => $completed
                ? ($progress->completed_at ?? now())
                : null,
        ])->save();

        return response()->json([
            'data' => $this->presentProgress($progress->fresh()),
            'video' => $this->present($policyVideo, $progress->fresh(), $this->canManage($actor)),
        ]);
    }

    /**
     * MP4/WebM only, verified by extension + container header + sniffed
     * MIME (same header check as the orientation video). Returns
     * [extension, canonical mime].
     *
     * @return array{0: string, 1: string}
     */
    private function validateVideoFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'Upload a valid MP4 or WebM policy video.']);
        }
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (! in_array($extension, ['mp4', 'webm'], true)) {
            throw ValidationException::withMessages(['file' => 'Policy video must be an MP4 or WebM file.']);
        }
        $tmpPath = $file->getRealPath();
        if ($tmpPath === false || ! $this->hasExpectedVideoHeader($tmpPath, $extension)) {
            throw ValidationException::withMessages(['file' => 'Upload a genuine MP4 or WebM video file.']);
        }
        $sniffed = strtolower((string) ($file->getMimeType() ?? ''));
        $expectedMime = $extension === 'mp4' ? 'video/mp4' : 'video/webm';
        // Symfony's mime guesser reports some valid MP4s as
        // application/mp4, and minimal containers as octet-stream;
        // the container-header check above is then the deciding proof.
        $allowedSniffed = $extension === 'mp4'
            ? ['video/mp4', 'application/mp4', 'application/octet-stream']
            : ['video/webm', 'application/octet-stream'];
        if (! in_array($sniffed, $allowedSniffed, true)) {
            throw ValidationException::withMessages(['file' => 'Upload a genuine MP4 or WebM video file.']);
        }

        return [$extension, $expectedMime];
    }

    private function hasExpectedVideoHeader(string $path, string $extension): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $header = fread($handle, 12);
        } finally {
            fclose($handle);
        }

        return $extension === 'mp4'
            ? is_string($header) && strlen($header) >= 8 && substr($header, 4, 4) === 'ftyp'
            : is_string($header) && str_starts_with($header, "\x1A\x45\xDF\xA3");
    }

    private function removeCurrent(User $actor, Request $request, PolicyVideo $policyVideo): void
    {
        if ($policyVideo->source_type === null && $policyVideo->video_url === null && ! $policyVideo->isUpload()) {
            return; // Already coming soon; remove is idempotent.
        }
        $before = $this->auditState($policyVideo);
        $oldDisk = $policyVideo->storage_disk;
        $oldKey = $policyVideo->storage_key;
        DB::transaction(function () use ($actor, $request, $policyVideo, $before): void {
            $policyVideo->forceFill([
                'video_url' => null,
                'source_type' => null,
                'storage_disk' => null,
                'storage_key' => null,
                'original_filename' => null,
                'mime' => null,
                'size_bytes' => null,
                'sha256' => null,
                'uploaded_at' => null,
                'updated_by_user_id' => (int) $actor->getKey(),
            ])->save();
            $this->audit->record($actor, 'policy_video.removed', 'policy_video',
                (int) $policyVideo->getKey(), $before, $this->auditState($policyVideo), $request->ip());
        });
        // File deleted, not retained: no history, no restore.
        $this->deleteStoredFile($oldDisk, $oldKey);
    }

    private function deleteStoredFile(?string $diskName, ?string $key): void
    {
        if ($key === null || $key === '') {
            return;
        }
        try {
            Storage::disk($diskName ?: (string) config('policy_videos.disk', 'private'))->delete($key);
        } catch (\Throwable) {
            // The chapter row no longer references the file; a failed
            // delete leaves an orphan on the private disk, never a
            // video employees can still reach.
        }
    }

    private function safeOriginalFilename(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', $name) ?? 'policy-video';

        return mb_substr(trim($name) === '' ? 'policy-video' : trim($name), 0, 255);
    }

    private function maxUploadMb(): int
    {
        return max(1, (int) config('policy_videos.max_upload_mb', 500));
    }

    private function findChapter(string $video): PolicyVideo
    {
        return PolicyVideo::query()->where('is_active', true)->findOrFail((int) $video);
    }

    private function streamVideo(Request $request, string $path, PolicyVideo $policyVideo): StreamedResponse
    {
        $size = @filesize($path);
        $stream = @fopen($path, 'rb');
        if ($stream === false || $size === false || $size < 1) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new ServiceUnavailableHttpException(null, 'Policy video storage is unavailable.');
        }

        $mime = $policyVideo->mime ?: 'video/mp4';
        $extension = $mime === 'video/webm' ? 'webm' : 'mp4';
        $range = $request->header('Range');
        $start = 0;
        $end = $size - 1;
        $status = 200;
        if (is_string($range) && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($range), $matches) === 1
            && ($matches[1] !== '' || $matches[2] !== '')) {
            $reqStart = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
            $reqEnd = $matches[2] === '' ? $size - 1 : min($size - 1, (int) $matches[2]);
            if ($reqStart <= $reqEnd && $reqStart < $size) {
                $start = $reqStart;
                $end = $reqEnd;
                $status = 206;
            }
        }

        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="e2v-policy-'.$policyVideo->slug.'.'.$extension.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(static function () use ($stream, $start, $length): void {
            try {
                if ($start > 0) {
                    fseek($stream, $start);
                }
                $remaining = $length;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }

    private function videoUrlRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                return; // Clearing the link = remove current video.
            }
            if (! is_string($value)) {
                $fail('The video link must be a valid https YouTube or MP4 URL.');

                return;
            }
            $url = trim($value);
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $valid = $parts !== false
                && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
                && $host !== ''
                && ! isset($parts['user'])
                && ! isset($parts['pass'])
                && $host !== 'localhost'
                && ! str_ends_with($host, '.local')
                && filter_var($host, FILTER_VALIDATE_IP) === false
                && PolicyVideo::kindForUrl($url) !== null;
            if (! $valid) {
                $fail('The video link must be an https YouTube URL or an https hosted MP4 URL.');
            }
        };
    }

    private function canManage(User $actor): bool
    {
        return $actor->hasAnyRole(['Admin', 'HR']);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        return $actor;
    }

    /** @return array<string, mixed> Audit before/after: action metadata only, never file contents. */
    private function auditState(PolicyVideo $video): array
    {
        return [
            'slug' => $video->slug,
            'source_type' => $video->source_type,
            'version' => (int) $video->version,
            'original_filename' => $video->original_filename,
            'size_bytes' => $video->size_bytes === null ? null : (int) $video->size_bytes,
        ];
    }

    /** @return array<string, mixed> */
    private function presentFresh(User $actor, PolicyVideo $policyVideo): array
    {
        $fresh = $policyVideo->fresh(['updatedBy:id,name']) ?? $policyVideo;
        $progress = PolicyVideoProgress::query()
            ->where('user_id', $actor->getKey())
            ->where('policy_video_id', $fresh->getKey())
            ->first();

        return $this->present($fresh, $progress, $this->canManage($actor));
    }

    /** @return array<string, mixed> */
    private function present(PolicyVideo $video, ?PolicyVideoProgress $progress, bool $canManage): array
    {
        $isUpload = $video->isUpload();

        return [
            'id' => (int) $video->getKey(),
            'slug' => $video->slug,
            'episode_code' => $video->episode_code,
            'title' => $video->title,
            'description' => $video->description,
            'sort_order' => (int) $video->sort_order,
            // Uploads play through the authenticated content route;
            // the private-disk path itself is never exposed.
            'video_url' => $isUpload
                ? '/api/v1/policy-videos/'.(int) $video->getKey().'/content'
                : $video->video_url,
            'source_type' => $isUpload ? 'upload' : ($video->video_url ? 'link' : null),
            'video_kind' => $video->videoKind(),
            'embed_url' => $video->embedUrl(),
            'duration_seconds' => $video->duration_seconds === null ? null : (int) $video->duration_seconds,
            'current_version' => (int) $video->version > 0 && ($isUpload || $video->video_url)
                ? (int) $video->version : null,
            // Publish details are Admin/HR-only; employees just watch.
            'original_filename' => $canManage ? $video->original_filename : null,
            'size_bytes' => $canManage && $video->size_bytes !== null ? (int) $video->size_bytes : null,
            'uploaded_at' => $canManage ? $video->uploaded_at?->toIso8601String() : null,
            'uploaded_by_name' => $canManage ? $video->updatedBy?->name : null,
            'progress' => $progress === null ? null : $this->presentProgress($progress),
        ];
    }

    /** @return array<string, mixed> */
    private function presentProgress(PolicyVideoProgress $progress): array
    {
        return [
            'policy_video_id' => (int) $progress->policy_video_id,
            'watched_seconds' => (int) $progress->watched_seconds,
            'last_position_seconds' => (int) $progress->last_position_seconds,
            'duration_seconds' => $progress->duration_seconds === null ? null : (int) $progress->duration_seconds,
            'percent' => (int) $progress->percent,
            'completed' => (bool) $progress->completed,
            'completed_at' => $progress->completed_at?->toIso8601String(),
            'updated_at' => $progress->updated_at?->toIso8601String(),
        ];
    }
}
