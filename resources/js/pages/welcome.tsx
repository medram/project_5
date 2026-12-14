import { Head, Link, usePage } from '@inertiajs/react';
import {
    ChartNoAxesCombined,
    Check,
    Crosshair,
    FileText,
    Folder,
    Globe2,
    Link2,
    PanelsTopLeft,
    QrCode,
    Webhook,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';
import { TrackingConsent } from '@/components/analytics/tracking-consent';
import { PublicTrackingPixels } from '@/components/analytics/public-tracking-pixels';
import MaintenanceBanner from '@/components/platform/maintenance-banner';
import PublicAdSlot from '@/components/platform/public-ad-slot';
import {
    PublicSiteFooter,
    PublicSiteHeader,
} from '@/components/platform/public-site-chrome';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { limitLabel } from '@/components/billing/usage-metrics';
import { maxAnnualSavings, pricingRate } from '@/lib/public-pricing';
import { cn } from '@/lib/utils';
import { dashboard, login, pricing, register } from '@/routes';
import type { BillingInterval, BillingPlan, PlanLimits } from '@/types/billing';

const emptyTrackingPixels = {
    page_view: [],
    button_click: [],
    lead_submit: [],
};

const heroChips = ['Short links', 'Bio pages', 'QR campaigns'];

const highlights: Array<{ icon: LucideIcon; title: string; copy: string }> = [
    {
        icon: Link2,
        title: 'Branded short links',
        copy: 'Memorable back-halves, folders, and your own domain.',
    },
    {
        icon: PanelsTopLeft,
        title: 'Bio and link pages',
        copy: 'A mobile-first page for your links, content, and calls to action.',
    },
    {
        icon: ChartNoAxesCombined,
        title: 'Click and scan insights',
        copy: 'See how links and QR campaigns perform, without a separate tool.',
    },
];

type Feature = {
    eyebrow: string;
    title: string;
    copy: string;
    bullets: string[];
    visual: 'links' | 'bio' | 'qr';
};

const features: Feature[] = [
    {
        eyebrow: 'Short links',
        title: 'Short URLs with room to work',
        copy: 'Customize each link, keep it organized, and send visitors to the right place from one workspace.',
        bullets: ['Custom back-halves', 'Folders and tags', 'Overlays and scheduling'],
        visual: 'links',
    },
    {
        eyebrow: 'Bio pages',
        title: 'One link for everything you share',
        copy: 'Build a mobile-first page with your links, text, images, and embeds, then update it whenever you need.',
        bullets: ['Content blocks', 'Appearance presets', 'Built-in insights'],
        visual: 'bio',
    },
    {
        eyebrow: 'QR campaigns',
        title: 'Turn any link into something scannable',
        copy: 'Create QR codes for links and pages, style them to match, and follow scans in the same place.',
        bullets: ['Custom style and logo', 'Access and scheduling', 'Scan insights'],
        visual: 'qr',
    },
];

const toolkit: Array<{
    icon: LucideIcon;
    title: string;
    copy: string;
    capability?: 'domains' | 'pixels';
}> = [
    {
        icon: Globe2,
        title: 'Custom domains',
        copy: 'Serve links and pages from a domain you own.',
        capability: 'domains',
    },
    {
        icon: Folder,
        title: 'Folders and tags',
        copy: 'Keep campaigns organized as the list grows.',
    },
    {
        icon: Crosshair,
        title: 'Tracking pixels',
        copy: 'Attach pixels to the links and pages you publish.',
        capability: 'pixels',
    },
    {
        icon: PanelsTopLeft,
        title: 'Overlays',
        copy: 'Add a banner or call to action over any destination.',
    },
    {
        icon: FileText,
        title: 'Link pages',
        copy: 'Publish lightweight campaign pages from the same workspace.',
    },
    {
        icon: Webhook,
        title: 'API keys and webhooks',
        copy: 'Automate link creation and receive click events.',
    },
];

const previewLinks = [
    { slug: 'launch', destination: 'example.com/product' },
    { slug: 'newsletter', destination: 'example.com/subscribe' },
    { slug: 'case-study', destination: 'example.com/work' },
];

const planHighlights: Array<{
    key: keyof PlanLimits;
    singular: string;
    plural: string;
}> = [
    { key: 'links', singular: 'short link', plural: 'short links' },
    { key: 'qr_campaigns', singular: 'QR campaign', plural: 'QR campaigns' },
    { key: 'bio_pages', singular: 'bio page', plural: 'bio pages' },
];

function PlanPrice({ plan, interval }: { plan: BillingPlan; interval: BillingInterval }) {
    const rate = pricingRate(plan, interval);

    if (rate.kind === 'free') {
        return <p className="text-3xl font-semibold tabular-nums">Free</p>;
    }

    if (rate.kind === 'unavailable') {
        return <p className="text-xl font-semibold">Price unavailable</p>;
    }

    return (
        <>
            <p>
                <span className="text-3xl font-semibold tabular-nums">
                    {rate.kind === 'annual' && rate.approximate && (
                        <>
                            <span className="sr-only">Approximately </span>
                            <span aria-hidden="true">≈</span>
                        </>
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
    );
}

function FeatureVisual({ kind }: { kind: Feature['visual'] }) {
    if (kind === 'links') {
        return (
            <div aria-hidden="true" className="rounded-3xl border bg-surface-secondary p-4 sm:p-6">
                <div className="rounded-2xl border bg-card p-3">
                    <div className="flex items-center gap-2 border-b pb-3">
                        <Link2 className="size-4 text-muted-foreground" strokeWidth={1.5} />
                        <span className="text-xs font-medium text-muted-foreground">Short links</span>
                    </div>
                    <div className="mt-2 flex flex-col gap-2">
                        {previewLinks.map((link) => (
                            <div key={link.slug} className="flex items-center justify-between gap-3 rounded-lg bg-surface-secondary px-3 py-2">
                                <div className="min-w-0">
                                    <p className="truncate text-sm font-medium">go.example/{link.slug}</p>
                                    <p className="truncate text-xs text-muted-foreground">{link.destination}</p>
                                </div>
                                <Check className="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                            </div>
                        ))}
                    </div>
                </div>
                <div className="mt-3 flex flex-wrap gap-2">
                    <span className="rounded-full bg-card px-3 py-1 text-xs text-muted-foreground">folder: Launch</span>
                    <span className="rounded-full bg-card px-3 py-1 text-xs text-muted-foreground">overlay on</span>
                </div>
            </div>
        );
    }

    if (kind === 'bio') {
        return (
            <div aria-hidden="true" className="flex justify-center rounded-3xl border bg-surface-secondary p-4 sm:p-6">
                <div className="w-full max-w-xs rounded-2xl border bg-card p-5">
                    <div className="flex flex-col items-center gap-1 text-center">
                        <span className="flex size-12 items-center justify-center rounded-full bg-surface-secondary text-sm font-semibold">AS</span>
                        <p className="mt-2 text-sm font-semibold">Acme Studio</p>
                        <p className="text-xs text-muted-foreground">Design and film</p>
                    </div>
                    <div className="mt-5 flex flex-col gap-2 text-sm">
                        <span className="rounded-lg border px-3 py-2 text-center">Latest work</span>
                        <span className="rounded-lg border px-3 py-2 text-center">Newsletter</span>
                        <span className="rounded-lg border px-3 py-2 text-center">Book a call</span>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div aria-hidden="true" className="flex flex-col items-center justify-center gap-3 rounded-3xl border bg-surface-secondary p-6 sm:p-10">
            <div className="rounded-2xl border bg-card p-5">
                <QrCode className="size-28 text-foreground sm:size-32" strokeWidth={1.25} />
            </div>
            <p className="text-sm font-medium">Scan to open</p>
            <div className="flex flex-wrap justify-center gap-2">
                <span className="rounded-full bg-card px-3 py-1 text-xs text-muted-foreground">colors</span>
                <span className="rounded-full bg-card px-3 py-1 text-xs text-muted-foreground">logo</span>
                <span className="rounded-full bg-card px-3 py-1 text-xs text-muted-foreground">margin</span>
            </div>
        </div>
    );
}

export default function Welcome() {
    const { auth, platform } = usePage().props;
    const { plans, annualDisplay } = usePage<{
        plans: BillingPlan[];
        annualDisplay: boolean;
    }>().props;
    const { trackingConsent, privacyUrl, canGrantConsent } = usePage<{
        trackingConsent: 'granted' | 'denied' | null;
        privacyUrl: string | null;
        canGrantConsent: boolean;
    }>().props;
    const t = useTranslation();
    const [selectedInterval, setSelectedInterval] = useState<BillingInterval>('year');
    const showAnnual =
        annualDisplay &&
        plans.some((plan) => plan.code !== 'free' && plan.annualPrice !== null);
    const interval = showAnnual ? selectedInterval : 'month';
    const savings = showAnnual ? maxAnnualSavings(plans) : 0;
    const registrationEnabled = platform?.visibility.registration ?? true;
    const pricingVisible = (platform?.visibility.pricing ?? true) && plans.length > 0;
    const primaryAction = auth.user
        ? { label: t('Open dashboard'), href: dashboard() }
        : registrationEnabled
          ? { label: t('Get started'), href: register() }
          : { label: t('Log in'), href: login() };

    return (
        <>
            <Head
                title={platform?.seo.homeTitle ?? platform?.seo.title ?? 'Welcome'}
            />
            <PublicTrackingPixels
                pixels={emptyTrackingPixels}
                consent={trackingConsent}
            >
                {null}
            </PublicTrackingPixels>
            <div className="flex min-h-screen flex-col bg-card text-foreground">
                <PublicSiteHeader />
                <MaintenanceBanner />
                <div className="mx-auto w-full max-w-6xl px-4 sm:px-6">
                    <PublicAdSlot slot="header" consent={trackingConsent} />
                </div>

                <main id="main-content" tabIndex={-1} className="mx-auto w-full max-w-6xl flex-1 px-4 focus:outline-none sm:px-6">
                    <section className="grid items-center gap-10 py-12 md:py-20 lg:grid-cols-[1.05fr_1fr] lg:gap-14">
                        <div className="flex min-w-0 flex-col items-start gap-6">
                            <div className="inline-flex flex-wrap items-center gap-2 rounded-full border bg-surface-secondary px-4 py-2 text-xs font-medium text-muted-foreground">
                                {heroChips.map((chip, index) => (
                                    <span key={chip} className="inline-flex items-center gap-2">
                                        {index > 0 && <span aria-hidden="true" className="size-1 rounded-full bg-border" />}
                                        {t(chip)}
                                    </span>
                                ))}
                            </div>
                            <h1 className="max-w-xl text-4xl leading-[1.05] font-semibold text-balance md:text-6xl md:tracking-tight">
                                {t('Made to be shared, built to be measured')}
                            </h1>
                            <p className="max-w-lg text-base leading-7 text-muted-foreground md:text-lg">
                                {t('Shorten links, publish bio pages and QR campaigns, and see how people respond — all from one workspace.')}
                            </p>
                            <div className="flex flex-wrap gap-3">
                                <Button asChild size="lg" className="min-h-11">
                                    <Link href={primaryAction.href}>{primaryAction.label}</Link>
                                </Button>
                                {(platform?.visibility.pricing ?? true) && (
                                    <Button asChild size="lg" variant="outline" className="min-h-11">
                                        <Link href={pricing()}>{t('View pricing')}</Link>
                                    </Button>
                                )}
                            </div>
                        </div>

                        <div aria-hidden="true" className="min-w-0 rounded-3xl border bg-surface-secondary p-2 sm:p-3">
                            <div className="rounded-2xl border bg-card p-3 sm:p-4">
                                <div className="flex items-center gap-2 border-b pb-3 text-xs text-muted-foreground">
                                    <span className="flex gap-1">
                                        <span className="size-2 rounded-full bg-border" />
                                        <span className="size-2 rounded-full bg-border" />
                                        <span className="size-2 rounded-full bg-border" />
                                    </span>
                                    <span className="ml-2 truncate rounded-md bg-surface-secondary px-2 py-1">app.linkpilot.test/links</span>
                                </div>
                                <div className="mt-3 grid gap-2 sm:grid-cols-[7.5rem_minmax(0,1fr)]">
                                    <div className="hidden flex-col gap-1 rounded-xl p-1 text-xs sm:flex">
                                        <span className="rounded-md bg-surface-secondary px-2 py-1.5 font-medium">Short links</span>
                                        <span className="px-2 py-1.5 text-muted-foreground">QR campaigns</span>
                                        <span className="px-2 py-1.5 text-muted-foreground">Bio pages</span>
                                        <span className="px-2 py-1.5 text-muted-foreground">Insights</span>
                                    </div>
                                    <div className="rounded-xl border p-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="text-sm font-medium">Short links</p>
                                            <span className="rounded-md bg-surface-secondary px-2 py-1 text-[11px] text-muted-foreground">Preview</span>
                                        </div>
                                        <div className="mt-2 flex flex-col gap-2">
                                            {previewLinks.map((link) => (
                                                <div key={link.slug} className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2">
                                                    <div className="min-w-0">
                                                        <p className="truncate text-xs font-medium">go.example/{link.slug}</p>
                                                        <p className="truncate text-[11px] text-muted-foreground">{link.destination}</p>
                                                    </div>
                                                    <Link2 className="size-3.5 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                                                </div>
                                            ))}
                                        </div>
                                        <div className="mt-3 flex items-center gap-2 rounded-lg bg-surface-secondary px-3 py-2 text-xs text-muted-foreground">
                                            <QrCode className="size-4 shrink-0" strokeWidth={1.5} />
                                            QR campaign ready to scan
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section className="border-t py-12 md:py-16" aria-labelledby="everything-in-one-place">
                        <div className="max-w-2xl">
                            <p className="text-sm font-medium text-muted-foreground">{t('Everything in one place')}</p>
                            <h2 id="everything-in-one-place" className="mt-2 text-2xl font-semibold tracking-tight md:text-3xl">
                                {t('A calmer way to share your links')}
                            </h2>
                            <p className="mt-3 text-base leading-7 text-muted-foreground">
                                {t('Whether you are sharing one campaign link or building a page for everything you do, LinkPilot keeps creation, publishing, and measurement together.')}
                            </p>
                        </div>
                        <div className="mt-8 grid gap-6 md:grid-cols-3">
                            {highlights.map(({ icon: Icon, title, copy }) => (
                                <div key={title} className="flex flex-col gap-2">
                                    <Icon aria-hidden="true" className="size-4 text-muted-foreground" strokeWidth={1.5} />
                                    <h3 className="text-base font-semibold">{t(title)}</h3>
                                    <p className="text-sm leading-6 text-muted-foreground">{t(copy)}</p>
                                </div>
                            ))}
                        </div>
                    </section>

                    {features.map((feature, index) => (
                        <section
                            key={feature.title}
                            aria-labelledby={`feature-${index}`}
                            className="grid items-center gap-8 border-t py-12 md:py-16 lg:grid-cols-2 lg:gap-14"
                        >
                            <div className={cn('min-w-0', index % 2 === 1 && 'lg:order-2')}>
                                <FeatureVisual kind={feature.visual} />
                            </div>
                            <div className="min-w-0">
                                <p className="text-sm font-medium text-muted-foreground">{t(feature.eyebrow)}</p>
                                <h2 id={`feature-${index}`} className="mt-2 text-2xl font-semibold tracking-tight md:text-3xl">
                                    {t(feature.title)}
                                </h2>
                                <p className="mt-3 max-w-lg text-base leading-7 text-muted-foreground">{t(feature.copy)}</p>
                                <ul className="mt-5 flex flex-col gap-2">
                                    {feature.bullets.map((bullet) => (
                                        <li key={bullet} className="flex items-center gap-2 text-sm">
                                            <Check aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                                            {t(bullet)}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </section>
                    ))}

                    <section className="border-t py-12 md:py-16" aria-labelledby="toolkit">
                        <div className="max-w-2xl">
                            <h2 id="toolkit" className="text-2xl font-semibold tracking-tight md:text-3xl">
                                {t('The toolkit your workspace expects')}
                            </h2>
                            <p className="mt-3 text-base leading-7 text-muted-foreground">
                                {t('From your first link to a growing set of campaigns, the workspace keeps the supporting tools in reach.')}
                            </p>
                        </div>
                        <div className="mt-8 grid gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-3">
                            {toolkit
                                .filter(({ capability }) => capability === undefined || (platform?.capabilities[capability] ?? true))
                                .map(({ icon: Icon, title, copy }) => (
                                    <div key={title} className="flex gap-3">
                                        <Icon aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                                        <div className="min-w-0">
                                            <h3 className="text-sm font-semibold">{t(title)}</h3>
                                            <p className="mt-1 text-sm leading-6 text-muted-foreground">{t(copy)}</p>
                                        </div>
                                    </div>
                                ))}
                        </div>
                    </section>

                    {pricingVisible && (
                        <section className="border-t py-12 md:py-16" aria-labelledby="home-pricing">
                            <div className="flex flex-wrap items-end justify-between gap-4">
                                <div className="max-w-2xl">
                                    <h2 id="home-pricing" className="text-2xl font-semibold tracking-tight md:text-3xl">
                                        {t('Plans that grow with your links')}
                                    </h2>
                                    <p className="mt-3 text-base leading-7 text-muted-foreground">
                                        {t('Start free, then add more links, QR campaigns, and pages when you need them.')}
                                    </p>
                                </div>
                                {showAnnual && (
                                    <fieldset className="flex flex-wrap gap-x-5">
                                        <legend className="sr-only">Billing period</legend>
                                        <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                                            <input
                                                type="radio"
                                                name="home-billing-period"
                                                value="year"
                                                checked={selectedInterval === 'year'}
                                                onChange={() => setSelectedInterval('year')}
                                                className="size-4 accent-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                            />
                                            <span>{t('Annual')}</span>
                                            {savings > 0 && <span className="text-primary dark:text-foreground">{t('Save up to :percent%', { percent: savings })}</span>}
                                        </label>
                                        <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                                            <input
                                                type="radio"
                                                name="home-billing-period"
                                                value="month"
                                                checked={selectedInterval === 'month'}
                                                onChange={() => setSelectedInterval('month')}
                                                className="size-4 accent-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                                            />
                                            <span>{t('Monthly')}</span>
                                        </label>
                                    </fieldset>
                                )}
                            </div>
                            <p role="status" className="sr-only">
                                {interval === 'year' ? t('Annual prices shown') : t('Monthly prices shown')}
                            </p>
                            <div className={cn(
                                'mt-8 grid gap-4',
                                plans.length === 1 && 'max-w-sm',
                                plans.length === 2 && 'md:grid-cols-2',
                                plans.length >= 3 && 'md:grid-cols-3',
                            )}>
                                {plans.map((plan) => (
                                    <div
                                        key={plan.code}
                                        className={cn(
                                            'flex flex-col gap-4 rounded-2xl border bg-card p-5',
                                            plan.featured && 'border-primary/40 bg-surface-secondary',
                                        )}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <h3 className="text-base font-semibold">{plan.name}</h3>
                                            {plan.featured && <Badge variant="secondary">{t('Most popular')}</Badge>}
                                        </div>
                                        <div>
                                            <PlanPrice plan={plan} interval={interval} />
                                        </div>
                                        <ul className="flex flex-col gap-2 text-sm">
                                            {planHighlights.map(({ key, singular, plural }) => {
                                                const value = plan.limits[key];
                                                return (
                                                    <li key={key} className="flex items-center gap-2">
                                                        <Check aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
                                                        {value === null
                                                            ? `${limitLabel(key, value)} ${plural}`
                                                            : value === 0
                                                              ? `No ${plural}`
                                                              : `Up to ${limitLabel(key, value)} ${value === 1 ? singular : plural}`}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                        <Button asChild variant={plan.featured ? 'default' : 'outline'} className="mt-auto min-h-11">
                                            <Link href={pricing()} aria-label={`${t('View plan')}: ${plan.name}`}>
                                                {t('View plan')}
                                            </Link>
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        </section>
                    )}

                    <section className="my-12 rounded-3xl bg-surface-secondary px-6 py-12 text-center md:my-16 md:py-16" aria-labelledby="home-cta">
                        <h2 id="home-cta" className="text-2xl font-semibold tracking-tight md:text-3xl">
                            {t('Start with your next link')}
                        </h2>
                        <p className="mx-auto mt-3 max-w-md text-base leading-7 text-muted-foreground">
                            {t('Create a short link, bio page, or QR campaign, then see how it performs.')}
                        </p>
                        <Button asChild size="lg" className="mt-6 min-h-11">
                            <Link href={primaryAction.href}>{primaryAction.label}</Link>
                        </Button>
                    </section>
                </main>

                <PublicSiteFooter />
                <div className="w-full px-4 pb-6 sm:px-6">
                    <TrackingConsent
                        consent={trackingConsent}
                        privacyUrl={privacyUrl}
                        canGrantConsent={canGrantConsent}
                    />
                </div>
            </div>
        </>
    );
}
