<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'father_name',
    'mother_name',
    'date_of_birth',
    'gender',
    'personal_email',
    'mobile_number',
    'alternate_number',
])]
class EmployeePersonalDetail extends Model
{
    protected function casts(): array
    {
        return [
            'date_of_birth' => 'immutable_date',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
