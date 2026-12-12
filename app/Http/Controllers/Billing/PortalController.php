<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\StripePortalRequest;
use App\Models\BillingProfile;
use App\Services\Billing\StripeReadiness;
use App\Services\Workspaces\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PortalController extends Controller
{
    public function __invoke(StripePortalRequest $request, WorkspaceContext $context, StripeReadiness $readiness): RedirectResponse
    {
        $workspace = $context->currentFor($request->user());
        Gate::authorize('manageBilling', $workspace);
        $profile = BillingProfile::query()->where('user_id', $request->user()->getKey())
            ->findOrFail((int) $request->validated('profile_id'));

        if (! $readiness->configured() || ! $profile->hasStripeId()) {
            throw ValidationException::withMessages([
                'billing' => 'Stripe billing is not configured. Review the billing setup checklist.',
            ]);
        }

        return $profile->redirectToBillingPortal(route('billing.index'));
    }
}
