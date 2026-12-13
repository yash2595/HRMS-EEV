<?php

namespace App\Policies;

class DesignationPolicy extends OrganizationCatalogPolicy
{
    protected function resourceName(): string
    {
        return 'designations';
    }
}
