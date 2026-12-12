<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SelectFreePlanRequest extends BillingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'plan' => ['required', 'string', Rule::in(['free'])],
        ];
    }
}
