<?php

namespace App\Services\Employees;

use App\Support\RequestMemo;

use App\Jobs\PublishWorkflowNotification;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employees\NotificationPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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
        private readonly OrientationVoiceProviderFactory $voiceFactory = new OrientationVoiceProviderFactory(),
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
                'completed_at_utc' => null, 'acknowledged_at_utc' => null, 'content_url' => null,
                'greeting' => $this->greetingPayload($actor, $employee),
            ];
        }
        $config = $this->configuration();
        $progress = DB::table('employee_orientation_video_progress')->where('employee_id', $employee->id)
            ->where('content_version', $config['version'])->first();
        $segRow = RequestMemo::hasTable('orientation_watched_segments')
            ? DB::table('orientation_watched_segments')->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])->first()
            : null;
        $completionRow = RequestMemo::hasTable('orientation_completion_records')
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
            'acknowledged_at_utc' => $completionRow?->acknowledged_at_utc ?? null,
            'greeting' => $this->greetingPayload($actor, $employee),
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

    // ------------------------------------------------------------------
    // Orientation greeting (name audio) + acknowledgement.
    //
    // The greeting is spoken in the SAME AI voice/dubbing tool that produced
    // the orientation video — never generic TTS. The name is fetched
    // automatically from the signed-in candidate's own employee/user profile;
    // nobody types names anywhere.
    //
    // Resolver order in greetingAudioUrl() (the ONE seam — a future voice
    // provider plugs in via OrientationVoiceProviderFactory):
    //   (1) cached clip for this employee (an uploaded override wins over a
    //       generated clip), (2) normalized-name match across
    //       candidate_name / candidate_names_json, (3) generate on demand
    //       through the configured AI voice provider and cache the clip
    //       server-side (private disk + orientation_greeting_audios row),
    //       (4) null — the page shows the name card only (audio_missing).
    // Generation runs synchronously inside show() ONLY when the candidate
    // opens the page and no clip exists; the first play per name costs one
    // provider round-trip, every later play is instant from cache.
    // Generation failure never breaks the orientation page: it is logged and
    // the resolver returns null.
    // ------------------------------------------------------------------

    /**
     * Greeting identity is fixed in exactly one place: first name +
     * designation (role) fetched from the employee profile, spoken in the
     * presenter's voice. Identity hash includes both, so a name or
     * designation change regenerates instead of serving a stale clip.
     * Uploaded HR override for the employee still wins (HR re-uploads
     * after a role change if the spoken designation must change).
     *
     * @return array{full_name:string,first_name:string,designation:?string,text:string,identity:string}|null
     */
    private function greetingIdentity(Employee $employee, ?User $actor = null): ?array
    {
        $employee->loadMissing(['user', 'designation']);
        $full = preg_replace('/\s+/u', ' ', trim((string) ($employee->user?->name ?? $actor?->name ?? ''))) ?? '';
        if ($full === '') {
            return null;
        }
        $first = explode(' ', $full)[0];
        $designation = preg_replace('/\s+/u', ' ', trim((string) ($employee->designation?->name ?? ''))) ?? '';
        $designation = $designation === '' ? null : $designation;
        $text = $designation !== null ? "Welcome {$first}, {$designation}." : "Welcome {$first}.";

        return [
            'full_name' => $full,
            'first_name' => $first,
            'designation' => $designation,
            'text' => $text,
            'identity' => hash('sha256', $this->normalizeCandidateName($first).'|'.$this->normalizeCandidateName($designation ?? '').'|greeting-v2'),
        ];
    }

    private function greetingColumnsExist(): bool
    {
        return Schema::hasColumn('orientation_greeting_audios', 'greeting_identity');
    }

    /** @return array{candidate_name: string, first_name: ?string, designation: ?string, greeting_text: ?string, audio_url: string|null, audio_missing: bool, voice_configured: bool} */
    private function greetingPayload(User $actor, Employee $employee): array
    {
        $identity = $this->greetingIdentity($employee, $actor);
        $audioUrl = $this->greetingAudioUrl($actor, $employee);

        return [
            'candidate_name' => $identity['full_name'] ?? ($actor->name ?? ''),
            'first_name' => $identity['first_name'] ?? null,
            'designation' => $identity['designation'] ?? null,
            'greeting_text' => $identity['text'] ?? null,
            'audio_url' => $audioUrl,
            'audio_missing' => $audioUrl === null,
            'voice_configured' => (bool) $this->voiceSettings()['configured'],
        ];
    }

    public function greetingAudioUrl(User $actor, ?Employee $employee = null): ?string
    {
        $employee ??= Employee::query()->where('user_id', $actor->id)->first();
        if ($employee === null) {
            return null;
        }
        $identity = $this->greetingIdentity($employee, $actor);
        if ($identity === null) {
            return null;
        }

        if ($this->resolveCachedGreetingRow($employee, $identity) !== null) {
            return route('api.v1.onboarding.orientation.greeting-audio');
        }

        $settings = $this->voiceSettings();
        if (! $settings['configured']) {
            return null;
        }

        try {
            $generated = $this->generateAndCacheGreeting($employee, $identity, $settings);
        } catch (\Throwable $exception) {
            // Never break the orientation page for a voice failure.
            Log::warning('Orientation greeting generation failed; showing the name card only.', [
                'employee_id' => $employee->id,
                'provider' => $settings['provider'],
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        return $generated !== null ? route('api.v1.onboarding.orientation.greeting-audio') : null;
    }

    /**
     * Cached-clip lookup: (1) exact employee_id match, (2) normalized-name
     * match against candidate_name / candidate_names_json. An uploaded
     * override always wins over a generated clip at the same step.
     */
    private function resolveCachedGreetingRow(Employee $employee, array $identity): ?object
    {
        if (! RequestMemo::hasTable('orientation_greeting_audios')) {
            return null;
        }
        $rows = DB::table('orientation_greeting_audios')->orderByDesc('id')->get();
        $hasIdentity = $this->greetingColumnsExist();
        $best = null;
        $bestScore = -1;
        foreach ($rows as $row) {
            $own = $row->employee_id !== null && (int) $row->employee_id === (int) $employee->id;
            $rowIdentity = $hasIdentity ? ($row->greeting_identity ?? null) : null;
            $score = 0;
            if ($own && $row->source === 'upload') {
                $score = 100; // HR override wins; HR re-uploads after role change
            } elseif ($rowIdentity !== null && hash_equals((string) $rowIdentity, $identity['identity'])) {
                $score = $own ? 90 : 80; // same first name + designation = same spoken text, safe to share
            } elseif ($rowIdentity === null && $identity['designation'] === null
                && $this->normalizeCandidateName((string) $row->candidate_name) === $this->normalizeCandidateName($identity['full_name'])) {
                $score = 40; // legacy name-only clip, only when no designation to speak
            }
            if ($score > $bestScore) {
                $best = $row;
                $bestScore = $score;
            }
        }

        return $bestScore > 0 ? $best : null;
    }

    /**
     * @param  array{provider?: string|null, voice_id?: string|null, model?: string|null, api_key?: string|null, configured?: bool}  $settings
     */
    private function generateAndCacheGreeting(Employee $employee, array $identity, array $settings): ?object
    {
        $provider = $this->voiceFactory->make($settings);
        $audio = $provider->generateSpeech($identity['text'], $settings);
        if (! is_string($audio) || strlen($audio) < 16 || ! $this->looksLikeMp3($audio)) {
            Log::warning('Orientation voice provider returned invalid audio; not caching.', [
                'employee_id' => $employee->id,
                'provider' => $settings['provider'],
            ]);

            return null;
        }

        $disk = Storage::disk('private');
        $key = 'orientation/greetings/'.str_replace('-', '', (string) Str::uuid()).'.mp3';
        if ($disk->put($key, $audio, ['visibility' => 'private']) === false) {
            throw new ServiceUnavailableHttpException(null, 'Greeting audio storage is unavailable.');
        }
        $sha256 = hash('sha256', $audio);

        try {
            $row = DB::transaction(function () use ($employee, $identity, $key, $sha256): object {
                // Re-check: another request may have cached a clip for this
                // name while generation was in flight.
                $existing = $this->resolveCachedGreetingRow($employee, $identity);
                if ($existing !== null) {
                    return (object) ['storage_key' => $existing->storage_key, 'id' => $existing->id];
                }
                $now = CarbonImmutable::now('UTC');
                $insert = [
                    'employee_id' => $employee->id,
                    'candidate_name' => $identity['full_name'],
                    'candidate_names_json' => null,
                    'source' => 'generated',
                    'storage_key' => $key,
                    'sha256' => $sha256,
                    'mime' => 'audio/mpeg',
                    'uploaded_by_user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($this->greetingColumnsExist()) {
                    $insert['designation_name'] = $identity['designation'];
                    $insert['greeting_text'] = $identity['text'];
                    $insert['greeting_identity'] = $identity['identity'];
                }
                $id = DB::table('orientation_greeting_audios')->insertGetId($insert);

                return (object) ['storage_key' => $key, 'id' => $id];
            }, 3);
        } catch (\Throwable $exception) {
            try {
                $disk->delete($key);
            } catch (\Throwable) {
            }
            throw $exception;
        }

        if ($row->storage_key !== $key) {
            // Lost the race: keep the existing clip, drop the orphan file.
            try {
                $disk->delete($key);
            } catch (\Throwable) {
            }
        }

        return $row;
    }

    private function normalizeCandidateName(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name));

        return mb_strtolower($collapsed ?? trim($name));
    }

    private function looksLikeMp3(string $bytes): bool
    {
        return strlen($bytes) >= 3
            && (str_starts_with($bytes, 'ID3')
                || (strlen($bytes) >= 2 && $bytes[0] === "\xFF" && $bytes[1] === "\xFB"));
    }

    /**
     * Stored voice configuration (system_settings `orientation.voice.*`,
     * PolicySettings pattern: JSON `{"value": <scalar>}`).
     * The API key resolves from env `ORIENTATION_VOICE_API_KEY` first; the
     * stored setting is a rehearsal/demo fallback only — production should
     * move the key to env. The key is never returned in any response and
     * never written to any log or audit row.
     *
     * @return array{provider: string|null, voice_id: string|null, model: string|null, api_key: string|null, configured: bool}
     */
    public function voiceSettings(): array
    {
        $provider = $this->storedVoiceValue('provider');
        $voiceId = $this->storedVoiceValue('voice_id');
        $model = $this->storedVoiceValue('model');
        $apiKey = $this->voiceApiKey();
        // Generation is possible only with the implemented ElevenLabs provider.
        $configured = $provider === 'elevenlabs' && $voiceId !== null && $apiKey !== null;

        return ['provider' => $provider, 'voice_id' => $voiceId, 'model' => $model, 'api_key' => $apiKey, 'configured' => $configured];
    }

    /** @return array{configured: bool, provider: string|null, voice_id: string|null, model: string|null} */
    public function voicePublicConfig(): array
    {
        $settings = $this->voiceSettings();

        return [
            'configured' => (bool) $settings['configured'],
            'provider' => $settings['provider'],
            'voice_id' => $settings['voice_id'],
            'model' => $settings['model'],
        ];
    }

    private function voiceApiKey(): ?string
    {
        $env = env('ORIENTATION_VOICE_API_KEY');
        if (is_string($env) && trim($env) !== '') {
            return trim($env);
        }

        return $this->storedVoiceValue('api_key');
    }

    private function storedVoiceValue(string $suffix): ?string
    {
        if (! RequestMemo::hasTable('system_settings')) {
            return null;
        }
        $raw = DB::table('system_settings')->where('setting_key', 'orientation.voice.'.$suffix)->value('setting_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded) || ! is_string($decoded['value'] ?? null) || trim((string) $decoded['value']) === '') {
            return null;
        }

        return trim((string) $decoded['value']);
    }

    private function storeVoiceValue(string $suffix, ?string $value, User $actor, CarbonImmutable $now): void
    {
        if (! RequestMemo::hasTable('system_settings')) {
            throw new ServiceUnavailableHttpException(null, 'Voice configuration storage is unavailable.');
        }
        $key = 'orientation.voice.'.$suffix;
        $row = DB::table('system_settings')->where('setting_key', $key)->lockForUpdate()->first();
        if ($value === null) {
            if ($row !== null) {
                DB::table('system_settings')->where('id', $row->id)->delete();
            }

            return;
        }
        $values = ['category' => 'orientation', 'setting_value' => json_encode(['value' => $value], JSON_THROW_ON_ERROR),
            'external_secret_reference' => null, 'description' => 'Orientation greeting voice: '.$suffix,
            'updated_by_user_id' => $actor->getKey(), 'updated_at' => $now];
        if ($row === null) {
            DB::table('system_settings')->insert($values + ['setting_key' => $key, 'created_at' => $now]);
        } else {
            DB::table('system_settings')->where('id', $row->id)->update($values);
        }
    }

    /** @param array<string, mixed> $input */
    public function updateVoiceConfig(User $actor, array $input): array
    {
        $this->assertOrientationManager($actor);
        $data = Validator::make($input, [
            'provider' => ['required', 'string', Rule::in(['elevenlabs', 'azure', 'manual'])],
            'voice_id' => ['required_unless:provider,manual', 'nullable', 'string', 'max:190'],
            'model' => ['sometimes', 'nullable', 'string', 'max:190'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();

        // When the key lives in env it always wins and a key sent here is
        // ignored (never stored) — production should keep the key in env.
        $envKeySet = is_string(env('ORIENTATION_VOICE_API_KEY')) && trim((string) env('ORIENTATION_VOICE_API_KEY')) !== '';

        return DB::transaction(function () use ($actor, $data, $envKeySet): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertOrientationManager($user);
            $now = CarbonImmutable::now('UTC');
            $this->storeVoiceValue('provider', (string) $data['provider'], $user, $now);
            if (array_key_exists('voice_id', $data) && $data['voice_id'] !== null) {
                $this->storeVoiceValue('voice_id', trim((string) $data['voice_id']), $user, $now);
            }
            if (array_key_exists('model', $data)) {
                $this->storeVoiceValue('model', $data['model'] === null ? null : trim((string) $data['model']), $user, $now);
            }
            $apiKeyStored = false;
            if (! $envKeySet && array_key_exists('api_key', $data) && is_string($data['api_key']) && trim($data['api_key']) !== '') {
                $this->storeVoiceValue('api_key', trim($data['api_key']), $user, $now);
                $apiKeyStored = true;
            }
            // Audit records only that a key was supplied / is env-managed —
            // never the key value itself.
            $this->audit->record($user, 'onboarding.orientation_voice_configured', 'system_setting', null, null, [
                'provider' => (string) $data['provider'],
                'voice_id' => $data['voice_id'] ?? null,
                'model' => $data['model'] ?? null,
                'api_key_source' => $envKeySet ? 'env' : ($apiKeyStored ? 'stored' : 'unchanged'),
            ]);

            return $this->voicePublicConfig();
        }, 3);
    }

    /**
     * Manual override only: HR/Admin uploads a name clip recorded in the
     * presenter's own voice for one candidate (optionally covering a batch
     * of names via `candidate_names`). The normal flow is automatic
     * generation — this endpoint never is. candidate_name is always taken
     * from the employee profile, never from the request.
     *
     * @param  mixed  $candidateNames  comma-separated string or JSON array of extra names this clip covers
     */
    public function uploadGreetingAudio(User $actor, int $employeeId, ?UploadedFile $file, mixed $candidateNames = null): array
    {
        $this->assertOrientationManager($actor);
        $employee = Employee::query()->findOrFail($employeeId);
        $identity = $this->greetingIdentity($employee);
        $candidateName = $identity['full_name'] ?? '';
        if (trim($candidateName) === '') {
            throw ValidationException::withMessages(['employee' => 'The employee has no profile name to greet.']);
        }
        if ($file === null || ! $file->isValid()) {
            throw ValidationException::withMessages(['audio' => 'Upload a valid MP3 or WAV greeting audio file.']);
        }
        Validator::make(['audio' => $file], ['audio' => ['required', 'file', 'max:2048']])->validate();
        $ext = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (! in_array($ext, ['mp3', 'wav'], true)) {
            throw ValidationException::withMessages(['audio' => 'Greeting audio must be an MP3 or WAV file.']);
        }
        $tmpPath = $file->getRealPath();
        if ($tmpPath === false || ! $this->hasExpectedAudioHeader($tmpPath, $ext)) {
            throw ValidationException::withMessages(['audio' => 'Upload a genuine MP3 or WAV audio file.']);
        }
        $names = $this->parseCandidateNames($candidateNames);
        $mime = $ext === 'wav' ? 'audio/wav' : 'audio/mpeg';

        $disk = Storage::disk('private');
        $key = 'orientation/greetings/'.str_replace('-', '', (string) Str::uuid()).'.'.$ext;
        $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
        if (! $stored) {
            throw new ServiceUnavailableHttpException(null, 'Greeting audio storage is unavailable.');
        }
        $path = $disk->path($key);
        $sha256 = hash_file('sha256', $path);
        if (! is_string($sha256) || strlen($sha256) !== 64) {
            $disk->delete($key);
            throw new ServiceUnavailableHttpException(null, 'Greeting audio checksum failed.');
        }

        try {
            return DB::transaction(function () use ($actor, $employee, $candidateName, $identity, $names, $mime, $key, $sha256, $disk): array {
                $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $this->assertOrientationManager($user);
                $now = CarbonImmutable::now('UTC');
                // Re-upload replaces the previous row for this employee/name
                // (including a previously generated clip for the same name).
                $oldKeys = [];
                foreach (DB::table('orientation_greeting_audios')->get() as $row) {
                    // Only this employee's rows: never delete a same-name colleague's clip.
                    $matchesEmployee = $row->employee_id !== null && (int) $row->employee_id === (int) $employee->id;
                    if ($matchesEmployee) {
                        $oldKeys[] = $row->storage_key;
                        DB::table('orientation_greeting_audios')->where('id', $row->id)->delete();
                    }
                }
                $insert = [
                    'employee_id' => $employee->id,
                    'candidate_name' => $candidateName,
                    'candidate_names_json' => $names === [] ? null : json_encode($names),
                    'source' => 'upload',
                    'storage_key' => $key,
                    'sha256' => $sha256,
                    'mime' => $mime,
                    'uploaded_by_user_id' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($this->greetingColumnsExist() && $identity !== null) {
                    $insert['designation_name'] = $identity['designation'];
                    $insert['greeting_text'] = $identity['text'];
                    $insert['greeting_identity'] = $identity['identity'];
                }
                DB::table('orientation_greeting_audios')->insert($insert);
                $this->audit->record($user, 'onboarding.orientation_greeting_uploaded', 'employee', (int) $employee->id, null, [
                    'candidate_name' => $candidateName, 'names_count' => count($names), 'mime' => $mime,
                ]);
                DB::afterCommit(function () use ($disk, $oldKeys): void {
                    foreach ($oldKeys as $oldKey) {
                        try {
                            $disk->delete($oldKey);
                        } catch (\Throwable) {
                        }
                    }
                });

                return [
                    'employee_id' => (int) $employee->id,
                    'candidate_name' => $candidateName,
                    'audio_url' => route('api.v1.onboarding.orientation.greeting-audio'),
                    'uploaded_at_utc' => $now->toIso8601String(),
                ];
            }, 3);
        } catch (\Throwable $exception) {
            try {
                $disk->delete($key);
            } catch (\Throwable) {
            }
            throw $exception;
        }
    }

    /** @return array<int, string> */
    private function parseCandidateNames(mixed $input): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (is_array($input)) {
            $raw = $input;
        } elseif (is_string($input)) {
            $trimmed = trim($input);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                $raw = is_array($decoded) ? $decoded : [$trimmed];
            } else {
                $raw = explode(',', $trimmed);
            }
        } else {
            return [];
        }
        $names = [];
        foreach ($raw as $name) {
            if (! is_string($name)) {
                continue;
            }
            $name = trim($name);
            if ($name !== '' && mb_strlen($name) <= 190) {
                $names[] = $name;
            }
        }

        return array_values(array_unique(array_slice($names, 0, 50)));
    }

    private function namesJsonContains(string $json, string $normalizedName): bool
    {
        $names = json_decode($json, true);
        if (! is_array($names)) {
            return false;
        }
        foreach ($names as $name) {
            if (is_string($name) && $this->normalizeCandidateName($name) === $normalizedName) {
                return true;
            }
        }

        return false;
    }

    private function hasExpectedAudioHeader(string $path, string $ext): bool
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
        if (! is_string($header)) {
            return false;
        }
        if ($ext === 'wav') {
            return strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WAVE';
        }

        return strlen($header) >= 3 && (str_starts_with($header, 'ID3')
            || (strlen($header) >= 2 && $header[0] === "\xFF" && $header[1] === "\xFB"));
    }

    /**
     * Greeting audio for streaming. Cached clips only — generation happens
     * in show() (greetingAudioUrl), never here. Same Gate/sequence checks
     * as content().
     *
     * @return array{path: string, mime: string}
     */
    public function greetingAudioContent(User $actor): array
    {
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        $identity = $this->greetingIdentity($employee, $actor);
        $row = $identity === null ? null : $this->resolveCachedGreetingRow($employee, $identity);
        if ($row === null) {
            throw new NotFoundHttpException('No greeting audio is available for this candidate.');
        }
        $disk = Storage::disk('private');
        if (! $disk->exists($row->storage_key)) {
            throw new NotFoundHttpException('No greeting audio is available for this candidate.');
        }
        $path = $disk->path($row->storage_key);
        if (! is_string($row->sha256) || ! hash_equals($row->sha256, hash_file('sha256', $path))) {
            throw new ServiceUnavailableHttpException(null, 'Greeting audio integrity verification failed.');
        }

        return ['path' => $path, 'mime' => $row->mime];
    }

    /**
     * Acknowledgement. The gate is the existing server-determined completion
     * record for the employee + current content version: completion requires
     * coverage >= the configured threshold (default 98.0%, config
     * onboarding.orientation_completion_coverage_pct) AND the end tail
     * covered (last N seconds, default 30) AND the wall-clock floor met
     * (total wall seconds >= floor(duration / max_playback_rate * 0.95)).
     * That is stricter than "95% + ended" and is NOT lowered here.
     * Idempotent: a second call returns 200 with the same timestamp and
     * sends no duplicate notification.
     *
     * @param array<string, mixed> $input
     */
    public function acknowledge(User $actor, array $input): array
    {
        if (array_diff(array_keys($input), ['confirmed']) !== []) {
            throw ValidationException::withMessages(['orientation' => 'Provide only the acknowledgement confirmation.']);
        }
        if (array_key_exists('confirmed', $input) && $input['confirmed'] !== true) {
            throw ValidationException::withMessages(['confirmed' => 'Acknowledgement must be confirmed.']);
        }
        $employee = Employee::query()->where('user_id', $actor->id)->firstOrFail();
        Gate::forUser($actor)->authorize('viewProfile', $employee);
        $this->assertSequenceReady($employee);
        $config = $this->configuration();

        $result = DB::transaction(function () use ($actor, $employee, $config): array {
            $user = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $record = DB::table('orientation_completion_records')
                ->where('employee_id', $employee->id)
                ->where('content_version', $config['version'])
                ->lockForUpdate()
                ->first();
            if ($record === null) {
                throw ValidationException::withMessages(['orientation' => 'Complete the orientation video before acknowledging it.']);
            }
            if ($record->acknowledged_at_utc !== null) {
                return [
                    // Second-precision ISO string: identical to the first
                    // call's value (the DB stores timestamps at second
                    // precision, so microseconds would make the two differ).
                    'acknowledged_at_utc' => CarbonImmutable::parse((string) $record->acknowledged_at_utc, 'UTC')->toIso8601String(),
                    'notified' => false,
                    'already_acknowledged' => true,
                ];
            }

            // Second precision, so the stored value round-trips exactly.
            $now = CarbonImmutable::parse(CarbonImmutable::now('UTC')->toDateTimeString(), 'UTC');
            DB::table('orientation_completion_records')->where('id', $record->id)->update([
                'acknowledged_at_utc' => $now,
                'acknowledged_by_user_id' => $user->id,
            ]);
            $this->audit->record($user, 'onboarding.orientation_acknowledged', 'employee', (int) $employee->id, null, [
                'content_version' => $config['version'],
            ]);

            $candidateName = $employee->user?->name ?? $user->name;
            // Resolve recipients BEFORE building the return array: the
            // afterCommit dispatch runs after this closure returns, so a
            // flag set inside that callback would always read false here.
            $hrIds = app(NotificationPublisher::class)->hrRecipients('employees.onboarding.review');
            $notified = $hrIds !== [];
            if ($hrIds === []) {
                Log::warning('Orientation acknowledgement had no HR recipient to notify.', [
                    'event_key' => 'onboarding.orientation_acknowledged',
                    'employee_id' => $employee->id,
                ]);
            }
            DB::afterCommit(function () use ($employee, $record, $config, $candidateName, $hrIds): void {
                try {
                    foreach ($hrIds as $hrId) {
                        PublishWorkflowNotification::dispatch(
                            $hrId,
                            'onboarding.orientation_acknowledged',
                            'orientation',
                            'orientation_completion_record',
                            (int) $record->id,
                            'Orientation acknowledged',
                            $candidateName.' acknowledged the orientation video ('.$config['version'].').',
                            'orientation-ack-'.$employee->id.'-'.$config['version'],
                            'employees.onboarding.review',
                        );
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Orientation acknowledgement notification could not be queued after commit.', [
                        'event_key' => 'onboarding.orientation_acknowledged',
                        'reference_id' => (int) $record->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            });

            return [
                'acknowledged_at_utc' => $now->toIso8601String(),
                'notified' => $notified,
                'already_acknowledged' => false,
            ];
        }, 3);

        // Master Drive copy of the acknowledgement record (Admin-only,
        // append-only, queued, idempotent). No-op while disabled.
        app(\App\Services\Drive\EmployeeDriveSyncService::class)
            ->queueOrientationAcknowledgement($employee, $actor);

        return $result;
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
        $configs = RequestMemo::hasTable('onboarding_orientation_configs')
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
            'voice' => $this->voicePublicConfig(),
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
        if (RequestMemo::hasTable('onboarding_orientation_configs')) {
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
                $completionId = DB::table('orientation_completion_records')->insertGetId([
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
                $notifier = app(WorkflowEventNotifier::class);
                $notifier->notifyEmployee((int) $employee->id, 'onboarding.orientation_completed', 'orientation',
                    'orientation_completion_record', (int) $completionId, 'Orientation video completed',
                    'You completed the orientation video ('.$config['version'].'). Please acknowledge it to finish this step.',
                    'orientation-completed-'.$employee->id.'-'.$config['version']);
                $notifier->notifyHr('employees.onboarding.review', 'onboarding.orientation_completed', 'orientation',
                    'orientation_completion_record', (int) $completionId, 'Orientation video completed',
                    $notifier->employeeName((int) $employee->id).' completed the orientation video ('.$config['version'].').',
                    'orientation-completed-'.$employee->id.'-'.$config['version'], (int) $actor->id);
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

        if (RequestMemo::hasTable('onboarding_orientation_configs')) {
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

            $completionId = DB::table('orientation_completion_records')->insertGetId([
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
            app(WorkflowEventNotifier::class)->notifyEmployee((int) $employee->id, 'onboarding.orientation_completed', 'orientation',
                'orientation_completion_record', (int) $completionId, 'Orientation completion recorded',
                'Your orientation completion ('.$config['version'].') was recorded by HR. Please acknowledge it to finish this step.',
                'orientation-completed-'.$employee->id.'-'.$config['version']);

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
