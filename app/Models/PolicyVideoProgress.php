<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One user's watch progress on one E2V policy video chapter.
 * Unique per (user, video); the progress endpoint upserts this row
 * idempotently and never lets watched/percent/completed go backwards.
 */
#[Fillable([
    'policy_video_id',
    'user_id',
    'watched_seconds',
    'last_position_seconds',
    'duration_seconds',
    'percent',
    'completed',
    'completed_at',
])]
class PolicyVideoProgress extends Model
{
    protected function casts(): array
    {
        return [
            'watched_seconds' => 'integer',
            'last_position_seconds' => 'integer',
            'duration_seconds' => 'integer',
            'percent' => 'integer',
            'completed' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    public function policyVideo(): BelongsTo
    {
        return $this->belongsTo(PolicyVideo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
