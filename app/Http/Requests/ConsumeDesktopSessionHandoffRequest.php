<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConsumeDesktopSessionHandoffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'handoff_code' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/i'],
        ];
    }
}
