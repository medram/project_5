<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutAttemptRequest;
use App\Services\Billing\PaymentCheckout;
use App\Services\Workspaces\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class PaymentCheckoutController extends Controller
{
    public function abandon(CheckoutAttemptRequest $request, WorkspaceContext $context, PaymentCheckout $checkout): RedirectResponse
    {
        $workspace = $context->currentFor($request->user());
        Gate::authorize('manageBilling', $workspace);
        $checkout->abandon($request->user(), (int) $request->validated('attempt_id'));

        return to_route('billing.index');
    }
}
