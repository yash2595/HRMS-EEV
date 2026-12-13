<?php

namespace App\Http\Resources\Employees;

use App\Services\Employees\EducationEvidenceRequirements;
use Illuminate\Http\Request;

class OnboardingEducationRecordResource extends EmployeeEducationRecordResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'specialization' => $this->specialization,
            'qualification_status' => $this->qualification_status,
            'score_max' => $this->score_max,
            'marksheet_document_id' => $this->marksheet_document_id,
            'certificate_document_id' => $this->certificate_document_id,
            'required_evidence' => EducationEvidenceRequirements::fields($this->resource),
        ];
    }
}
