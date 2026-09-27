<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TestingDatabaseGuardTest extends \PHPUnit\Framework\TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private ?\Illuminate\Contracts\Container\Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Higiene: o harness abaixo chama Container::setInstance() com uma
        // Application fabricada para conduzir a guarda. É um GLOBAL, e sem o repor
        // os testes seguintes no processo herdam um contentor com quatro bindings
        // e um base path temporário. Repõe-se aqui o contentor anterior, aconteça
        // o que acontecer. Não corrige nenhum defeito conhecido: os testes Feature
        // recriam o contentor no createApplication(). O «colapso» Unit→Feature da
        // LF-100306 era ambiente (a DB de testes inacessível), não isto.
        $this->previousContainer = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        $this->previousContainer = null;

        foreach ($this->tempDirs as $dir) {
            @unlink($dir.'/.env');
            @unlink($dir.'/.env.testing');
            @rmdir($dir);
        }

        $this->tempDirs = [];

        parent::tearDown();
    }

    #[DataProvider('allowedDatabases')]
    public function test_guard_allows_any_database_that_is_not_the_application_one(array $database, string $expected): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $case->runGuard($this->app('testing', $database, 'lf_seguros'));

        $this->assertSame($expected, $case->databaseSeen);
        $this->assertTrue($case->refreshDatabaseCalled);
    }

    public function test_guard_rejects_the_application_database_before_refresh_database(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'lf_seguros'], 'lf_seguros'));
            $this->fail('The guard did not reject the application database.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mysql/lf_seguros', $exception->getMessage());
            // The whole point of the guard: it fires before migrate:fresh can drop anything.
            $this->assertFalse($case->refreshDatabaseCalled);
        }
    }

    /**
     * The protected database is whatever .env names — not a literal inside the guard.
     * A machine whose .env says lf_test must be protected just as one saying lf_seguros.
     */
    public function test_guard_protects_whatever_database_the_env_file_names(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'lf_test'], 'lf_test'));
            $this->fail('The guard did not reject the application database.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mysql/lf_test', $exception->getMessage());
            $this->assertFalse($case->refreshDatabaseCalled);
        }
    }

    public function test_guard_is_case_insensitive_about_the_application_database(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);

        $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'LF_Seguros'], 'lf_seguros'));
    }

    /**
     * Why the rule is a relationship and not a name: every concurrent run needs its own
     * database, because RefreshDatabase runs migrate:fresh. If this test ever fails,
     * parallel test runs have started dropping each other's schema.
     */
    public function test_guard_allows_a_per_process_database(): void
    {
        foreach (['test_lf_seguros_agent7', 'rev355_db', 'f5_delta_rev'] as $database) {
            $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => $database], 'lf_seguros'));

            $this->assertSame($database, $case->databaseSeen);
            $this->assertTrue($case->refreshDatabaseCalled);
        }
    }

    public function test_guard_rejects_non_testing_environment(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_ENV=testing');

        $case->runGuard($this->app('local', ['driver' => 'mysql', 'database' => 'test_lf_seguros'], 'lf_seguros'));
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
        ], 'lf_seguros'));
    }

    /**
     * No .env, or one naming no database: there is no application database to protect,
     * so APP_ENV=testing is the only gate left. Asserted rather than assumed, because
     * this branch decides whether a CI container can run the suite at all.
     */
    public function test_guard_allows_when_the_env_file_names_no_database(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'anything_at_all'], null));

        $this->assertSame('anything_at_all', $case->databaseSeen);
        $this->assertTrue($case->refreshDatabaseCalled);
    }

    public function test_guard_ignores_an_inline_comment_on_the_env_value(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mysql/lf_seguros');

        $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'lf_seguros'], 'lf_seguros # a base real'));
    }

    /**
     * A .env naming its database through DB_URL rather than DB_DATABASE must be protected
     * just the same. Reading only DB_DATABASE would leave it unguarded while still looking
     * guarded, which is worse than no guard at all.
     */
    public function test_guard_protects_a_database_named_only_by_db_url(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app(
                'testing',
                ['driver' => 'mysql', 'database' => 'lf_seguros'],
                null,
                'mysql://lf:secret@127.0.0.1:3306/lf_seguros'
            ));
            $this->fail('The guard did not reject a database named by DB_URL.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mysql/lf_seguros', $exception->getMessage());
            $this->assertFalse($case->refreshDatabaseCalled);
        }
    }

    public function test_db_database_wins_over_db_url_when_both_are_present(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);

        $case->runGuard($this->app(
            'testing',
            ['driver' => 'mysql', 'database' => 'lf_seguros'],
            'lf_seguros',
            'mysql://lf:secret@127.0.0.1:3306/something_else'
        ));
    }

    /**
     * A .env.testing must not switch the protection off.
     *
     * Laravel repoints environmentFilePath() to .env.testing whenever APP_ENV=testing and
     * the file exists. If the guard read that, the mere presence of a .env.testing would
     * silently disable it — a guard that looks present and is not, which is the failure
     * mode this whole change exists to remove.
     */
    public function test_a_dot_env_testing_file_does_not_disable_the_guard(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app(
                'testing',
                ['driver' => 'mysql', 'database' => 'lf_seguros'],
                'lf_seguros',      // .env — the application database
                null,
                'some_test_db'     // .env.testing — what Laravel would repoint to
            ));
            $this->fail('A .env.testing file disabled the guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mysql/lf_seguros', $exception->getMessage());
            $this->assertFalse($case->refreshDatabaseCalled);
        }
    }

    public function test_the_error_message_names_a_mechanism_that_actually_works(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'lf_seguros'], 'lf_seguros'));
            $this->fail('The guard did not reject the application database.');
        } catch (RuntimeException $exception) {
            // An exported variable is the only thing that overrides phpunit.xml's <env>,
            // so that is what the message must tell people to do.
            $this->assertStringContainsString('DB_DATABASE=', $exception->getMessage());
            $this->assertStringNotContainsString('.env.testing', $exception->getMessage());
        }
    }

    /**
     * `export DB_DATABASE=…` is a legal Dotenv line. Without the optional `export` in the
     * pattern the guard reads nothing and goes inert on such a .env — present, and useless.
     */
    public function test_guard_reads_an_exported_env_line(): void
    {
        $case = new TestingDatabaseGuardHarness('test_guard_runs_before_refresh_database');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mysql/lf_seguros');

        $case->runGuard($this->appWithRawEnv('testing', ['driver' => 'mysql', 'database' => 'lf_seguros'], "export DB_DATABASE=lf_seguros\n"));
    }

    /**
     * LF-100306: uma DB de testes que não responde fazia a suite inteira parecer um
     * colapso Unit→Feature. O erro tem de dizer que é ambiente e onde procurou.
     */
    public function test_an_unreachable_test_database_is_named_as_environment(): void
    {
        $case = new UnreachableDatabaseHarness('test_guard_runs_before_refresh_database');
        $case->failure = $this->queryException('SQLSTATE[HY000] [2002] Connection refused');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 't306', 'port' => 33306], 'lf_seguros'));
            $this->fail('A falha de ligação não chegou ao setUpTraits.');
        } catch (RunAborted $exception) {
            // Âncora positiva: o refreshDatabase correu mesmo (a guarda deixou passar t306).
            $this->assertTrue($case->refreshDatabaseCalled);
            // Onde procurou vem da configuração em vigor, não de um host assumido.
            $this->assertStringContainsString('127.0.0.1:33306/t306', $exception->getMessage());
            $this->assertStringContainsString('(erro 2002)', $exception->getMessage());
            $this->assertStringContainsString('DB_HOST=127.0.0.1 DB_PORT=33306 DB_USERNAME=mida', $exception->getMessage());
            $this->assertSame(1, $case->aborts);
        }
    }

    /**
     * Noutra máquina a DB de testes está noutro host: a mensagem diz esse host, porque
     * lê a ligação que falhou, e não 127.0.0.1:33306.
     */
    public function test_the_message_names_the_configured_host_not_a_fixed_one(): void
    {
        $case = new UnreachableDatabaseHarness('test_guard_runs_before_refresh_database');
        $case->failure = $this->queryException('SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db failed');

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'ci_tests', 'host' => 'db', 'port' => 3307], 'lf_seguros'));
            $this->fail('A falha de ligação não chegou ao setUpTraits.');
        } catch (RunAborted $exception) {
            $this->assertTrue($case->refreshDatabaseCalled);
            $this->assertStringContainsString('db:3307/ci_tests', $exception->getMessage());
            $this->assertStringNotContainsString('127.0.0.1:33306/', $exception->getMessage());
            $this->assertSame(1, $case->aborts);
        }
    }

    /**
     * Uma DB que não foi criada no servidor de testes responde 1044 (sem acesso), não
     * 1049: também é ambiente, e também pára a execução uma vez.
     */
    public function test_a_database_the_user_cannot_access_is_named_as_environment(): void
    {
        $case = new UnreachableDatabaseHarness('test_guard_runs_before_refresh_database');
        $case->failure = $this->queryException("SQLSTATE[HY000] [1044] Access denied for user 'mida'@'%' to database 'nao_criada'");

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 'nao_criada', 'port' => 33306], 'lf_seguros'));
            $this->fail('A falha de acesso não chegou ao setUpTraits.');
        } catch (RunAborted $exception) {
            $this->assertTrue($case->refreshDatabaseCalled);
            $this->assertStringContainsString('127.0.0.1:33306/nao_criada (erro 1044)', $exception->getMessage());
            $this->assertSame(1, $case->aborts);
        }
    }

    /**
     * Um erro de SQL que não é de ligação é do teste, não do ambiente: sai intacto.
     */
    public function test_other_query_errors_pass_through_untouched(): void
    {
        $case = new UnreachableDatabaseHarness('test_guard_runs_before_refresh_database');
        $case->failure = $this->queryException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 't306.users' doesn't exist");

        try {
            $case->runGuard($this->app('testing', ['driver' => 'mysql', 'database' => 't306'], 'lf_seguros'));
            $this->fail('O erro de SQL desapareceu.');
        } catch (QueryException $exception) {
            $this->assertTrue($case->refreshDatabaseCalled);
            $this->assertSame($case->failure, $exception);
            $this->assertSame(0, $case->aborts);
        }
    }

    private function queryException(string $message): QueryException
    {
        return new QueryException('mysql', 'select 1', [], new PDOException($message));
    }

    public static function allowedDatabases(): array
    {
        return [
            'mysql test database' => [['driver' => 'mysql', 'database' => 'test_lf_seguros'], 'test_lf_seguros'],
            'sqlite memory' => [['driver' => 'sqlite', 'database' => ':memory:'], ':memory:'],
        ];
    }

    /**
     * @param  string|null  $envDatabase  raw DB_DATABASE value written into the app's .env
     * @param  string|null  $envUrl       raw DB_URL value written into the app's .env
     */
    private function app(
        string $env,
        array $database,
        ?string $envDatabase,
        ?string $envUrl = null,
        ?string $testingEnvDatabase = null
    ): Application {
        $base = sys_get_temp_dir().'/pr355-guard-'.bin2hex(random_bytes(6));
        mkdir($base, 0777, true);
        $this->tempDirs[] = $base;

        file_put_contents(
            $base.'/.env',
            "APP_ENV=local\n"
            .($envDatabase === null ? '' : "DB_DATABASE={$envDatabase}\n")
            .($envUrl === null ? '' : "DB_URL={$envUrl}\n")
        );

        if ($testingEnvDatabase !== null) {
            // What Laravel does when APP_ENV=testing and a .env.testing exists.
            file_put_contents($base.'/.env.testing', "DB_DATABASE={$testingEnvDatabase}\n");
        }

        $app = new Application($base);

        if ($testingEnvDatabase !== null) {
            $app->loadEnvironmentFrom('.env.testing');
        }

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

    private function appWithRawEnv(string $env, array $database, string $rawEnv): Application
    {
        $app = $this->app($env, $database, null);
        file_put_contents(rtrim($app->environmentPath(), '/').'/.env', $rawEnv);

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

class UnreachableDatabaseHarness extends TestingDatabaseGuardHarness
{
    public ?QueryException $failure = null;

    public int $aborts = 0;

    public function refreshDatabase(): void
    {
        $this->refreshDatabaseCalled = true;

        throw $this->failure;
    }

    // O verdadeiro termina o processo; aqui lança, para o teste ver a mensagem.
    protected function abortRun(string $message): never
    {
        $this->aborts++;

        throw new RunAborted($message);
    }
}

class RunAborted extends RuntimeException
{
}
