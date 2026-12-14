<?php

namespace App\Services\Employees;

/**
 * PRD exit-status labels derived from exit_type + archive state.
 * No schema change: the label is computed at read time.
 *
 *  - Active exit process (draft / notice / pending clearance) -> Notice
 *  - Archived after resignation                              -> Resigned
 *  - Archived after termination                              -> Terminated
 *  - Archived after retirement / contract end / other exit   -> Relieved
 *  - Archived or inactive with no exit record               -> Inactive
 *  - Otherwise                                               -> Active
 */
final class ExitStatusLabel
{
    public static function derive(?string $employeeStatus, mixed $archivedAt, ?string $exitType, ?string $exitStatus): string
    {
        if (in_array($exitStatus, ['draft', 'notice_period', 'pending_clearance'], true)) {
            return 'Notice';
        }
        $archived = $employeeStatus === 'archived' || ($archivedAt !== null && $archivedAt !== '');
        if ($archived || $exitStatus === 'completed') {
            return match ($exitType) {
                'resignation' => 'Resigned',
                'termination' => 'Terminated',
                'retirement', 'contract_end', 'other' => 'Relieved',
                default => 'Inactive',
            };
        }
        if (in_array($employeeStatus, ['inactive', 'suspended'], true)) {
            return 'Inactive';
        }

        return 'Active';
    }
}
