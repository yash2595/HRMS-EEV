<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['vendor_code', 'name', 'contact_name', 'email', 'phone', 'address', 'status'])]
class Vendor extends Model
{
    public function expenses(): HasMany
    {
        return $this->hasMany(ProjectExpense::class);
    }
}
