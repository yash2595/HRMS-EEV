<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_expense_id', 'uploaded_by_user_id', 'storage_disk', 'storage_key', 'original_filename', 'mime_type', 'file_size_bytes', 'file_sha256', 'status'])]
class ProjectExpenseDocument extends Model
{
    public function expense(): BelongsTo
    {
        return $this->belongsTo(ProjectExpense::class, 'project_expense_id');
    }
}
