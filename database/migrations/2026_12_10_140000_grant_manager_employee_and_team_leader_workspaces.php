<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        User::query()->whereHas('roles', fn ($query) => $query->where('name', 'Manager')->where('guard_name', 'web'))
            ->eachById(fn (User $user) => $user->assignRole('Team Leader', 'Employee'));
    }

    public function down(): void
    {
        // Preserve role grants: these may also have been explicitly assigned by an administrator.
    }
};
