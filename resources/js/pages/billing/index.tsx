import { Head, router, usePage } from '@inertiajs/react';
import { Check, CreditCard, ExternalLink } from 'lucide-react';
import { useRef, useState } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { formatMoney } from '@/lib/money';
import { checkout, portal } from '@/routes/billing';
import { abandon } from '@/routes/billing/checkout';
import { checkout as paypalCheckout, cancel as paypalCancel, refresh as paypalRefresh } from '@/routes/billing/paypal';
import { update as updatePlan } from '@/routes/billing/plan';
import type {
    BillingPageProps,
    BillingPlan,
    PlanLimits,
} from '@/types/billing';
import {
    limitLabel,
    metricIcons,
    UsageRow,
    usageOrder,
} from '@/components/billing/usage-metrics';

const planFeatureRows: Array<{
    key: keyof PlanLimits;
    singular: string;
    plural: string;
}> = [
    { key: 'links', singular: 'short link', plural: 'short links' },
    { key: 'link_pages', singular: 'link page', plural: 'link pages' },
    { key: 'domains', singular: 'custom domain', plural: 'custom domains' },
    {
        key: 'storage_bytes',
        singular: 'of retained media',
        plural: 'of retained media',
    },
];

function formatAmount(plan: BillingPlan, amount: number | null): string {
    if (amount === null) return 'Price unavailable';
    return plan.code === 'free' ? 'Free' : formatMoney(amount, plan.currency);
}

export default function BillingIndex({
    effectivePlan,
    effectiveSource,
    override,
    providerSubscriptions,
    plans,
    usage,
    canManageBilling,
    billing,
}: BillingPageProps) {
    const [processing, setProcessing] = useState(false);
    const [cancelId, setCancelId] = useState<number | null>(null);
    const [abandonId, setAbandonId] = useState<number | null>(null);
    const [portalProfileId, setPortalProfileId] = useState<number | null>(null);
    const effectiveSubscription = providerSubscriptions.find(
        (subscription) => subscription.isEffective,
    );
    const liveSubscriptions = providerSubscriptions.filter(
        (subscription) =>
            subscription.onGracePeriod ||
            !['canceled', 'incomplete_expired', 'CANCELLED', 'EXPIRED'].includes(
                subscription.status,
            ),
    );
    const errorRef = useRef<HTMLDivElement>(null);
    const { errors } = usePage().props;
    const billingErrors = Object.entries(errors);

    function focusErrors() {
        requestAnimationFrame(() => errorRef.current?.focus());
    }

    function startStripe(plan: string, interval: 'month' | 'year') {
        router.get(checkout.url({ plan, interval }), {}, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onError: focusErrors,
            onFinish: () => setProcessing(false),
        });
    }

    function startPayPal(plan: string, interval: 'month' | 'year') {
        router.post(paypalCheckout.url({ plan, interval }), {}, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onError: focusErrors,
            onFinish: () => setProcessing(false),
        });
    }

    function cancelPayPal(subscriptionId: number) {
        router.post(paypalCancel.url(), { subscription_id: subscriptionId }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: () => setCancelId(null),
            onError: focusErrors,
            onFinish: () => setProcessing(false),
        });
    }
    function refreshPayPal(subscriptionId: number) {
        router.post(paypalRefresh.url(), { subscription_id: subscriptionId }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onError: focusErrors,
            onFinish: () => setProcessing(false),
        });
    }

    function abandonCheckout(attemptId: number) {
        router.post(abandon.url(), { attempt_id: attemptId }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: () => setAbandonId(null),
            onError: focusErrors,
            onFinish: () => setProcessing(false),
        });
    }

    function openPortal(profileId: number) {
        setPortalProfileId(profileId);
        router.get(portal.url({ query: { profile_id: profileId } }), {}, {
            preserveScroll: true,
            onError: focusErrors,
            onFinish: () => setPortalProfileId(null),
        });
    }


    function selectFreePlan() {
        router.patch(
            updatePlan.url(),
            { plan: 'free' },
            { preserveScroll: true, onError: focusErrors },
        );
    }

    const providerManaged = effectiveSource === 'stripe' || effectiveSource === 'paypal';
    const subscriptionMessage = effectiveSubscription?.provider === 'paypal'
        ? 'Cancel the PayPal subscription before changing plans'
        : 'Manage the paid subscription in the Stripe portal before changing plans';
    const pendingCheckouts = billing.pendingCheckouts;
    const hasPendingCheckout = pendingCheckouts.length > 0;

    return (
        <>
            <Head title="Billing & usage" />

            <div className="mx-auto flex w-full max-w-7xl min-w-0 flex-col gap-5 px-5 pt-4 pb-10">
                <PageHeader
                    title="Plan and usage"
                    description={canManageBilling
                        ? 'One plan and one usage allowance across the workspaces you own.'
                        : "This workspace uses its owner's plan. Only the owner can view shared usage and manage billing."}
                />

                <div className="grid gap-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>Current plan</CardTitle>
                            <CardDescription>
                                Active workspace entitlement
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="flex items-baseline justify-between gap-4">
                                <p className="text-xl font-semibold">
                                    {effectivePlan.name}
                                </p>
                                <p className="text-sm tabular-nums">
                                    {providerManaged && effectiveSubscription
                                        ? effectiveSubscription.baseAmount != null &&
                                          effectiveSubscription.currency
                                            ? `${formatMoney(effectiveSubscription.baseAmount, effectiveSubscription.currency)}${effectiveSubscription.interval === 'year' ? '/yr' : effectiveSubscription.interval === 'month' ? '/mo' : ''}`
                                            : 'Price unavailable'
                                        : `${override ? 'Catalog price: ' : ''}${formatAmount(effectivePlan, effectivePlan.monthlyPrice)}${effectivePlan.monthlyPrice !== null && effectivePlan.code !== 'free' ? '/mo' : ''}`}
                                </p>
                            </div>

                            {liveSubscriptions.length > 1 && (
                                <p className="rounded-lg border border-warning/40 bg-warning/10 p-3 text-sm text-warning-soft-foreground">
                                    Multiple existing subscriptions are still billed
                                    separately. Manage each below before starting
                                    another.
                                </p>
                            )}

                            {providerSubscriptions.map((subscription) => (
                                <div
                                    key={`${subscription.provider}-${subscription.id}`}
                                    className="space-y-2 rounded-lg border p-3 text-sm"
                                >
                                    <p className="font-medium">
                                        {subscription.provider === 'paypal'
                                            ? 'PayPal'
                                            : 'Stripe'}{' '}
                                        status: {subscription.status}
                                        {subscription.isEffective
                                            ? ' · Current plan source'
                                            : ''}
                                    </p>
                                    {subscription.interval && (
                                        <p className="text-muted-foreground">
                                            Billing interval:{' '}
                                            {subscription.interval === 'year'
                                                ? 'Yearly'
                                                : 'Monthly'}
                                        </p>
                                    )}
                                    {subscription.baseAmount != null &&
                                        subscription.currency && (
                                            <p className="text-muted-foreground tabular-nums">
                                                {formatMoney(
                                                    subscription.baseAmount,
                                                    subscription.currency,
                                                )}
                                            </p>
                                        )}
                                    {subscription.endsAt && (
                                        <p className="text-muted-foreground">
                                            Access through{' '}
                                            {new Date(
                                                subscription.endsAt,
                                            ).toLocaleDateString()}
                                        </p>
                                    )}
                                    <div className="flex flex-wrap gap-2">
                                        {billing.portalReady &&
                                            canManageBilling &&
                                            subscription.provider ===
                                                'stripe' && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="max-sm:min-h-11"
                                                    disabled={processing}
                                                    onClick={() =>
                                                        openPortal(
                                                            subscription.profileId,
                                                        )
                                                    }
                                                >
                                                    <ExternalLink data-icon="inline-start" />
                                                    {portalProfileId ===
                                                    subscription.profileId
                                                        ? 'Opening portal…'
                                                        : 'Open Stripe billing portal'}
                                                </Button>
                                            )}
                                        {canManageBilling &&
                                            subscription.provider ===
                                                'paypal' &&
                                            subscription.canRefresh &&
                                            !hasPendingCheckout && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="max-sm:min-h-11"
                                                    disabled={processing}
                                                    onClick={() =>
                                                        refreshPayPal(
                                                            subscription.id,
                                                        )
                                                    }
                                                >
                                                    Refresh PayPal status
                                                </Button>
                                            )}
                                        {canManageBilling &&
                                            subscription.provider ===
                                                'paypal' &&
                                            subscription.canCancel && (
                                                <AlertDialog
                                                    open={
                                                        cancelId ===
                                                        subscription.id
                                                    }
                                                    onOpenChange={(open) =>
                                                        setCancelId(
                                                            open
                                                                ? subscription.id
                                                                : null,
                                                        )
                                                    }
                                                >
                                                    <AlertDialogTrigger asChild>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            className="max-sm:min-h-11"
                                                            disabled={processing}
                                                        >
                                                            Cancel PayPal
                                                            subscription now
                                                        </Button>
                                                    </AlertDialogTrigger>
                                                    <AlertDialogContent>
                                                        <AlertDialogHeader>
                                                            <AlertDialogTitle>
                                                                Cancel PayPal
                                                                subscription?
                                                            </AlertDialogTitle>
                                                            <AlertDialogDescription>
                                                                Cancellation
                                                                takes effect
                                                                immediately.
                                                                Your paid
                                                                subscription
                                                                access will end
                                                                once
                                                                cancellation is
                                                                confirmed.
                                                            </AlertDialogDescription>
                                                        </AlertDialogHeader>
                                                        {billingErrors.length >
                                                            0 && (
                                                            <div
                                                                ref={errorRef}
                                                                role="alert"
                                                                tabIndex={-1}
                                                                className="text-sm text-destructive"
                                                            >
                                                                {billingErrors.map(
                                                                    ([
                                                                        key,
                                                                        message,
                                                                    ]) => (
                                                                        <p
                                                                            key={
                                                                                key
                                                                            }
                                                                        >
                                                                            {
                                                                                message
                                                                            }
                                                                        </p>
                                                                    ),
                                                                )}
                                                            </div>
                                                        )}
                                                        <AlertDialogFooter>
                                                            <AlertDialogCancel
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                Keep
                                                                subscription
                                                            </AlertDialogCancel>
                                                            <AlertDialogAction
                                                                disabled={
                                                                    processing
                                                                }
                                                                onClick={(
                                                                    event,
                                                                ) => {
                                                                    event.preventDefault();
                                                                    cancelPayPal(
                                                                        subscription.id,
                                                                    );
                                                                }}
                                                            >
                                                                {processing
                                                                    ? 'Cancelling…'
                                                                    : 'Cancel subscription'}
                                                            </AlertDialogAction>
                                                        </AlertDialogFooter>
                                                    </AlertDialogContent>
                                                </AlertDialog>
                                            )}
                                    </div>
                                </div>
                            ))}

                            {override && (
                                <p className="text-sm text-muted-foreground">
                                    {override.reason}
                                    {override.expiresAt &&
                                        ` · expires ${new Date(
                                            override.expiresAt,
                                        ).toLocaleDateString()}`}
                                </p>
                            )}
                            {billingErrors.length > 0 && cancelId === null && abandonId === null && (
                                <div ref={errorRef} role="alert" tabIndex={-1} className="text-sm text-destructive">
                                    {billingErrors.map(([key, message]) => <p key={key}>{message}</p>)}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                    {pendingCheckouts.map((pendingCheckout) => (
                        <Card key={pendingCheckout.id}>
                            <CardHeader>
                                <CardTitle>A checkout is in progress</CardTitle>
                                <CardDescription>
                                    Finish or cancel your {pendingCheckout.provider === 'paypal' ? 'PayPal' : 'Stripe'} checkout before starting another.
                                </CardDescription>
                            </CardHeader>
                            {canManageBilling && (
                                <CardContent className="flex flex-wrap gap-2">
                                    {pendingCheckout.resumeUrl && (
                                        <Button asChild variant="outline" className="max-sm:min-h-11">
                                            <a href={pendingCheckout.resumeUrl}>Resume checkout</a>
                                        </Button>
                                    )}
                                    {pendingCheckout.provider === 'paypal' && pendingCheckout.paypalSubscriptionId !== null && (
                                        <Button type="button" variant="outline" className="max-sm:min-h-11" disabled={processing} onClick={() => refreshPayPal(pendingCheckout.paypalSubscriptionId as number)}>
                                            Refresh PayPal status
                                        </Button>
                                    )}
                                    <AlertDialog open={abandonId === pendingCheckout.id} onOpenChange={(open) => setAbandonId(open ? pendingCheckout.id : null)}>
                                        <AlertDialogTrigger asChild>
                                            <Button type="button" variant="outline" className="max-sm:min-h-11" disabled={processing}>Cancel checkout</Button>
                                        </AlertDialogTrigger>
                                        <AlertDialogContent>
                                            <AlertDialogHeader>
                                                <AlertDialogTitle>Cancel checkout?</AlertDialogTitle>
                                                <AlertDialogDescription>
                                                    This will cancel the checkout in progress. You can start a new checkout afterwards.
                                                </AlertDialogDescription>
                                            </AlertDialogHeader>
                                            {billingErrors.length > 0 && <div ref={errorRef} role="alert" tabIndex={-1} className="text-sm text-destructive">{billingErrors.map(([key, message]) => <p key={key}>{message}</p>)}</div>}
                                            <AlertDialogFooter>
                                                <AlertDialogCancel disabled={processing}>Keep checkout</AlertDialogCancel>
                                                <AlertDialogAction disabled={processing} onClick={(event) => { event.preventDefault(); abandonCheckout(pendingCheckout.id); }}>
                                                    {processing ? 'Cancelling…' : 'Cancel checkout'}
                                                </AlertDialogAction>
                                            </AlertDialogFooter>
                                        </AlertDialogContent>
                                    </AlertDialog>
                                </CardContent>
                            )}
                        </Card>
                    ))}

                    {!billing.checkoutReady && !billing.paypalReady && canManageBilling && (
                        <div className="rounded-xl border bg-card px-5 py-4">
                            <p className="text-sm">
                                Checkout is not available yet
                            </p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Payments have not been configured for this
                                environment. Existing limits still apply.
                            </p>
                        </div>
                    )}

                    {usage && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Usage across your workspaces</CardTitle>
                                <CardDescription>
                                    Downgrades keep existing resources; only new
                                    over-limit writes are blocked.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-3 md:grid-cols-2">
                                {usageOrder.map(({ key, noun }) => (
                                    <UsageRow
                                        key={key}
                                        metric={usage[key]}
                                        noun={noun}
                                        metricKey={key}
                                    />
                                ))}
                            </CardContent>
                        </Card>
                    )}

                    <div className="grid gap-4 xl:grid-cols-3">
                        {plans.map((plan) => {
                            const active = plan.code === effectivePlan.code;

                            return (
                                <Card key={plan.code} className="flex flex-col">
                                    <CardHeader>
                                        <div className="flex items-start justify-between gap-3">
                                            <div>
                                                <CardTitle>
                                                    {plan.name}
                                                </CardTitle>
                                                <CardDescription className="text-xs tabular-nums">
                                                    {plan.code === 'free'
                                                        ? 'No cost'
                                                        : `${formatAmount(plan, plan.monthlyPrice)}${plan.monthlyPrice === null ? '' : '/mo'}`}
                                                    {billing.annualDisplay &&
                                                        plan.code !== 'free' &&
                                                        ` · ${formatAmount(plan, plan.annualPrice)}${plan.annualPrice === null ? '' : '/yr'}`}
                                                </CardDescription>
                                            </div>
                                            {active && (
                                                <span className="text-xs text-muted-foreground">
                                                    Current plan
                                                </span>
                                            )}
                                        </div>
                                    </CardHeader>
                                    <CardContent className="flex-1 space-y-2 text-sm">
                                        {plan.description && (
                                            <p className="text-muted-foreground">
                                                {plan.description}
                                            </p>
                                        )}
                                        {planFeatureRows.map(
                                            ({ key, singular, plural }) => {
                                                const limit = plan.limits[key];
                                                const Icon = metricIcons[key];

                                                return (
                                                    <p
                                                        key={key}
                                                        className="flex items-center gap-2"
                                                    >
                                                        <Icon
                                                            className="size-4 shrink-0 text-muted-foreground"
                                                            aria-hidden="true"
                                                        />
                                                        <span className="font-medium tabular-nums">
                                                            {limitLabel(
                                                                key,
                                                                limit,
                                                            )}
                                                        </span>{' '}
                                                        {limit === 1
                                                            ? singular
                                                            : plural}
                                                    </p>
                                                );
                                            },
                                        )}
                                    </CardContent>
                                    <CardFooter className="flex flex-wrap gap-2">
                                        {active ? (
                                            <span className="flex items-center gap-2 text-sm text-muted-foreground">
                                                <Check
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                Active plan
                                            </span>
                                        ) : plan.code === 'free' ? (
                                            canManageBilling &&
                                            !billing.hasProviderSubscription && !hasPendingCheckout ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="max-sm:min-h-11"
                                                    onClick={selectFreePlan}
                                                >
                                                    <Check data-icon="inline-start" />
                                                    Select Free
                                                </Button>
                                            ) : (
                                                <span className="text-sm text-muted-foreground">
                                                    {hasPendingCheckout
                                                        ? 'Finish or cancel the checkout in progress'
                                                        : billing.hasProviderSubscription
                                                          ? subscriptionMessage
                                                          : 'Only workspace owners can change plans'}
                                                </span>
                                            )
                                        ) : canManageBilling &&
                                          billing.enabled &&
                                          !billing.hasProviderSubscription && !hasPendingCheckout ? (
                                            <div className="flex flex-wrap gap-2">
                                                {billing.checkoutReady && plan.checkout.month && (
                                                    <Button type="button" className="max-sm:min-h-11" disabled={processing} onClick={() => startStripe(plan.code, 'month')}>
                                                        <CreditCard data-icon="inline-start" />
                                                        Card monthly
                                                    </Button>
                                                )}
                                                {billing.annualDisplay && billing.checkoutReady && plan.checkout.year && (
                                                    <Button type="button" variant="outline" className="max-sm:min-h-11" disabled={processing} onClick={() => startStripe(plan.code, 'year')}>
                                                        <CreditCard data-icon="inline-start" />
                                                        Card yearly
                                                    </Button>
                                                )}
                                                {billing.paypalReady && plan.paypalCheckout.month && (
                                                    <Button type="button" variant="outline" className="max-sm:min-h-11" disabled={processing} onClick={() => startPayPal(plan.code, 'month')}>
                                                        {processing ? 'Opening checkout…' : 'PayPal monthly'}
                                                    </Button>
                                                )}
                                                {billing.annualDisplay && billing.paypalReady && plan.paypalCheckout.year && (
                                                    <Button type="button" variant="outline" className="max-sm:min-h-11" disabled={processing} onClick={() => startPayPal(plan.code, 'year')}>
                                                        {processing ? 'Opening checkout…' : 'PayPal yearly'}
                                                    </Button>
                                                )}
                                                {!((billing.checkoutReady && (plan.checkout.month || (billing.annualDisplay && plan.checkout.year))) ||
                                                    (billing.paypalReady && (plan.paypalCheckout.month || (billing.annualDisplay && plan.paypalCheckout.year)))) && (
                                                    <span className="text-sm text-muted-foreground">Price unavailable</span>
                                                )}
                                            </div>
                                        ) : (
                                            <span className="text-sm text-muted-foreground">
                                                {hasPendingCheckout
                                                    ? 'Finish or cancel the checkout in progress'
                                                    : billing.hasProviderSubscription
                                                      ? subscriptionMessage
                                                      : canManageBilling
                                                        ? 'Checkout is not configured'
                                                        : 'Only workspace owners can change plans'}
                                            </span>
                                        )}
                                    </CardFooter>
                                </Card>
                            );
                        })}
                    </div>
                </div>
            </div>
        </>
    );
}
