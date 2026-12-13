<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id', 'account_holder_name', 'bank_name', 'account_number', 'ifsc_code',
    'proof_document_id', 'verification_status', 'reviewed_by_user_id', 'reviewed_at_utc',
])]
#[Hidden(['account_number'])]
class EmployeePayrollBankDetail extends Model
{
    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'reviewed_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function proofDocument(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class, 'proof_document_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
