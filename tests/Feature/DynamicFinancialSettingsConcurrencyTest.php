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

    public function test_concurrent_approval_waits_and_cannot_apply_or_audit_twice(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $database = DB::connection()->getDatabaseName();
        $dbConfig = DB::connection()->getConfig();
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        $actor = User::factory()->create();
        $actor->assignRole('CEO');
        $service = app(DynamicSettingService::class);
        $proposal = $service->record([
            'provider' => 'bpstat', 'variable_key' => 'rates.euribor_6m',
            'unit' => 'percent', 'value' => '2.8500',
            'source_identifier' => '13168438',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168438',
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
echo "READY\n";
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
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'READY')));
            usleep(200000);
            $this->assertTrue($process->isRunning(), 'The second decision must wait for the first transaction.');
            DB::commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput());
            $this->assertStringContainsString('HTTP:409', $process->getOutput());
            $this->assertSame(2.85, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
            $this->assertSame(1, CreditSimulatorSettingAudit::count());
            $this->assertSame($actor->id, $proposal->fresh()->decided_by);
            // Round-trip only this PR's migration, without rolling back the
            // unrelated application migrations.
            $migration = require database_path('migrations/2026_09_28_120000_create_dynamic_financial_settings_tables.php');
            $migration->down();
            $this->assertFalse(Schema::hasTable('dynamic_setting_change_proposals'));
            $this->assertFalse(Schema::hasTable('external_setting_observations'));
            $migration->up();
            $this->assertTrue(Schema::hasTable('dynamic_setting_change_proposals'));
            $this->assertTrue(Schema::hasTable('external_setting_observations'));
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
echo "READY\n";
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
            $this->assertTrue($process->waitUntil(fn ($type, $output) => str_contains($output, 'READY')));
            usleep(200000);
            $this->assertTrue($process->isRunning(), 'A second fetch must wait for the baseline lock.');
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

    public static function rateKeys(): array
    {
        return [['rates.euribor_6m'], ['rates.euribor_12m'], ['vh_default_euribor']];
    }
}
