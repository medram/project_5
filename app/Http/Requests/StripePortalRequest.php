<?php

namespace App\Http\Requests;

class StripePortalRequest extends BillingRequest
{
    public function rules(): array
    {
        return ['profile_id' => ['required', 'integer', 'min:1']];
    }
}
