<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_invoice_id', 'recorded_by_user_id', 'paid_on', 'amount', 'currency', 'payment_reference', 'notes', 'idempotency_key', 'entry_type', 'reverses_payment_id'])]
class ProjectInvoicePayment extends Model
{
    protected function casts(): array
    {
        return ['paid_on' => 'immutable_date', 'amount' => 'decimal:2'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ProjectInvoice::class, 'project_invoice_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_payment_id');
    }
}
