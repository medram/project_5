<?php

namespace App\Services\Billing;

use App\Enums\PlanMetric;
use App\Models\BillingPlanOverride;
use App\Models\ContentMedia;
use App\Models\PayPalSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceApiToken;
use App\Services\Notifications\WorkspaceNotificationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Cashier\Subscription;

class WorkspaceUsage
{
    public function __construct(
        private readonly EffectiveAccountPlan $effectivePlan,
        private readonly BillingPlanOverrides $overrides,
    ) {}

    public function planFor(Workspace $workspace): Plan
    {
        return $this->effectivePlan->for($workspace->owner()->firstOrFail())['plan'];
    }

    /** @return array{plan: Plan, source: string, override: BillingPlanOverride|null, subscription: Subscription|PayPalSubscription|null} */
    public function effectivePlanFor(Workspace $workspace): array
    {
        return $this->effectivePlan->for($workspace->owner()->firstOrFail());
    }

    /** @return array<string, array{label: string, used: int, limit: int|null, overLimit: bool}> */
    public function for(Workspace $workspace): array
    {
        $owner = $workspace->owner()->firstOrFail();
        $plan = $this->effectivePlan->for($owner)['plan'];

        return [
            'links' => $this->metricForOwner($owner, $plan, PlanMetric::Links),
            'folders' => $this->metricForOwner($owner, $plan, PlanMetric::Folders),
            'qr_campaigns' => $this->metricForOwner($owner, $plan, PlanMetric::QrCampaigns),
            'bio_pages' => $this->metricForOwner($owner, $plan, PlanMetric::BioPages),
            'domains' => $this->metricForOwner($owner, $plan, PlanMetric::Domains),
            'pixels' => $this->metricForOwner($owner, $plan, PlanMetric::Pixels),
            'members' => $this->metricForOwner($owner, $plan, PlanMetric::Members),
            'webhooks' => $this->metricForOwner($owner, $plan, PlanMetric::Webhooks),
            'link_pages' => $this->metricForOwner($owner, $plan, PlanMetric::LinkPages),
            'api_keys' => $this->metricForOwner($owner, $plan, PlanMetric::ApiKeys),
            'storage_bytes' => $this->metricForOwner($owner, $plan, PlanMetric::StorageBytes),
        ];
    }

    /** @return array{label: string, used: int, limit: int|null, overLimit: bool} */
    public function metricFor(Workspace $workspace, PlanMetric $metric): array
    {
        return $this->metricForOwner($workspace->owner()->firstOrFail(), $this->planFor($workspace), $metric);
    }

    public function assignPlan(Workspace $workspace, Plan $plan): BillingPlanOverride
    {
        return DB::transaction(function () use ($workspace, $plan): BillingPlanOverride {
            $owner = $workspace->owner()->firstOrFail();
            $previousPlanId = (int) $this->planFor($workspace)->getKey();
            $override = $this->overrides->assign($owner, $plan, null, 'manual', 'Manual plan assignment.');

            if ($previousPlanId !== (int) $plan->getKey()) {
                app(WorkspaceNotificationService::class)->notifyManagers(
                    $workspace,
                    'billing',
                    'Workspace plan updated',
                    "The workspace plan is now {$plan->name}.",
                    'workspace',
                    (int) $workspace->getKey(),
                );
            }

            return $override;
        });
    }

    /** @param CarbonInterface|null $expiresAt Reserved for the admin override workflow. */
    public function assignOverride(
        Workspace $workspace,
        Plan $plan,
        ?User $actor,
        string $source,
        string $reason,
        ?CarbonInterface $startsAt = null,
        ?CarbonInterface $expiresAt = null,
    ): BillingPlanOverride {
        return $this->overrides->assign($workspace->owner()->firstOrFail(), $plan, $actor, $source, $reason, $startsAt, $expiresAt);
    }

    /** @return array{plan: string, limit: int|null, members: int, pending: int, available: int|null, overLimit: bool} */
    public function memberCapacityFor(Workspace $workspace): array
    {
        $owner = $workspace->owner()->firstOrFail();
        $plan = $this->planFor($workspace);
        $members = $this->acceptedSeats($owner);
        $pending = $this->pendingSeats($owner, $members);

        return [
            'plan' => $plan->name,
            'limit' => $plan->member_limit,
            'members' => count($members),
            'pending' => count($pending),
            'available' => $plan->member_limit === null ? null : max(0, $plan->member_limit - count($members) - count($pending)),
            'overLimit' => $plan->member_limit !== null && count($members) + count($pending) > $plan->member_limit,
        ];
    }

    public function assertCanReserveInvitation(Workspace $workspace, string $normalizedEmail): void
    {
        $owner = $workspace->owner()->firstOrFail();
        $capacity = $this->memberCapacityFor($workspace);
        $members = $this->acceptedSeats($owner);
        $pending = $this->pendingSeats($owner, $members);
        $email = mb_strtolower(trim($normalizedEmail));

        if (in_array($email, $members, true) || in_array($email, $pending, true)) {
            return;
        }
        if ($capacity['limit'] !== null && count($members) + count($pending) >= $capacity['limit']) {
            throw ValidationException::withMessages([
                'plan' => "The {$capacity['plan']} plan allows up to {$capacity['limit']} workspace members, including pending invitations.",
            ]);
        }
    }

    public function assertCanReceiveWorkspace(User $incomingOwner, Workspace $workspace): void
    {
        $plan = $this->effectivePlan->for($incomingOwner)['plan'];
        $workspaceIds = $this->ownedWorkspaceIds($incomingOwner);
        $workspaceIds[] = (int) $workspace->getKey();

        $incomingSeatEmails = DB::table('workspace_user')
            ->join('users', 'users.id', '=', 'workspace_user.user_id')
            ->where('workspace_user.workspace_id', $workspace->getKey())
            ->where('workspace_user.user_id', '!=', $workspace->owner_id)
            ->pluck('users.email')
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->merge(
                DB::table('workspace_invitations')->where('workspace_id', $workspace->getKey())
                    ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->pluck('email')
                    ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email))),
            )->unique()->all();

        foreach (PlanMetric::cases() as $metric) {
            $limit = $plan->getAttribute($metric->planColumn());
            if ($limit === null) {
                continue;
            }
            $current = $this->usedFor($this->ownedWorkspaceIds($incomingOwner), $metric);
            $projected = $metric === PlanMetric::Members
                ? count($incomingSeatEmails)
                : $this->usedFor($workspaceIds, $metric);
            if ($projected > $current && $projected > $limit) {
                throw ValidationException::withMessages([
                    'user_id' => "The new owner's account does not have enough {$metric->label()} capacity for this workspace.",
                ]);
            }
        }
    }

    private function metricForOwner(User $owner, Plan $plan, PlanMetric $metric): array
    {
        $limit = $plan->getAttribute($metric->planColumn());

        return $this->metric($metric->label(), $this->usedFor($this->ownedWorkspaceIds($owner), $metric), $limit);
    }

    /** @return array<int, int> */
    private function ownedWorkspaceIds(User $owner): array
    {
        return DB::table('workspaces')->where('owner_id', $owner->getKey())->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** @return array<int, string> */
    private function acceptedSeats(User $owner): array
    {
        return DB::table('workspace_user')
            ->join('users', 'users.id', '=', 'workspace_user.user_id')
            ->whereIn('workspace_user.workspace_id', $this->ownedWorkspaceIds($owner))
            ->distinct()->orderBy('workspace_user.user_id')->pluck('users.email')
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))->all();
    }

    /**
     * @param  array<int, string>  $members
     * @return array<int, string>
     */
    private function pendingSeats(User $owner, array $members): array
    {
        return DB::table('workspace_invitations')
            ->whereIn('workspace_id', $this->ownedWorkspaceIds($owner))
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->get(['email'])
            ->map(fn (object $invitation): string => mb_strtolower(trim((string) $invitation->email)))
            ->reject(fn (string $email): bool => in_array($email, $members, true))
            ->unique()->sort()->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function pooledSeats(User $owner, Workspace $incoming): array
    {
        $members = DB::table('workspace_user')
            ->join('users', 'users.id', '=', 'workspace_user.user_id')
            ->whereIn('workspace_user.workspace_id', $this->ownedWorkspaceIds($owner))
            ->pluck('users.email');
        $members = $members->merge(
            DB::table('workspace_user')->join('users', 'users.id', '=', 'workspace_user.user_id')
                ->where('workspace_user.workspace_id', $incoming->getKey())->pluck('users.email'),
        );
        $pending = DB::table('workspace_invitations')
            ->where(fn ($query) => $query->whereIn('workspace_id', $this->ownedWorkspaceIds($owner))
                ->orWhere('workspace_id', $incoming->getKey()))
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->pluck('email');

        return $members->merge($pending)->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->unique()->values()->all();
    }

    /** @param array<int, int> $workspaceIds */
    private function usedFor(array $workspaceIds, PlanMetric $metric): int
    {
        if ($workspaceIds === []) {
            return 0;
        }

        return match ($metric) {
            PlanMetric::Links => DB::table('links')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::Folders => DB::table('folders')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::QrCampaigns => DB::table('qr_codes')->whereIn('workspace_id', $workspaceIds)
                ->where('source', 'campaign')->whereNotNull('destination_url')->count(),
            PlanMetric::BioPages => DB::table('bio_pages')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::Domains => DB::table('custom_domains')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::Pixels => DB::table('tracking_pixels')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::Members => DB::table('workspace_user')->whereIn('workspace_id', $workspaceIds)
                ->distinct()->count('user_id'),
            PlanMetric::Webhooks => DB::table('webhooks')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::LinkPages => DB::table('link_pages')->whereIn('workspace_id', $workspaceIds)->count(),
            PlanMetric::ApiKeys => WorkspaceApiToken::query()->whereIn('workspace_id', $workspaceIds)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            PlanMetric::StorageBytes => (int) ContentMedia::withTrashed()->whereIn('workspace_id', $workspaceIds)->sum('byte_size'),
        };
    }

    /** @return array{label: string, used: int, limit: int|null, overLimit: bool} */
    private function metric(string $label, int $used, ?int $limit): array
    {
        return ['label' => $label, 'used' => $used, 'limit' => $limit, 'overLimit' => $limit !== null && $used > $limit];
    }
}
