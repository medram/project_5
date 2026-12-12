<?php

namespace Tests\Feature\Billing;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class MemberBillingMigrationTest extends TestCase
{
    private const LEGACY_LAST = '2026_11_25_000002_create_paypal_subscriptions_table.php';

    private const EXPANSION = '2026_12_12_000000_expand_member_billing_profiles.php';

    private const CUTOVER = '2026_12_12_000001_cut_over_member_billing_profiles.php';

    private const CHILDREN = ['subscriptions', 'paypal_subscriptions', 'payment_checkout_attempts', 'workspace_plan_overrides', 'billing_health_records'];

    public function test_expansion_preserves_legacy_writes_and_rolls_back_only_its_owner_index(): void
    {
        $connection = $this->legacyConnection();
        $db = DB::connection($connection);
        $schema = Schema::connection($connection);
        $now = now();
        $owner = $db->table('users')->insertGetId([
            'name' => 'Billing owner', 'email' => 'billing-owner@example.test', 'password' => 'secret',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $workspace = $db->table('workspaces')->insertGetId([
            'name' => 'Legacy workspace', 'slug' => 'legacy-billing', 'owner_id' => $owner,
            'stripe_id' => 'cus_legacy', 'pm_type' => 'card', 'pm_last_four' => '4242',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $originalIndexes = $schema->getIndexes('workspaces');
        $hadOwnerIndex = collect($originalIndexes)->contains(fn (array $index): bool => ($index['columns'][0] ?? null) === 'owner_id');

        $this->runExpansion($connection);

        $this->assertTrue($schema->hasTable('billing_profiles'));
        $this->assertTrue(collect($schema->getIndexes('workspaces'))->contains(fn (array $index): bool => ($index['columns'][0] ?? null) === 'owner_id'));
        foreach (['subscriptions', 'paypal_subscriptions', 'payment_checkout_attempts', 'workspace_plan_overrides', 'billing_health_records'] as $table) {
            $this->assertTrue($schema->getColumn($table, 'billing_profile_id')['nullable']);
        }
        $db->table('subscriptions')->insert([
            'workspace_id' => $workspace, 'type' => 'default', 'stripe_id' => 'sub_legacy',
            'stripe_status' => 'active', 'stripe_price' => 'price_legacy', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('billing_profiles')->insert([
            ['user_id' => $owner, 'is_primary' => null, 'legacy_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now],
            ['user_id' => $owner, 'is_primary' => true, 'legacy_workspace_id' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        try {
            $db->table('billing_profiles')->insert(['user_id' => $owner, 'is_primary' => true]);
            $this->fail('A user must not have two primary billing profiles.');
        } catch (QueryException) {
            // The unique key is enforced by the database.
        }
        $this->assertSame('cus_legacy', $db->table('workspaces')->where('id', $workspace)->value('stripe_id'));
        $this->assertSame('sub_legacy', $db->table('subscriptions')->where('workspace_id', $workspace)->value('stripe_id'));
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));

        $db->table('billing_profiles')->delete();
        Artisan::call('migrate:rollback', ['--database' => $connection, '--step' => 1, '--force' => true]);

        $this->assertFalse($schema->hasTable('billing_profiles'));
        $this->assertFalse($schema->hasColumn('subscriptions', 'billing_profile_id'));
        $this->assertSame('sub_legacy', $db->table('subscriptions')->where('workspace_id', $workspace)->value('stripe_id'));
        $this->assertSame($hadOwnerIndex, collect($schema->getIndexes('workspaces'))->contains(fn (array $index): bool => ($index['columns'][0] ?? null) === 'owner_id'));
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    public function test_expansion_preserves_a_preexisting_named_owner_index_on_rollback(): void
    {
        $connection = $this->legacyConnection();
        $schema = Schema::connection($connection);
        if (! collect($schema->getIndexes('workspaces'))->contains(fn (array $index): bool => $index['name'] === 'workspaces_owner_id_index')) {
            $schema->table('workspaces', fn ($table) => $table->index('owner_id', 'workspaces_owner_id_index'));
        }

        $this->runExpansion($connection);
        Artisan::call('migrate:rollback', ['--database' => $connection, '--step' => 1, '--force' => true]);

        $this->assertTrue(collect($schema->getIndexes('workspaces'))->contains(fn (array $index): bool => $index['name'] === 'workspaces_owner_id_index'));
        $this->assertSame([], DB::connection($connection)->select('PRAGMA foreign_key_check'));
    }

    public function test_cutover_preserves_provider_records_and_reverses_before_account_writes(): void
    {
        $connection = $this->legacyConnection();
        $db = DB::connection($connection);
        $schema = Schema::connection($connection);
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $before = $this->childRows($connection);
        $this->runCutover($connection);

        $profiles = $db->table('billing_profiles')->get()->keyBy('legacy_workspace_id');
        $this->assertCount(4, $profiles);
        $this->assertSame($fixture['owner'], $profiles[$fixture['first']]->user_id);
        $this->assertSame($fixture['owner'], $profiles[$fixture['second']]->user_id);
        $this->assertSame($fixture['otherOwner'], $profiles[$fixture['other']]->user_id);
        $this->assertSame('cus_first', $profiles[$fixture['first']]->stripe_id);
        $this->assertSame('cus_second', $profiles[$fixture['second']]->stripe_id);
        $this->assertFalse($profiles->has($fixture['empty']));
        foreach (self::CHILDREN as $table) {
            $this->assertSame(0, $db->table($table)->whereNull('billing_profile_id')->count());
            $this->assertFalse($schema->getColumn($table, 'billing_profile_id')['nullable']);
            $this->assertTrue($schema->getColumn($table, 'workspace_id')['nullable']);
            foreach ($db->table($table)->get() as $row) {
                $this->assertSame($profiles[$row->workspace_id]->id, $row->billing_profile_id);
            }
        }
        $this->assertSame($before, $this->childRows($connection));
        $this->assertSame('si_item_only', $db->table('subscription_items')->value('stripe_id'));
        $this->assertSame('price_item_only', $db->table('subscription_items')->value('stripe_price'));
        $this->assertSame($fixture['link'], $db->table('links')->value('id'));
        $this->assertSame($fixture['second'], $db->table('links')->value('workspace_id'));
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));

        $originalDefault = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection($connection);
            (require database_path('migrations/'.self::CUTOVER))->up();
        } finally {
            DB::setDefaultConnection($originalDefault);
        }
        $this->assertSame($profiles[$fixture['second']]->id, $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['second'])->value('id'));
        $this->assertSame($before, $this->childRows($connection));

        $db->table('billing_profiles')->where('id', $profiles[$fixture['first']]->id)
            ->update(['stripe_id' => 'cus_first_updated', 'pm_last_four' => '3333']);
        Artisan::call('migrate:rollback', ['--database' => $connection, '--step' => 1, '--force' => true]);
        $this->assertSame('cus_first_updated', $db->table('workspaces')->where('id', $fixture['first'])->value('stripe_id'));
        $this->assertSame('3333', $db->table('workspaces')->where('id', $fixture['first'])->value('pm_last_four'));
        $this->assertSame($before, $this->childRows($connection));
        foreach (self::CHILDREN as $table) {
            $this->assertFalse($schema->getColumn($table, 'workspace_id')['nullable']);
            $this->assertTrue($schema->getColumn($table, 'billing_profile_id')['nullable']);
        }

        $this->runCutover($connection);
        $this->assertSame($profiles[$fixture['first']]->id, $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['first'])->value('id'));
        $this->assertSame('cus_first_updated', $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['first'])->value('stripe_id'));
        $this->assertSame($before, $this->childRows($connection));
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    public function test_cutover_rollback_refuses_a_primary_profile_before_schema_changes(): void
    {
        $connection = $this->legacyConnection();
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $this->runCutover($connection);
        $db = DB::connection($connection);
        $db->table('billing_profiles')->insert(['user_id' => $fixture['owner'], 'is_primary' => true]);

        $this->assertRollbackRefused($connection);
        $this->assertFalse(Schema::connection($connection)->getColumn('subscriptions', 'billing_profile_id')['nullable']);
        $this->assertTrue($db->table('billing_profiles')->where('user_id', $fixture['owner'])->where('is_primary', true)->exists());
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    public function test_cutover_rollback_refuses_a_transferred_origin_before_schema_changes(): void
    {
        $connection = $this->legacyConnection();
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $this->runCutover($connection);
        $db = DB::connection($connection);
        $db->table('workspaces')->where('id', $fixture['first'])->update(['owner_id' => $fixture['otherOwner']]);

        $this->assertRollbackRefused($connection);
        $this->assertFalse(Schema::connection($connection)->getColumn('subscriptions', 'billing_profile_id')['nullable']);
        $this->assertSame($fixture['owner'], $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['first'])->value('user_id'));
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    public function test_deleting_an_origin_workspace_keeps_its_payer_history_and_blocks_rollback(): void
    {
        $connection = $this->legacyConnection();
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $this->runCutover($connection);
        $db = DB::connection($connection);
        $profileId = $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['health'])->value('id');
        $db->table('workspaces')->where('id', $fixture['health'])->delete();

        $this->assertTrue($db->table('billing_profiles')->where('id', $profileId)->exists());
        $this->assertTrue($db->table('billing_health_records')->where('billing_profile_id', $profileId)->whereNull('workspace_id')->exists());
        $this->assertRollbackRefused($connection);
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    public function test_cutover_rejects_orphaned_workspace_ownership_before_mapping(): void
    {
        $connection = $this->legacyConnection();
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $db = DB::connection($connection);
        $db->statement('PRAGMA foreign_keys = OFF');
        $db->table('workspaces')->where('id', $fixture['first'])->update(['owner_id' => 999999]);
        $db->statement('PRAGMA foreign_keys = ON');

        try {
            $this->runCutover($connection);
            $this->fail('Cutover must refuse an orphaned workspace owner.');
        } catch (LogicException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertSame(0, $db->table('billing_profiles')->count());
        $this->assertTrue(Schema::connection($connection)->getColumn('subscriptions', 'billing_profile_id')['nullable']);
    }

    public function test_cutover_rollback_refuses_duplicate_restored_customer_ids_before_ddl(): void
    {
        $connection = $this->legacyConnection();
        $fixture = $this->seedCutoverFixtures($connection);
        $this->runExpansion($connection);
        $this->runCutover($connection);
        $db = DB::connection($connection);
        $db->table('workspaces')->where('id', $fixture['empty'])->update(['stripe_id' => 'cus_conflict']);
        $db->table('billing_profiles')->where('legacy_workspace_id', $fixture['first'])->update(['stripe_id' => 'cus_conflict']);

        $this->assertRollbackRefused($connection);
        $this->assertSame('cus_conflict', $db->table('workspaces')->where('id', $fixture['empty'])->value('stripe_id'));
        $this->assertFalse(Schema::connection($connection)->getColumn('subscriptions', 'billing_profile_id')['nullable']);
        $this->assertSame([], $db->select('PRAGMA foreign_key_check'));
    }

    private function assertRollbackRefused(string $connection): void
    {
        try {
            Artisan::call('migrate:rollback', ['--database' => $connection, '--step' => 1, '--force' => true]);
            $this->fail('Rollback must refuse a billing state that cannot be restored safely.');
        } catch (LogicException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    private function runCutover(string $connection): void
    {
        $path = database_path('migrations/'.self::CUTOVER);
        $this->assertFileExists($path);
        Artisan::call('migrate', ['--database' => $connection, '--path' => [$path], '--realpath' => true, '--force' => true]);
    }

    private function childRows(string $connection): array
    {
        $result = [];
        foreach (self::CHILDREN as $table) {
            $result[$table] = DB::connection($connection)->table($table)->orderBy('id')->get()
                ->map(function (object $row): array {
                    $values = (array) $row;
                    unset($values['billing_profile_id']);

                    return $values;
                })->all();
        }

        return $result;
    }

    private function seedCutoverFixtures(string $connection): array
    {
        $db = DB::connection($connection);
        $now = now();
        $owner = $db->table('users')->insertGetId(['name' => 'First owner', 'email' => 'first@example.test', 'password' => 'secret']);
        $otherOwner = $db->table('users')->insertGetId(['name' => 'Other owner', 'email' => 'other@example.test', 'password' => 'secret']);
        $workspace = fn (string $slug, int $user, ?string $stripe = null): int => (int) $db->table('workspaces')->insertGetId([
            'name' => $slug, 'slug' => $slug, 'owner_id' => $user, 'stripe_id' => $stripe,
            'pm_type' => $stripe === null ? null : 'card', 'pm_last_four' => $stripe === null ? null : '4242',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $first = $workspace('billing-first', $owner, 'cus_first');
        $second = $workspace('billing-second', $owner, 'cus_second');
        $health = $workspace('billing-health', $owner);
        $empty = $workspace('billing-empty', $owner);
        $other = $workspace('billing-other', $otherOwner, 'cus_other');
        $pro = (int) $db->table('plans')->where('code', 'pro')->value('id');
        $business = (int) $db->table('plans')->where('code', 'business')->value('id');
        foreach ([[$pro, 'price_first'], [$business, 'price_item_only']] as [$plan, $price]) {
            $db->table('plan_stripe_prices')->insert([
                'plan_id' => $plan, 'stripe_price_id' => $price, 'interval' => 'month', 'currency' => 'USD',
                'unit_amount' => 2900, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $db->table('subscriptions')->insert([
            'workspace_id' => $first, 'type' => 'default', 'stripe_id' => 'sub_first', 'stripe_status' => 'active',
            'stripe_price' => 'price_first', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $itemSubscription = $db->table('subscriptions')->insertGetId([
            'workspace_id' => $second, 'type' => 'default', 'stripe_id' => 'sub_second', 'stripe_status' => 'active',
            'stripe_price' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('subscription_items')->insert([
            'subscription_id' => $itemSubscription, 'stripe_id' => 'si_item_only', 'stripe_product' => 'prod_second',
            'stripe_price' => 'price_item_only', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $paypalPrice = $db->table('plan_paypal_prices')->insertGetId([
            'plan_id' => $pro, 'paypal_plan_id' => 'P-pro', 'interval' => 'month', 'currency' => 'USD',
            'unit_amount' => 2900, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('paypal_subscriptions')->insert([
            'workspace_id' => $first, 'plan_paypal_price_id' => $paypalPrice,
            'custom_id' => '11111111-1111-4111-8111-111111111111', 'paypal_subscription_id' => 'I-pro',
            'status' => 'ACTIVE', 'last_paid_at' => $now, 'next_billing_at' => $now->copy()->addMonth(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('payment_checkout_attempts')->insert([
            'workspace_id' => $second, 'plan_id' => $pro, 'provider' => 'paypal', 'interval' => 'month',
            'reference' => '22222222-2222-4222-8222-222222222222', 'provider_id' => 'I-pending',
            'approval_url' => 'https://example.test/approve', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('workspace_plan_overrides')->insert([
            'workspace_id' => $second, 'plan_id' => $pro, 'source' => 'manual', 'reason' => 'Fixture',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('billing_health_records')->insert([
            'workspace_id' => $health, 'type' => 'unmapped_stripe_price', 'stripe_price' => 'price_unknown',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $link = $db->table('links')->insertGetId([
            'workspace_id' => $second, 'user_id' => $owner, 'slug' => 'billing-fixture-link',
            'destination_url' => 'https://example.test', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return compact('owner', 'otherOwner', 'first', 'second', 'health', 'empty', 'other', 'link');
    }

    private function legacyConnection(): string
    {
        $name = 'member_billing_probe';
        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            'busy_timeout' => null, 'journal_mode' => null, 'synchronous' => null, 'transaction_mode' => 'DEFERRED',
        ]);
        DB::purge($name);
        DB::connection($name);
        $paths = collect(glob(database_path('migrations/*.php')))
            ->filter(fn (string $path): bool => basename($path) <= self::LEGACY_LAST)
            ->sort()->values()->all();
        Artisan::call('migrate', ['--database' => $name, '--path' => $paths, '--realpath' => true, '--force' => true]);

        return $name;
    }

    private function runExpansion(string $connection): void
    {
        $path = database_path('migrations/'.self::EXPANSION);
        $this->assertFileExists($path);
        Artisan::call('migrate', ['--database' => $connection, '--path' => [$path], '--realpath' => true, '--force' => true]);
    }
}
