<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'address_type',
    'line_1',
    'line_2',
    'locality',
    'city',
    'district',
    'state',
    'postal_code',
    'country_code',
    'effective_from',
    'effective_to',
])]
class EmployeeAddress extends Model
{
    protected function casts(): array
    {
        return [
            'proof_document_id' => 'integer',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
        ];
    }

    public function proofDocument(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class, 'proof_document_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
