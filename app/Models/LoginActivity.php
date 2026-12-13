<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginActivity extends Model
{
    protected $table = 'login_activity';

    protected $fillable = [
        'user_id',
        'employee_id',
        'system_access_session_id',
        'event',
        'ip_address',
        'user_agent',
        'client_type',
        'location_result',
        'latitude',
        'longitude',
        'accuracy_meters',
        'occurred_at_utc',
    ];

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'accuracy_meters' => 'decimal:2',
        'occurred_at_utc' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
