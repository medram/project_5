<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlatformPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminBillingOverrideRequest;
use App\Http\Requests\Admin\AdminBillingSubscriptionRequest;
use App\Http\Requests\Admin\AdminOverrideRevokeRequest;
use App\Models\BillingPlanOverride;
use App\Models\Plan;
use App\Models\PlanStripePrice;
use App\Models\User;
use App\Services\Billing\BillingPlanOverrides;
use App\Services\Billing\EffectiveAccountPlan;
use App\Services\Billing\PayPalReadiness;
use App\Services\Billing\PayPalSubscriptions;
use App\Services\Billing\StripeReadiness;
use App\Services\Platform\AdminAudit;
use App\Services\Platform\PlatformAuthorization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Cashier\Subscription;
use Throwable;

class AdminSubscriptionController extends Controller
{
    public function __construct(
        private readonly EffectiveAccountPlan $effectivePlan,
        private readonly BillingPlanOverrides $overrides,
        private readonly PayPalSubscriptions $paypal,
        private readonly PayPalReadiness $paypalReadiness,
        private readonly StripeReadiness $readiness,
        private readonly PlatformAuthorization $authorization,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['q'] ?? ''));
        $now = now();
        $query = User::query()
            ->with([
                'billingProfiles' => fn ($profiles) => $profiles->orderBy('id'),
                'billingProfiles.planOverrides' => fn ($overrides) => $overrides
                    ->with('plan:id,code,name')->orderByRaw('expires_at IS NULL, expires_at asc')->orderByDesc('id'),
                'billingProfiles.subscriptions' => fn ($subscriptions) => $subscriptions->orderByDesc('created_at')->orderByDesc('id'),
                'billingProfiles.paypalSubscriptions' => fn ($subscriptions) => $subscriptions->with('price')->orderByDesc('id'),
            ])
            ->withCount('ownedWorkspaces');
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn (Builder $accounts) => $accounts
                ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('ownedWorkspaces', fn ($workspaces) => $workspaces->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])));
        }

        $accounts = $query->orderBy('id')->paginate(20)->withQueryString()
            ->through(fn (User $account): array => $this->accountRow($account, $now));

        return Inertia::render('admin/subscriptions/index', [
            'accounts' => $accounts,
            'filters' => ['q' => $search],
            'plans' => Plan::query()->where('is_active', true)->orderBy('monthly_price')
                ->get(['code', 'name'])->map(fn (Plan $plan): array => ['code' => $plan->code, 'name' => $plan->name])->all(),
            'sources' => BillingPlanOverrides::SOURCES,
            'readiness' => ['configured' => $this->readiness->configured(), 'missing' => $this->readiness->missing()],
        ]);
    }

    public function cancel(AdminBillingSubscriptionRequest $request, User $user): RedirectResponse
    {
        $this->assertProviderManagement($request);
        $provider = $request->validated('provider');
        if ($provider === 'paypal') {
            $this->paypal->cancel($user, (int) $request->validated('subscription_id'));
            $this->record($request, $user, 'cancel_subscription', ['provider' => 'paypal', 'provider_status' => 'CANCELLED']);

            return back(fallback: route('admin.subscriptions.index'));
        }

        $this->assertStripeReady();
        $subscription = $this->stripeSubscription($user, (int) $request->validated('subscription_id'));
        if ($subscription->ends_at !== null) {
            throw ValidationException::withMessages(['provider' => 'This subscription is already scheduled to end.']);
        }
        try {
            $subscription->cancel();
        } catch (Throwable) {
            throw ValidationException::withMessages(['provider' => 'Stripe did not accept the cancellation. Check provider readiness and try again.']);
        }
        $this->record($request, $user, 'cancel_subscription', ['provider' => 'stripe', 'provider_status' => $subscription->stripe_status]);

        return back(fallback: route('admin.subscriptions.index'));
    }

    public function resume(AdminBillingSubscriptionRequest $request, User $user): RedirectResponse
    {
        $this->assertProviderManagement($request);
        if ($request->validated('provider') !== 'stripe') {
            throw ValidationException::withMessages(['provider' => 'Only Stripe subscriptions can be resumed.']);
        }
        $this->assertStripeReady();
        $subscription = $this->stripeSubscription($user, (int) $request->validated('subscription_id'));
        if (! $subscription->onGracePeriod()) {
            throw ValidationException::withMessages(['provider' => 'This subscription is not within a restorable grace period.']);
        }
        try {
            $subscription->resume();
        } catch (Throwable) {
            throw ValidationException::withMessages(['provider' => 'Stripe did not accept the resume. Check provider readiness and try again.']);
        }
        $this->record($request, $user, 'resume_subscription', ['provider' => 'stripe', 'provider_status' => $subscription->stripe_status]);

        return back(fallback: route('admin.subscriptions.index'));
    }

    public function storeOverride(AdminBillingOverrideRequest $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_if($actor === null, 403);
        abort_unless($this->authorization->allows($actor, PlatformPermission::AdminBillingManage), 403);
        $validated = $request->validated();
        $plan = Plan::query()->where('code', $validated['plan'])->where('is_active', true)->sole();
        $expiresAt = isset($validated['expires_at'])
            ? CarbonImmutable::parse($validated['expires_at'], 'UTC')->endOfDay()
            : null;
        $override = $this->overrides->assign($user, $plan, $actor, $validated['source'], trim($validated['reason']), null, $expiresAt);

        if ($override->wasRecentlyCreated) {
            $this->audit->record($actor, PlatformPermission::AdminBillingManage, 'assign_override', $user, trim($validated['reason']), [
                'plan' => $plan->code, 'source' => $validated['source'], 'expires_at' => $expiresAt?->toDateString(), 'override_id' => $override->id,
            ]);
        }

        return back(fallback: route('admin.subscriptions.index'));
    }

    public function revokeOverride(AdminOverrideRevokeRequest $request, User $user, BillingPlanOverride $override): RedirectResponse
    {
        abort_unless((int) $override->billingProfile->user_id === (int) $user->getKey(), 404);
        $actor = $request->user();
        abort_if($actor === null, 403);
        abort_unless($this->authorization->allows($actor, PlatformPermission::AdminBillingManage), 403);
        $wasActive = $override->revoked_at === null;
        $this->overrides->revoke($override, $actor, trim($request->validated()['reason']));
        if ($wasActive) {
            $this->audit->record($actor, PlatformPermission::AdminBillingManage, 'revoke_override', $user, trim($request->validated()['reason']), ['override_id' => $override->id]);
        }

        return back(fallback: route('admin.subscriptions.index'));
    }

    /** @return array<string, mixed> */
    private function accountRow(User $account, mixed $now): array
    {
        $effective = $this->effectivePlan->for($account);
        $profiles = $account->billingProfiles;
        $providers = [];

        foreach ($profiles as $profile) {
            foreach ($profile->subscriptions as $subscription) {
                $live = in_array($subscription->stripe_status, ['active', 'trialing', 'past_due'], true)
                    || ($subscription->stripe_status === 'canceled' && $subscription->ends_at?->isFuture());
                if (! $live && (int) $profile->subscriptions->max('id') !== (int) $subscription->id) {
                    continue;
                }
                $prices = collect([$subscription->stripe_price])->merge($subscription->items->pluck('stripe_price'))->filter()->unique();
                $mapping = PlanStripePrice::query()->whereIn('stripe_price_id', $prices)->get()->keyBy('stripe_price_id')
                    ->map(fn (PlanStripePrice $price) => $price)->first(fn (?PlanStripePrice $price) => $price !== null);
                $providers[] = [
                    'id' => $subscription->id, 'profileId' => $profile->id, 'name' => 'stripe',
                    'configured' => $this->readiness->configured(), 'status' => $subscription->stripe_status,
                    'priceId' => $subscription->stripe_price,
                    'amount' => $mapping?->verified_at !== null ? $mapping?->unit_amount : null,
                    'currency' => $mapping?->verified_at !== null ? $mapping?->currency : null,
                    'interval' => $mapping?->interval, 'currentPeriodEnd' => null,
                    'endsAt' => $subscription->ends_at?->toISOString(),
                    'canCancel' => $subscription->ends_at === null && $this->readiness->configured(),
                    'canResume' => $subscription->ends_at !== null && $subscription->ends_at->isFuture() && $this->readiness->configured(),
                ];
            }
            foreach ($profile->paypalSubscriptions as $subscription) {
                $live = in_array($subscription->status, ['APPROVAL_PENDING', 'APPROVED', 'ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'], true);
                if (! $live && (int) $profile->paypalSubscriptions->max('id') !== (int) $subscription->id) {
                    continue;
                }
                $providers[] = [
                    'id' => $subscription->id, 'profileId' => $profile->id, 'name' => 'paypal',
                    'configured' => $this->paypalReadiness->configured(), 'status' => $subscription->status,
                    'priceId' => $subscription->price?->paypal_plan_id, 'amount' => $subscription->price?->unit_amount,
                    'currency' => $subscription->price?->currency, 'interval' => $subscription->price?->interval,
                    'currentPeriodEnd' => $subscription->next_billing_at?->toISOString(), 'endsAt' => null,
                    'canCancel' => $this->paypalReadiness->configured() && in_array($subscription->status, ['ACTIVE', 'SUSPENDED', 'PAYMENT_FAILED'], true),
                    'canResume' => false,
                ];
            }
        }
        usort($providers, fn (array $left, array $right): int => [$left['profileId'], $right['id']] <=> [$right['profileId'], $left['id']]);

        $activeOverrides = $profiles->flatMap->planOverrides
            ->filter(fn (BillingPlanOverride $override): bool => $override->revoked_at === null
                && ($override->starts_at === null || $override->starts_at->lessThanOrEqualTo($now))
                && ($override->expires_at === null || $override->expires_at->greaterThan($now)))
            ->values();

        return [
            'account' => ['id' => $account->id, 'name' => $account->name, 'email' => $account->email, 'workspacesCount' => (int) $account->owned_workspaces_count],
            'effectivePlan' => [
                'code' => $effective['plan']->code, 'name' => $effective['plan']->name,
                'source' => $effective['source'], 'overrideExpiresAt' => $effective['override']?->expires_at?->toISOString(),
            ],
            'providers' => $providers,
            'overrides' => $activeOverrides->map(fn (BillingPlanOverride $override): array => [
                'id' => $override->id,
                'plan' => $override->plan === null ? null : ['code' => $override->plan->code, 'name' => $override->plan->name],
                'source' => $override->source, 'reason' => $override->reason,
                'startsAt' => $override->starts_at?->toISOString(), 'expiresAt' => $override->expires_at?->toISOString(),
            ])->all(),
        ];
    }

    private function stripeSubscription(User $account, int $id): Subscription
    {
        return Subscription::query()->whereIn('billing_profile_id', $account->billingProfiles()->select('id'))
            ->findOrFail($id);
    }

    private function assertProviderManagement(Request $request): void
    {
        $actor = $request->user();
        abort_if($actor === null, 403);
        abort_unless($this->authorization->allows($actor, PlatformPermission::AdminBillingManage), 403);
    }

    private function assertStripeReady(): void
    {
        if (! $this->readiness->configured()) {
            throw ValidationException::withMessages(['provider' => 'Stripe is not configured; provider actions are disabled.']);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function record(Request $request, User $account, string $action, array $metadata): void
    {
        $actor = $request->user();
        abort_if($actor === null, 403);
        $this->audit->record($actor, PlatformPermission::AdminBillingManage, $action, $account, null, $metadata);
    }
}
