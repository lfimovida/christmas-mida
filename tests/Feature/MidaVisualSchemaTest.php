<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Database contract for the visual-release tables.
 *
 * These tables coordinate transactions and row locks, so their engine and
 * relationship indexes are part of the feature contract.  The test is kept in
 * the migrations group because the schema assertions require a real MySQL
 * information_schema connection.
 */
#[Group('migrations')]
class MidaVisualSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'mida_visual_releases',
        'mida_visual_active',
        'mida_visual_activation_events',
    ];

    public function test_visual_tables_are_transactional_and_have_no_foreign_keys(): void
    {
        foreach (self::TABLES as $table) {
            $engine = DB::selectOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            );

            $this->assertSame('InnoDB', $engine?->ENGINE, $table);
            $this->assertSame(0, (int) DB::scalar(
                'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            ), $table.' must not define foreign keys');
        }

        foreach ([
            ['mida_visual_releases', ['created_by']],
            ['mida_visual_active', ['release_id']],
            ['mida_visual_activation_events', ['from_release_id']],
            ['mida_visual_activation_events', ['to_release_id']],
            ['mida_visual_activation_events', ['actor_id']],
        ] as [$table, $columns]) {
            $this->assertTrue(Schema::hasIndex($table, $columns), $table.'('.implode(',', $columns).') index missing');
        }
    }

    public function test_visual_migration_is_replay_safe_and_does_not_change_existing_rows(): void
    {
        $snapshot = DB::table('mida_visual_active')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $historyCount = DB::table('mida_visual_activation_events')->count();

        $migration = require database_path('migrations/2026_09_29_100000_make_mida_visual_tables_transactional.php');
        $migration->up();
        $migration->up();

        $this->assertSame($snapshot, DB::table('mida_visual_active')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($historyCount, DB::table('mida_visual_activation_events')->count());

        foreach (self::TABLES as $table) {
            $this->assertSame('InnoDB', DB::selectOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )?->ENGINE, $table);
        }
    }

    public function test_migrations_can_be_reapplied_from_zero(): void
    {
        $this->prepareDdl();
        $migrations = array_map(fn ($file) => require $file, glob(database_path('migrations/2026_09_25_*mida*.php')));
        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }
        $engine = DB::scalar('SELECT @@SESSION.default_storage_engine');
        try {
            DB::statement('SET SESSION default_storage_engine = MyISAM');
            foreach ($migrations as $migration) {
                $migration->up();
            }
            $this->test_visual_tables_are_transactional_and_have_no_foreign_keys();
            $reconcile = require database_path('migrations/2026_09_29_100000_make_mida_visual_tables_transactional.php');
            $reconcile->down();
            $reconcile->up();
            $reconcile->up();
            $this->test_visual_tables_are_transactional_and_have_no_foreign_keys();
        } finally {
            DB::statement("SET SESSION default_storage_engine = '{$engine}'");
        }
    }

    public function test_existing_foreign_keys_are_removed(): void
    {
        $this->prepareDdl();
        DB::statement('ALTER TABLE mida_visual_releases ADD CONSTRAINT mida_visual_releases_created_by_fk FOREIGN KEY (created_by) REFERENCES users(id)');
        DB::statement('ALTER TABLE mida_visual_active ADD CONSTRAINT mida_visual_active_release_fk FOREIGN KEY (release_id) REFERENCES mida_visual_releases(id)');
        DB::statement('ALTER TABLE mida_visual_activation_events ADD CONSTRAINT mida_visual_events_from_fk FOREIGN KEY (from_release_id) REFERENCES mida_visual_releases(id)');
        DB::statement('ALTER TABLE mida_visual_activation_events ADD CONSTRAINT mida_visual_events_to_fk FOREIGN KEY (to_release_id) REFERENCES mida_visual_releases(id)');
        DB::statement('ALTER TABLE mida_visual_activation_events ADD CONSTRAINT mida_visual_events_actor_fk FOREIGN KEY (actor_id) REFERENCES users(id)');

        $this->assertSame(5, (int) DB::scalar("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('mida_visual_releases', 'mida_visual_active', 'mida_visual_activation_events')"));

        $migration = require database_path('migrations/2026_09_29_100000_make_mida_visual_tables_transactional.php');
        $migration->up();

        foreach (self::TABLES as $table) {
            $this->assertSame(0, (int) DB::scalar(
                'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]
            ));
        }

        $this->test_visual_tables_are_transactional_and_have_no_foreign_keys();
    }

    public function test_legacy_myisam_tables_with_data_converge_without_touching_other_mida_tables(): void
    {
        $this->prepareDdl();
        $otherEngines = collect(DB::select(
            "SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, 5) = 'mida_'
             AND TABLE_NAME NOT IN (?, ?, ?)", self::TABLES
        ))->mapWithKeys(fn ($row) => [$row->name => $row->engine])->all();

        $release = DB::table('mida_visual_releases')->insertGetId(['note' => 'legacy', 'bust' => '{}', 'full' => '{}', 'created_by' => null, 'created_at' => now()]);
        DB::table('mida_visual_active')->where('id', 1)->update(['release_id' => $release, 'revision' => 4]);
        $event = DB::table('mida_visual_activation_events')->insertGetId(['from_release_id' => null, 'to_release_id' => $release, 'actor_id' => null, 'reason' => 'legacy', 'created_at' => now()]);
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE `{$table}` ENGINE = MyISAM");
        }

        $migration = require database_path('migrations/2026_09_29_100000_make_mida_visual_tables_transactional.php');
        $migration->up();

        $this->assertSame($release, DB::table('mida_visual_active')->value('release_id'));
        $this->assertSame(4, DB::table('mida_visual_active')->value('revision'));
        $this->assertSame(1, DB::table('mida_visual_activation_events')->where('id', $event)->count());
        foreach ($otherEngines as $table => $engine) {
            $this->assertSame($engine, DB::selectOne(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]
            )?->ENGINE, $table.' must not be converted');
        }

        $migration->up();
        $this->test_visual_tables_are_transactional_and_have_no_foreign_keys();
        $this->assertSame('legacy', DB::table('mida_visual_releases')->where('id', $release)->value('note'));
        $this->assertSame($release, DB::table('mida_visual_activation_events')->where('id', $event)->value('to_release_id'));
    }

    private function prepareDdl(): void
    {
        DB::rollBack();
        RefreshDatabaseState::$migrated = false;
    }
}
