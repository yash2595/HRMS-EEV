<?php

namespace App\Services\Employees;

use App\Models\EmployeeEducationRecord;

class EducationEvidenceRequirements
{
    /** @return list<string> */
    public static function fields(EmployeeEducationRecord $record): array
    {
        if ($record->qualification_status !== 'completed') {
            return [];
        }
        $level = strtolower(trim($record->qualification));
        if (in_array($level, ['professional certification', 'professional_certification'], true)
            || str_starts_with($level, 'professional certification:')) {
            return ['certificate_document_id'];
        }
        if (self::isSchoolMarksheetOnly($level)) {
            return ['marksheet_document_id'];
        }

        return ['marksheet_document_id', 'certificate_document_id'];
    }

    private static function isSchoolMarksheetOnly(string $level): bool
    {
        if (in_array($level, ['x', 'xii', 'ssc', 'hsc'], true)) {
            return true;
        }
        foreach (['10th', '12th', 'class x', 'class xii', 'matric', 'higher secondary', 'senior secondary'] as $keyword) {
            if (str_contains($level, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
