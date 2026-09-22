<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TestingDatabaseGuardTest extends \PHPUnit\Framework\TestCase
{
    #[DataProvider('allowedDatabases')]
    public function test_guard_allows_only_testing_environment_with_dedicated_database(array $database, string $expected): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $case->runGuard($this->app('testing', $database));

        $this->assertSame($expected, $case->databaseSeen);
        $this->assertTrue($case->refreshDatabaseCalled);
    }

    public function test_guard_rejects_lf_seguros_before_refresh_database(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'lf_seguros']));
            $this->fail('The guard did not reject the development database.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mysql/lf_seguros', $exception->getMessage());
            $this->assertFalse($case->refreshDatabaseCalled);
        }
    }

    public function test_guard_rejects_non_testing_environment(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV=testing');

        $case->runGuard($this->app('local', ['driver' => 'mysql', 'database' => 'test_lf_seguros']));
    }

    public function test_guard_resolves_database_url_overrides_without_connecting(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mysql/lf_seguros');

        $case->runGuard($this->app('testing', [
            'driver' => 'mysql',
            'url' => 'mysql://test@localhost/lf_seguros',
            'database' => 'test_lf_seguros',
        ]));
    }

    public static function allowedDatabases(): array
    {
        return [
            'mysql test database' => [['driver' => 'mysql', 'database' => 'test_lf_seguros'], 'test_lf_seguros'],
            'sqlite memory' => [['driver' => 'sqlite', 'database' => ':memory:'], ':memory:'],
        ];
    }

    private function app(string $env, array $database): Application
    {
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('env', $env);
        $connection = $database['driver'];
        $app->instance('config', new Repository([
            'database' => [
                'default' => $connection,
                'connections' => [
                    $connection => $database + [
                        'host' => '127.0.0.1',
                        'port' => 3306,
                        'username' => 'test',
                        'password' => '',
                        'prefix' => '',
                    ],
                ],
            ],
        ]));
        $app->singleton('db.factory', fn ($app) => new ConnectionFactory($app));
        $app->singleton('db', fn ($app) => new DatabaseManager($app, $app['db.factory']));

        return $app;
    }
}

class TestingDatabaseGuardHarness extends TestCase
{
    use RefreshDatabase;

    public bool $refreshDatabaseCalled = false;
    public ?string $databaseSeen = null;

    public function runGuard(Application $app): void
    {
        Container::setInstance($app);
        $this->app = $app;
        $this->setUpTraits();
    }

    public function refreshDatabase(): void
    {
        $this->refreshDatabaseCalled = true;
        $connection = $this->app['config']->get('database.default');
        $this->databaseSeen = $this->app['db']->connection($connection)->getConfig('database');
    }
}
