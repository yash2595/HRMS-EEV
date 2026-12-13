<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreEmployeeWfhRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'requested_by_user_id' => ['prohibited'],
            'status' => ['prohibited'],
            'work_timezone' => ['prohibited'],
            'period_type' => ['required', 'in:full_day,partial_day,multi_day'],
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i:sP'],
            'ends_at' => ['required', 'date_format:Y-m-d\\TH:i:sP', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:4000'],
        ];
    }
}
