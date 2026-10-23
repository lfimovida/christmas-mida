<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSettingAudit;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessReadiness;
use Tests\TestCase;

class DynamicFinancialSettingsConcurrencyTest extends TestCase
{
    // A second process must see committed fixtures; RefreshDatabase's test
    // transaction would hide them. Both processes are guarded to the test DB.
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        // These fixtures are committed for the child process. The next test
        // must rebuild its migration defaults rather than inherit them.
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    #[DataProvider('rateKeys')]
    public function test_concurrent_approval_waits_and_cannot_apply_or_audit_twice(string $key): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $database = DB::connection()->getDatabaseName();
        $dbConfig = DB::connection()->getConfig();
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.75, 'rates.euribor_12m' => 2.95], null);
        $auditCount = CreditSimulatorSettingAudit::count();
        $vhRevision = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision;
        $id = $key === 'rates.euribor_6m' ? '13168438' : '13168437';
        $service = app(DynamicSettingService::class);
        $proposal = $service->record([
            'provider' => 'bpstat', 'variable_key' => $key,
            'unit' => 'percent', 'value' => '2.8500',
            'source_identifier' => $id,
            'source_url' => 'https://bpstat.bportugal.pt/serie/'.$id,
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ]);

        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
if (!$app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== $argv[3]
    || $db->selectOne('SELECT DATABASE() AS db')->db !== $argv[3]) { exit(91); }
$actor = App\Models\User::findOrFail((int) $argv[2]);
echo 'READY:'.$db->selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
flush();
try {
    app(App\Services\DynamicSettings\DynamicSettingService::class)
        ->decide((int) $argv[1], $actor, 'approve');
    exit(92);
} catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
    echo 'HTTP:'.$exception->getStatusCode();
    exit($exception->getStatusCode() === 409 ? 0 : 93);
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $code, (string) $proposal->id, (string) $actor->id, $database], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => $database, 'DB_URL' => '',
            'DB_HOST' => $dbConfig['host'], 'DB_PORT' => (string) $dbConfig['port'],
            'DB_USERNAME' => $dbConfig['username'], 'DB_PASSWORD' => $dbConfig['password'],
            'DB_SOCKET' => $dbConfig['unix_socket'] ?? '',
        ], null, 90);
        DB::beginTransaction();
        try {
            $this->assertSame('approved', $service->decide($proposal->id, $actor, 'approve'));
            $process->start();
            $this->waitForDatabaseLock($process);
            DB::commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput());
            $this->assertStringContainsString('HTTP:409', $process->getOutput());
            $this->assertSame($key === 'rates.euribor_6m' ? 2.85 : 2.75, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
            $this->assertSame($key === 'rates.euribor_12m' ? 2.85 : 2.95, (float) CreditSimulatorSettings::all()['rates.euribor_12m']);
            $this->assertSame($key === 'vh_default_euribor' ? '2.850' : '2.217', GeneralSetting::getValue('vh_default_euribor'));
            $this->assertSame($auditCount + ($key === 'vh_default_euribor' ? 0 : 1), CreditSimulatorSettingAudit::count());
            $this->assertSame($vhRevision + ($key === 'vh_default_euribor' ? 1 : 0), GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision);
            $this->assertSame($actor->id, $proposal->fresh()->decided_by);
            // Round-trip only this PR's migration, without rolling back the
            // unrelated application migrations.
            $migration = require database_path('migrations/2026_09_28_120000_create_dynamic_financial_settings_tables.php');
            $migration->down();
            $this->assertFalse(Schema::hasTable('dynamic_setting_change_proposals'));
            $this->assertFalse(Schema::hasTable('external_setting_observations'));
            $migration->up();
            $revisionMigration = require database_path('migrations/2026_10_23_120000_add_vh_euribor_revision.php');
            $revisionMigration->up();
            $this->assertTrue(Schema::hasTable('dynamic_setting_change_proposals'));
            $this->assertTrue(Schema::hasTable('external_setting_observations'));
            $this->assertTrue(Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    #[DataProvider('rateKeys')]
    public function test_concurrent_fetches_reuse_one_proposal_and_notification(string $key): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('test_lf_seguros', DB::selectOne('SELECT DATABASE() AS db')->db);
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $recipient = User::factory()->create();
        $recipient->assignRole('CEO');
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        // DatabaseTruncation removes migration defaults between cases.
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.75, 'rates.euribor_12m' => 2.95], null);
        $auditCount = CreditSimulatorSettingAudit::count();
        $id = $key === 'rates.euribor_6m' ? '13168438' : '13168437';
        $data = [
            'provider' => 'bpstat', 'variable_key' => $key, 'unit' => 'percent', 'value' => '2.8500',
            'source_identifier' => $id, 'source_url' => 'https://bpstat.bportugal.pt/serie/'.$id,
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC')->toIso8601String(),
            'metadata' => ['frequency' => 'monthly_average'],
        ];
        $dbConfig = DB::connection()->getConfig();
        $database = DB::getDatabaseName();
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
if (!$app->environment('testing') || $db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'test_lf_seguros'
    || $db->selectOne('SELECT DATABASE() AS db')->db !== 'test_lf_seguros') { exit(91); }
echo 'READY:'.$db->selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
flush();
$proposal = app(App\Services\DynamicSettings\DynamicSettingService::class)
    ->record(json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR));
echo 'PROPOSAL:'.$proposal->id;
PHP;
        $process = new Process([PHP_BINARY, '-r', $code, json_encode($data, JSON_THROW_ON_ERROR)], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database, 'DB_URL' => '',
            'DB_HOST' => $dbConfig['host'], 'DB_PORT' => (string) $dbConfig['port'],
            'DB_USERNAME' => $dbConfig['username'], 'DB_PASSWORD' => $dbConfig['password'],
            'DB_SOCKET' => $dbConfig['unix_socket'] ?? '',
        ], null, 90);
        DB::beginTransaction();
        try {
            $proposal = app(DynamicSettingService::class)->record($data);
            $process->start();
            $this->waitForDatabaseLock($process);
            DB::commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('PROPOSAL:'.$proposal->id, $process->getOutput());
            $this->assertDatabaseCount('external_setting_observations', 1);
            $this->assertDatabaseCount('dynamic_setting_change_proposals', 1);
            $this->assertDatabaseCount('notifications', 1);
            $this->assertSame('pending', $proposal->fresh()->status);
            $this->assertSame($auditCount, CreditSimulatorSettingAudit::count());
            $this->assertSame(2.75, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
            $this->assertSame(2.95, (float) CreditSimulatorSettings::all()['rates.euribor_12m']);
            $this->assertSame('2.217', GeneralSetting::getValue('vh_default_euribor'));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_concurrent_housing_writers_increment_the_revision_twice(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('test_lf_seguros', DB::getDatabaseName());
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        $before = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision;
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
if (!$app->environment('testing') || $db->getDatabaseName() !== 'test_lf_seguros'
    || (int) $db->selectOne('SELECT @@port AS port')->port !== 3322) { exit(91); }
echo 'READY:'.$db->selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
flush();
App\Models\GeneralSetting::setValue('vh_default_euribor', '3.200');
echo 'WRITTEN';
PHP;
        $process = $this->housingChild($code);
        DB::beginTransaction();
        try {
            GeneralSetting::setValue('vh_default_euribor', '3.100');
            $process->start();
            $this->waitForDatabaseLock($process, 'general_settings');
            DB::commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('WRITTEN', $process->getOutput());
            $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
            $this->assertSame('3.200', $row->value);
            $this->assertSame($before + 2, $row->vh_euribor_revision);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_manual_change_during_approval_makes_the_proposal_stale(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('test_lf_seguros', DB::getDatabaseName());
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.75, 'rates.euribor_12m' => 2.95], null);
        $service = app(DynamicSettingService::class);
        $proposal = $service->record([
            'provider' => 'bpstat', 'variable_key' => 'vh_default_euribor',
            'unit' => 'percent', 'value' => '2.8500', 'source_identifier' => '13168437',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168437',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ]);
        $before = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail()->vh_euribor_revision;
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
if (!$app->environment('testing') || $db->getDatabaseName() !== 'test_lf_seguros'
    || (int) $db->selectOne('SELECT @@port AS port')->port !== 3322) { exit(91); }
$actor = App\Models\User::findOrFail((int) $argv[2]);
echo 'READY:'.$db->selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
flush();
$status = app(App\Services\DynamicSettings\DynamicSettingService::class)->decide((int) $argv[1], $actor, 'approve');
echo 'STATUS:'.$status;
exit($status === 'stale' ? 0 : 94);
PHP;
        $process = $this->housingChild($code, [(string) $proposal->id, (string) $actor->id]);
        DB::beginTransaction();
        try {
            GeneralSetting::setValue('vh_default_euribor', '3.100');
            $process->start();
            $this->waitForDatabaseLock($process, 'general_settings');
            DB::commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('STATUS:stale', $process->getOutput());
            $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
            $this->assertSame('3.100', $row->value);
            $this->assertSame($before + 1, $row->vh_euribor_revision);
            $this->assertSame('stale', $proposal->fresh()->status);
            $this->assertNull($proposal->fresh()->applied_value);
            $this->assertSame($actor->id, $proposal->fresh()->decided_by);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_housing_writer_fails_closed_when_general_settings_uses_myisam(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('test_lf_seguros', DB::getDatabaseName());
        $this->assertSame(3322, (int) DB::selectOne('SELECT @@port AS port')->port);
        GeneralSetting::updateOrCreate(['key' => 'vh_default_euribor'], ['value' => '2.217', 'type' => 'string']);
        $row = GeneralSetting::where('key', 'vh_default_euribor')->firstOrFail();
        $this->assertSame('InnoDB', DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'general_settings')->value('ENGINE'));

        DB::statement('ALTER TABLE general_settings ENGINE = MyISAM');
        try {
            try {
                GeneralSetting::setValue('vh_default_euribor', '3.100');
                $this->fail('A MyISAM writer must not change housing without an atomic revision.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('InnoDB', $exception->getMessage());
            }
            $this->assertSame($row->value, $row->fresh()->value);
            $this->assertSame($row->vh_euribor_revision, $row->fresh()->vh_euribor_revision);
        } finally {
            DB::statement('ALTER TABLE general_settings ENGINE = InnoDB');
        }
    }

    private function housingChild(string $code, array $arguments = []): Process
    {
        $dbConfig = DB::connection()->getConfig();

        return new Process([PHP_BINARY, '-r', $code, ...$arguments], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'test_lf_seguros', 'DB_URL' => '',
            'DB_HOST' => $dbConfig['host'], 'DB_PORT' => (string) $dbConfig['port'],
            'DB_USERNAME' => $dbConfig['username'], 'DB_PASSWORD' => $dbConfig['password'],
            'DB_SOCKET' => $dbConfig['unix_socket'] ?? '',
        ], null, 90);
    }

    private function waitForDatabaseLock(Process $process, string $table = 'credit_simulator_settings'): void
    {
        ProcessReadiness::waitFor($process, "\n");
        $parentConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        // A complete line is required: a partial pipe read can end after the
        // first digit, which would silently select the wrong connection ID.
        $readyOutput = $process->getOutput();
        $this->assertSame(1, preg_match('/^READY:(\d+)\r?\n/m', $readyOutput, $matches), 'Missing full child connection ID: '.$readyOutput);
        $childConnection = (int) $matches[1];
        $this->assertNotSame($parentConnection, $childConnection, 'Concurrency requires two real database connections.');
        $lastState = null;
        do {
            try {
                $process->checkTimeout();
            } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
                $this->fail('Timed out before the child attempted its locked read; parent='.$parentConnection.' child='.$childConnection.' state='.($lastState ?? 'none').'; stdout='.substr($process->getOutput(), -4096)
                    .'; stderr='.substr($process->getErrorOutput(), -4096));
            }
            $running = $process->isRunning();
            // The isolated test account needs PROCESS to inspect the child.
            // MariaDB can report a FOR UPDATE blocked in "Creating sort index"
            // while omitting it from innodb_trx. Inspect the actual SQL attempt
            // instead; the parent still holds its conflicting transaction.
            $connection = DB::selectOne(
                'SELECT COMMAND, STATE, INFO FROM information_schema.PROCESSLIST WHERE ID = ?',
                [$childConnection],
            );
            $lastState = $connection?->STATE;
            $query = strtolower((string) ($connection?->INFO ?? ''));
            if ($running && $connection?->COMMAND === 'Execute'
                && str_contains($query, $table)
                && str_contains($query, 'for update')) {
                $this->assertGreaterThan(0, DB::transactionLevel(), 'The parent must retain its lock until the child attempts the read.');

                return;
            }
            if (! $running) {
                $this->fail('Child exited before the locked read; parent='.$parentConnection.' child='.$childConnection.' state='.($lastState ?? 'none').' exit='.$process->getExitCode()
                    .'; stdout='.substr($process->getOutput(), -4096).'; stderr='.substr($process->getErrorOutput(), -4096));
            }
            usleep(10000);
        } while (true);
    }

    public static function rateKeys(): array
    {
        return [['rates.euribor_6m'], ['rates.euribor_12m'], ['vh_default_euribor']];
    }
}
