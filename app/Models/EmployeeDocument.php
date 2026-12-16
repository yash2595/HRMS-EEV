<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDocument extends Model
{
    // Only the document service assigns storage, ownership and review attributes.
    protected $guarded = ['*'];

    protected $hidden = ['storage_disk', 'storage_key', 'original_filename', 'sha256', 'review_notes', 'drive_sync_status', 'drive_file_id', 'drive_file_link', 'drive_sync_error', 'drive_synced_at_utc'];

    protected function casts(): array
    {
        return [
            'uploaded_at_utc' => 'immutable_datetime', 'size_bytes' => 'integer',
            'employment_history_id' => 'integer', 'supersedes_document_id' => 'integer',
            'employment_evidence_period' => 'immutable_date',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employmentHistory(): BelongsTo
    {
        return $this->belongsTo(EmployeeEmploymentHistory::class, 'employment_history_id');
    }

    public function supersedesDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_document_id');
    }
}
