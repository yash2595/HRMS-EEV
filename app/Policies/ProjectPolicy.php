<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectAccess;

class ProjectPolicy
{
    public function __construct(private readonly ProjectAccess $access) {}

    public function viewAny(User $actor): bool
    {
        return $this->access->allowed($actor, 'projects.view.all')
            || $this->access->allowed($actor, 'projects.view.own')
            || $this->access->allowed($actor, 'projects.view.assigned')
            || $this->access->allowed($actor, 'projects.view.team');
    }

    public function view(User $actor, Project $project): bool
    {
        return $this->access->visible($actor)->where('projects.id', $project->getKey())->exists();
    }

    public function create(User $actor): bool
    {
        return $this->access->allowed($actor, 'projects.create');
    }

    public function update(User $actor, Project $project): bool
    {
        return $project->status !== 'archived' && $this->access->canManage($actor, $project);
    }

    public function archive(User $actor, Project $project): bool
    {
        return $project->status !== 'archived' && $this->access->allowed($actor, 'projects.archive.all');
    }
}
