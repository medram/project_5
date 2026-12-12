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

    private const OWNER_INDEX_MARKER = 'billing_profiles_user_primary_owner_index_unique';

    public function up(): void
    {
        $ownerIndexed = collect(Schema::getIndexes('workspaces'))
            ->contains(fn (array $index): bool => ($index['columns'][0] ?? null) === 'owner_id');

        if (! Schema::hasTable('billing_profiles')) {
            $collation = Schema::getColumn('workspaces', 'stripe_id')['collation'];
            Schema::create('billing_profiles', function (Blueprint $table) use ($ownerIndexed, $collation): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('is_primary')->nullable();
                $table->unsignedBigInteger('legacy_workspace_id')->nullable()->unique();
                $stripeId = $table->string('stripe_id', 191)->nullable();
                if ($collation !== null) {
                    $stripeId->collation($collation);
                }
                $stripeId->unique();
                $table->string('pm_type', 40)->nullable();
                $table->string('pm_last_four', 4)->nullable();
                $table->timestamp('trial_ends_at')->nullable();
                $table->timestamps();
                $table->unique(
                    ['user_id', 'is_primary'],
                    $ownerIndexed ? 'billing_profiles_user_primary_unique' : self::OWNER_INDEX_MARKER,
                );
            });
        }

        if (! $ownerIndexed && $this->addedOwnerIndex()) {
            Schema::table('workspaces', fn (Blueprint $table) => $table->index('owner_id', 'workspaces_owner_id_index'));
        }

        foreach (self::CHILDREN as $child) {
            if (! Schema::hasColumn($child, 'billing_profile_id')) {
                Schema::table($child, fn (Blueprint $table) => $table->unsignedBigInteger('billing_profile_id')->nullable());
            }
            $unique = $child === 'payment_checkout_attempts';
            $indexName = $child.'_billing_profile_id_'.($unique ? 'unique' : 'index');
            if (! Schema::hasIndex($child, $indexName)) {
                Schema::table($child, function (Blueprint $table) use ($unique, $indexName): void {
                    if ($unique) {
                        $table->unique('billing_profile_id', $indexName);
                    } else {
                        $table->index('billing_profile_id', $indexName);
                    }
                });
            }
            $hasForeignKey = collect(Schema::getForeignKeys($child))->contains(
                fn (array $key): bool => $key['columns'] === ['billing_profile_id'] && $key['foreign_table'] === 'billing_profiles',
            );
            if (! $hasForeignKey) {
                Schema::table($child, fn (Blueprint $table) => $table->foreign('billing_profile_id')->references('id')->on('billing_profiles')->cascadeOnDelete());
            }
        }
    }

    public function down(): void
    {
        if (DB::table('billing_profiles')->whereNotNull('is_primary')->exists()) {
            throw new LogicException('Cannot remove billing profiles after an account has acquired a primary billing profile.');
        }

        foreach (self::CHILDREN as $child) {
            Schema::table($child, function (Blueprint $table) use ($child): void {
                $table->dropForeign(['billing_profile_id']);
                if ($child === 'payment_checkout_attempts') {
                    $table->dropUnique(['billing_profile_id']);
                } else {
                    $table->dropIndex(['billing_profile_id']);
                }
                $table->dropColumn('billing_profile_id');
            });
        }

        if ($this->addedOwnerIndex() && Schema::hasIndex('workspaces', 'workspaces_owner_id_index')) {
            Schema::table('workspaces', fn (Blueprint $table) => $table->dropIndex('workspaces_owner_id_index'));
        }
        Schema::dropIfExists('billing_profiles');
    }

    private function addedOwnerIndex(): bool
    {
        return Schema::hasIndex('billing_profiles', self::OWNER_INDEX_MARKER, 'unique');
    }
};
