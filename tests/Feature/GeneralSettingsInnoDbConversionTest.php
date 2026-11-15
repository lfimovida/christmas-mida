<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-1543 — the conversion's mechanics on a scratch copy of the prod table
 * (MyISAM + long-unique HASH), so no migrate is needed: no RefreshDatabase,
 * because every ALTER here would commit its transaction anyway.
 */
class GeneralSettingsInnoDbConversionTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_10_30_090000_convert_general_settings_to_innodb.php';

    private const TABLE = 'lf1543_general_settings_probe';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        DB::statement('DROP TABLE IF EXISTS `'.self::TABLE.'`');
        // DEV's SHOW CREATE TABLE general_settings, verbatim.
        DB::statement('CREATE TABLE `'.self::TABLE.'` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `key` varchar(255) NOT NULL,
            `value` text DEFAULT NULL,
            `type` varchar(255) NOT NULL DEFAULT \'string\',
            `description` varchar(255) DEFAULT NULL,
            `created_at` timestamp NULL DEFAULT NULL,
            `updated_at` timestamp NULL DEFAULT NULL,
            `vh_euribor_revision` bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `general_settings_key_unique` (`key`) USING HASH
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        DB::table(self::TABLE)->insert([
            ['key' => 'vh_default_euribor', 'value' => '2.217', 'type' => 'string', 'vh_euribor_revision' => 3],
            ['key' => 'lf1543_marker', 'value' => "linha 1\nlinha 2 — ç", 'type' => 'string', 'vh_euribor_revision' => 0],
        ]);
        $this->assertSame('MyISAM', $this->engine());
    }

    protected function tearDown(): void
    {
        DB::purge('lf1543_peer');
        DB::statement('DROP TABLE IF EXISTS `'.self::TABLE.'`');
        parent::tearDown();
    }

    private function migration(int $lockWaitSeconds = 5): object
    {
        $migration = require base_path(self::MIGRATION);
        $migration->table = self::TABLE;
        $migration->lockWaitSeconds = $lockWaitSeconds;

        return $migration;
    }

    private function engine(): string
    {
        return (string) DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', self::TABLE)->value('ENGINE');
    }

    private function rows(): array
    {
        return DB::table(self::TABLE)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** A second session holding a table lock: the ALTER's metadata lock must wait. */
    private function lockFromPeer(): void
    {
        config(['database.connections.lf1543_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'lf1543_peer'])]);
        DB::purge('lf1543_peer');
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection('lf1543_peer')->getPdo());
        DB::connection('lf1543_peer')->unprepared('LOCK TABLES `'.self::TABLE.'` READ');
    }

    private function unlockPeer(): void
    {
        DB::connection('lf1543_peer')->unprepared('UNLOCK TABLES');
    }

    public function test_defaults_are_the_real_table_and_five_seconds_three_times(): void
    {
        $migration = require base_path(self::MIGRATION);

        $this->assertSame('general_settings', $migration->table);
        $this->assertSame(5, $migration->lockWaitSeconds);
        $this->assertSame(3, $migration->maxAttempts);
    }

    public function test_myisam_is_converted_keeping_rows_unique_and_session_timeout(): void
    {
        $before = $this->rows();
        DB::statement('SET SESSION lock_wait_timeout = 77');

        $migration = $this->migration();
        $migration->up();

        $this->assertSame('InnoDB', $this->engine());
        $this->assertSame(1, $migration->attempts);
        $this->assertSame($before, $this->rows());
        $this->assertSame(77, (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS t')->t);
        $unique = DB::selectOne('SELECT INDEX_TYPE, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [DB::getDatabaseName(), self::TABLE, 'general_settings_key_unique']);
        $this->assertSame('BTREE', $unique->INDEX_TYPE);
        $this->assertSame(0, (int) $unique->NON_UNIQUE);
        try {
            DB::table(self::TABLE)->insert(['key' => 'lf1543_marker', 'value' => 'x', 'type' => 'string']);
            $this->fail('The unique on key must survive the conversion.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    public function test_innodb_table_is_left_untouched(): void
    {
        DB::statement('ALTER TABLE `'.self::TABLE.'` ENGINE=InnoDB');
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $migration = $this->migration();
        $migration->up();

        $this->assertSame('InnoDB', $this->engine());
        $this->assertSame(0, $migration->attempts);
        $this->assertSame([], array_values(array_filter($statements, fn ($sql) => stripos($sql, 'ALTER') !== false || stripos($sql, 'lock_wait_timeout') !== false)));
    }

    public function test_down_does_not_convert_back(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $this->assertSame('InnoDB', $this->engine());
    }

    public function test_outside_production_a_held_lock_is_retried_three_times_then_throws(): void
    {
        $this->assertFalse(app()->isProduction());
        $this->lockFromPeer();
        $migration = $this->migration(1);
        $started = microtime(true);
        try {
            $migration->up();
            $this->fail('Outside production a failed conversion must throw.');
        } catch (QueryException $e) {
            $this->assertSame(1205, (int) $e->errorInfo[1]);
        } finally {
            $this->unlockPeer();
        }

        $this->assertSame(3, $migration->attempts);
        $this->assertGreaterThanOrEqual(2.5, microtime(true) - $started);
        $this->assertSame('MyISAM', $this->engine());
    }

    public function test_in_production_a_held_lock_is_reported_and_the_deploy_goes_on(): void
    {
        $this->app['env'] = 'production';
        $this->assertTrue(app()->isProduction());
        Log::spy();
        $this->lockFromPeer();
        $migration = $this->migration(1);
        try {
            $migration->up();
        } finally {
            $this->unlockPeer();
        }

        $this->assertSame(3, $migration->attempts);
        $this->assertSame('MyISAM', $this->engine());
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => str_contains($message, 'could not convert '.self::TABLE)
            && ($context['attempts'] ?? null) === 3)->once();

        // The documented recovery (re-running up()) converts once the lock is gone.
        $again = $this->migration(1);
        $again->up();
        $this->assertSame('InnoDB', $this->engine());
    }
}
