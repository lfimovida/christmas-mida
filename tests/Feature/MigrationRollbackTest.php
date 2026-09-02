<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Regression test for LF-100114: migrate:rollback was broken on main because
 * several down() methods dropped an index still needed by a foreign key
 * (errno 1553), plus a few stale table/column names (1451 / 1091 / 1146).
 *
 * The headline offender named in the card is
 * 2026_07_20_000000_add_scenarios_to_funding_simulation_maps, whose down()
 * dropped fsm_proposal_scenario_bank_unique — the proposal_id FK's backing
 * index — before restoring an alternative. This proves the full
 * migrate -> migrate:rollback -> migrate round trip completes, and that the
 * simulation-maps migration's up() effects come and go across the cycle.
 *
 * It drives the migrator directly (not the DatabaseMigrations trait) so it can
 * assert on rollback itself. It rebuilds the schema, so it is intentionally
 * kept in its own file and leaves the database fully migrated at the end.
 *
 * Rebuilding the whole schema makes this ~2 min, so it is tagged 'migrations'
 * and excluded from the default suite in phpunit.xml. Run it on demand with
 * `php artisan test --group=migrations` (and in CI).
 */
#[Group('migrations')]
class MigrationRollbackTest extends TestCase
{
    private function indexExists(string $table, string $name): bool
    {
        return ! empty(DB::select(
            "SHOW INDEX FROM `{$table}` WHERE Key_name = ?",
            [$name]
        ));
    }

    public function test_full_migrate_rollback_migrate_round_trip_is_clean(): void
    {
        // 1. Fresh, fully-migrated schema (everything in a single batch).
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));

        // up() of the 2026_07_20 migration: scenario columns exist, the new
        // scenario unique exists and the old (proposal_id, bank_name) unique is
        // gone.
        $this->assertTrue(Schema::hasColumn('funding_simulation_maps', 'scenario_index'));
        $this->assertTrue(Schema::hasColumn('funding_simulation_maps', 'prestacao'));
        $this->assertTrue($this->indexExists('funding_simulation_maps', 'fsm_proposal_scenario_bank_unique'));
        $this->assertFalse($this->indexExists('funding_simulation_maps', 'funding_simulation_maps_proposal_id_bank_name_unique'));

        // 2. Roll the whole batch back. Before the fix this aborted with 1553 on
        //    the funding_simulation_maps unique (and later on 1451/1091/1146).
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        $this->assertFalse(Schema::hasTable('funding_simulation_maps'));

        // 3. Re-apply everything: the down() methods must leave the schema in a
        //    state where up() can run again (repeatability).
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertTrue(Schema::hasColumn('funding_simulation_maps', 'scenario_index'));
        $this->assertTrue($this->indexExists('funding_simulation_maps', 'fsm_proposal_scenario_bank_unique'));
        $this->assertFalse($this->indexExists('funding_simulation_maps', 'funding_simulation_maps_proposal_id_bank_name_unique'));
    }
}
