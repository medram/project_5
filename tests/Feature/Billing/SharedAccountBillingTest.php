<?php

namespace Tests\Feature\Billing;

use App\Models\BillingPlanOverride;
use App\Models\BillingProfile;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\BillingPlanOverrides;
use App\Services\Billing\EffectiveAccountPlan;
use App\Services\Billing\PaymentCheckout;
use App\Services\Billing\WorkspaceUsage;
use App\Services\Notifications\NotificationVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Cashier\Cashier;
use Tests\TestCase;

class SharedAccountBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_and_subscriptions_belong_to_the_account_profile(): void
    {
        $owner = User::factory()->create(['name' => 'Billing Owner', 'email' => 'owner@example.test']);
        $this->assertSame(BillingProfile::class, Cashier::$customerModel);
        $this->assertDatabaseCount('billing_profiles', 0);
        $team = Workspace::query()->create(['owner_id' => $owner->id, 'name' => 'Team', 'slug' => 'billing-team']);
        $this->assertDatabaseCount('billing_profiles', 0);
        $this->assertSame(2, $owner->ownedWorkspaces()->count());
        $this->assertTrue($owner->ownedWorkspaces()->whereKey($team->id)->exists());

        DB::transaction(function () use ($owner): void {
            $lockedOwner = User::query()->whereKey($owner->id)->lockForUpdate()->sole();
            $profile = BillingProfile::primaryFor($lockedOwner);
            $this->assertSame($profile->id, BillingProfile::primaryFor($lockedOwner)->id);
            $this->assertSame('Billing Owner', $profile->stripeName());
            $this->assertSame('owner@example.test', $profile->stripeEmail());
            $this->assertTrue($profile->owner->is($owner));
            $profile->subscriptions()->create([
                'type' => 'default', 'stripe_id' => 'sub_older', 'stripe_status' => 'active',
                'stripe_price' => 'price_old', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
            ]);
            $newer = $profile->subscriptions()->create([
                'type' => 'default', 'stripe_id' => 'sub_newer', 'stripe_status' => 'active',
                'stripe_price' => 'price_new', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->assertSame(['sub_newer', 'sub_older'], $profile->subscriptions()->pluck('stripe_id')->all());
            $this->assertTrue($newer->owner->is($profile));
            $this->assertSame(1, $lockedOwner->billingProfiles()->count());
        });
    }

    public function test_account_profile_owns_provider_and_override_history_without_a_workspace(): void
    {
        $owner = User::factory()->create();
        $this->assertTrue(class_exists(BillingPlanOverride::class));
        $profile = DB::transaction(fn () => BillingProfile::primaryFor(User::query()->whereKey($owner->id)->lockForUpdate()->sole()));
        $plan = Plan::query()->where('code', 'pro')->sole();
        $paypalPrice = DB::table('plan_paypal_prices')->insertGetId([
            'plan_id' => $plan->id, 'paypal_plan_id' => 'P-profile', 'interval' => 'month', 'currency' => 'USD',
            'unit_amount' => 2900, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paypal = $profile->paypalSubscriptions()->create([
            'plan_paypal_price_id' => $paypalPrice, 'custom_id' => '11111111-1111-4111-8111-111111111111',
            'paypal_subscription_id' => 'I-profile', 'status' => 'ACTIVE',
        ]);
        $attempt = $profile->checkoutAttempt()->create([
            'plan_id' => $plan->id, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => '22222222-2222-4222-8222-222222222222', 'provider_id' => 'I-pending',
            'approval_url' => 'https://example.test/approve',
        ]);
        $override = $profile->planOverrides()->create([
            'plan_id' => $plan->id, 'source' => 'manual', 'reason' => 'Account grant',
        ]);
        $health = $profile->billingHealthRecords()->create(['type' => 'unmapped_stripe_price']);

        $this->assertTrue($paypal->billingProfile->is($profile));
        $this->assertTrue($attempt->billingProfile->is($profile));
        $this->assertTrue($override->billingProfile->is($profile));
        $this->assertTrue($health->billingProfile->is($profile));
        $this->assertTrue($plan->overrides()->whereKey($override->id)->exists());
        foreach (['paypal_subscriptions', 'payment_checkout_attempts', 'workspace_plan_overrides', 'billing_health_records'] as $table) {
            $this->assertSame($profile->id, DB::table($table)->whereNull('workspace_id')->value('billing_profile_id'));
        }
    }

    public function test_account_override_deduplicates_only_equivalent_assignments_and_keeps_revocation_history(): void
    {
        $owner = User::factory()->create();
        $plan = Plan::query()->where('code', 'pro')->sole();
        $service = app(BillingPlanOverrides::class);

        $first = $service->assign($owner, $plan, $owner, 'support_grant', 'Initial grant.');
        $same = $service->assign($owner, $plan, $owner, 'support_grant', 'Initial grant.');
        $changed = $service->assign($owner, $plan, $owner, 'support_grant', 'Changed reason.');
        $futureStart = now()->addDay()->startOfSecond();
        $future = $service->assign($owner, $plan, $owner, 'promotion', 'Scheduled grant.', $futureStart);
        $sameFuture = $service->assign($owner, $plan, $owner, 'promotion', 'Scheduled grant.', $futureStart);
        $laterFuture = $service->assign($owner, $plan, $owner, 'promotion', 'Scheduled grant.', $futureStart->copy()->addDay());
        $service->revoke($changed, $owner, 'Grant ended.');

        $this->assertSame($first->id, $same->id);
        $this->assertNotSame($first->id, $changed->id);
        $this->assertSame($future->id, $sameFuture->id);
        $this->assertNotSame($future->id, $laterFuture->id);
        $this->assertNotNull($changed->fresh()->revoked_at);
        $this->assertSame($owner->id, $changed->fresh()->revoked_by_user_id);
        $this->assertSame('Grant ended.', $changed->fresh()->revocation_reason);
        $this->assertSame(1, $owner->billingProfiles()->where('is_primary', true)->count());
        $this->assertNull(DB::table('workspace_plan_overrides')->where('id', $first->id)->value('workspace_id'));
    }

    public function test_owner_plan_uses_the_highest_existing_provider_tier_and_falls_back(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $personal = $owner->personalWorkspace()->sole();
        $team = Workspace::query()->create(['owner_id' => $owner->id, 'name' => 'Other team', 'slug' => 'plan-team']);
        $pro = Plan::query()->where('code', 'pro')->sole();
        $business = Plan::query()->where('code', 'business')->sole();
        $business->update(['is_active' => false]);
        $this->mapStripePrice($pro, 'price_pro');
        $this->mapStripePrice($business, 'price_business');
        $first = $owner->billingProfiles()->create(['legacy_workspace_id' => 101]);
        $second = $owner->billingProfiles()->create(['legacy_workspace_id' => 102]);
        $first->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_pro', 'stripe_status' => 'active', 'stripe_price' => 'price_pro']);
        $higher = $second->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_business', 'stripe_status' => 'active', 'stripe_price' => 'price_business']);
        $resolver = app(EffectiveAccountPlan::class);

        $this->assertSame('business', $resolver->for($owner)['plan']->code);
        $this->assertSame($business->id, $resolver->selection($owner->id)->value('plan_id'));
        $this->assertSame($business->id, $resolver->selection()->where('user_id', $owner->id)->value('plan_id'));
        $this->assertSame('business', app(WorkspaceUsage::class)->planFor($personal)->code);
        $this->assertSame('business', app(WorkspaceUsage::class)->planFor($team)->code);
        $this->assertSame('free', $resolver->for($other)['plan']->code);
        $higher->update(['stripe_status' => 'canceled', 'ends_at' => now()->addDay()]);
        $this->assertSame('business', $resolver->for($owner)['plan']->code);
        $higher->update(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()]);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);

        $first->planOverrides()->create(['plan_id' => Plan::query()->where('code', 'free')->value('id'), 'source' => 'legacy_manual', 'reason' => 'Imported Free.']);
        $this->assertSame('free', $resolver->for($owner)['plan']->code);
        $higher->update(['stripe_status' => 'active', 'ends_at' => null]);
        $this->assertSame('business', $resolver->for($owner)['plan']->code);
        app(BillingPlanOverrides::class)->assign($owner, $pro, $owner, 'support_grant', 'Account grant.');
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
        $this->assertSame('support_grant', $resolver->for($owner)['source']);
    }

    public function test_primary_free_selection_does_not_suppress_a_later_verified_provider_plan(): void
    {
        $owner = User::factory()->create();
        $free = Plan::query()->where('code', 'free')->sole();
        $pro = Plan::query()->where('code', 'pro')->sole();
        app(BillingPlanOverrides::class)->assign($owner, $free, $owner, 'owner_free', 'Selected Free in billing.');
        $resolver = app(EffectiveAccountPlan::class);
        $this->assertSame('free', $resolver->for($owner)['plan']->code);
        $this->mapStripePrice($pro, 'price_confirmed');
        $profile = $owner->billingProfiles()->where('is_primary', true)->sole();
        $profile->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_confirmed', 'stripe_status' => 'active', 'stripe_price' => 'price_confirmed']);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
        $this->assertSame('stripe', $resolver->for($owner)['source']);
    }

    public function test_latest_unmapped_stripe_fails_closed_until_an_item_price_maps(): void
    {
        $owner = User::factory()->create();
        $pro = Plan::query()->where('code', 'pro')->sole();
        $this->mapStripePrice($pro, 'price_item');
        $profile = $owner->billingProfiles()->create(['legacy_workspace_id' => 103]);
        $profile->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_old_mapped', 'stripe_status' => 'active',
            'stripe_price' => 'price_item', 'created_at' => now()->subDay(),
        ]);
        $new = $profile->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_new_unmapped', 'stripe_status' => 'trialing',
            'stripe_price' => 'price_unknown', 'created_at' => now(),
        ]);
        $resolver = app(EffectiveAccountPlan::class);
        $this->assertSame('free', $resolver->for($owner)['plan']->code);
        $health = $profile->billingHealthRecords()->where('type', 'unmapped_stripe_price')->sole();
        $this->assertNull($health->resolved_at);
        $new->items()->create(['stripe_id' => 'si_mapped', 'stripe_product' => 'prod_mapped', 'stripe_price' => 'price_item']);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
        $this->assertNotNull($health->fresh()->resolved_at);
    }

    public function test_paid_paypal_requires_verified_payment_and_a_future_billing_date(): void
    {
        $owner = User::factory()->create();
        $pro = Plan::query()->where('code', 'pro')->sole();
        $profile = $owner->billingProfiles()->create(['legacy_workspace_id' => 104]);
        $price = DB::table('plan_paypal_prices')->insertGetId([
            'plan_id' => $pro->id, 'paypal_plan_id' => 'P-paid', 'interval' => 'month', 'currency' => 'USD',
            'unit_amount' => 2900, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $subscription = $profile->paypalSubscriptions()->create([
            'plan_paypal_price_id' => $price, 'custom_id' => '33333333-3333-4333-8333-333333333333',
            'paypal_subscription_id' => 'I-paid', 'status' => 'ACTIVE', 'next_billing_at' => now()->addDay(),
        ]);
        $resolver = app(EffectiveAccountPlan::class);
        $this->assertSame('free', $resolver->for($owner)['plan']->code);
        $subscription->update(['last_paid_at' => now()]);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
        $subscription->update(['next_billing_at' => now()->subSecond()]);
        $this->assertSame('free', $resolver->for($owner)['plan']->code);
        DB::table('plan_paypal_prices')->where('id', $price)->update(['unit_amount' => 0]);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
    }

    public function test_profile_ranking_uses_latest_active_override_and_stripe_price_precedence(): void
    {
        $owner = User::factory()->create();
        $pro = Plan::query()->where('code', 'pro')->sole();
        $business = Plan::query()->where('code', 'business')->sole();
        $this->mapStripePrice($pro, 'price_rank_pro');
        $this->mapStripePrice($business, 'price_rank_business');
        $profile = $owner->billingProfiles()->create(['legacy_workspace_id' => 105]);
        $stamp = now()->subHour()->startOfSecond();
        $profile->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_rank_old', 'stripe_status' => 'active',
            'stripe_price' => 'price_rank_business', 'created_at' => $stamp,
        ]);
        $latest = $profile->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_rank_new', 'stripe_status' => 'active',
            'stripe_price' => 'price_rank_pro', 'created_at' => $stamp,
        ]);
        $latest->items()->create(['stripe_id' => 'si_rank_first', 'stripe_product' => 'prod_a', 'stripe_price' => 'price_rank_business']);
        $latest->items()->create(['stripe_id' => 'si_rank_second', 'stripe_product' => 'prod_b', 'stripe_price' => 'price_rank_pro']);
        $resolver = app(EffectiveAccountPlan::class);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
        $latest->update(['stripe_price' => 'price_missing']);
        $this->assertSame('business', $resolver->for($owner)['plan']->code);
        $profile->planOverrides()->create(['plan_id' => $business->id, 'source' => 'manual', 'reason' => 'Null start.']);
        $profile->planOverrides()->create(['plan_id' => $pro->id, 'source' => 'manual', 'reason' => 'Started.', 'starts_at' => now()->subDay()]);
        $profile->planOverrides()->create(['plan_id' => $business->id, 'source' => 'manual', 'reason' => 'Future.', 'starts_at' => now()->addDay()]);
        $profile->planOverrides()->create(['plan_id' => $business->id, 'source' => 'manual', 'reason' => 'Expired.', 'starts_at' => now()->subHours(2), 'expires_at' => now()->subHour()]);
        $this->assertSame('pro', $resolver->for($owner)['plan']->code);
    }

    public function test_effective_plan_changes_notify_only_the_payer_with_a_safe_account_link(): void
    {
        $owner = User::factory()->create();
        $guest = User::factory()->create();
        $workspace = $owner->personalWorkspace()->sole();
        $workspace->members()->attach($guest->id, ['role' => 'admin']);
        $plan = Plan::query()->where('code', 'pro')->sole();
        $overrides = app(BillingPlanOverrides::class);
        $grant = $overrides->assign($owner, $plan, $owner, 'support_grant', 'Private grant.');

        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(0, $guest->notifications()->count());
        $notification = $owner->notifications()->sole();
        $visibility = app(NotificationVisibility::class);
        $this->assertSame(1, $visibility->query($owner)->count());
        $this->assertTrue($visibility->canView($owner, $notification));
        $this->assertFalse($visibility->canView($guest, $notification));
        $this->assertSame(route('notifications.index'), $visibility->present($notification)['href']);
        $this->assertSame('account', $notification->data['target_type']);
        $this->assertSame($owner->id, $notification->data['target_id']);
        $this->assertNull($notification->data['workspace_id']);
        $overrides->assign($owner, $plan, $owner, 'support_grant', 'Private grant.');
        $this->assertSame(1, $owner->notifications()->count());
        $overrides->revoke($grant, $owner, 'Ended.');
        $this->assertSame(2, $owner->notifications()->count());
        $this->assertTrue($owner->notifications()->get()->contains(fn ($item): bool => $item->data['body'] === 'Your account plan is now Free.'));
    }

    public function test_pending_checkout_blocks_all_provider_starts_across_owned_profiles(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $plan = Plan::query()->where('code', 'pro')->sole();
        $first = $owner->billingProfiles()->create(['legacy_workspace_id' => 201]);
        $second = $owner->billingProfiles()->create(['legacy_workspace_id' => 202]);
        $foreign = $other->billingProfiles()->create(['legacy_workspace_id' => 203]);
        $attempt = $first->checkoutAttempt()->create([
            'plan_id' => $plan->id, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => '44444444-4444-4444-8444-444444444444', 'provider_id' => 'I-blocker',
            'approval_url' => 'https://www.paypal.com/approve',
        ]);
        $foreign->checkoutAttempt()->create([
            'plan_id' => $plan->id, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => '55555555-5555-4555-8555-555555555555', 'provider_id' => 'I-foreign',
            'approval_url' => 'https://www.paypal.com/approve',
        ]);
        $second->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_blocker', 'stripe_status' => 'past_due', 'stripe_price' => 'price_other',
        ]);
        $checkout = app(PaymentCheckout::class);
        $this->assertSame([$attempt->id], $checkout->pending($owner)->pluck('id')->all());
        $this->assertTrue($checkout->hasSubscription($owner));
        try {
            $checkout->startStripe($owner, $plan, 'month', 'unused', []);
            $this->fail('An owner with a pending checkout must not start Stripe.');
        } catch (ValidationException $exception) {
            $this->assertSame('Resume or cancel the checkout already in progress before starting another.', $exception->errors()['billing'][0]);
        }
        $this->assertSame($attempt->id, $checkout->pending($owner)->sole()->id);
    }

    public function test_stripe_pending_is_satisfied_only_by_a_newer_sync_on_the_same_profile(): void
    {
        $owner = User::factory()->create();
        $plan = Plan::query()->where('code', 'pro')->sole();
        $first = $owner->billingProfiles()->create(['legacy_workspace_id' => 204]);
        $second = $owner->billingProfiles()->create(['legacy_workspace_id' => 205]);
        $attempt = $first->checkoutAttempt()->create([
            'plan_id' => $plan->id, 'provider' => 'stripe', 'interval' => 'month',
            'reference' => '66666666-6666-4666-8666-666666666666', 'provider_id' => 'cs_pending',
            'approval_url' => 'https://checkout.stripe.com/session',
        ]);
        $attempt->forceFill(['created_at' => now()->subDay()])->save();
        $second->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_other_profile', 'stripe_status' => 'canceled',
            'created_at' => now(),
        ]);
        $first->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_before_attempt', 'stripe_status' => 'canceled',
            'created_at' => now()->subDays(2),
        ]);
        $checkout = app(PaymentCheckout::class);
        $this->assertSame([$attempt->id], $checkout->pending($owner)->pluck('id')->all());
        $first->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_after_attempt', 'stripe_status' => 'canceled',
            'created_at' => now(),
        ]);
        $this->assertTrue($checkout->pending($owner)->isEmpty());
        $this->assertDatabaseHas('payment_checkout_attempts', ['id' => $attempt->id]);
    }

    public function test_billing_mutations_authorize_the_real_owner_before_validating_ids(): void
    {
        $owner = User::factory()->create();
        $impostor = User::factory()->create();
        $workspace = $owner->personalWorkspace()->sole();
        $workspace->members()->attach($impostor->id, ['role' => 'owner']);
        $impostor->forceFill(['current_workspace_id' => $workspace->id])->save();
        $this->actingAs($impostor);

        $this->patch('/account-settings/billing/plan', [])->assertForbidden();
        $this->post('/billing/checkout/abandon', [])->assertForbidden();
        $this->post('/billing/paypal/refresh', [])->assertForbidden();
        $this->post('/billing/paypal/cancel', [])->assertForbidden();
        $this->get('/billing/portal')->assertForbidden();
    }

    public function test_billing_actions_require_explicit_local_ids_and_reject_foreign_records(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $profile = $other->billingProfiles()->create(['legacy_workspace_id' => 301]);
        $plan = Plan::query()->where('code', 'pro')->sole();
        $attempt = $profile->checkoutAttempt()->create([
            'plan_id' => $plan->id, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => '77777777-7777-4777-8777-777777777777', 'provider_id' => 'I-other',
            'approval_url' => 'https://www.paypal.com/approve',
        ]);
        $price = DB::table('plan_paypal_prices')->insertGetId([
            'plan_id' => $plan->id, 'paypal_plan_id' => 'P-other', 'interval' => 'month', 'currency' => 'USD',
            'unit_amount' => 2900, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $subscription = $profile->paypalSubscriptions()->create([
            'plan_paypal_price_id' => $price, 'custom_id' => '88888888-8888-4888-8888-888888888888',
            'paypal_subscription_id' => 'I-other', 'status' => 'ACTIVE',
        ]);
        $this->actingAs($owner)->from('/account-settings/billing');

        $this->post('/billing/checkout/abandon', [])->assertSessionHasErrors('attempt_id');
        $this->post('/billing/paypal/refresh', [])->assertSessionHasErrors('subscription_id');
        $this->post('/billing/paypal/cancel', [])->assertSessionHasErrors('subscription_id');
        $this->get('/billing/portal')->assertSessionHasErrors('profile_id');
        $this->post('/billing/checkout/abandon', ['attempt_id' => $attempt->id])->assertNotFound();
        $this->post('/billing/paypal/refresh', ['subscription_id' => $subscription->id])->assertNotFound();
        $this->post('/billing/paypal/cancel', ['subscription_id' => $subscription->id])->assertNotFound();
        $this->get('/billing/portal?profile_id='.$profile->id)->assertNotFound();
        $this->assertDatabaseHas('payment_checkout_attempts', ['id' => $attempt->id]);
        $this->assertDatabaseHas('paypal_subscriptions', ['id' => $subscription->id, 'status' => 'ACTIVE']);
    }

    public function test_return_routes_show_the_signed_in_payers_plan_and_ignore_query_parameters(): void
    {
        $this->withoutVite();
        $payer = User::factory()->create();
        $other = User::factory()->create();
        $joined = $other->personalWorkspace()->sole();
        $joined->members()->attach($payer->id, ['role' => 'member']);
        $payer->forceFill(['current_workspace_id' => $joined->id])->save();
        $pro = Plan::query()->where('code', 'pro')->sole();
        $this->mapStripePrice($pro, 'price_return');
        $profile = $payer->billingProfiles()->create(['legacy_workspace_id' => 401]);
        $profile->subscriptions()->create([
            'type' => 'default', 'stripe_id' => 'sub_return', 'stripe_status' => 'active',
            'stripe_price' => 'price_return', 'created_at' => now()->subDay(),
        ]);

        $this->actingAs($payer)->get('/billing/checkout/success?session_id=fake')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('effectivePlan.code', 'pro')->where('effectiveSource', 'stripe')
            ->where('processing', false)->missing('sessionReturned'));
        $profile->checkoutAttempt()->create([
            'plan_id' => $pro->id, 'provider' => 'stripe', 'interval' => 'month',
            'reference' => '99999999-9999-4999-8999-999999999999', 'provider_id' => 'cs_pending_return',
            'approval_url' => 'https://checkout.stripe.com/return',
        ]);
        $this->get('/billing/checkout/success?session_id=fake')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('effectivePlan.code', 'pro')->where('processing', true));
        $this->actingAs($other)->get('/billing/checkout/success?session_id=fake')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('effectivePlan.code', 'free')->where('processing', true)->missing('sessionReturned'));
    }

    public function test_billing_page_redacts_account_data_from_invited_members(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $workspace = $owner->personalWorkspace()->sole();
        $workspace->members()->attach($member->id, ['role' => 'admin']);
        $member->forceFill(['current_workspace_id' => $workspace->id])->save();
        $pro = Plan::query()->where('code', 'pro')->sole();
        app(BillingPlanOverrides::class)->assign($owner, $pro, $owner, 'support_grant', 'Owner grant.');
        $profile = $owner->billingProfiles()->where('is_primary', true)->sole();
        $profile->checkoutAttempt()->create([
            'plan_id' => $pro->id, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'provider_id' => 'I-private',
            'approval_url' => 'https://www.paypal.com/private',
        ]);

        $this->actingAs($member)->get('/account-settings/billing')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('effectivePlan.code', 'pro')
            ->where('canManageBilling', false)
            ->where('effectiveSource', null)
            ->where('override', null)
            ->where('providerSubscriptions', [])
            ->where('usage', null)
            ->where('billing.pendingCheckouts', [])
            ->where('billing.hasProviderSubscription', false));
        $this->actingAs($owner)->get('/account-settings/billing')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canManageBilling', true)
            ->where('effectiveSource', 'support_grant')
            ->where('billing.pendingCheckouts.0.provider', 'paypal')
            ->where('billing.pendingCheckouts.0.resumeUrl', 'https://www.paypal.com/private')
            ->has('usage.links')
            ->missing('providerSubscription'));
    }

    private function mapStripePrice(Plan $plan, string $price): void
    {
        DB::table('plan_stripe_prices')->insert([
            'plan_id' => $plan->id, 'stripe_price_id' => $price, 'interval' => 'month', 'currency' => 'USD',
            'unit_amount' => $plan->monthly_price, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
