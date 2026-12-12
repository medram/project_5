<?php

namespace App\Services\Billing;

use App\Models\BillingPlanOverride;
use App\Models\BillingProfile;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\AccountNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BillingPlanOverrides
{
    public const SOURCES = ['legacy_manual', 'manual', 'support_grant', 'promotion'];

    public function __construct(
        private readonly AccountBillingLock $lock,
        private readonly EffectiveAccountPlan $effectivePlan,
    ) {}

    public function assign(
        User $owner,
        Plan $plan,
        ?User $actor,
        string $source,
        string $reason,
        ?CarbonInterface $startsAt = null,
        ?CarbonInterface $expiresAt = null,
    ): BillingPlanOverride {
        $ownerFree = $source === 'owner_free'
            && $plan->code === 'free'
            && $actor !== null && $actor->is($owner)
            && $reason === 'Selected Free in billing.';
        if (! in_array($source, self::SOURCES, true) && ! $ownerFree) {
            throw ValidationException::withMessages(['source' => 'Choose an approved override source.']);
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Explain the override in 500 characters or fewer.']);
        }
        if ($expiresAt !== null && $expiresAt->lessThanOrEqualTo($startsAt ?? Carbon::now())) {
            throw ValidationException::withMessages(['expires_at' => 'The override expiry must be in the future.']);
        }

        return DB::transaction(function () use ($owner, $plan, $actor, $source, $reason, $startsAt, $expiresAt): BillingPlanOverride {
            $this->lock->users((int) $owner->getKey());
            $lockedOwner = User::query()->lockForUpdate()->findOrFail($owner->getKey());
            $profile = BillingProfile::primaryFor($lockedOwner);
            $now = Carbon::now();
            $existing = $profile->planOverrides()->whereNull('revoked_at')->orderByDesc('id')->first();
            if ($existing !== null && $existing->plan_id === (int) $plan->getKey()) {
                $existing->setAttribute('expires_at', $existing->expires_at?->copy());
            }

            if ($existing !== null
                && (int) $existing->plan_id === (int) $plan->getKey()
                && $existing->source === $source
                && $existing->reason === $reason
                && (($expiresAt === null && $existing->expires_at === null)
                    || ($expiresAt !== null && $existing->expires_at !== null && $existing->expires_at->getTimestamp() === $expiresAt->getTimestamp()))
                && (($startsAt === null || $startsAt->lessThanOrEqualTo($now))
                    ? (($existing->starts_at === null || $existing->starts_at->lessThanOrEqualTo($now))
                        && ($existing->expires_at === null || $existing->expires_at->greaterThan($now)))
                    : ($existing->starts_at !== null && $existing->starts_at->equalTo($startsAt)))) {
                return $existing;
            }

            $previousPlanId = (int) $this->effectivePlan->for($lockedOwner)['plan']->getKey();
            $override = $profile->planOverrides()->create([
                'plan_id' => $plan->getKey(),
                'actor_user_id' => $actor?->getKey(),
                'source' => $source,
                'reason' => $reason,
                'starts_at' => $startsAt ?? $now,
                'expires_at' => $expiresAt,
            ]);
            $this->notifyIfChanged($lockedOwner, $previousPlanId);

            return $override;
        });
    }

    public function revoke(BillingPlanOverride $override, ?User $actor, string $reason): BillingPlanOverride
    {
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Explain the revocation in 500 characters or fewer.']);
        }
        $profile = $override->billingProfile()->firstOrFail();
        $ownerId = (int) $profile->user_id;

        return DB::transaction(function () use ($override, $actor, $reason, $profile, $ownerId): BillingPlanOverride {
            $this->lock->users($ownerId);
            BillingProfile::query()->whereKey($profile->getKey())->where('user_id', $ownerId)->firstOrFail();
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            $locked = BillingPlanOverride::query()->lockForUpdate()->findOrFail($override->getKey());
            if ($locked->revoked_at !== null) {
                return $locked;
            }
            $previousPlanId = (int) $this->effectivePlan->for($owner)['plan']->getKey();

            $locked->forceFill([
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor?->getKey(),
                'revocation_reason' => $reason,
            ])->save();
            $this->notifyIfChanged($owner, $previousPlanId);

            return $locked;
        });
    }

    private function notifyIfChanged(User $owner, int $previousPlanId): void
    {
        $plan = $this->effectivePlan->for($owner)['plan'];
        if ((int) $plan->getKey() !== $previousPlanId) {
            $owner->notify(new AccountNotification(
                category: 'billing',
                title: 'Account plan updated',
                body: "Your account plan is now {$plan->name}.",
                targetType: 'account',
                targetId: (int) $owner->getKey(),
            ));
        }
    }
}
