<?php

namespace App\Services\Billing;

use App\Models\BillingHealthRecord;
use App\Models\BillingPlanOverride;
use App\Models\PayPalSubscription;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Subscription;

final class EffectiveAccountPlan
{
    public function __construct(private readonly PlanCatalogPresenter $catalog) {}

    /** @return array{plan: Plan, source: string, override: BillingPlanOverride|null, subscription: Subscription|PayPalSubscription|null} */
    public function for(User $owner): array
    {
        $this->recordStripeHealth((int) $owner->getKey());
        $winner = $this->selection((int) $owner->getKey())->first();

        if ($winner === null) {
            return ['plan' => Plan::query()->where('code', 'free')->firstOrFail(), 'source' => 'free', 'override' => null, 'subscription' => null];
        }

        return [
            'plan' => Plan::query()->findOrFail($winner->plan_id),
            'source' => $winner->source,
            'override' => $winner->override_id === null ? null : BillingPlanOverride::query()->with('plan')->findOrFail($winner->override_id),
            'subscription' => $winner->stripe_subscription_id !== null
                ? Subscription::query()->findOrFail($winner->stripe_subscription_id)
                : ($winner->paypal_subscription_id === null ? null : PayPalSubscription::query()->with('price.plan')->findOrFail($winner->paypal_subscription_id)),
        ];
    }

    public function selection(?int $ownerId = null): Builder
    {
        $overrideWins = "ov.override_id IS NOT NULL AND NOT (COALESCE(bp.is_primary, 0) = 1 AND ov.override_source = 'owner_free' AND (sp.plan_id IS NOT NULL OR pp.plan_id IS NOT NULL))";
        $profiles = DB::table('billing_profiles as bp')
            ->leftJoinSub($this->latestOverrides($ownerId), 'ov', 'ov.billing_profile_id', '=', 'bp.id')
            ->leftJoinSub($this->latestStripe($ownerId), 'sp', 'sp.billing_profile_id', '=', 'bp.id')
            ->leftJoinSub($this->latestPayPal($ownerId), 'pp', 'pp.billing_profile_id', '=', 'bp.id')
            ->selectRaw('bp.user_id, bp.id AS billing_profile_id, COALESCE(bp.is_primary, 0) AS is_primary')
            ->selectRaw("CASE WHEN {$overrideWins} THEN ov.plan_id WHEN sp.plan_id IS NOT NULL THEN sp.plan_id ELSE pp.plan_id END AS plan_id")
            ->selectRaw("CASE WHEN {$overrideWins} THEN ov.override_source WHEN sp.plan_id IS NOT NULL THEN 'stripe' WHEN pp.plan_id IS NOT NULL THEN 'paypal' ELSE NULL END AS source")
            ->selectRaw("CASE WHEN {$overrideWins} THEN ov.override_id ELSE NULL END AS override_id")
            ->selectRaw("CASE WHEN NOT ({$overrideWins}) AND sp.plan_id IS NOT NULL THEN sp.stripe_subscription_id ELSE NULL END AS stripe_subscription_id")
            ->selectRaw("CASE WHEN NOT ({$overrideWins}) AND sp.plan_id IS NULL AND pp.plan_id IS NOT NULL THEN pp.paypal_subscription_id ELSE NULL END AS paypal_subscription_id")
            ->selectRaw("CASE WHEN COALESCE(bp.is_primary, 0) = 1 AND ({$overrideWins}) THEN 1 ELSE 0 END AS primary_override");
        if ($ownerId !== null) {
            $profiles->where('bp.user_id', $ownerId);
        }

        $plans = $this->catalog->ordered(Plan::query()->get());
        $freeId = (int) Plan::query()->where('code', 'free')->firstOrFail()->getKey();
        $case = 'CASE candidates.plan_id';
        $bindings = [$freeId];
        foreach ($plans as $rank => $plan) {
            $case .= ' WHEN ? THEN ?';
            $bindings[] = (int) $plan->getKey();
            $bindings[] = $rank + 1;
        }
        $case .= ' ELSE 0 END';
        $ranked = DB::query()->fromSub($profiles, 'candidates')
            ->whereNotNull('candidates.plan_id')
            ->select('candidates.*')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY candidates.user_id ORDER BY candidates.primary_override DESC, CASE WHEN candidates.plan_id = ? THEN 0 ELSE 1 END DESC, {$case} DESC, candidates.is_primary DESC, candidates.billing_profile_id DESC) AS account_rank", $bindings);

        $winners = DB::query()->fromSub($ranked, 'ranked_accounts')
            ->where('account_rank', 1)
            ->select('user_id', 'plan_id', 'source', 'billing_profile_id', 'override_id', 'stripe_subscription_id', 'paypal_subscription_id');

        return DB::query()->fromSub($winners, 'account_plan_selection');
    }

    private function latestOverrides(?int $ownerId): Builder
    {
        $rows = DB::table('workspace_plan_overrides as o')
            ->whereNull('o.revoked_at')
            ->where(fn ($query) => $query->whereNull('o.starts_at')->orWhere('o.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('o.expires_at')->orWhere('o.expires_at', '>', now()))
            ->selectRaw('o.id AS override_id, o.billing_profile_id, o.plan_id, o.source AS override_source')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY o.billing_profile_id ORDER BY CASE WHEN o.starts_at IS NULL THEN 1 ELSE 0 END, o.starts_at DESC, o.id DESC) AS row_rank');
        $this->scopeOwner($rows, 'o.billing_profile_id', $ownerId);

        return DB::query()->fromSub($rows, 'ranked_overrides')->where('row_rank', 1);
    }

    private function latestStripe(?int $ownerId): Builder
    {
        $rows = DB::table('subscriptions as s')
            ->leftJoin('plan_stripe_prices as direct', 'direct.stripe_price_id', '=', 's.stripe_price')
            ->where(fn ($query) => $query->whereIn('s.stripe_status', ['active', 'trialing'])
                ->orWhere(fn ($grace) => $grace->whereNotNull('s.ends_at')->where('s.ends_at', '>', now())))
            ->selectRaw('s.id AS stripe_subscription_id, s.billing_profile_id')
            ->selectRaw('COALESCE(direct.plan_id, (SELECT item_price.plan_id FROM subscription_items AS item INNER JOIN plan_stripe_prices AS item_price ON item_price.stripe_price_id = item.stripe_price WHERE item.subscription_id = s.id ORDER BY item.id ASC LIMIT 1)) AS plan_id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY s.billing_profile_id ORDER BY s.created_at DESC, s.id DESC) AS row_rank');
        $this->scopeOwner($rows, 's.billing_profile_id', $ownerId);

        return DB::query()->fromSub($rows, 'ranked_stripe')->where('row_rank', 1);
    }

    private function latestPayPal(?int $ownerId): Builder
    {
        $rows = DB::table('paypal_subscriptions as p')
            ->join('plan_paypal_prices as price', 'price.id', '=', 'p.plan_paypal_price_id')
            ->where('p.status', 'ACTIVE')
            ->where(fn ($query) => $query->where('price.unit_amount', 0)
                ->orWhere(fn ($paid) => $paid->whereNotNull('p.last_paid_at')->where('p.next_billing_at', '>', now())))
            ->selectRaw('p.id AS paypal_subscription_id, p.billing_profile_id, price.plan_id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY p.billing_profile_id ORDER BY p.id DESC) AS row_rank');
        $this->scopeOwner($rows, 'p.billing_profile_id', $ownerId);

        return DB::query()->fromSub($rows, 'ranked_paypal')->where('row_rank', 1);
    }

    private function scopeOwner(Builder $query, string $profileColumn, ?int $ownerId): void
    {
        if ($ownerId !== null) {
            $query->whereIn($profileColumn, DB::table('billing_profiles')->where('user_id', $ownerId)->select('id'));
        }
    }

    private function recordStripeHealth(int $ownerId): void
    {
        foreach ($this->latestStripe($ownerId)->get() as $row) {
            if ($row->plan_id !== null) {
                BillingHealthRecord::query()->where('billing_profile_id', $row->billing_profile_id)
                    ->where('type', 'unmapped_stripe_price')->whereNull('resolved_at')->update(['resolved_at' => now()]);

                continue;
            }
            $subscription = Subscription::query()->findOrFail($row->stripe_subscription_id);
            $prices = collect([$subscription->stripe_price])
                ->merge($subscription->items->sortBy('id')->pluck('stripe_price'))
                ->filter(fn (mixed $price): bool => is_string($price) && $price !== '')->unique()->values();
            BillingHealthRecord::query()->updateOrCreate([
                'billing_profile_id' => $row->billing_profile_id,
                'type' => 'unmapped_stripe_price',
                'stripe_price' => mb_substr($prices->implode(','), 0, 191),
            ], [
                'details' => ['subscription_id' => $subscription->getKey(), 'subscription_status' => $subscription->stripe_status, 'prices' => $prices->all()],
                'resolved_at' => null,
            ]);
        }
    }
}
