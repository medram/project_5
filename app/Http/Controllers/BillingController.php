<?php

namespace App\Http\Controllers;

use App\Http\Requests\SelectFreePlanRequest;
use App\Models\PayPalSubscription;
use App\Models\Plan;
use App\Models\PlanStripePrice;
use App\Models\User;
use App\Services\Billing\AccountBillingLock;
use App\Services\Billing\BillingPlanOverrides;
use App\Services\Billing\PaymentCheckout;
use App\Services\Billing\PayPalReadiness;
use App\Services\Billing\PlanCatalogPresenter;
use App\Services\Billing\StripeReadiness;
use App\Services\Billing\WorkspaceUsage;
use App\Services\Settings\PlatformSettings;
use App\Services\Workspaces\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Cashier\Subscription;

class BillingController extends Controller
{
    public function __construct(
        private readonly WorkspaceUsage $usage,
        private readonly StripeReadiness $readiness,
        private readonly PayPalReadiness $paypal,
        private readonly PaymentCheckout $checkout,
        private readonly PlanCatalogPresenter $plans,
        private readonly AccountBillingLock $billingLock,
        private readonly BillingPlanOverrides $overrides,
    ) {}

    public function index(Request $request, WorkspaceContext $context): Response
    {
        $workspace = $context->currentFor($request->user());
        Gate::authorize('viewBilling', $workspace);
        $effective = $this->usage->effectivePlanFor($workspace);
        $owner = $workspace->owner()->firstOrFail();
        $isOwner = $request->user()->is($owner) && Gate::allows('manageBilling', $workspace);
        $pending = $isOwner ? $this->checkout->pending($owner) : collect();
        $subscriptions = $isOwner ? $this->providerSubscriptions($owner, $effective['subscription']) : [];

        return Inertia::render('billing/index', [
            'effectivePlan' => $this->plans->data($effective['plan']),
            'effectiveSource' => $isOwner ? $effective['source'] : null,
            'override' => ! $isOwner || $effective['override'] === null ? null : [
                'source' => $effective['override']->source,
                'reason' => $effective['override']->reason,
                'expiresAt' => $effective['override']->expires_at?->toISOString(),
            ],
            'providerSubscriptions' => $subscriptions,
            'plans' => $this->plans->all(),
            'canManageBilling' => $isOwner,
            'usage' => $isOwner ? $this->usage->for($workspace) : null,
            'billing' => [
                'enabled' => (bool) (app(PlatformSettings::class)->resolved()['subscriptions']['billing_enabled'] ?? true),
                'annualDisplay' => (bool) (app(PlatformSettings::class)->resolved()['subscriptions']['annual_display'] ?? true),
                'checkoutReady' => $this->readiness->checkoutReady(),
                'paypalReady' => $this->paypal->checkoutReady(),
                'hasProviderSubscription' => $isOwner && $this->checkout->hasSubscription($owner),
                'pendingCheckouts' => $pending->map(fn ($attempt): array => [
                    'id' => $attempt->id,
                    'provider' => $attempt->provider,
                    'resumeUrl' => $attempt->approval_url,
                    'paypalSubscriptionId' => $attempt->provider === 'paypal'
                        ? PayPalSubscription::query()->where('billing_profile_id', $attempt->billing_profile_id)
                            ->where('custom_id', $attempt->reference)->value('id')
                        : null,
                ])->values()->all(),
                'portalReady' => $this->readiness->configured(),
                'missing' => $this->readiness->missing(),
                'promotionCodes' => (bool) config('linkpilot.billing.promotion_codes'),
            ],
        ]);
    }

    public function selectFree(SelectFreePlanRequest $request, WorkspaceContext $context): RedirectResponse
    {
        $workspace = $context->currentFor($request->user());
        Gate::authorize('manageBilling', $workspace);
        $owner = $request->user();
        $freePlan = Plan::query()->where('code', $request->validated('plan'))->sole();
        DB::transaction(function () use ($owner, $freePlan): void {
            $this->billingLock->users((int) $owner->getKey());
            $locked = User::query()->lockForUpdate()->findOrFail($owner->getKey());
            if ($this->checkout->hasSubscription($locked) || $this->checkout->pending($locked)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'subscription' => 'Manage the existing subscription or checkout before changing the local plan.',
                ]);
            }
            $this->overrides->assign($locked, $freePlan, $locked, 'owner_free', 'Selected Free in billing.');
        });

        return to_route('billing.index');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function providerSubscriptions(User $owner, Subscription|PayPalSubscription|null $effective): array
    {
        $stripe = Subscription::query()->with('items')->whereIn('billing_profile_id', $owner->billingProfiles()->select('id'))
            ->orderBy('billing_profile_id')->orderByDesc('id')->get();
        $paypal = PayPalSubscription::query()->with('price')->whereIn('billing_profile_id', $owner->billingProfiles()->select('id'))
            ->orderBy('billing_profile_id')->orderByDesc('id')->get();
        $rows = [];

        foreach ($stripe as $subscription) {
            $live = in_array($subscription->stripe_status, ['active', 'trialing', 'past_due'], true)
                || ($subscription->stripe_status === 'canceled' && $subscription->ends_at?->isFuture());
            if (! $live && ! $this->isLatestForProfile($subscription->billing_profile_id, $subscription->id, $stripe)) {
                continue;
            }
            $prices = collect([$subscription->stripe_price])->merge($subscription->items->pluck('stripe_price'))
                ->filter(fn ($price): bool => is_string($price) && $price !== '')->unique();
            $mappings = PlanStripePrice::query()->whereIn('stripe_price_id', $prices)->get()->keyBy('stripe_price_id');
            $mapping = $prices->map(fn ($price) => $mappings[$price] ?? null)->first(fn ($entry) => $entry !== null);
            $verified = $mapping !== null && $mapping->verified_at !== null && $mapping->unit_amount !== null;
            $rows[] = [
                'id' => $subscription->id,
                'profileId' => $subscription->billing_profile_id,
                'provider' => 'stripe',
                'canCancel' => false,
                'canRefresh' => false,
                'isEffective' => $effective instanceof Subscription && $effective->is($subscription),
                'status' => $subscription->stripe_status,
                'price' => $subscription->stripe_price,
                'interval' => $mapping?->interval,
                'baseAmount' => $verified ? $mapping->unit_amount : null,
                'currency' => $verified ? $mapping->currency : null,
                'trialEndsAt' => $subscription->trial_ends_at?->toISOString(),
                'endsAt' => $subscription->ends_at?->toISOString(),
                'onGracePeriod' => $subscription->ends_at !== null && $subscription->ends_at->isFuture()
                    && in_array($subscription->stripe_status, ['active', 'canceled'], true),
            ];
        }

        foreach ($paypal as $subscription) {
            $live = in_array($subscription->status, ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'], true);
            if (! $live && ! $this->isLatestForProfile($subscription->billing_profile_id, $subscription->id, $paypal)) {
                continue;
            }
            $rows[] = [
                'id' => $subscription->id,
                'profileId' => $subscription->billing_profile_id,
                'provider' => 'paypal',
                'canCancel' => $this->paypal->configured() && in_array($subscription->status, ['ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'], true),
                'canRefresh' => in_array($subscription->status, ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'], true),
                'isEffective' => $effective instanceof PayPalSubscription && $effective->is($subscription),
                'status' => $subscription->status,
                'price' => null,
                'interval' => $subscription->price->interval,
                'baseAmount' => $subscription->price->unit_amount,
                'currency' => $subscription->price->currency,
                'trialEndsAt' => null,
                'endsAt' => null,
                'onGracePeriod' => false,
            ];
        }

        usort($rows, fn (array $left, array $right): int => [$left['profileId'], $right['id']] <=> [$right['profileId'], $left['id']]);

        return $rows;
    }

    private function isLatestForProfile(int $profileId, int $id, Collection $rows): bool
    {
        return (int) $rows->where('billing_profile_id', $profileId)->max('id') === $id;
    }
}
