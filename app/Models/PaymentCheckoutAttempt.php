<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['billing_profile_id', 'plan_id', 'provider', 'interval', 'reference', 'provider_id', 'approval_url'])]
class PaymentCheckoutAttempt extends Model
{
    /** @return BelongsTo<BillingProfile, $this> */
    public function billingProfile(): BelongsTo
    {
        return $this->belongsTo(BillingProfile::class);
    }
}
