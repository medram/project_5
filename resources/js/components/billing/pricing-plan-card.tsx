import { Link } from '@inertiajs/react';
import { Check, Minus } from 'lucide-react';
import type { ReactNode } from 'react';
import { limitLabel } from '@/components/billing/usage-metrics';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Separator } from '@/components/ui/separator';
import { pricingRate } from '@/lib/public-pricing';
import { login, register } from '@/routes';
import { index as billingIndex } from '@/routes/billing';
import type {
    BillingInterval,
    BillingPlan,
    PlanLimits,
    PricingPageProps,
} from '@/types/billing';

type PricingPlanCardProps = {
    plan: BillingPlan;
    interval: BillingInterval;
    current: boolean;
    isAuthenticated: boolean;
    registrationEnabled: boolean;
    canManageBilling: boolean;
    billingEnabled: boolean;
    checkoutReady: PricingPageProps['checkoutReady'];
    showDomains: boolean;
    showPixels: boolean;
};

const features: Array<{
    key: keyof PlanLimits;
    singular: string;
    plural: string;
}> = [
    { key: 'links', singular: 'short link', plural: 'short links' },
    { key: 'bio_pages', singular: 'bio page', plural: 'bio pages' },
    { key: 'qr_campaigns', singular: 'direct QR campaign', plural: 'direct QR campaigns' },
    { key: 'link_pages', singular: 'link page', plural: 'link pages' },
    { key: 'folders', singular: 'folder', plural: 'folders' },
    { key: 'domains', singular: 'custom domain', plural: 'custom domains' },
    { key: 'pixels', singular: 'tracking pixel', plural: 'tracking pixels' },
    { key: 'members', singular: 'workspace member', plural: 'workspace members' },
];

export function PricingPlanCard({
    plan,
    interval,
    current,
    isAuthenticated,
    registrationEnabled,
    canManageBilling,
    billingEnabled,
    checkoutReady,
    showDomains,
    showPixels,
}: PricingPlanCardProps) {
    const rate = pricingRate(plan, interval);
    const canCheckout =
        billingEnabled &&
        rate.kind !== 'unavailable' &&
        ((checkoutReady.stripe && plan.checkout[interval]) ||
            (checkoutReady.paypal && plan.paypalCheckout[interval]));
    let action: ReactNode;

    if (current) {
        action = <Badge variant="secondary">Current plan</Badge>;
    } else if (isAuthenticated && !canManageBilling) {
        action = <p>Only workspace owners can change plans</p>;
    } else if (plan.code === 'free') {
        const label = isAuthenticated
            ? 'Manage in billing'
            : registrationEnabled
              ? 'Get started'
              : 'Log in';
        const href = isAuthenticated
            ? billingIndex()
            : registrationEnabled
              ? register()
              : login();
        action = (
            <Button asChild variant={plan.featured ? 'default' : 'outline'} className="min-h-11 w-full whitespace-normal">
                <Link href={href} aria-label={`${label}: ${plan.name}`}>
                    {label}
                </Link>
            </Button>
        );
    } else if (!canCheckout) {
        action = <p>Checkout unavailable</p>;
    } else {
        const label = isAuthenticated ? 'Manage in billing' : 'Sign in to choose';
        action = (
            <Button asChild variant={plan.featured ? 'default' : 'outline'} className="min-h-11 w-full whitespace-normal">
                <Link href={billingIndex()} aria-label={`${label}: ${plan.name}`}>
                    {label}
                </Link>
            </Button>
        );
    }

    return (
        <Card className="min-w-0 gap-0 py-6 md:row-span-4 md:grid md:grid-rows-subgrid md:py-4 lg:py-8">
            <CardHeader className="gap-3 px-6 md:px-4 lg:px-8">
                <div className="flex min-h-6 items-start">
                    {plan.featured && <Badge variant="secondary">Most popular</Badge>}
                </div>
                <CardTitle as="h2" className="text-xl break-words">{plan.name}</CardTitle>
                {plan.description && <CardDescription>{plan.description}</CardDescription>}
            </CardHeader>

            <CardContent className="px-6 pt-6 md:px-4 lg:px-8">
                {rate.kind === 'free' ? (
                    <p className="text-3xl font-semibold tabular-nums">Free</p>
                ) : rate.kind === 'unavailable' ? (
                    <p className="text-xl font-semibold">Price unavailable</p>
                ) : (
                    <>
                        <p>
                            <span className="text-3xl font-semibold tabular-nums">
                                {rate.kind === 'annual' && rate.approximate && (
                                    <><span className="sr-only">Approximately </span><span aria-hidden="true">≈</span></>
                                )}
                                {rate.amount}
                            </span>{' '}
                            <span className="text-sm text-muted-foreground">per month</span>
                        </p>
                        {rate.kind === 'annual' && (
                            <p className="mt-1 text-sm text-muted-foreground">
                                Billed as {rate.annualTotal} per year
                            </p>
                        )}
                    </>
                )}
            </CardContent>

            <CardContent className="flex min-h-11 items-center px-6 pt-6 text-sm text-muted-foreground md:px-4 lg:px-8">
                {action}
            </CardContent>

            <CardContent className="px-6 pt-6 md:px-4 lg:px-8">
                <Separator />
                <h3 className="mt-6 text-sm font-semibold">What’s included</h3>
                <ul className="mt-4 flex flex-col gap-3 text-sm">
                    {features.map(({ key, singular, plural }) => {
                        if ((key === 'domains' && !showDomains) || (key === 'pixels' && !showPixels)) return null;
                        const value = plan.limits[key];
                        const label = value === null
                            ? `${limitLabel(key, value)} ${plural}`
                            : value === 0
                              ? `No ${plural}`
                              : `Up to ${limitLabel(key, value)} ${value === 1 ? singular : plural}`;
                        const Icon = value === 0 ? Minus : Check;
                        return (
                            <li key={key} className="flex items-start gap-2">
                                <Icon aria-hidden="true" className={value === 0 ? 'mt-0.5 size-4 shrink-0 text-muted-foreground' : 'mt-0.5 size-4 shrink-0 text-primary'} />
                                <span>{label}</span>
                            </li>
                        );
                    })}
                </ul>
            </CardContent>
        </Card>
    );
}
