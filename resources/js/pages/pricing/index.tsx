import { Head, Link, usePage } from '@inertiajs/react';
import { MessagesSquare } from 'lucide-react';
import { useState } from 'react';
import { PublicSiteFooter, PublicSiteHeader } from '@/components/platform/public-site-chrome';
import { PricingPlanCard } from '@/components/billing/pricing-plan-card';
import MaintenanceBanner from '@/components/platform/maintenance-banner';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
} from '@/components/ui/empty';
import { maxAnnualSavings } from '@/lib/public-pricing';
import { cn } from '@/lib/utils';
import { dashboard, home, login } from '@/routes';
import type { BillingInterval, PricingPageProps } from '@/types/billing';

export default function Pricing({
    plans,
    currentPlanCode,
    canManageBilling,
    annualDisplay,
    billingEnabled,
    checkoutReady,
}: PricingPageProps) {
    const { auth, platform } = usePage().props;
    const [selectedInterval, setSelectedInterval] = useState<BillingInterval>('year');
    const showAnnual =
        annualDisplay &&
        plans.some((plan) => plan.code !== 'free' && plan.annualPrice !== null);
    const interval = showAnnual ? selectedInterval : 'month';
    const savings = showAnnual ? maxAnnualSavings(plans) : 0;
    const registrationEnabled = platform?.visibility.registration ?? true;
    const emptyAction = auth.user
        ? { label: 'Dashboard', href: dashboard() }
        : platform?.homepage === 'pricing'
          ? { label: 'Log in', href: login() }
          : { label: 'Back to home', href: home() };

    return (
        <>
            <Head title={platform?.seo.pricingTitle ?? 'Pricing'} />
            <div className="flex min-h-screen flex-col bg-card text-foreground">
                <PublicSiteHeader />
                <MaintenanceBanner />

                <main id="main-content" tabIndex={-1} className="mx-auto w-full max-w-6xl flex-1 px-4 pt-8 pb-16 focus:outline-none sm:px-6 md:pt-15">
                    <div className="text-center">
                        <h1 className="text-3xl font-semibold tracking-tight text-balance md:text-4xl">
                            Choose a plan for your links and campaigns
                        </h1>
                        {showAnnual && (
                            <>
                                <fieldset className="mt-6 flex flex-wrap justify-center gap-x-6">
                                    <legend className="sr-only">Billing period</legend>
                                    <label className="flex min-h-11 cursor-pointer items-center gap-2">
                                        <input
                                            type="radio"
                                            name="billing-period"
                                            value="year"
                                            checked={selectedInterval === 'year'}
                                            onChange={() => setSelectedInterval('year')}
                                            className="size-4 accent-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        />
                                        <span>Annual</span>
                                        {savings > 0 && <span className="text-sm font-medium text-primary dark:text-foreground">Save up to {savings}%</span>}
                                    </label>
                                    <label className="flex min-h-11 cursor-pointer items-center gap-2">
                                        <input
                                            type="radio"
                                            name="billing-period"
                                            value="month"
                                            checked={selectedInterval === 'month'}
                                            onChange={() => setSelectedInterval('month')}
                                            className="size-4 accent-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                        />
                                        <span>Monthly</span>
                                    </label>
                                </fieldset>
                                <p role="status" className="sr-only">
                                    {interval === 'year' ? 'Annual prices shown' : 'Monthly prices shown'}
                                </p>
                            </>
                        )}
                    </div>

                    {plans.length > 0 ? (
                        <>
                            <div className={cn(
                                'mx-auto mt-10 grid gap-6 md:mt-18 md:gap-4 lg:gap-6',
                                plans.length === 1 && 'max-w-sm',
                                plans.length === 2 && 'md:grid-cols-2',
                                plans.length >= 3 && 'md:grid-cols-3',
                            )}>
                                {plans.map((plan) => (
                                    <PricingPlanCard
                                        key={plan.code}
                                        plan={plan}
                                        interval={interval}
                                        current={plan.code === currentPlanCode}
                                        isAuthenticated={!!auth.user}
                                        registrationEnabled={registrationEnabled}
                                        canManageBilling={canManageBilling}
                                        billingEnabled={billingEnabled}
                                        checkoutReady={checkoutReady}
                                        showDomains={platform?.capabilities.domains ?? true}
                                        showPixels={platform?.capabilities.pixels ?? true}
                                    />
                                ))}
                            </div>
                            <p className="mt-6 text-center text-sm text-muted-foreground">
                                Plan limits apply across all the workspaces you own. Invited members share the workspace owner's plan. Downgrading does not delete existing content.
                            </p>
                        </>
                    ) : (
                        <Empty className="mt-10 md:mt-18">
                            <EmptyHeader>
                                <EmptyTitle>No plans available</EmptyTitle>
                                <EmptyDescription>
                                    There are no workspace plans to compare right now.
                                </EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                <Button asChild className="min-h-11">
                                    <Link href={emptyAction.href}>{emptyAction.label}</Link>
                                </Button>
                            </EmptyContent>
                        </Empty>
                    )}

                    {platform?.visibility.contact && platform.supportEmail && (
                        <section className="mt-16 flex flex-col items-center gap-3 text-center md:mt-28">
                            <MessagesSquare aria-hidden="true" className="size-8 text-primary" />
                            <h2 className="text-xl font-semibold">Questions about plans?</h2>
                            <p className="text-sm text-muted-foreground">
                                Contact us for help choosing a workspace plan.
                            </p>
                            <Button asChild variant="outline" className="mt-2 min-h-11">
                                <a href={`mailto:${platform.supportEmail}`}>Contact us</a>
                            </Button>
                        </section>
                    )}
                </main>

                <PublicSiteFooter />
            </div>
        </>
    );
}
