<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDriveSyncItem extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'reference_id' => 'integer',
            'synced_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
