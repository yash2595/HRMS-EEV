<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $timestamp = now('UTC');

        DB::table('departments')
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id'])
            ->each(function (object $department) use ($timestamp): void {
                $designation = DB::table('designations')
                    ->where('department_id', $department->id)
                    ->where('name', 'Employee')
                    ->first(['id', 'status', 'deleted_at']);

                if ($designation !== null) {
                    if ($designation->status !== 'active' || $designation->deleted_at !== null) {
                        DB::table('designations')->where('id', $designation->id)->update([
                            'status' => 'active',
                            'deleted_at' => null,
                            'updated_at' => $timestamp,
                        ]);
                    }

                    return;
                }

                $code = 'EEV-EMP-'.$department->id;
                $suffix = 1;
                while (DB::table('designations')->where('code', $code)->exists()) {
                    $code = 'EEV-EMP-'.$department->id.'-'.$suffix;
                    $suffix++;
                }

                DB::table('designations')->insert([
                    'department_id' => $department->id,
                    'code' => $code,
                    'name' => 'Employee',
                    'status' => 'active',
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                    'deleted_at' => null,
                ]);
            });
    }

    public function down(): void
    {
        // Keep catalog data after rollback: employees may already reference it.
    }
};
