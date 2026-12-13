<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['project_id', 'created_by_user_id', 'invoice_number', 'issued_on', 'due_on', 'amount_before_tax', 'tax_amount', 'currency', 'status', 'storage_key'])]
class ProjectInvoice extends Model
{
    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'due_on' => 'immutable_date', 'amount_before_tax' => 'decimal:2', 'tax_amount' => 'decimal:2'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ProjectInvoicePayment::class);
    }
}
