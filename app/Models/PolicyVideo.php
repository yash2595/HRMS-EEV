<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chapter of the E2V HR policy video series (Yash, 2026-12-17):
 * a 2–3 minute video per HR policy chapter, listed on the employee
 * dashboard Policy Videos page so an employee can review one chapter
 * without watching the full orientation film. The video itself is
 * hosted outside the database (YouTube unlisted or a hosted MP4);
 * only its link lives here, set by Admin/HR. `video_url` stays null
 * ("coming soon") until that chapter's film is published.
 */
#[Fillable([
    'slug',
    'episode_code',
    'title',
    'description',
    'sort_order',
    'video_url',
    'source_type',
    'storage_disk',
    'storage_key',
    'original_filename',
    'mime',
    'size_bytes',
    'sha256',
    'version',
    'uploaded_at',
    'duration_seconds',
    'is_active',
    'updated_by_user_id',
])]
class PolicyVideo extends Model
{
    /**
     * The fixed series bible: Trailer + Episodes 1–13. Seeded
     * idempotently by the migration and PolicyVideoSeeder; existing
     * rows (including Admin/HR-set links) are never overwritten.
     *
     * @var list<array{slug: string, episode_code: string, title: string, description: string}>
     */
    public const CHAPTERS = [
        ['slug' => 'trailer', 'episode_code' => 'Trailer', 'title' => 'E2V Policy Series Trailer', 'description' => 'A short introduction to the E2V HR policy video series and how to use it.'],
        ['slug' => 'welcome', 'episode_code' => 'E1', 'title' => 'Welcome to E2V', 'description' => 'Welcome, company introduction and what to expect in your first days at E2V.'],
        ['slug' => 'working-day', 'episode_code' => 'E2', 'title' => 'Your Working Day', 'description' => 'Office hours, clock-in and clock-out, breaks and how your working day is recorded.'],
        ['slug' => 'daily-workflow', 'episode_code' => 'E3', 'title' => 'Daily Workflow', 'description' => 'Tasks, daily work reporting (TCR), updates and how work moves through your team.'],
        ['slug' => 'leave', 'episode_code' => 'E4', 'title' => 'Leave', 'description' => 'Leave types, balances, how to apply, approvals and planning your time off.'],
        ['slug' => 'conduct', 'episode_code' => 'E5', 'title' => 'Conduct at Work', 'description' => 'Professional conduct, respect, attendance discipline and workplace behaviour.'],
        ['slug' => 'confidentiality-data-ai', 'episode_code' => 'E6', 'title' => 'Confidentiality, Data & AI', 'description' => 'Protecting company and client data, confidentiality duties and responsible AI use.'],
        ['slug' => 'ip-clients', 'episode_code' => 'E7', 'title' => 'Intellectual Property & Clients', 'description' => 'Ownership of work created at E2V and how we represent the company to clients.'],
        ['slug' => 'performance', 'episode_code' => 'E8', 'title' => 'Performance', 'description' => 'Goals, reviews, feedback and how performance is measured and supported.'],
        ['slug' => 'conflict-remote', 'episode_code' => 'E9', 'title' => 'Conflict & Remote Work', 'description' => 'Resolving disagreements respectfully and the rules for work from home / remote work.'],
        ['slug' => 'pay', 'episode_code' => 'E10', 'title' => 'Pay', 'description' => 'Salary structure, pay cycle, deductions and where to check your pay details.'],
        ['slug' => 'leaving', 'episode_code' => 'E11', 'title' => 'Leaving E2V', 'description' => 'Notice period, handover, exit process and final settlement.'],
        ['slug' => 'speak-up', 'episode_code' => 'E12', 'title' => 'Speak Up', 'description' => 'How to raise concerns, grievances and suggestions safely, without fear.'],
        ['slug' => 'who-does-what', 'episode_code' => 'E13', 'title' => 'Who Does What', 'description' => 'Roles and responsibilities across Admin, Manager, Team Leader, HR and Employee.'],
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'duration_seconds' => 'integer',
            'size_bytes' => 'integer',
            'version' => 'integer',
            'uploaded_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function progress(): HasMany
    {
        return $this->hasMany(PolicyVideoProgress::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * Insert any missing chapter rows. Idempotent and append-only:
     * rows that already exist keep their title/link exactly as set.
     */
    public static function ensureDefaults(): void
    {
        foreach (self::CHAPTERS as $index => $chapter) {
            self::query()->firstOrCreate(
                ['slug' => $chapter['slug']],
                [
                    'episode_code' => $chapter['episode_code'],
                    'title' => $chapter['title'],
                    'description' => $chapter['description'],
                    'sort_order' => $index,
                    'video_url' => null,
                    'duration_seconds' => null,
                    'is_active' => true,
                ],
            );
        }
    }

    /** True when the current chapter video is an Admin/HR upload. */
    public function isUpload(): bool
    {
        return $this->source_type === 'upload'
            && is_string($this->storage_key) && $this->storage_key !== '';
    }

    /** 'upload' | 'youtube' | 'mp4' | null (coming soon). */
    public function videoKind(): ?string
    {
        return $this->isUpload() ? 'upload' : self::kindForUrl($this->video_url);
    }

    public static function kindForUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        if (self::youtubeVideoId($url) !== null) {
            return 'youtube';
        }
        $path = (string) parse_url($url, PHP_URL_PATH);

        return str_ends_with(strtolower($path), '.mp4') ? 'mp4' : null;
    }

    /** Privacy-enhanced embed URL for YouTube links, null otherwise. */
    public function embedUrl(): ?string
    {
        $id = $this->isUpload() ? null : self::youtubeVideoId($this->video_url);

        return $id === null ? null : 'https://www.youtube-nocookie.com/embed/'.$id.'?rel=0&enablejsapi=1';
    }

    public static function youtubeVideoId(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $parts = parse_url(trim($url));
        if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $candidate = null;
        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            if ($path === '/watch') {
                parse_str((string) ($parts['query'] ?? ''), $query);
                $candidate = is_string($query['v'] ?? null) ? $query['v'] : null;
            } elseif (preg_match('~^/(?:embed|shorts|live)/([^/?#]+)~', $path, $matches) === 1) {
                $candidate = $matches[1];
            }
        } elseif ($host === 'youtu.be' && preg_match('~^/([^/?#]+)~', $path, $matches) === 1) {
            $candidate = $matches[1];
        }

        return $candidate !== null && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $candidate) === 1
            ? $candidate
            : null;
    }
}
