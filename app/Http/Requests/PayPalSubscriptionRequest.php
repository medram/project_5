<?php

namespace App\Http\Requests;

class PayPalSubscriptionRequest extends BillingRequest
{
    public function rules(): array
    {
        return ['subscription_id' => ['required', 'integer', 'min:1']];
    }
}
