<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeTaskTimeInterval extends Model
{
    protected $table = 'employee_task_time_intervals';

    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'started_at_utc' => 'immutable_datetime',
            'ended_at_utc' => 'immutable_datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'project_task_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ProjectTaskAssignment::class, 'project_task_assignment_id');
    }

    public function attendanceSession(): BelongsTo
    {
        return $this->belongsTo(AttendanceSession::class);
    }

    public function officialDutyRequest(): BelongsTo
    {
        return $this->belongsTo(OfficialDutyRequest::class);
    }

    public function desktopDevice(): BelongsTo
    {
        return $this->belongsTo(DesktopDevice::class);
    }
}
