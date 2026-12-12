<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Cashier\Billable;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;

#[Fillable(['user_id', 'is_primary', 'legacy_workspace_id', 'stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at'])]
class BillingProfile extends Model
{
    use Billable;

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'trial_ends_at' => 'datetime'];
    }

    public static function primaryFor(User $lockedOwner): self
    {
        return $lockedOwner->billingProfiles()->firstOrCreate(['is_primary' => true]);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function stripeName(): ?string
    {
        return $this->owner?->name;
    }

    public function stripeEmail(): ?string
    {
        return $this->owner?->email;
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Cashier::$subscriptionModel, $this->getForeignKey())->orderByDesc('created_at');
    }

    /** @return HasMany<PayPalSubscription, $this> */
    public function paypalSubscriptions(): HasMany
    {
        return $this->hasMany(PayPalSubscription::class);
    }

    /** @return HasMany<BillingPlanOverride, $this> */
    public function planOverrides(): HasMany
    {
        return $this->hasMany(BillingPlanOverride::class);
    }

    /** @return HasMany<BillingHealthRecord, $this> */
    public function billingHealthRecords(): HasMany
    {
        return $this->hasMany(BillingHealthRecord::class);
    }

    /** @return HasOne<PaymentCheckoutAttempt, $this> */
    public function checkoutAttempt(): HasOne
    {
        return $this->hasOne(PaymentCheckoutAttempt::class);
    }
}
