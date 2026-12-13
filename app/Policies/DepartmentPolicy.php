<?php

namespace App\Policies;

class DepartmentPolicy extends OrganizationCatalogPolicy
{
    protected function resourceName(): string
    {
        return 'departments';
    }
}
