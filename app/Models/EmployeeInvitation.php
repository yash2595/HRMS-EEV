<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['employee_id', 'user_id', 'issued_by_user_id', 'recipient_email', 'token_hash', 'expires_at'])]
#[Hidden(['token_hash'])]
class EmployeeInvitation extends Model
{
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            // Mail-delivery outcome (system-set by
            // EmployeeInvitationDelivery, never mass-assigned):
            // sent | failed | not_configured.
            'delivery_attempt_count' => 'integer',
            'delivery_attempted_at_utc' => 'immutable_datetime',
            'delivered_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }
}
