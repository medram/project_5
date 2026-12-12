<?php

namespace App\Services\Accounts;

use App\Enums\PlatformRoleCode;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PaymentCheckout;
use App\Services\Platform\PlatformAuthorization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ScheduleAccountDeletion
{
    public function schedule(User $user): void
    {
        DB::transaction(function () use ($user): void {
            app(PlatformAuthorization::class)->lockSuperAdmin();
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            /** @var User $locked */
            if ($locked->deletion_requested_at !== null) {
                return;
            }

            $this->assertCanSchedule($locked);

            $locked->forceFill([
                'deletion_requested_at' => now(),
                'purge_after' => now()->addDays(30),
                'remember_token' => null,
            ])->save();

            DB::table('sessions')->where('user_id', $locked->getKey())->delete();
            $locked->tokens()->delete();
        });
    }

    public function assertCanSchedule(User $user): void
    {
        if ($user->hasPlatformRole(PlatformRoleCode::SuperAdmin)) {
            throw ValidationException::withMessages([
                'account' => 'Remove platform administrator access before deleting this account.',
            ]);
        }

        $ownedWorkspaceIds = Workspace::query()
            ->where('owner_id', $user->getKey())
            ->pluck('id');

        $sharedWorkspace = Workspace::query()
            ->whereIn('id', $ownedWorkspaceIds)
            ->whereHas('members', fn ($members) => $members->where('users.id', '!=', $user->getKey()))
            ->first();

        if ($sharedWorkspace !== null) {
            throw ValidationException::withMessages([
                'workspaces' => "Transfer ownership of {$sharedWorkspace->name} to another member before deleting your account.",
            ]);
        }

        $checkout = app(PaymentCheckout::class);

        if ($checkout->hasSubscription($user) || $checkout->pending($user)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'subscription' => 'Manage or cancel your account subscription or checkout before deleting this account.',
            ]);
        }
    }
}
