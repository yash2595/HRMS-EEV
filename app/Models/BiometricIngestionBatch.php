<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['device_id', 'issued_by_user_id', 'source', 'idempotency_key', 'request_fingerprint', 'status', 'records_seen', 'records_accepted', 'records_unmapped', 'records_duplicate', 'records_ambiguous', 'records_rejected', 'checkpoint_before', 'checkpoint_after', 'retry_count', 'retry_after', 'last_error_code', 'started_at', 'completed_at'])]
class BiometricIngestionBatch extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'records_seen' => 'integer',
            'records_accepted' => 'integer',
            'records_unmapped' => 'integer',
            'records_duplicate' => 'integer',
            'records_ambiguous' => 'integer',
            'records_rejected' => 'integer',
            'retry_count' => 'integer',
            'retry_after' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(BiometricDevice::class, 'device_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(BiometricIngestionRecord::class, 'batch_id');
    }
}
