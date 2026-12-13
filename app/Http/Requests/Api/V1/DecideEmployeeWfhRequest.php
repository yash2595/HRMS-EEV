<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class DecideEmployeeWfhRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'reason' => $this->routeIs('api.v1.wfh-requests.reject')
                ? ['required', 'string', 'max:2000']
                : ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['prohibited'],
            'decided_by_user_id' => ['prohibited'],
            'approved' => ['prohibited'],
        ];
    }
}
