<?php

namespace App\Services\Billing;

use App\Models\BillingProfile;
use App\Models\PaymentCheckoutAttempt;
use App\Models\PayPalSubscription;
use App\Models\Plan;
use App\Models\PlanPayPalPrice;
use App\Models\User;
use App\Services\Settings\PlatformSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Subscription;
use Throwable;

final class PaymentCheckout
{
    public function __construct(
        private readonly PayPalClient $paypal,
        private readonly PayPalPlanVerifier $paypalPlans,
        private readonly PayPalReadiness $paypalReadiness,
        private readonly StripeReadiness $stripeReadiness,
        private readonly AccountBillingLock $lock,
    ) {}

    public function hasSubscription(User $owner): bool
    {
        return $this->hasStripeSubscription($owner)
            || PayPalSubscription::query()->whereIn('billing_profile_id', $this->profileIds($owner))
                ->whereIn('status', ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'])->exists();
    }

    /** @return Collection<int, PaymentCheckoutAttempt> */
    public function pending(User $owner): Collection
    {
        return $this->unresolvedAttempts($owner)->orderBy('billing_profile_id')->orderByDesc('id')->get();
    }

    public function startPayPal(User $owner, Plan $plan, PlanPayPalPrice $price, string $interval): string
    {
        try {
            return DB::transaction(function () use ($owner, $plan, $price, $interval): string {
                $locked = $this->lockOwner($owner);
                DB::table('platform_setting_sections')->where('section', 'subscriptions')->lockForUpdate()->first();
                $settings = app(PlatformSettings::class);
                $settings->applyRuntime();
                if (! (bool) ($settings->resolved()['subscriptions']['billing_enabled'] ?? false)
                    || ! $this->paypalReadiness->checkoutReady()) {
                    throw ValidationException::withMessages(['billing' => 'PayPal checkout is not configured.']);
                }
                $this->cleanupSatisfiedAttempts($locked);
                $this->assertAvailable($locked);
                $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
                $currentPrice = $this->paypalReadiness->price($plan, $interval);
                if ($currentPrice === null || $currentPrice->id !== $price->id) {
                    throw ValidationException::withMessages(['billing' => 'This plan has changed. Refresh billing and choose it again.']);
                }
                $price = $currentPrice;
                try {
                    $amount = $this->paypalPlans->amount($price->paypal_plan_id, $plan, $interval);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['billing' => 'The PayPal plan could not be verified. Please contact the platform administrator.']);
                }
                if ($amount !== $price->unit_amount) {
                    throw ValidationException::withMessages(['billing' => 'The PayPal price has changed. Please contact the platform administrator.']);
                }
                $this->assertPayPalWebhook();
                $profile = BillingProfile::primaryFor($locked);
                $reference = (string) Str::uuid();
                $subscription = PayPalSubscription::query()->create([
                    'billing_profile_id' => $profile->id,
                    'plan_paypal_price_id' => $price->id,
                    'custom_id' => $reference,
                    'status' => 'CREATING',
                ]);
                $result = $this->paypal->createSubscription(
                    $price->paypal_plan_id,
                    $reference,
                    rtrim((string) config('app.url'), '/').route('billing.paypal.success', [], false),
                    rtrim((string) config('app.url'), '/').route('billing.paypal.cancelled', [], false),
                    $reference,
                );
                $id = $result['id'] ?? null;
                $approval = null;
                foreach (is_array($result['links'] ?? null) ? $result['links'] : [] as $link) {
                    if (is_array($link) && ($link['rel'] ?? null) === 'approve') {
                        $approval = $link;
                        break;
                    }
                }
                $url = $approval['href'] ?? null;
                if (! is_string($id) || $id === '' || ! is_string($url) || ! $this->isPayPalUrl($url)
                    || ! in_array($result['status'] ?? null, ['APPROVAL_PENDING', 'APPROVED'], true)) {
                    throw new \RuntimeException('Invalid PayPal checkout response.');
                }
                $subscription->update(['paypal_subscription_id' => $id, 'status' => $result['status']]);
                PaymentCheckoutAttempt::query()->create([
                    'billing_profile_id' => $profile->id, 'plan_id' => $plan->id, 'provider' => 'paypal',
                    'interval' => $interval, 'reference' => $reference, 'provider_id' => $id, 'approval_url' => $url,
                ]);

                return $url;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['billing' => 'PayPal checkout could not be started. Please try again.']);
        }
    }

    /** @param array<string, mixed> $options */
    public function startStripe(User $owner, Plan $plan, string $interval, string $priceId, array $options): string
    {
        try {
            return DB::transaction(function () use ($owner, $plan, $interval, $priceId, $options): string {
                $locked = $this->lockOwner($owner);
                $this->cleanupSatisfiedAttempts($locked);
                $this->assertAvailable($locked);
                $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
                if ($this->stripeReadiness->priceId($plan, $interval) !== $priceId) {
                    throw ValidationException::withMessages(['billing' => 'This plan has changed. Refresh billing and choose it again.']);
                }
                $profile = BillingProfile::primaryFor($locked);
                $options['client_reference_id'] = (string) $profile->getKey();
                $options['subscription_data']['metadata']['billing_profile_id'] = (string) $profile->getKey();
                $checkout = $profile->newSubscription('default', $priceId)->checkout($options);
                $session = $checkout->asStripeCheckoutSession();
                if (empty($session->id) || ! is_string($session->url) || $session->url === '') {
                    throw new \RuntimeException('Invalid Stripe checkout response.');
                }
                PaymentCheckoutAttempt::query()->create([
                    'billing_profile_id' => $profile->id, 'plan_id' => $plan->id, 'provider' => 'stripe',
                    'interval' => $interval, 'reference' => (string) Str::uuid(),
                    'provider_id' => $session->id, 'approval_url' => $session->url,
                ]);

                return $session->url;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['billing' => 'Stripe checkout could not be started. Please try again.']);
        }
    }

    public function abandon(User $owner, int $attemptId): void
    {
        try {
            DB::transaction(function () use ($owner, $attemptId): void {
                $this->lock->users((int) $owner->getKey());
                $locked = User::query()->lockForUpdate()->findOrFail($owner->getKey());
                $attempt = PaymentCheckoutAttempt::query()->whereIn('billing_profile_id', $this->profileIds($locked))
                    ->lockForUpdate()->findOrFail($attemptId);
                $profile = $attempt->billingProfile()->firstOrFail();
                if ($attempt->provider === 'stripe') {
                    $sessions = $profile->stripe()->checkout->sessions;
                    $session = $sessions->retrieve($attempt->provider_id, []);
                    if ($session->status === 'complete') {
                        throw ValidationException::withMessages(['billing' => 'This checkout is complete. Wait for subscription confirmation before changing plans.']);
                    }
                    if ($session->status === 'open') {
                        $sessions->expire($attempt->provider_id, []);
                    } elseif ($session->status !== 'expired') {
                        throw new \RuntimeException('Unexpected Stripe checkout status.');
                    }
                } elseif ($attempt->provider === 'paypal') {
                    $subscription = PayPalSubscription::query()->where('billing_profile_id', $profile->id)
                        ->where('custom_id', $attempt->reference)->lockForUpdate()->firstOrFail();
                    $remote = $this->paypal->subscription($attempt->provider_id);
                    if (($remote['id'] ?? null) !== $attempt->provider_id || ($remote['custom_id'] ?? null) !== $attempt->reference) {
                        throw new \RuntimeException('Unexpected PayPal subscription.');
                    }
                    $status = $remote['status'] ?? null;
                    if (in_array($status, ['ACTIVE', 'SUSPENDED'], true)) {
                        throw ValidationException::withMessages(['billing' => 'This checkout is already approved. Wait for subscription confirmation before changing plans.']);
                    }
                    if (in_array($status, ['APPROVAL_PENDING', 'APPROVED'], true)) {
                        $this->paypal->cancelSubscription($attempt->provider_id, 'Customer cancelled checkout');
                    } elseif (! in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                        throw new \RuntimeException('Unexpected PayPal subscription status.');
                    }
                    $subscription->update(['status' => 'CANCELLED']);
                } else {
                    throw new \RuntimeException('Unknown checkout provider.');
                }
                $attempt->delete();
            });
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['billing' => 'The provider could not cancel this checkout. Try again before starting another.']);
        }
    }

    private function assertAvailable(User $owner): void
    {
        if ($this->unresolvedAttempts($owner)->exists()) {
            throw ValidationException::withMessages(['billing' => 'Resume or cancel the checkout already in progress before starting another.']);
        }
        if ($this->hasSubscription($owner)) {
            throw ValidationException::withMessages(['subscription' => 'Cancel or manage the existing paid subscription before starting another checkout.']);
        }
    }

    private function assertPayPalWebhook(): void
    {
        try {
            $id = (string) config('services.paypal.webhook_id');
            $webhook = $this->paypal->webhook($id);
            $expectedUrl = rtrim((string) config('app.url'), '/').route('billing.paypal.webhook', [], false);
            $events = [];
            foreach (is_array($webhook['event_types'] ?? null) ? $webhook['event_types'] : [] as $event) {
                if (is_array($event) && is_string($event['name'] ?? null)) {
                    $events[] = $event['name'];
                }
            }
            $required = [
                'BILLING.SUBSCRIPTION.ACTIVATED', 'BILLING.SUBSCRIPTION.UPDATED',
                'BILLING.SUBSCRIPTION.CANCELLED', 'BILLING.SUBSCRIPTION.EXPIRED',
                'BILLING.SUBSCRIPTION.SUSPENDED', 'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
                'PAYMENT.SALE.COMPLETED',
            ];
            if (($webhook['id'] ?? null) !== $id || ($webhook['url'] ?? null) !== $expectedUrl
                || (! in_array('*', $events, true) && array_diff($required, $events) !== [])) {
                throw new \RuntimeException('PayPal webhook configuration is incomplete.');
            }
        } catch (Throwable) {
            throw ValidationException::withMessages(['billing' => 'PayPal webhook setup is incomplete. Please contact the platform administrator.']);
        }
    }

    private function hasStripeSubscription(User $owner): bool
    {
        return Subscription::query()->whereIn('billing_profile_id', $this->profileIds($owner))->where(function ($query): void {
            $query->whereNotIn('stripe_status', ['canceled', 'incomplete_expired'])
                ->orWhere(fn ($grace) => $grace->where('stripe_status', 'canceled')->where('ends_at', '>', now()));
        })->exists();
    }

    private function lockOwner(User $owner): User
    {
        $this->lock->users((int) $owner->getKey());
        $locked = User::query()->lockForUpdate()->findOrFail($owner->getKey());
        if ($locked->is_suspended || $locked->deletion_requested_at !== null) {
            throw ValidationException::withMessages(['billing' => 'This account cannot start a checkout.']);
        }

        return $locked;
    }

    private function profileIds(User $owner): QueryBuilder
    {
        return DB::table('billing_profiles')->where('user_id', $owner->getKey())->select('id');
    }

    /** @return Builder<PaymentCheckoutAttempt> */
    private function unresolvedAttempts(User $owner): Builder
    {
        return PaymentCheckoutAttempt::query()->whereIn('billing_profile_id', $this->profileIds($owner))
            ->where(fn ($query) => $query->where('provider', '!=', 'stripe')
                ->orWhereNotExists(fn (QueryBuilder $synced) => $this->matchingStripeSync($synced)));
    }

    private function cleanupSatisfiedAttempts(User $owner): void
    {
        PaymentCheckoutAttempt::query()->whereIn('billing_profile_id', $this->profileIds($owner))
            ->where('provider', 'stripe')
            ->whereExists(fn (QueryBuilder $synced) => $this->matchingStripeSync($synced))->delete();
    }

    private function matchingStripeSync(QueryBuilder $query): void
    {
        $query->selectRaw('1')->from('subscriptions as synced')
            ->whereColumn('synced.billing_profile_id', 'payment_checkout_attempts.billing_profile_id')
            ->whereColumn('synced.created_at', '>=', 'payment_checkout_attempts.created_at');
    }

    private function isPayPalUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && is_string($host) && ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
    }
}
