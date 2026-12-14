import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vite-plus/test';
import { PricingPlanCard } from './pricing-plan-card';
import type { BillingPlan } from '@/types/billing';

const plan: BillingPlan = {
    code: 'pro',
    name: 'Pro',
    description: null,
    monthlyPrice: 1000,
    annualPrice: 10000,
    currency: 'usd',
    featured: true,
    sortOrder: 1,
    limits: {
        links: null,
        folders: 0,
        qr_campaigns: 1,
        bio_pages: 2,
        domains: 1,
        pixels: 1,
        members: 1,
        webhooks: 0,
        link_pages: 1,
        api_keys: 0,
        storage_bytes: 0,
    },
    checkout: { month: true, year: false },
    paypalCheckout: { month: false, year: true },
};

const defaults = {
    plan,
    interval: 'year' as const,
    current: false,
    isAuthenticated: false,
    registrationEnabled: true,
    canManageBilling: false,
    billingEnabled: true,
    checkoutReady: { stripe: true, paypal: true },
    showDomains: true,
    showPixels: true,
};

function render(overrides: Partial<Parameters<typeof PricingPlanCard>[0]> = {}) {
    return renderToStaticMarkup(<PricingPlanCard {...defaults} {...overrides} />);
}

describe('pricing plan card', () => {
    it('shows the rounded annual equivalent and exact annual total', () => {
        const html = render();
        expect(html).toContain('Approximately');
        expect(html).toContain('≈');
        expect(html).toContain('$8.33');
        expect(html).toContain('Billed as $100 per year');
        expect(html).toContain('aria-label="Sign in to choose: Pro"');
        expect(html).toContain('href="/account-settings/billing"');
    });

    it('requires readiness and a mapping for the same provider and interval', () => {
        const unavailable = render({ checkoutReady: { stripe: true, paypal: false } });
        expect(unavailable).toContain('Checkout unavailable');
        expect(unavailable).not.toContain('href="/account-settings/billing"');
        const monthly = render({ interval: 'month', checkoutReady: { stripe: true, paypal: false } });
        expect(monthly).toContain('aria-label="Sign in to choose: Pro"');
        expect(monthly).not.toContain('Billed as');
        expect(render({ plan: { ...plan, annualPrice: null } })).toContain('Price unavailable');
    });

    it('preserves current-plan and member restrictions before checkout availability', () => {
        const current = render({ current: true, billingEnabled: false });
        expect(current).toContain('Current plan');
        expect(current).not.toContain('Checkout unavailable');
        const member = render({ isAuthenticated: true, canManageBilling: false });
        expect(member).toContain('Only workspace owners can change plans');
        expect(member).not.toContain('href="/account-settings/billing"');
        const owner = render({ isAuthenticated: true, canManageBilling: true });
        expect(owner).toContain('aria-label="Manage in billing: Pro"');
    });

    it('allows free registration or login even when billing is disabled', () => {
        const free = { ...plan, code: 'free', name: 'Free', monthlyPrice: 0, annualPrice: 0 };
        const guest = render({ plan: free, billingEnabled: false });
        expect(guest).toContain('aria-label="Get started: Free"');
        expect(guest).toContain('href="/register"');
        expect(guest).not.toContain('per month');
        const closed = render({ plan: free, registrationEnabled: false, billingEnabled: false });
        expect(closed).toContain('aria-label="Log in: Free"');
        expect(closed).toContain('href="/login"');
    });

    it('describes unlimited, singular, plural, zero and hidden capabilities', () => {
        const html = render({ showDomains: false, showPixels: false });
        expect(html).toContain('Unlimited short links');
        expect(html).toContain('Up to 1 direct QR campaign');
        expect(html).toContain('Up to 2 bio pages');
        expect(html).toContain('No folders');
        expect(html).not.toContain('custom domain');
        expect(html).not.toContain('tracking pixel');
    });
});
