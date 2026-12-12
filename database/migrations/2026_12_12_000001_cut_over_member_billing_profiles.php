<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHILDREN = [
        'subscriptions',
        'paypal_subscriptions',
        'payment_checkout_attempts',
        'workspace_plan_overrides',
        'billing_health_records',
    ];

    public function up(): void
    {
        $this->assertImportable();

        DB::table('workspaces')->where(function ($query): void {
            $query->whereNotNull('workspaces.stripe_id')
                ->orWhereNotNull('workspaces.pm_type')
                ->orWhereNotNull('workspaces.pm_last_four')
                ->orWhereNotNull('workspaces.trial_ends_at');
            foreach (self::CHILDREN as $child) {
                $query->orWhereExists(fn ($rows) => $rows->selectRaw('1')->from($child)
                    ->whereColumn($child.'.workspace_id', 'workspaces.id'));
            }
        })->select('workspaces.*')->orderBy('workspaces.id')
            ->chunkById(200, function ($workspaces): void {
                foreach ($workspaces as $workspace) {
                    $createdAt = DB::table('billing_profiles')->where('legacy_workspace_id', $workspace->id)->value('created_at');
                    DB::table('billing_profiles')->updateOrInsert(
                        ['legacy_workspace_id' => $workspace->id],
                        [
                            'user_id' => $workspace->owner_id,
                            'is_primary' => null,
                            'stripe_id' => $workspace->stripe_id,
                            'pm_type' => $workspace->pm_type,
                            'pm_last_four' => $workspace->pm_last_four,
                            'trial_ends_at' => $workspace->trial_ends_at,
                            'created_at' => $createdAt ?? now(),
                            'updated_at' => now(),
                        ],
                    );
                }
            }, 'workspaces.id', 'id');

        foreach (self::CHILDREN as $child) {
            DB::table($child)->whereNull('billing_profile_id')->update([
                'billing_profile_id' => DB::table('billing_profiles')->select('id')
                    ->whereColumn('billing_profiles.legacy_workspace_id', $child.'.workspace_id'),
            ]);
        }
        $this->assertMappedChildren();

        foreach (self::CHILDREN as $child) {
            $this->configureForeignKey($child, 'workspace_id', 'workspaces', true, 'set null');
            $this->configureForeignKey($child, 'billing_profile_id', 'billing_profiles', false, 'cascade');
        }
    }

    public function down(): void
    {
        $this->assertRestorable();

        DB::transaction(function (): void {
            DB::table('workspaces')->whereIn('id', DB::table('billing_profiles')->select('legacy_workspace_id'))
                ->update(['stripe_id' => null]);
            DB::table('billing_profiles')->orderBy('id')->chunkById(200, function ($profiles): void {
                foreach ($profiles as $profile) {
                    DB::table('workspaces')->where('id', $profile->legacy_workspace_id)->update([
                        'stripe_id' => $profile->stripe_id,
                        'pm_type' => $profile->pm_type,
                        'pm_last_four' => $profile->pm_last_four,
                        'trial_ends_at' => $profile->trial_ends_at,
                    ]);
                }
            });
        });

        foreach (self::CHILDREN as $child) {
            $this->configureForeignKey($child, 'workspace_id', 'workspaces', false, 'cascade');
            $this->configureForeignKey($child, 'billing_profile_id', 'billing_profiles', true, 'cascade');
        }
    }

    private function assertImportable(): void
    {
        if (DB::table('billing_profiles')->whereNotNull('is_primary')->exists()) {
            throw new LogicException('Cannot import workspace billing after account billing writes have started.');
        }
        if (DB::table('workspaces')->leftJoin('users', 'users.id', '=', 'workspaces.owner_id')->whereNull('users.id')->exists()) {
            throw new LogicException('Cannot import billing while a workspace has no valid owner.');
        }
        if (DB::table('billing_profiles')->leftJoin('workspaces', 'workspaces.id', '=', 'billing_profiles.legacy_workspace_id')
            ->where(function ($query): void {
                $query->whereNull('workspaces.id')->orWhereColumn('workspaces.owner_id', '!=', 'billing_profiles.user_id');
            })->exists()) {
            throw new LogicException('Cannot reassign an imported billing profile to a different workspace owner.');
        }
        foreach (self::CHILDREN as $child) {
            if (DB::table($child)->leftJoin('workspaces', 'workspaces.id', '=', $child.'.workspace_id')
                ->whereNull('workspaces.id')->exists()) {
                throw new LogicException("Cannot import orphaned billing rows from [{$child}].");
            }
        }
    }

    private function assertMappedChildren(): void
    {
        foreach (self::CHILDREN as $child) {
            $invalid = DB::table($child)->leftJoin('billing_profiles', 'billing_profiles.id', '=', $child.'.billing_profile_id')
                ->leftJoin('workspaces', 'workspaces.id', '=', $child.'.workspace_id')
                ->where(function ($query) use ($child): void {
                    $query->whereNull('billing_profiles.id')
                        ->orWhereNull('workspaces.id')
                        ->orWhereColumn('billing_profiles.legacy_workspace_id', '!=', $child.'.workspace_id')
                        ->orWhereColumn('billing_profiles.user_id', '!=', 'workspaces.owner_id');
                })->exists();
            if ($invalid) {
                throw new LogicException("Cannot complete billing cutover: [{$child}] has unmapped or mismatched rows.");
            }
        }
    }

    private function assertRestorable(): void
    {
        if (DB::table('billing_profiles')->whereNotNull('is_primary')->orWhereNull('legacy_workspace_id')->exists()) {
            throw new LogicException('Cannot restore workspace billing after account billing profiles have been created.');
        }
        if (DB::table('billing_profiles')->leftJoin('workspaces', 'workspaces.id', '=', 'billing_profiles.legacy_workspace_id')
            ->where(function ($query): void {
                $query->whereNull('workspaces.id')->orWhereColumn('workspaces.owner_id', '!=', 'billing_profiles.user_id');
            })->exists()) {
            throw new LogicException('Cannot restore billing to a missing or transferred workspace.');
        }
        $this->assertMappedChildren();

        $restoredCustomers = DB::table('workspaces')
            ->leftJoin('billing_profiles', 'billing_profiles.legacy_workspace_id', '=', 'workspaces.id')
            ->selectRaw('CASE WHEN billing_profiles.id IS NULL THEN workspaces.stripe_id ELSE billing_profiles.stripe_id END AS stripe_id');
        if (DB::query()->fromSub($restoredCustomers, 'restored_customers')
            ->whereNotNull('stripe_id')->groupBy('stripe_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new LogicException('Cannot restore duplicate Stripe customer identities to workspaces.');
        }
    }

    private function configureForeignKey(string $tableName, string $column, string $parent, bool $nullable, string $onDelete): void
    {
        $foreignKey = collect(Schema::getForeignKeys($tableName))->first(
            fn (array $key): bool => $key['columns'] === [$column] && $key['foreign_table'] === $parent,
        );
        $nullableMatches = Schema::getColumn($tableName, $column)['nullable'] === $nullable;
        $actionMatches = $foreignKey !== null && strtolower($foreignKey['on_delete']) === $onDelete;

        if ($foreignKey !== null && (! $nullableMatches || ! $actionMatches)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign([$column]));
            $foreignKey = null;
        }
        if (! $nullableMatches) {
            Schema::table($tableName, fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable($nullable)->change());
        }
        if ($foreignKey === null) {
            Schema::table($tableName, function (Blueprint $table) use ($column, $parent, $onDelete): void {
                $foreign = $table->foreign($column)->references('id')->on($parent);
                if ($onDelete === 'set null') {
                    $foreign->nullOnDelete();
                } else {
                    $foreign->cascadeOnDelete();
                }
            });
        }
    }
};
