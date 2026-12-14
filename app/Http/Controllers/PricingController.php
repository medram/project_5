<?php

namespace App\Http\Controllers;

use App\Services\Billing\PayPalReadiness;
use App\Services\Billing\PlanCatalogPresenter;
use App\Services\Billing\StripeReadiness;
use App\Services\Billing\WorkspaceUsage;
use App\Services\Settings\PlatformSettings;
use App\Services\Workspaces\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PricingController extends Controller
{
    public function __invoke(
        Request $request,
        WorkspaceContext $context,
        PlanCatalogPresenter $plans,
        WorkspaceUsage $usage,
        PlatformSettings $settings,
        StripeReadiness $stripe,
        PayPalReadiness $paypal,
    ): Response {
        $currentPlanCode = null;
        $canManageBilling = false;
        $user = $request->user();
        $subscriptions = $settings->resolved()['subscriptions'] ?? [];
        $billingEnabled = (bool) ($subscriptions['billing_enabled'] ?? true);

        if ($user !== null) {
            $workspace = $context->currentFor($user);
            $currentPlanCode = $usage->planFor($workspace)->code;
            $canManageBilling = Gate::allows('manageBilling', $workspace);
        }

        return Inertia::render('pricing/index', [
            'plans' => $plans->all(),
            'currentPlanCode' => $currentPlanCode,
            'canManageBilling' => $canManageBilling,
            'annualDisplay' => (bool) ($subscriptions['annual_display'] ?? true),
            'billingEnabled' => $billingEnabled,
            'checkoutReady' => [
                'stripe' => $billingEnabled && $stripe->checkoutReady(),
                'paypal' => $billingEnabled && $paypal->checkoutReady(),
            ],
        ]);
    }
}
