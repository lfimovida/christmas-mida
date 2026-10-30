<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * LF-1543 — prod/DEV have general_settings as MyISAM (with MariaDB's HASH
 * unique), so the VH Euribor proposal refused to run. The ALTERs below commit
 * implicitly, hence DatabaseMigrations and a re-migrate after each test.
 */
class GeneralSettingsInnoDbMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_10_30_090000_convert_general_settings_to_innodb.php';

    public function runDatabaseMigrations()
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(static function () {
            RefreshDatabaseState::$migrated = false;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('CEO', 'web');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);
    }

    private function engine(): string
    {
        return (string) DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'general_settings')->value('ENGINE');
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    /** The prod shape: MyISAM, and the unique on `key` as MariaDB's long-unique HASH. */
    private function makeProdShape(): void
    {
        DB::statement('ALTER TABLE general_settings DROP INDEX general_settings_key_unique');
        DB::statement('ALTER TABLE general_settings ENGINE=MyISAM');
        DB::statement('ALTER TABLE general_settings ADD UNIQUE KEY general_settings_key_unique (`key`) USING HASH');
        $this->assertSame('MyISAM', $this->engine());
    }

    private function observation(): array
    {
        return [
            'provider' => 'bpstat',
            'variable_key' => 'vh_default_euribor',
            'unit' => 'percent',
            'value' => '2.9537',
            'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null,
            'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ];
    }

    public function test_myisam_general_settings_is_converted_keeping_rows_and_unique_and_vh_proposal_runs(): void
    {
        $this->makeProdShape();
        DB::table('general_settings')->insert(['key' => 'lf1543_marker', 'value' => "linha 1\nlinha 2 — ç", 'type' => 'string', 'vh_euribor_revision' => 7]);
        $before = DB::table('general_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertNotEmpty(array_filter($before, fn ($r) => $r['key'] === 'vh_default_euribor'));

        // The reported failure, reproduced on the prod shape.
        try {
            app(DynamicSettingService::class)->record($this->observation());
            $this->fail('The VH proposal should refuse a MyISAM general_settings.');
        } catch (RuntimeException $e) {
            $this->assertSame('A operação requer a tabela general_settings em InnoDB.', $e->getMessage());
        }
        $this->expectRuntimeOnSetValue('A revisão VH requer general_settings em InnoDB.');

        $this->migrate();

        $this->assertSame('InnoDB', $this->engine());
        $this->assertSame($before, DB::table('general_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $unique = DB::selectOne("SELECT INDEX_TYPE, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'general_settings' AND INDEX_NAME = 'general_settings_key_unique'", [DB::getDatabaseName()]);
        $this->assertSame('BTREE', $unique->INDEX_TYPE);
        $this->assertSame(0, (int) $unique->NON_UNIQUE);
        try {
            DB::table('general_settings')->insert(['key' => 'lf1543_marker', 'value' => 'x', 'type' => 'string']);
            $this->fail('The unique on key must survive the conversion.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        // The VH path now runs end to end: proposal, approval, revision bump.
        $proposal = app(DynamicSettingService::class)->record($this->observation());
        $this->assertNotNull($proposal);
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        $revision = (int) DB::table('general_settings')->where('key', 'vh_default_euribor')->value('vh_euribor_revision');
        $this->assertSame('approved', app(DynamicSettingService::class)->decide($proposal->id, $actor, 'approve'));
        $this->assertSame('2.954', GeneralSetting::getValue('vh_default_euribor'));
        $this->assertSame($revision + 1, (int) DB::table('general_settings')->where('key', 'vh_default_euribor')->value('vh_euribor_revision'));
    }

    public function test_innodb_general_settings_is_left_untouched(): void
    {
        $this->assertSame('InnoDB', $this->engine());
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->migrate();

        $this->assertSame('InnoDB', $this->engine());
        $this->assertSame([], array_values(array_filter($statements, fn ($sql) => stripos($sql, 'ALTER') !== false || stripos($sql, 'lock_wait_timeout') !== false)));
    }

    public function test_down_does_not_convert_back(): void
    {
        $this->makeProdShape();
        $this->migrate();
        (require base_path(self::MIGRATION))->down();

        $this->assertSame('InnoDB', $this->engine());
    }

    private function expectRuntimeOnSetValue(string $message): void
    {
        try {
            GeneralSetting::setValue('vh_default_euribor', '3.000');
            $this->fail('setValue should refuse a MyISAM general_settings.');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
