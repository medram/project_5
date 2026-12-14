<?php

namespace Tests\Feature\Installation;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_composite_indexes_fit_mysql_and_mariadb_identifier_limits(): void
    {
        foreach ([
            ['link_page_blocks', ['link_page_id', 'link_page_variant_id', 'position']],
            ['workspace_plan_overrides', ['workspace_id', 'revoked_at', 'expires_at']],
        ] as [$table, $columns]) {
            $indexes = array_values(array_filter(
                Schema::getIndexes($table),
                fn (array $index): bool => $index['columns'] === $columns,
            ));

            $this->assertCount(1, $indexes, "Missing composite index on {$table}");
            $this->assertLessThanOrEqual(64, strlen($indexes[0]['name']), "Index on {$table} exceeds the database identifier limit");
        }
    }

    public function test_bio_page_creation_without_appearance_receives_an_empty_object(): void
    {
        $user = User::factory()->create();
        $id = DB::table('bio_pages')->insertGetId([
            'user_id' => $user->id,
            'workspace_id' => $user->current_workspace_id,
            'handle' => 'default-appearance',
            'display_name' => 'Default appearance',
        ]);

        $this->assertEquals((object) [], json_decode(DB::table('bio_pages')->where('id', $id)->value('appearance')));
    }

    public function test_current_schema_index_names_fit_database_identifier_limits(): void
    {
        $tooLong = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getIndexes($table['name']) as $index) {
                if (strlen($index['name']) > 64) {
                    $tooLong[] = $index['name'];
                }
            }
        }

        $this->assertSame([], $tooLong, 'Index names exceed the MySQL/MariaDB 64-character limit');
    }

    public function test_variant_rollback_accepts_both_current_and_legacy_sqlite_index_names(): void
    {
        $migration = require database_path('migrations/2026_10_23_000400_create_link_page_variants.php');

        foreach ([false, true] as $legacy) {
            DB::beginTransaction();
            try {
                if ($legacy) {
                    $indexes = array_values(array_filter(
                        Schema::getIndexes('link_page_blocks'),
                        fn (array $index): bool => $index['columns'] === ['link_page_id', 'link_page_variant_id', 'position'],
                    ));
                    $this->assertCount(1, $indexes);
                    Schema::table('link_page_blocks', fn (Blueprint $table) => $table->dropIndex($indexes[0]['name']));
                    Schema::table('link_page_blocks', fn (Blueprint $table) => $table->index(
                        ['link_page_id', 'link_page_variant_id', 'position'],
                        'link_page_blocks_link_page_id_link_page_variant_id_position_index',
                    ));
                }

                $migration->down();
                $this->assertFalse(Schema::hasColumn('link_page_blocks', 'link_page_variant_id'));
                $this->assertFalse(Schema::hasTable('link_page_variants'));
            } finally {
                DB::rollBack();
            }
        }
    }
}
