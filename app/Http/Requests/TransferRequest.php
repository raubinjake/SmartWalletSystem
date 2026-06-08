<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'auto_retry' => ['sometimes', 'boolean'],
        ];
    }

    public function autoRetry(): bool
    {
        return $this->boolean('auto_retry');
    }
}
