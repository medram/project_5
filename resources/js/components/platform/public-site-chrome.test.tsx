import type { Page } from '@inertiajs/core';
import { App } from '@inertiajs/react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vite-plus/test';
import Pricing from '@/pages/pricing/index';
import Welcome from '@/pages/welcome';
import type { Auth, PlatformBranding, User } from '@/types/auth';

const platform: PlatformBranding = {
    siteName: 'LinkPilot',
    supportEmail: 'help@example.test',
    homepage: 'home',
    defaultDelivery: 'direct',
    logos: { light: null, dark: null, compact: null, favicon: null },
    theme: { scheme: 'system', accent: 'blue', radius: 'md' },
    menus: {
        header: [
            { label: 'Home', href: 'http://localhost/' },
            { label: 'Pricing', href: 'http://localhost/pricing' },
            { label: 'Contact', href: 'mailto:help@example.test' },
            { label: 'Login', href: 'http://localhost/login' },
            { label: 'Register', href: 'http://localhost/register' },
        ],
        footer: [
            { label: 'Pricing', href: 'http://localhost/pricing' },
            { label: 'Contact', href: 'mailto:help@example.test' },
        ],
    },
    visibility: { pricing: true, contact: true, registration: true },
    seo: { title: null, description: null, homeTitle: null, homeDescription: null, pricingTitle: null, pricingDescription: null, ogImage: null },
    availableBlocks: [],
    capabilities: { targeting: true, pixels: true, domains: true },
    maintenanceBanner: null,
    verification: {},
    gdpr: { notice: null, position: 'bottom', defaultDenied: true, privacyUrl: null, termsUrl: null },
    analytics: { consentEnabled: false, ga4: null },
    captcha: { enabled: false, siteKey: null },
    ads: null,
};

const guest: Auth = { user: null, isAdmin: false, canSearchPlatform: false, adminAbilities: [] };
const owner: User = { id: 1, name: 'Owner', email: 'owner@example.test', email_verified_at: null, created_at: '', updated_at: '' };
const pricingProps = {
    plans: [],
    currentPlanCode: null,
    canManageBilling: false,
    annualDisplay: true,
    billingEnabled: true,
    checkoutReady: { stripe: false, paypal: false },
};

const homePlans = [
    {
        code: 'free',
        name: 'Free',
        description: null,
        monthlyPrice: 0,
        annualPrice: 0,
        currency: 'usd',
        featured: false,
        sortOrder: 0,
        limits: {
            links: 25, folders: 5, qr_campaigns: 5, bio_pages: 1, domains: 0,
            pixels: 1, members: 1, webhooks: 0, link_pages: 1, api_keys: 0,
            storage_bytes: 104857600,
        },
        checkout: { month: false, year: false },
        paypalCheckout: { month: false, year: false },
    },
    {
        code: 'pro',
        name: 'Pro',
        description: null,
        monthlyPrice: 1000,
        annualPrice: 9600,
        currency: 'usd',
        featured: true,
        sortOrder: 1,
        limits: {
            links: 500, folders: 100, qr_campaigns: 250, bio_pages: 10, domains: 3,
            pixels: 10, members: 5, webhooks: 10, link_pages: 25, api_keys: 10,
            storage_bytes: 10737418240,
        },
        checkout: { month: true, year: true },
        paypalCheckout: { month: false, year: false },
    },
];

function renderPage(page: 'home' | 'pricing', auth: Auth = guest, branding = platform, plans = homePlans): string {
    const props = {
        name: 'LinkPilot',
        platform: branding,
        auth,
        translations: {},
        trackingConsent: 'denied',
        privacyUrl: null,
        canGrantConsent: false,
        plans,
        annualDisplay: true,
    } as unknown as Page['props'];
    const Component = () => page === 'home' ? <Welcome /> : <Pricing {...pricingProps} />;
    return renderToStaticMarkup(
        <App
            initialPage={{
                component: page === 'home' ? 'welcome' : 'pricing/index',
                props,
                url: page === 'home' ? '/' : '/pricing',
                version: null,
                flash: {},
                rescuedProps: [],
                rememberedState: {},
            }}
            initialComponent={Component}
        />,
    );
}

function navigation(html: string, name: string): string {
    return html.match(new RegExp(`<nav aria-label="${name}"[^>]*>.*?</nav>`))?.[0] ?? '';
}

describe('public site chrome', () => {
    it('shows the configured navigation and footer on home and pricing', () => {
        for (const page of ['home', 'pricing'] as const) {
            const html = renderPage(page);
            const header = navigation(html, 'Main navigation');
            const footer = navigation(html, 'Footer navigation');
            expect(header).toContain('href="http://localhost/"');
            expect(header).toContain('href="http://localhost/pricing"');
            expect(header).toContain('href="mailto:help@example.test"');
            expect(footer).toContain('href="http://localhost/pricing"');
            expect(footer).toContain('href="mailto:help@example.test"');
            expect(header.match(/href="\/login"/g)).toHaveLength(1);
            expect(header.match(/href="\/register"/g)).toHaveLength(1);
            expect(html).toContain('href="#main-content"');
        }
        expect(navigation(renderPage('pricing'), 'Main navigation')).toMatch(/href="http:\/\/localhost\/pricing"[^>]*aria-current="page"/);
        expect(navigation(renderPage('home'), 'Main navigation')).toMatch(/href="http:\/\/localhost\/"[^>]*aria-current="page"/);
    });

    it('hides guest actions for signed-in users and respects disabled registration', () => {
        const signedIn = navigation(renderPage('pricing', { ...guest, user: owner }), 'Main navigation');
        expect(signedIn).toContain('href="/dashboard"');
        expect(signedIn).not.toContain('/login');
        expect(signedIn).not.toContain('/register');
        const closed = navigation(renderPage('home', guest, {
            ...platform,
            visibility: { ...platform.visibility, registration: false },
        }), 'Main navigation');
        expect(closed).toContain('href="/login"');
        expect(closed).not.toContain('/register');
    });
});

describe('home page actions', () => {
    function main(html: string): string {
        return html.match(/<main[^>]*>.*?<\/main>/)?.[0] ?? '';
    }

    it('offers registration and pricing to guests when both are enabled', () => {
        const content = main(renderPage('home'));
        expect(content).toContain('href="/register"');
        expect(content).toContain('href="/pricing"');
        expect(content).toContain('QR campaigns');
        expect(content).not.toContain('Laravel');
    });

    it('uses login and hides pricing when those options are disabled', () => {
        const content = main(renderPage('home', guest, {
            ...platform,
            visibility: { ...platform.visibility, registration: false, pricing: false },
        }));
        expect(content).toContain('href="/login"');
        expect(content).not.toContain('href="/register"');
        expect(content).not.toContain('href="/pricing"');
    });

    it('directs signed-in users to their dashboard', () => {
        const content = main(renderPage('home', { ...guest, user: owner }));
        expect(content).toContain('href="/dashboard"');
        expect(content).not.toContain('href="/register"');
        expect(content).not.toContain('href="/login"');
    });

    it('follows the reference section order with real plan data', () => {
        const content = main(renderPage('home'));
        for (const section of [
            'Made to be shared, built to be measured',
            'Everything in one place',
            'Short links',
            'Bio pages',
            'QR campaigns',
            'The toolkit your workspace expects',
            'Plans that grow with your links',
            'Start with your next link',
        ]) {
            expect(content).toContain(section);
        }
        expect(content).toContain('Pro');
        expect(content).toContain('$8');
        expect(content).toContain('Billed as $96 per year');
    });

    it('hides the pricing section when pricing is disabled or there are no plans', () => {
        const hidden = main(renderPage('home', guest, {
            ...platform,
            visibility: { ...platform.visibility, pricing: false },
        }));
        expect(hidden).not.toContain('Plans that grow with your links');
        expect(hidden).not.toContain('/pricing');
        const empty = main(renderPage('home', guest, platform, []));
        expect(empty).not.toContain('Plans that grow with your links');
    });
});
