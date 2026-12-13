<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'contact_name',
    'relationship',
    'phone_number',
    'alternate_phone_number',
    'is_primary',
    'effective_from',
    'effective_to',
])]
class EmployeeEmergencyContact extends Model
{
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
