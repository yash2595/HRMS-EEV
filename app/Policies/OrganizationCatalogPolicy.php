<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Employees\EmployeeScopedAuthorization;

abstract class OrganizationCatalogPolicy
{
    public function __construct(private readonly EmployeeScopedAuthorization $authorization) {}

    abstract protected function resourceName(): string;

    public function viewAny(User $actor): bool
    {
        return $this->authorization->hasPermission($actor, 'organization.'.$this->resourceName().'.view');
    }

    public function create(User $actor): bool
    {
        return $this->authorization->hasPermission($actor, 'organization.'.$this->resourceName().'.manage');
    }

    public function manageAny(User $actor): bool
    {
        return $this->create($actor);
    }

    public function archiveAny(User $actor): bool
    {
        return $this->authorization->hasPermission($actor, 'organization.'.$this->resourceName().'.archive');
    }

    public function update(User $actor): bool
    {
        return $this->authorization->hasPermission($actor, 'organization.'.$this->resourceName().'.manage');
    }

    public function archive(User $actor): bool
    {
        return $this->archiveAny($actor);
    }
}
