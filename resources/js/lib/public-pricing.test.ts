import { describe, expect, it } from 'vite-plus/test';
import { maxAnnualSavings, pricingRate } from './public-pricing';
import type { BillingPlan } from '@/types/billing';

const paidPlan: BillingPlan = {
    code: 'pro',
    name: 'Pro',
    description: null,
    monthlyPrice: 1000,
    annualPrice: 9600,
    currency: 'usd',
    featured: false,
    sortOrder: 1,
    limits: {
        links: 1,
        folders: 1,
        qr_campaigns: 1,
        bio_pages: 1,
        domains: 1,
        pixels: 1,
        members: 1,
        webhooks: 1,
        link_pages: 1,
        api_keys: 1,
        storage_bytes: 1,
    },
    checkout: { month: true, year: true },
    paypalCheckout: { month: false, year: false },
};

describe('public pricing', () => {
    it('formats monthly and exact annual rates in minor units', () => {
        expect(pricingRate(paidPlan, 'month')).toEqual({
            kind: 'monthly',
            amount: '$10',
        });
        expect(pricingRate(paidPlan, 'year')).toEqual({
            kind: 'annual',
            amount: '$8',
            annualTotal: '$96',
            approximate: false,
        });
        expect(maxAnnualSavings([paidPlan])).toBe(20);
    });

    it('marks a rounded annual monthly equivalent and preserves the total', () => {
        expect(pricingRate({ ...paidPlan, annualPrice: 10000 }, 'year')).toEqual({
            kind: 'annual',
            amount: '$8.33',
            annualTotal: '$100',
            approximate: true,
        });
    });

    it('never substitutes another interval and keeps free plans cadence-free', () => {
        expect(pricingRate({ ...paidPlan, annualPrice: null }, 'year')).toEqual({
            kind: 'unavailable',
        });
        expect(pricingRate({ ...paidPlan, monthlyPrice: null }, 'month')).toEqual({
            kind: 'unavailable',
        });
        const free = { ...paidPlan, code: 'free', monthlyPrice: 0, annualPrice: 0 };
        expect(pricingRate(free, 'month')).toEqual({ kind: 'free' });
        expect(pricingRate(free, 'year')).toEqual({ kind: 'free' });
    });

    it('ignores missing, nonpositive, equal, higher and sub-one-percent pairs', () => {
        const pairs: Array<[number | null, number | null]> = [
            [null, 9600],
            [1000, null],
            [0, 9600],
            [1000, 0],
            [-1000, 9600],
            [1000, -1],
            [1000, 12000],
            [1000, 13000],
            [1000, 11950],
        ];
        for (const [monthlyPrice, annualPrice] of pairs) {
            expect(maxAnnualSavings([{ ...paidPlan, monthlyPrice, annualPrice }])).toBe(0);
        }
        expect(maxAnnualSavings([{ ...paidPlan, code: 'free' }])).toBe(0);
    });

    it('takes the highest saving and rounds down', () => {
        expect(
            maxAnnualSavings([
                { ...paidPlan, annualPrice: 10800 },
                { ...paidPlan, annualPrice: 9504 },
            ]),
        ).toBe(20);
    });
});
