<?php

namespace App\Policies;

class OfficePolicy extends OrganizationCatalogPolicy
{
    protected function resourceName(): string
    {
        return 'offices';
    }
}
