<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        // Money is integer minor units; reject zero, negatives, and non-integers up front.
        return [
            'amount_minor' => ['required', 'integer', 'min:1'],
        ];
    }
}
