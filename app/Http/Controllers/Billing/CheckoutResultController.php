<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\PayPalSubscription;
use App\Services\Billing\EffectiveAccountPlan;
use App\Services\Billing\PaymentCheckout;
use App\Services\Billing\PlanCatalogPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CheckoutResultController extends Controller
{
    public function __construct(
        private readonly EffectiveAccountPlan $effectivePlan,
        private readonly PaymentCheckout $checkout,
        private readonly PlanCatalogPresenter $plans,
    ) {}

    public function success(Request $request): Response
    {
        return $this->result($request, 'stripe', false);
    }

    public function cancel(Request $request): Response
    {
        return $this->result($request, 'stripe', true);
    }

    public function paypalSuccess(Request $request): Response
    {
        return $this->result($request, 'paypal', false);
    }

    public function paypalCancelled(Request $request): Response
    {
        return $this->result($request, 'paypal', true);
    }

    private function result(Request $request, string $provider, bool $cancelled): Response
    {
        $owner = $request->user();
        $effective = $this->effectivePlan->for($owner);
        $subscription = $effective['source'] === $provider ? $effective['subscription'] : null;

        return Inertia::render('billing/checkout-result', [
            'status' => $cancelled ? 'cancelled' : 'success',
            'checkoutProvider' => $provider,
            'processing' => ! $cancelled && ($effective['source'] !== $provider
                || $this->checkout->pending($owner)->contains(fn ($attempt): bool => $attempt->provider === $provider)),
            'effectivePlan' => $this->plans->data($effective['plan']),
            'effectiveSource' => $effective['source'],
            'provider' => $subscription === null ? null : [
                'status' => $subscription instanceof PayPalSubscription ? $subscription->status : $subscription->stripe_status,
                'endsAt' => $subscription instanceof PayPalSubscription ? null : $subscription->ends_at?->toISOString(),
            ],
        ]);
    }
}
