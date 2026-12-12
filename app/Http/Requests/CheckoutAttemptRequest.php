<?php

namespace App\Http\Requests;

class CheckoutAttemptRequest extends BillingRequest
{
    public function rules(): array
    {
        return ['attempt_id' => ['required', 'integer', 'min:1']];
    }
}
