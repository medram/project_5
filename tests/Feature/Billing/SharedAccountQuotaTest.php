<?php

namespace Tests\Feature\Billing;

use App\Enums\PlanMetric;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\AccountBillingLock;
use App\Services\Billing\EnforcesPlanLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use Tests\TestCase;

class SharedAccountQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_fence_reloads_the_selected_workspace_and_rejects_stale_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $workspace = $owner->personalWorkspace()->sole();
        $locked = DB::transaction(fn () => app(AccountBillingLock::class)->workspace($workspace, $other->id));
        $this->assertTrue($locked->is($workspace));

        DB::table('workspaces')->where('id', $workspace->id)->update(['owner_id' => $other->id]);
        try {
            DB::transaction(fn () => app(AccountBillingLock::class)->workspace($workspace));
            $this->fail('A stale workspace must not be mutated under the wrong owner fence.');
        } catch (ValidationException $exception) {
            $this->assertSame('Workspace ownership changed. Reload and try again.', $exception->errors()['workspace'][0]);
        }
    }

    public function test_last_pooled_slot_is_serialized_across_connections(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'account-quota-');
        $this->assertNotFalse($file);
        $name = 'quota_probe';
        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true,
            'busy_timeout' => 50, 'journal_mode' => 'wal', 'synchronous' => 'normal', 'transaction_mode' => 'DEFERRED',
        ]);
        DB::purge($name);
        $original = DB::getDefaultConnection();
        try {
            Artisan::call('migrate', ['--database' => $name, '--force' => true]);
            DB::setDefaultConnection($name);
            $owner = User::factory()->create();
            $first = $owner->personalWorkspace()->sole();
            $second = Workspace::query()->create(['owner_id' => $owner->id, 'name' => 'Sibling', 'slug' => 'quota-sibling']);
            $second->members()->attach($owner->id, ['role' => 'owner']);
            Plan::query()->where('code', 'free')->update(['link_limit' => 2]);
            $this->link($first, $owner, 'first-a');
            $pdo = new PDO('sqlite:'.$file);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = 50');
            $contended = null;

            DB::transaction(function () use ($second, $owner, $pdo, &$contended): void {
                app(AccountBillingLock::class)->workspace($second);
                try {
                    $pdo->exec('BEGIN IMMEDIATE');
                    $pdo->exec('ROLLBACK');
                } catch (\PDOException $exception) {
                    $contended = $exception->getMessage();
                }
                app(EnforcesPlanLimits::class)->create($second, PlanMetric::Links, fn (Workspace $locked) => $locked->links()->create([
                    'user_id' => $owner->id, 'slug' => 'committed-a', 'destination_url' => 'https://example.test/a', 'is_active' => true,
                ]));
            });

            $this->assertNotNull($contended, 'The competing connection must be blocked by the owner fence.');
            $this->expectException(ValidationException::class);
            app(EnforcesPlanLimits::class)->create($second, PlanMetric::Links, fn (Workspace $locked) => $locked->links()->create([
                'user_id' => $owner->id, 'slug' => 'rejected-b', 'destination_url' => 'https://example.test/b', 'is_active' => true,
            ]));
        } finally {
            DB::setDefaultConnection($original);
            DB::purge($name);
            @unlink($file);
        }
    }

    private function link(Workspace $workspace, User $owner, string $slug): void
    {
        $workspace->links()->create([
            'user_id' => $owner->id, 'slug' => $slug, 'destination_url' => "https://example.test/{$slug}", 'is_active' => true,
        ]);
    }
}
