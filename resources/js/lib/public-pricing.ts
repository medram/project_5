import { formatMoney } from '@/lib/money';
import type { BillingInterval, BillingPlan } from '@/types/billing';

export type PricingRate =
    | { kind: 'free' }
    | { kind: 'unavailable' }
    | { kind: 'monthly'; amount: string }
    | {
          kind: 'annual';
          amount: string;
          annualTotal: string;
          approximate: boolean;
      };

export function pricingRate(
    plan: BillingPlan,
    interval: BillingInterval,
): PricingRate {
    if (plan.code === 'free') return { kind: 'free' };

    if (interval === 'month') {
        return plan.monthlyPrice === null
            ? { kind: 'unavailable' }
            : { kind: 'monthly', amount: formatMoney(plan.monthlyPrice, plan.currency) };
    }

    if (plan.annualPrice === null) return { kind: 'unavailable' };

    return {
        kind: 'annual',
        amount: formatMoney(plan.annualPrice / 12, plan.currency),
        annualTotal: formatMoney(plan.annualPrice, plan.currency),
        approximate: plan.annualPrice % 12 !== 0,
    };
}

export function maxAnnualSavings(plans: readonly BillingPlan[]): number {
    let maximum = 0;

    for (const plan of plans) {
        if (
            plan.code === 'free' ||
            plan.monthlyPrice === null ||
            plan.annualPrice === null ||
            plan.monthlyPrice <= 0 ||
            plan.annualPrice <= 0
        ) {
            continue;
        }

        const annualizedMonthly = plan.monthlyPrice * 12;
        const savings = Math.floor(
            ((annualizedMonthly - plan.annualPrice) * 100) / annualizedMonthly,
        );
        maximum = Math.max(maximum, savings);
    }

    return maximum;
}
