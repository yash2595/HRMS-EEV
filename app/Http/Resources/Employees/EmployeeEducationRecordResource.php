<?php

namespace App\Http\Resources\Employees;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeEducationRecordResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'qualification' => $this->qualification,
            'course' => $this->course,
            'institution' => $this->institution,
            'board_or_university' => $this->board_or_university,
            'passing_year' => $this->passing_year,
            'score_type' => $this->score_type,
            'score_value' => $this->score_value,
            'score_max' => $this->score_max,
            'specialization' => $this->specialization,
            'qualification_status' => $this->qualification_status,
            'verification_status' => $this->verification_status,
        ];
    }
}
