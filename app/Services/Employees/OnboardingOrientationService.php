<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class OnboardingOrientationService
{
    public function __construct(
        private readonly OnboardingPersonalInformation $onboarding,
        private readonly EmployeeScopedAuthorization $authorization,
        private readonly WorkspaceContext $workspace,
        private readonly OrganizationAudit $audit,
        private readonly OrientationSegmentValidator $validator = new OrientationSegmentValidator(),
    ) {}

    public function show(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        if (! $this->isMediaAvailable()) {
            return [
                'configured' => false, 'content_version' => null, 'duration_seconds' => null,
                'max_playback_rate' => (float) config('onboarding.orientation_max_playback_rate', 2.0),
                'position_seconds' => 0, 'verified_position_seconds' => 0,
                'completed_at_utc' => null, 'content_url' => null,
            ];
        }
        $config = $this->configuration();
        $progress = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
            ->where('content_version', $config['version'])->first();
        $segRow = Schema::hasTable('orientation_watched_segments')
            ? DB::table('orientation_watched_segments')->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])->first()
            : null;
        $completionRow = Schema::hasTable('orientation_completion_records')
            ? DB::table('orientation_completion_records')->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])->first()
            : null;
        $segments = $segRow ? (json_decode((string) $segRow->segments_json, true) ?: []) : [];
        $verifiedUpTo = $segRow ? (int) $segRow->verified_up_to_seconds : ($progress?->tracking_state === 'server_tracked' ? (int) $progress->watched_seconds : 0);
        $rewind = (int) config('onboarding.orientation_resume_rewind_seconds', 5);
        $resumeAt = max(0, $verifiedUpTo - $rewind);
        $eval = $this->validator->evaluateCompletion($segments, $config['duration'], (int) ($segRow->total_wall_seconds ?? 0), $this->validatorConfig($config));

        return [
            'configured' => true, 'content_version' => $config['version'],
            'player_provider' => $config['provider'],
            'duration_seconds' => $config['duration'], 'max_playback_rate' => $config['max_rate'],
            'min_playback_rate' => (float) config('onboarding.orientation_min_playback_rate', 0.75),
            'playback_session_id' => $progress?->tracking_state === 'server_tracked' ? $progress->playback_session_id : null,
            'next_event_sequence' => $progress?->tracking_state === 'server_tracked' ? (int) $progress->last_event_sequence + 1 : 1,
            'position_seconds' => $progress?->tracking_state === 'server_tracked' ? (int) $progress->last_position_seconds : 0,
            'verified_position_seconds' => $verifiedUpTo,
            'resume_at' => $resumeAt,
            'watched_segments' => $segments,
            'coverage_pct' => $completionRow ? (float) $completionRow->coverage_pct : $eval['coverage_pct'],
            'remaining_ranges' => $eval['remaining_ranges'],
            'completed_at_utc' => $completionRow?->completed_at_utc ?? ($progress?->tracking_state === 'server_tracked' ? $progress->completed_at_utc : null),
            'captions' => [
                ['lang' => 'en', 'label' => 'English', 'url' => route('api.v1.onboarding.orientation.captions', ['lang' => 'en'])],
                ['lang' => 'hi', 'label' => 'Hindi', 'url' => route('api.v1.onboarding.orientation.captions', ['lang' => 'hi'])],
            ],
            'config' => $this->validatorConfig($config),
            'content_url' => $config['provider'] === 'youtube'
                ? $this->youtubeEmbedUrl((string) $config['youtube_id'])
                : route('api.v1.onboarding.orientation.content'),
        ];
    }

    public function content(User $actor): string
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        $config = $this->configuration();
        if (! $this->mediaAvailable()) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ($config['provider'] === 'youtube') {
            throw new ServiceUnavailableHttpException(null, 'Use the configured orientation player URL.');
        }
        $disk = Storage::disk('private');
        $path = $disk->path($config['key']);
        if (! $this->hasExpectedVideoHeader($path, $config['key'])
            || ! hash_equals($config['sha256'], hash_file('sha256', $path))) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content integrity verification failed.');
        }

        return $path;
    }

    /** @param array<string, mixed> $input */
    public function recordProgress(User $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['position_seconds', 'session_id', 'event_id', 'sequence']) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only the playback session, event, sequence and current position.']);
        }
        $data = Validator::make($input, [
            'position_seconds' => ['required', 'integer', 'min:0'],
            'session_id' => ['sometimes', 'nullable', 'uuid'],
            'event_id' => ['required', 'uuid'],
            'sequence' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ])->validate();
        $config = $this->configuration();
        if (! $this->mediaAvailable()) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ((int) $data['position_seconds'] > $config['duration']) {
            throw ValidationException::withMessages(['position_seconds' => 'Position must be inside the configured video duration.']);
        }

        return DB::transaction(function () use ($actor, $data, $config): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->onboarding->assertEditable($user, $employee);
            $this->assertSequenceReady($employee);
            $now = CarbonImmutable::now('UTC');
            $progress = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])->lockForUpdate()->first();
            $position = (int) $data['position_seconds'];
            $eventId = strtolower((string) $data['event_id']);
            $sequence = (int) $data['sequence'];
            $sessionId = isset($data['session_id']) && is_string($data['session_id'])
                ? strtolower($data['session_id']) : null;

            if ($progress?->tracking_state === 'server_tracked'
                && $sequence === (int) $progress->last_event_sequence
                && hash_equals((string) $progress->last_event_id, $eventId)) {
                if ($sessionId !== null && ! hash_equals((string) $progress->playback_session_id, $sessionId)) {
                    throw new ConflictHttpException('The playback session changed. Reload the orientation player.');
                }
                if ($position !== (int) $progress->last_position_seconds) {
                    throw new ConflictHttpException('A repeated playback event cannot change its saved position.');
                }

                return $this->progressRepresentation($progress, $config['version']);
            }

            if ($progress === null || $progress->tracking_state !== 'server_tracked') {
                if ($position !== 0 || $sequence !== 1 || $sessionId !== null) {
                    throw ValidationException::withMessages(['position_seconds' => 'Start a fresh verified session at the beginning of the approved video.']);
                }
                $sessionId = (string) Str::uuid();
                $state = [
                    'last_position_seconds' => 0, 'watched_seconds' => 0,
                    'playback_session_id' => $sessionId, 'last_event_id' => $eventId,
                    'last_event_sequence' => $sequence, 'tracking_state' => 'server_tracked',
                    'last_watched_at_utc' => $now, 'completed_at_utc' => null, 'updated_at' => $now,
                ];
                if ($progress === null) {
                    DB::table('employee_orientation_video_progress')->insert($state + [
                        'employee_id' => $employee->id, 'content_version' => $config['version'],
                        'duration_seconds' => $config['duration'], 'created_at' => $now,
                    ]);
                } else {
                    DB::table('employee_orientation_video_progress')->where('id', $progress->id)->update($state);
                }
                $maximum = 0;
                $completedAt = null;
            } else {
                if ((int) $progress->duration_seconds !== $config['duration']) {
                    throw new ConflictHttpException('Orientation content changed. Reload onboarding before continuing.');
                }
                if ($sessionId === null || ! hash_equals((string) $progress->playback_session_id, $sessionId)) {
                    throw new ConflictHttpException('Another playback session owns this progress. Resume the saved session.');
                }
                $lastSequence = (int) $progress->last_event_sequence;
                if ($sequence <= $lastSequence || $sequence !== $lastSequence + 1) {
                    throw new ConflictHttpException('Playback events must arrive once and in order. Reload saved progress.');
                }
                $previous = (int) $progress->last_position_seconds;
                $maximum = (int) $progress->watched_seconds;
                if ($position > $previous) {
                    $lastAt = CarbonImmutable::parse($progress->last_watched_at_utc, 'UTC');
                    if ($lastAt->greaterThan($now)) {
                        throw new ConflictHttpException('Orientation progress is inconsistent. Reload before continuing.');
                    }
                    $elapsed = min($config['max_heartbeat'], max(0, (int) $lastAt->diffInSeconds($now, true)));
                    $allowedAdvance = (int) floor($elapsed * $config['max_rate']);
                    if ($position - $previous > $allowedAdvance) {
                        throw ValidationException::withMessages(['position_seconds' => 'Video progress advanced faster than server time allows.']);
                    }
                    $maximum = max($maximum, $position);
                } elseif ($position < $previous && $position > $maximum) {
                    throw ValidationException::withMessages(['position_seconds' => 'Replays may only seek within already verified portions.']);
                }
                $completedAt = $maximum >= $config['duration'] && $position === $config['duration']
                    ? ($progress->completed_at_utc ?? $now) : $progress->completed_at_utc;
                DB::table('employee_orientation_video_progress')->where('id', $progress->id)->update([
                    'last_position_seconds' => $position, 'watched_seconds' => $maximum,
                    'last_event_id' => $eventId, 'last_event_sequence' => $sequence,
                    'last_watched_at_utc' => $now, 'completed_at_utc' => $completedAt, 'updated_at' => $now,
                ]);
                $sessionId = (string) $progress->playback_session_id;
            }

            $this->audit->record($user, 'onboarding.orientation_progress_recorded', 'employee', (int) $employee->id, null, [
                'content_version' => $config['version'], 'position_seconds' => $position,
                'verified_position_seconds' => $maximum, 'sequence' => $sequence,
                'completed' => $maximum >= $config['duration'] && $position === $config['duration'],
            ]);

            return [
                'session_id' => $sessionId, 'event_id' => $eventId, 'next_event_sequence' => $sequence + 1,
                'content_version' => $config['version'], 'position_seconds' => $position,
                'verified_position_seconds' => $maximum,
                'completed' => $maximum >= $config['duration'] && $position === $config['duration'],
                'completed_at_utc' => $completedAt,
            ];
        }, 3);
    }

    private function progressRepresentation(object $progress, string $version): array
    {
        return [
            'session_id' => (string) $progress->playback_session_id,
            'event_id' => (string) $progress->last_event_id,
            'next_event_sequence' => (int) $progress->last_event_sequence + 1,
            'content_version' => $version,
            'position_seconds' => (int) $progress->last_position_seconds,
            'verified_position_seconds' => (int) $progress->watched_seconds,
            'completed' => $progress->completed_at_utc !== null,
            'completed_at_utc' => $progress->completed_at_utc,
        ];
    }

    /** @return array{version: string, duration: int} */
    public function activeRequirements(): array
    {
        try {
            $config = $this->configuration();

            return ['version' => (string) $config['version'], 'duration' => (int) $config['duration']];
        } catch (\Throwable) {
            return ['version' => '', 'duration' => 0];
        }
    }

    public function manageList(User $actor): array
    {
        $this->assertOrientationManager($actor);
        $configs = Schema::hasTable('onboarding_orientation_configs')
            ? DB::table('onboarding_orientation_configs')
                ->orderByRaw("CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
                ->orderByDesc('id')
                ->get()
            : collect();

        $activeFallback = null;
        if ($configs->where('status', 'published')->isEmpty()) {
            try {
                $cfg = $this->configurationFromEnv();
                if ($this->isMediaAvailable()) {
                    $activeFallback = [
                        'id' => null,
                        'title' => 'Configured environment orientation',
                        'version' => $cfg['version'],
                        'provider' => $cfg['provider'],
                        'duration_seconds' => $cfg['duration'],
                        'max_playback_rate' => $cfg['max_rate'],
                        'youtube_video_id' => $cfg['youtube_id'],
                        'status' => 'published',
                        'published_at_utc' => null,
                        'content_url' => $cfg['provider'] === 'youtube' ? $this->youtubeEmbedUrl((string) $cfg['youtube_id']) : null,
                    ];
                }
            } catch (\Throwable) {
                $activeFallback = null;
            }
        }

        return [
            'videos' => $configs->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'title' => $item->title,
                'version' => $item->version,
                'provider' => $item->provider,
                'duration_seconds' => (int) $item->duration_seconds,
                'max_playback_rate' => (float) $item->max_playback_rate,
                'youtube_video_id' => $item->youtube_video_id,
                'status' => $item->status,
                'published_at_utc' => $item->published_at_utc,
                'retired_at_utc' => $item->retired_at_utc,
                'content_url' => $item->provider === 'youtube'
                    ? $this->youtubeEmbedUrl((string) $item->youtube_video_id)
                    : route('api.v1.onboarding.orientation.manage.content', ['config' => $item->id]),
            ])->all(),
            'fallback' => $activeFallback,
        ];
    }

    public function uploadAndPublish(User $actor, array $input, ?UploadedFile $file = null): array
    {
        $this->assertOrientationManager($actor);
        $data = Validator::make($input, [
            'title' => ['required', 'string', 'max:190'],
            'provider' => ['required', 'string', Rule::in(['private_file', 'youtube'])],
            'duration_seconds' => ['required', 'integer', 'min:1', 'max:14400'],
            'max_playback_rate' => ['sometimes', 'numeric', 'min:1', 'max:2'],
            'youtube_video_id' => ['required_if:provider,youtube', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{11}$/D'],
        ])->validate();

        $provider = (string) $data['provider'];
        $maxRate = round((float) ($data['max_playback_rate'] ?? 1.0), 2);
        $version = 'orient-'.CarbonImmutable::now('UTC')->format('YmdHis').'-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 8);

        $key = null;
        $sha256 = null;
        $disk = Storage::disk('private');
        if ($provider === 'private_file') {
            if ($file === null || ! $file->isValid()) {
                throw ValidationException::withMessages(['file' => 'Upload a valid MP4 or WebM orientation video.']);
            }
            $ext = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
            if (! in_array($ext, ['mp4', 'webm'], true)) {
                throw ValidationException::withMessages(['file' => 'Orientation video must be an MP4 or WebM file.']);
            }
            $tmpPath = $file->getRealPath();
            if ($tmpPath === false || ! $this->hasExpectedVideoHeader($tmpPath, 'video.'.$ext)) {
                throw ValidationException::withMessages(['file' => 'Upload a genuine MP4 or WebM video file.']);
            }
            $key = 'orientation/'.str_replace('-', '', (string) Str::uuid()).'.'.$ext;
            $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
            if (! $stored) {
                throw new ServiceUnavailableHttpException(null, 'Orientation video storage is unavailable.');
            }
            $path = $disk->path($key);
            $sha256 = hash_file('sha256', $path);
            if (! is_string($sha256) || strlen($sha256) !== 64) {
                $disk->delete($key);
                throw new ServiceUnavailableHttpException(null, 'Orientation video checksum failed.');
            }
        }

        try {
            return DB::transaction(function () use ($actor, $data, $provider, $maxRate, $version, $key, $sha256): array {
                $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertOrientationManager($user);
                $now = CarbonImmutable::now('UTC');
                DB::table('onboarding_orientation_configs')->where('status', 'published')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('onboarding_orientation_configs')->where('status', 'published')->update([
                    'status' => 'retired', 'retired_at_utc' => $now, 'updated_at' => $now,
                ]);
                $id = DB::table('onboarding_orientation_configs')->insertGetId([
                    'title' => trim((string) $data['title']),
                    'version' => $version,
                    'provider' => $provider,
                    'storage_disk' => $provider === 'private_file' ? 'private' : null,
                    'storage_key' => $key,
                    'sha256' => $sha256,
                    'youtube_video_id' => $provider === 'youtube' ? (string) $data['youtube_video_id'] : null,
                    'duration_seconds' => (int) $data['duration_seconds'],
                    'max_playback_rate' => $maxRate,
                    'status' => 'published',
                    'uploaded_by_user_id' => $user->id,
                    'published_at_utc' => $now,
                    'retired_at_utc' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->audit->record($user, 'onboarding.orientation_published', 'onboarding_orientation_config', (int) $id, null, [
                    'version' => $version, 'provider' => $provider, 'duration_seconds' => (int) $data['duration_seconds'],
                ]);

                return [
                    'id' => (int) $id, 'title' => trim((string) $data['title']), 'version' => $version,
                    'provider' => $provider, 'duration_seconds' => (int) $data['duration_seconds'],
                    'max_playback_rate' => $maxRate, 'status' => 'published',
                ];
            }, 3);
        } catch (\Throwable $e) {
            if ($key !== null) {
                try {
                    $disk->delete($key);
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    public function updateConfig(User $actor, int $configId, array $input, ?UploadedFile $file = null): array
    {
        $this->assertOrientationManager($actor);
        $existing = DB::table('onboarding_orientation_configs')->where('id', $configId)->first();
        if ($existing === null) {
            throw new NotFoundHttpException;
        }
        $data = Validator::make($input, [
            'title' => ['sometimes', 'required', 'string', 'max:190'],
            'provider' => ['sometimes', 'required', 'string', Rule::in(['private_file', 'youtube'])],
            'duration_seconds' => ['sometimes', 'required', 'integer', 'min:1', 'max:14400'],
            'max_playback_rate' => ['sometimes', 'numeric', 'min:1', 'max:2'],
            'youtube_video_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{11}$/D'],
        ])->validate();

        $provider = (string) ($data['provider'] ?? $existing->provider);
        $mediaChanged = $file !== null
            || ($provider === 'youtube' && isset($data['youtube_video_id']) && $data['youtube_video_id'] !== $existing->youtube_video_id)
            || ($provider !== $existing->provider);

        if ($mediaChanged) {
            return $this->uploadAndPublish($actor, [
                'title' => (string) ($data['title'] ?? $existing->title),
                'provider' => $provider,
                'duration_seconds' => (int) ($data['duration_seconds'] ?? $existing->duration_seconds),
                'max_playback_rate' => (float) ($data['max_playback_rate'] ?? $existing->max_playback_rate),
                'youtube_video_id' => $provider === 'youtube' ? ($data['youtube_video_id'] ?? $existing->youtube_video_id) : null,
            ], $file);
        }

        if (isset($data['duration_seconds']) && (int) $data['duration_seconds'] !== (int) $existing->duration_seconds) {
            return DB::transaction(function () use ($actor, $existing, $data, $provider): array {
                $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertOrientationManager($user);
                $now = CarbonImmutable::now('UTC');
                $version = 'orient-'.$now->format('YmdHis').'-'.substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
                $maxRate = round((float) ($data['max_playback_rate'] ?? $existing->max_playback_rate), 2);
                DB::table('onboarding_orientation_configs')->where('status', 'published')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('onboarding_orientation_configs')->where('status', 'published')->update([
                    'status' => 'retired', 'retired_at_utc' => $now, 'updated_at' => $now,
                ]);
                $id = DB::table('onboarding_orientation_configs')->insertGetId([
                    'title' => trim((string) ($data['title'] ?? $existing->title)),
                    'version' => $version,
                    'provider' => $provider,
                    'storage_disk' => $existing->storage_disk,
                    'storage_key' => $existing->storage_key,
                    'sha256' => $existing->sha256,
                    'youtube_video_id' => $existing->youtube_video_id,
                    'duration_seconds' => (int) $data['duration_seconds'],
                    'max_playback_rate' => $maxRate,
                    'status' => 'published',
                    'uploaded_by_user_id' => $user->id,
                    'published_at_utc' => $now,
                    'retired_at_utc' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->audit->record($user, 'onboarding.orientation_published', 'onboarding_orientation_config', (int) $id, null, [
                    'version' => $version, 'provider' => $provider, 'duration_seconds' => (int) $data['duration_seconds'],
                ]);

                return [
                    'id' => (int) $id, 'title' => trim((string) ($data['title'] ?? $existing->title)), 'version' => $version,
                    'provider' => $provider, 'duration_seconds' => (int) $data['duration_seconds'],
                    'max_playback_rate' => $maxRate, 'status' => 'published',
                ];
            }, 3);
        }

        if ($data === []) {
            throw ValidationException::withMessages(['orientation' => 'Provide updated metadata or a replacement orientation video.']);
        }

        return DB::transaction(function () use ($actor, $configId, $data): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertOrientationManager($user);
            $updates = ['updated_at' => CarbonImmutable::now('UTC')];
            if (array_key_exists('title', $data)) {
                $updates['title'] = trim((string) $data['title']);
            }
            if (array_key_exists('max_playback_rate', $data)) {
                $updates['max_playback_rate'] = round((float) $data['max_playback_rate'], 2);
            }
            DB::table('onboarding_orientation_configs')->where('id', $configId)->update($updates);
            $row = DB::table('onboarding_orientation_configs')->where('id', $configId)->first();
            $this->audit->record($user, 'onboarding.orientation_updated', 'onboarding_orientation_config', $configId, null, [
                'fields' => array_keys($data),
            ]);

            return [
                'id' => (int) $row->id, 'title' => $row->title, 'version' => $row->version,
                'provider' => $row->provider, 'duration_seconds' => (int) $row->duration_seconds,
                'max_playback_rate' => (float) $row->max_playback_rate, 'status' => $row->status,
            ];
        }, 3);
    }

    public function manageContent(User $actor, int $configId): string
    {
        $this->assertOrientationManager($actor);
        $item = DB::table('onboarding_orientation_configs')->where('id', $configId)->first();
        if ($item === null || $item->provider !== 'private_file' || ! is_string($item->storage_key)) {
            throw new NotFoundHttpException;
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($item->storage_key)) {
            throw new NotFoundHttpException;
        }
        $path = $disk->path($item->storage_key);
        if (! $this->hasExpectedVideoHeader($path, $item->storage_key)
            || ! is_string($item->sha256)
            || ! hash_equals($item->sha256, hash_file('sha256', $path))) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content integrity verification failed.');
        }

        return $path;
    }

    private function assertOrientationManager(User $actor): void
    {
        abort_unless(in_array($this->workspace->activeRoleName($actor), ['HR', 'Admin'], true)
            && $this->authorization->hasPermission($actor, 'employees.provision'), 403);
    }

    public function isMediaAvailable(): bool
    {
        try {
            return $this->mediaAvailable();
        } catch (\Throwable) {
            return false;
        }
    }

    private function mediaAvailable(): bool
    {
        $config = $this->configuration();
        if ($config['provider'] === 'youtube') {
            return true;
        }
        if (! is_string($config['key']) || $config['key'] === '' || ! is_string($config['sha256'])
            || preg_match('/^[a-f0-9]{64}$/D', $config['sha256']) !== 1) {
            return false;
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($config['key'])) {
            return false;
        }
        $path = $disk->path($config['key']);
        if (! is_file($path)) {
            return false;
        }
        if (! $this->hasExpectedVideoHeader($path, $config['key'])) {
            return false;
        }
        $cacheKey = 'onboarding.orientation.integrity.'.hash('sha256', implode('|', [
            $config['version'], $config['sha256'], (string) filesize($path), (string) filemtime($path),
        ]));

        return Cache::remember($cacheKey, now()->addMinute(), static fn (): bool => hash_equals($config['sha256'], hash_file('sha256', $path)));
    }

    private function assertSequenceReady(Employee $employee): void
    {
        $record = DB::table('employee_onboarding_records')->where('employee_id', $employee->id)
            ->orderByDesc('submission_version')->first();
        if ($record === null || ! in_array($record->status, ['draft', 'in_progress', 'correction_required'], true)) {
            throw ValidationException::withMessages(['stage' => 'Submit the employee profile and policy acknowledgements before orientation.']);
        }
        $now = CarbonImmutable::now('UTC');
        $policies = DB::table('policy_documents')->where('status', 'published')
            ->where('effective_from_utc', '<=', $now)
            ->where(fn ($query) => $query->whereNull('retired_at_utc')->orWhere('retired_at_utc', '>', $now))
            ->pluck('id');
        if ($policies->isEmpty() || DB::table('employee_policy_acceptances')->where('employee_id', $employee->id)
            ->whereIn('policy_document_id', $policies)->count() !== $policies->count()) {
            throw ValidationException::withMessages(['stage' => 'Read and accept every current policy before orientation.']);
        }
    }

    private function hasExpectedVideoHeader(string $path, string $key): bool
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

        return str_ends_with(strtolower($key), '.mp4')
            ? is_string($header) && strlen($header) >= 8 && substr($header, 4, 4) === 'ftyp'
            : is_string($header) && str_starts_with($header, "\x1A\x45\xDF\xA3");
    }

    /** @return array{provider: string, version: string, duration: int, max_rate: float, max_heartbeat: int, key: ?string, sha256: ?string, youtube_id: ?string} */
    private function configuration(): array
    {
        if (Schema::hasTable('onboarding_orientation_configs')) {
            $published = DB::table('onboarding_orientation_configs')
                ->where('status', 'published')
                ->orderByDesc('id')
                ->get();

            foreach ($published as $active) {
                $provider = (string) $active->provider;
                if ($provider === 'private_file' && (! is_string($active->storage_key) || ! Storage::disk('private')->exists($active->storage_key))) {
                    continue;
                }

                $maxRate = (float) $active->max_playback_rate;

                return [
                    'provider' => $provider,
                    'version' => (string) $active->version,
                    'duration' => (int) $active->duration_seconds,
                    'max_rate' => $maxRate >= 1.0 && $maxRate <= 2.0 ? $maxRate : 1.0,
                    'max_heartbeat' => (int) config('onboarding.orientation_max_heartbeat_seconds', 30),
                    'key' => is_string($active->storage_key) ? $active->storage_key : null,
                    'sha256' => is_string($active->sha256) ? strtolower($active->sha256) : null,
                    'youtube_id' => is_string($active->youtube_video_id) ? $active->youtube_video_id : null,
                ];
            }
        }

        return $this->configurationFromEnv();
    }

    /** @return array{provider: string, version: string, duration: int, max_rate: float, max_heartbeat: int, key: ?string, sha256: ?string, youtube_id: ?string} */
    private function configurationFromEnv(): array
    {
        $provider = config('onboarding.orientation_provider', 'private_file');
        $version = config('onboarding.orientation_version');
        $duration = (int) config('onboarding.orientation_duration_seconds', 0);
        $key = config('onboarding.orientation_storage_key');
        $sha = config('onboarding.orientation_sha256');
        $youtubeId = config('onboarding.orientation_youtube_video_id');
        $maxRate = (float) config('onboarding.orientation_max_playback_rate', 2.0);
        if (! is_string($version) || $version === '' || strlen($version) > 64 || $duration < 1
            || ! is_finite($maxRate) || $maxRate < 1.0 || $maxRate > 2.0
            || ! in_array($provider, ['private_file', 'youtube'], true)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }

        if ($provider === 'youtube' && (! is_string($youtubeId) || preg_match('/^[A-Za-z0-9_-]{11}$/D', $youtubeId) !== 1)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        if ($provider === 'private_file' && (config('onboarding.orientation_storage_disk') !== 'private'
            || ! is_string($key) || preg_match('#^orientation/[A-Za-z0-9_-]+\.(mp4|webm)$#D', $key) !== 1)) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }

        return [
            'provider' => $provider, 'version' => $version, 'duration' => $duration,
            'max_rate' => $maxRate,
            'max_heartbeat' => (int) config('onboarding.orientation_max_heartbeat_seconds', 30),
            'key' => is_string($key) ? $key : null, 'sha256' => is_string($sha) ? strtolower($sha) : null,
            'youtube_id' => is_string($youtubeId) ? $youtubeId : null,
        ];
    }

    private function youtubeEmbedUrl(string $videoId): string
    {
        $parameters = [
            'rel' => '0', 'modestbranding' => '1', 'enablejsapi' => '1',
            'controls' => '0', 'disablekb' => '1', 'fs' => '0', 'playsinline' => '1',
        ];
        $origin = config('app.url');
        if (is_string($origin) && filter_var($origin, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($origin, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $parameters['origin'] = rtrim($origin, '/');
        }

        return 'https://www.youtube.com/embed/'.$videoId.'?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    public function startSession(User $actor, ?string $userAgent = null, ?string $ipAddress = null, ?string $device = null): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        if (! $this->isMediaAvailable()) {
            throw new ServiceUnavailableHttpException(null, 'Orientation content is not configured.');
        }
        $config = $this->configuration();
        $vConfig = $this->validatorConfig($config);

        return DB::transaction(function () use ($employee, $config, $vConfig, $userAgent, $ipAddress, $device): array {
            $now = CarbonImmutable::now('UTC');
            $sessionId = (string) Str::uuid();
            $token = bin2hex(random_bytes(24));

            DB::table('orientation_playback_sessions')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->where('status', 'active')
                ->update([
                    'status' => 'superseded',
                    'superseded_by_session_id' => $sessionId,
                    'ended_at_utc' => $now,
                    'updated_at' => $now,
                ]);

            DB::table('orientation_playback_sessions')->insert([
                'id' => $sessionId,
                'employee_id' => $employee->id,
                'content_version' => $config['version'],
                'token_hash' => hash('sha256', $token),
                'device' => $device ? mb_substr($device, 0, 190) : null,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 512) : null,
                'ip_address' => $ipAddress ? mb_substr($ipAddress, 0, 64) : null,
                'status' => 'active',
                'superseded_by_session_id' => null,
                'started_at_utc' => $now,
                'last_heartbeat_at_utc' => $now,
                'ended_at_utc' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $segRow = DB::table('orientation_watched_segments')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->lockForUpdate()
                ->first();

            if ($segRow === null) {
                DB::table('orientation_watched_segments')->insert([
                    'employee_id' => $employee->id,
                    'content_version' => $config['version'],
                    'segments_json' => '[]',
                    'last_position_seconds' => 0,
                    'verified_up_to_seconds' => 0,
                    'total_wall_seconds' => 0,
                    'muted_seconds' => 0,
                    'hidden_seconds' => 0,
                    'max_rate_used' => 1.00,
                    'sessions_count' => 1,
                    'last_seq' => 0,
                    'flags_json' => '[]',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $segments = [];
                $verifiedUpTo = 0;
                $totalWall = 0;
                $lastSeq = 0;
            } else {
                DB::table('orientation_watched_segments')->where('id', $segRow->id)->update([
                    'sessions_count' => (int) $segRow->sessions_count + 1,
                    'updated_at' => $now,
                ]);
                $segments = json_decode((string) $segRow->segments_json, true) ?: [];
                $verifiedUpTo = (int) $segRow->verified_up_to_seconds;
                $totalWall = (int) $segRow->total_wall_seconds;
                $lastSeq = (int) $segRow->last_seq;
            }

            $completion = DB::table('orientation_completion_records')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->first();
            $eval = $this->validator->evaluateCompletion($segments, $config['duration'], $totalWall, $vConfig);
            $resumeAt = max(0, $verifiedUpTo - (int) config('onboarding.orientation_resume_rewind_seconds', 5));

            return [
                'session_id' => $sessionId,
                'token' => $token,
                'content_version' => $config['version'],
                'duration_seconds' => $config['duration'],
                'allowed_from' => 0,
                'allowed_max_position' => $verifiedUpTo,
                'verified_up_to' => $verifiedUpTo,
                'resume_at' => $resumeAt,
                'next_seq' => $lastSeq + 1,
                'watched_segments' => $segments,
                'coverage_pct' => $completion ? (float) $completion->coverage_pct : $eval['coverage_pct'],
                'remaining_ranges' => $eval['remaining_ranges'],
                'completed' => $completion !== null,
                'completed_at_utc' => $completion?->completed_at_utc,
                'config' => $vConfig,
            ];
        }, 3);
    }

    /** @param array<string, mixed> $input */
    public function heartbeat(User $actor, array $input): array
    {
        if (array_key_exists('completed', $input)) {
            throw ValidationException::withMessages(['orientation' => 'Completion is server-determined and cannot be set by the client.']);
        }
        $allowedKeys = ['session_id', 'seq', 'media_position', 'playback_rate', 'state', 'visible', 'muted', 'captions_only', 'fullscreen', 'buffered_stall', 'client_mono', 'events'];
        if (array_diff(array_keys($input), $allowedKeys) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only valid playback heartbeat fields.']);
        }

        $data = Validator::make($input, [
            'session_id' => ['required', 'uuid'],
            'seq' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'media_position' => ['required', 'numeric', 'min:0'],
            'playback_rate' => ['required', 'numeric', 'min:0.1', 'max:32'],
            'state' => ['required', Rule::in(['playing', 'paused', 'buffering', 'ended'])],
            'visible' => ['required', 'boolean'],
            'muted' => ['sometimes', 'boolean'],
            'captions_only' => ['sometimes', 'boolean'],
            'fullscreen' => ['sometimes', 'boolean'],
            'buffered_stall' => ['sometimes', 'boolean'],
            'client_mono' => ['sometimes', 'numeric', 'min:0'],
            'events' => ['sometimes', 'array', 'max:25'],
        ])->validate();

        $config = $this->configuration();
        $vConfig = $this->validatorConfig($config);

        return DB::transaction(function () use ($actor, $data, $config, $vConfig): array {
            $employee = Employee::query()->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->onboarding->assertEditable($user, $employee);
            $this->assertSequenceReady($employee);

            $now = CarbonImmutable::now('UTC');
            $sessionId = strtolower((string) $data['session_id']);
            $session = DB::table('orientation_playback_sessions')
                ->where('id', $sessionId)
                ->where('employee_id', $employee->id)
                ->lockForUpdate()
                ->first();

            if ($session === null || $session->content_version !== $config['version']) {
                throw new ConflictHttpException('Playback session is invalid or belongs to another video version.');
            }

            $segRow = DB::table('orientation_watched_segments')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->lockForUpdate()
                ->first();

            if ($session->status === 'superseded') {
                $verified = $segRow ? (int) $segRow->verified_up_to_seconds : 0;

                return [
                    'ack' => false,
                    'action' => 'SUPERSEDED',
                    'superseded_by' => $session->superseded_by_session_id,
                    'verified_up_to' => $verified,
                    'allowed_max_position' => $verified,
                ];
            }

            $seq = (int) $data['seq'];
            $segments = $segRow ? (json_decode((string) $segRow->segments_json, true) ?: []) : [];
            $lastSeq = $segRow ? (int) $segRow->last_seq : 0;
            $verifiedUpTo = $segRow ? (int) $segRow->verified_up_to_seconds : 0;
            $totalWall = $segRow ? (int) $segRow->total_wall_seconds : 0;

            if ($seq <= $lastSeq) {
                $eval = $this->validator->evaluateCompletion($segments, $config['duration'], $totalWall, $vConfig);

                return [
                    'ack' => true,
                    'idempotent' => true,
                    'action' => 'CONTINUE',
                    'verified_up_to' => $verifiedUpTo,
                    'allowed_max_position' => $verifiedUpTo,
                    'watched_segments' => $segments,
                    'coverage_pct' => $eval['coverage_pct'],
                    'remaining_ranges' => $eval['remaining_ranges'],
                    'completed' => DB::table('orientation_completion_records')
                        ->where('employee_id', $employee->id)
                        ->where('content_version', $config['version'])
                        ->exists(),
                ];
            }

            $state = [
                'segments' => $segments,
                'last_position' => $segRow ? (int) $segRow->last_position_seconds : 0,
                'verified_up_to' => $verifiedUpTo,
                'last_heartbeat_at' => $session->last_heartbeat_at_utc
                    ? CarbonImmutable::parse($session->last_heartbeat_at_utc, 'UTC')
                    : CarbonImmutable::parse($session->started_at_utc, 'UTC'),
                'total_wall_seconds' => $totalWall,
                'muted_seconds' => $segRow ? (int) $segRow->muted_seconds : 0,
                'hidden_seconds' => $segRow ? (int) $segRow->hidden_seconds : 0,
                'max_rate_used' => $segRow ? (float) $segRow->max_rate_used : 1.0,
                'flags' => $segRow && $segRow->flags_json ? (json_decode((string) $segRow->flags_json, true) ?: []) : [],
            ];

            $result = $this->validator->processHeartbeat($state, $data, $now, $vConfig);

            DB::table('orientation_playback_sessions')->where('id', $sessionId)->update([
                'last_heartbeat_at_utc' => $now,
                'updated_at' => $now,
            ]);

            DB::table('orientation_watched_segments')->where('id', $segRow->id)->update([
                'segments_json' => json_encode($result['segments']),
                'last_position_seconds' => $result['last_position'],
                'verified_up_to_seconds' => $result['verified_up_to'],
                'total_wall_seconds' => $result['total_wall_seconds'],
                'muted_seconds' => $result['muted_seconds'],
                'hidden_seconds' => $result['hidden_seconds'],
                'max_rate_used' => $result['max_rate_used'],
                'last_seq' => $seq,
                'flags_json' => json_encode($result['flags']),
                'updated_at' => $now,
            ]);

            if (! empty($data['events']) && is_array($data['events'])) {
                foreach (array_slice($data['events'], 0, 10) as $evt) {
                    if (! is_array($evt)) {
                        continue;
                    }
                    DB::table('orientation_playback_events')->insert([
                        'session_id' => $sessionId,
                        'employee_id' => $employee->id,
                        'seq' => $seq,
                        'event_type' => mb_substr((string) ($evt['type'] ?? 'HEARTBEAT'), 0, 64),
                        'payload_json' => json_encode($evt),
                        'created_at' => $now,
                    ]);
                }
            }

            $eval = $this->validator->evaluateCompletion($result['segments'], $config['duration'], $result['total_wall_seconds'], $vConfig);
            $existingCompletion = DB::table('orientation_completion_records')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->first();

            $completedAt = $existingCompletion?->completed_at_utc;
            if ($existingCompletion === null && $eval['completed']) {
                $completedAt = $now;
                $sessionsCount = (int) ($segRow->sessions_count ?? 1);
                $evidenceHash = hash('sha256', implode('|', [
                    $employee->id,
                    $config['version'],
                    $now->toIso8601String(),
                    $eval['coverage_pct'],
                    $result['total_wall_seconds'],
                    $sessionsCount,
                ]));
                DB::table('orientation_completion_records')->insert([
                    'employee_id' => $employee->id,
                    'content_version' => $config['version'],
                    'completed_at_utc' => $now,
                    'coverage_pct' => $eval['coverage_pct'],
                    'total_wall_seconds' => $result['total_wall_seconds'],
                    'max_rate_used' => $result['max_rate_used'],
                    'sessions_count' => $sessionsCount,
                    'evidence_hash' => $evidenceHash,
                    'is_override' => false,
                    'override_by_user_id' => null,
                    'override_reason' => null,
                    'accessibility_accommodation' => false,
                    'created_at' => $now,
                ]);
            }

            // Keep legacy employee_orientation_video_progress in sync for onboarding gates
            $this->syncLegacyProgress(
                $employee->id,
                $config['version'],
                $config['duration'],
                $result['last_position'],
                $result['verified_up_to'],
                $sessionId,
                $seq,
                $now,
                $completedAt,
            );

            return [
                'ack' => true,
                'action' => $result['action'],
                'verified_up_to' => $result['verified_up_to'],
                'allowed_max_position' => $result['allowed_max_position'],
                'credited_seconds' => $result['credited_seconds'],
                'watched_segments' => $result['segments'],
                'coverage_pct' => $eval['coverage_pct'],
                'remaining_ranges' => $eval['remaining_ranges'],
                'wall_floor_met' => $eval['wall_floor_met'],
                'tail_covered' => $eval['tail_covered'],
                'flags' => $result['flags'],
                'completed' => $completedAt !== null,
                'completed_at_utc' => $completedAt,
            ];
        }, 3);
    }

    public function captionsVtt(User $actor, string $lang): string
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $lang = strtolower($lang) === 'hi' ? 'hi' : 'en';
        $config = $this->configuration();

        if (Schema::hasTable('onboarding_orientation_configs')) {
            $active = DB::table('onboarding_orientation_configs')
                ->where('version', $config['version'])
                ->first();
            if ($active && ! empty($active->captions_json)) {
                $decoded = json_decode((string) $active->captions_json, true);
                if (is_array($decoded) && is_string($decoded[$lang] ?? null) && trim($decoded[$lang]) !== '') {
                    return $decoded[$lang];
                }
            }
        }

        if ($lang === 'hi') {
            return "WEBVTT\n\n00:00:00.000 --> 00:00:08.000\nEmployment Express Verband LLP ओरिएंटेशन वीडियो में आपका स्वागत है।\n\n00:00:08.000 --> 00:00:18.000\nकृपया नीतियों, उपस्थिति, TCR और कार्यस्थल आचार संहिता को ध्यान से देखें।\n";
        }

        return "WEBVTT\n\n00:00:00.000 --> 00:00:08.000\nWelcome to the Employment Express Verband LLP mandatory orientation walkthrough.\n\n00:00:08.000 --> 00:00:18.000\nPlease review company policies, attendance, TCR compliance, and workplace standards.\n";
    }

    /** @param array<string, mixed> $input */
    public function grantOverride(User $actor, int $employeeId, array $input): array
    {
        $this->assertOrientationManager($actor);
        $data = Validator::make($input, [
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'accessibility_accommodation' => ['sometimes', 'boolean'],
        ])->validate();

        $config = $this->configuration();

        return DB::transaction(function () use ($actor, $employeeId, $data, $config): array {
            $employee = Employee::query()->findOrFail($employeeId);
            $now = CarbonImmutable::now('UTC');
            $existing = DB::table('orientation_completion_records')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                throw new ConflictHttpException('An orientation completion record already exists for this employee and video version.');
            }

            $segRow = DB::table('orientation_watched_segments')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->first();
            $segments = $segRow ? (json_decode((string) $segRow->segments_json, true) ?: []) : [];
            $coveragePct = $this->validator->evaluateCompletion($segments, $config['duration'], (int) ($segRow->total_wall_seconds ?? 0), $this->validatorConfig($config))['coverage_pct'];
            $evidenceHash = hash('sha256', "override|{$employee->id}|{$config['version']}|{$actor->id}|{$now->toIso8601String()}");

            DB::table('orientation_completion_records')->insert([
                'employee_id' => $employee->id,
                'content_version' => $config['version'],
                'completed_at_utc' => $now,
                'coverage_pct' => $coveragePct,
                'total_wall_seconds' => (int) ($segRow->total_wall_seconds ?? 0),
                'max_rate_used' => (float) ($segRow->max_rate_used ?? 1.0),
                'sessions_count' => (int) ($segRow->sessions_count ?? 0),
                'evidence_hash' => $evidenceHash,
                'is_override' => true,
                'override_by_user_id' => $actor->id,
                'override_reason' => trim((string) $data['reason']),
                'accessibility_accommodation' => (bool) ($data['accessibility_accommodation'] ?? false),
                'created_at' => $now,
            ]);

            $this->syncLegacyProgress(
                $employee->id,
                $config['version'],
                $config['duration'],
                $config['duration'],
                $config['duration'],
                (string) Str::uuid(),
                1,
                $now,
                $now,
            );

            $this->audit->record($actor, 'onboarding.orientation_override_granted', 'employee', $employee->id, null, [
                'content_version' => $config['version'],
                'reason' => trim((string) $data['reason']),
                'accessibility_accommodation' => (bool) ($data['accessibility_accommodation'] ?? false),
            ]);

            return [
                'employee_id' => $employee->id,
                'content_version' => $config['version'],
                'is_override' => true,
                'completed_at_utc' => $now->toIso8601String(),
                'evidence_hash' => $evidenceHash,
            ];
        }, 3);
    }

    public function complianceReport(User $actor): array
    {
        $this->assertOrientationManager($actor);
        $config = $this->configuration();
        $employees = Employee::query()
            ->with('user:id,name,email')
            ->whereNull('archived_at')
            ->orderBy('id')
            ->get(['id', 'user_id', 'employee_number']);
        $segmentsByEmp = DB::table('orientation_watched_segments')->where('content_version', $config['version'])->get()->keyBy('employee_id');
        $completionsByEmp = DB::table('orientation_completion_records')->where('content_version', $config['version'])->get()->keyBy('employee_id');

        return [
            'content_version' => $config['version'],
            'duration_seconds' => $config['duration'],
            'employees' => $employees->map(function (Employee $emp) use ($segmentsByEmp, $completionsByEmp, $config): array {
                $seg = $segmentsByEmp->get($emp->id);
                $comp = $completionsByEmp->get($emp->id);
                $segments = $seg ? (json_decode((string) $seg->segments_json, true) ?: []) : [];
                $eval = $this->validator->evaluateCompletion($segments, $config['duration'], (int) ($seg->total_wall_seconds ?? 0), $this->validatorConfig($config));
                $flags = $seg && $seg->flags_json ? (json_decode((string) $seg->flags_json, true) ?: []) : [];

                return [
                    'employee_id' => $emp->id,
                    'employee_number' => $emp->employee_number,
                    'full_name' => $emp->user?->name,
                    'official_email' => $emp->user?->email,
                    'status' => $comp ? 'COMPLETED' : ($seg ? 'IN_PROGRESS' : 'NOT_STARTED'),
                    'coverage_pct' => $comp ? (float) $comp->coverage_pct : $eval['coverage_pct'],
                    'sessions_count' => (int) ($seg->sessions_count ?? 0),
                    'total_wall_seconds' => (int) ($seg->total_wall_seconds ?? 0),
                    'flags' => $flags,
                    'is_override' => (bool) ($comp->is_override ?? false),
                    'completed_at_utc' => $comp?->completed_at_utc,
                    'last_watched_at_utc' => $seg?->updated_at,
                ];
            })->all(),
        ];
    }

    public function pruneOldEvents(?int $retentionDays = null): int
    {
        $days = max(1, $retentionDays ?? (int) config('onboarding.orientation_playback_events_retention_days', 90));
        $cutoff = CarbonImmutable::now('UTC')->subDays($days);

        return DB::table('orientation_playback_events')->where('created_at', '<', $cutoff)->delete();
    }

    /** @param array<string, mixed> $config
     *  @return array<string, mixed> */
    private function validatorConfig(array $config): array
    {
        return [
            'duration_seconds' => $config['duration'],
            'min_playback_rate' => (float) config('onboarding.orientation_min_playback_rate', 0.75),
            'max_playback_rate' => $config['max_rate'],
            'completion_coverage_pct' => (float) config('onboarding.orientation_completion_coverage_pct', 98.0),
            'end_tail_seconds' => (int) config('onboarding.orientation_end_tail_seconds', 30),
            'heartbeat_gap_seconds' => (int) config('onboarding.orientation_max_heartbeat_seconds', 30),
            'hidden_pause_seconds' => (int) config('onboarding.orientation_hidden_pause_seconds', 10),
            'muted_credit_limit_seconds' => (int) config('onboarding.orientation_muted_credit_limit_seconds', 60),
            'tolerance' => 1.15,
            'slack_seconds' => 2,
        ];
    }

    private function syncLegacyProgress(
        int $employeeId,
        string $version,
        int $duration,
        int $lastPosition,
        int $verifiedUpTo,
        string $sessionId,
        int $seq,
        CarbonImmutable $now,
        mixed $completedAt,
    ): void {
        $existing = DB::table('employee_orientation_video_progress')
            ->where('employee_id', $employeeId)
            ->where('content_version', $version)
            ->first();

        $payload = [
            'duration_seconds' => $duration,
            'last_position_seconds' => $lastPosition,
            'watched_seconds' => $verifiedUpTo,
            'playback_session_id' => $sessionId,
            'last_event_id' => (string) Str::uuid(),
            'last_event_sequence' => max(1, $seq),
            'tracking_state' => 'server_tracked',
            'last_watched_at_utc' => $now,
            'completed_at_utc' => $completedAt,
            'updated_at' => $now,
        ];

        if ($existing === null) {
            DB::table('employee_orientation_video_progress')->insert($payload + [
                'employee_id' => $employeeId,
                'content_version' => $version,
                'created_at' => $now,
            ]);
        } else {
            DB::table('employee_orientation_video_progress')->where('id', $existing->id)->update($payload);
        }
    }
}
