<?php

namespace Tests\Unit;

use App\Models\EmployeeEducationRecord;
use App\Services\Employees\EducationEvidenceRequirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EducationEvidenceRequirementsTest extends TestCase
{
    public static function scenarios(): array
    {
        return [
            ['Bachelor Degree', 'completed', ['marksheet_document_id', 'certificate_document_id']],
            ['10th', 'completed', ['marksheet_document_id']],
            ['12th', 'completed', ['marksheet_document_id']],
            ['Higher Secondary', 'completed', ['marksheet_document_id']],
            ['10th', 'pursuing', []],
            ['Professional Certification', 'completed', ['certificate_document_id']],
            ['Professional Certification: Vendor Exam', 'completed', ['certificate_document_id']],
            ['Bachelor Degree', 'pursuing', []],
            ['Bachelor Degree', 'discontinued', []],
            ['Bachelor Degree', null, []],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_evidence_applicability(string $qualification, ?string $status, array $expected): void
    {
        $record = new EmployeeEducationRecord;
        $record->forceFill(['qualification' => $qualification, 'qualification_status' => $status]);
        $this->assertSame($expected, EducationEvidenceRequirements::fields($record));
    }
}
