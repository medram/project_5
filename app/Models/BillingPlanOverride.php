<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $billing_profile_id
 * @property int $plan_id
 * @property int|null $actor_user_id
 * @property string $source
 * @property string $reason
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $revoked_at
 * @property int|null $revoked_by_user_id
 * @property string|null $revocation_reason
 */
#[Fillable([
    'billing_profile_id',
    'plan_id',
    'actor_user_id',
    'source',
    'reason',
    'starts_at',
    'expires_at',
    'revoked_at',
    'revoked_by_user_id',
    'revocation_reason',
])]
class BillingPlanOverride extends Model
{
    protected $table = 'workspace_plan_overrides';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BillingProfile, $this> */
    public function billingProfile(): BelongsTo
    {
        return $this->belongsTo(BillingProfile::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
