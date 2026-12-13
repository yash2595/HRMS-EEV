<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['department_id', 'office_id', 'code', 'name', 'status'])]
class Team extends Model
{
    use SoftDeletes;

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TeamMember::class);
    }

    public function leadershipAssignments(): HasMany
    {
        return $this->hasMany(TeamLeadAssignment::class);
    }

    public function employees(): BelongsToMany
    {
        $now = CarbonImmutable::now('UTC');

        return $this->belongsToMany(Employee::class, 'team_members', 'team_id', 'employee_id')
            ->withPivot(['id', 'membership_type', 'status', 'effective_from', 'effective_to'])
            ->withTimestamps()
            ->wherePivot('status', '!=', 'cancelled')
            ->wherePivot('effective_from', '<=', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('team_members.effective_to')->orWhere('team_members.effective_to', '>', $now);
            });
    }
}
