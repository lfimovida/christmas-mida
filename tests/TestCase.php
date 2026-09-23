<?php

namespace Tests;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->guardTestingDatabase($app);

        return $app;
    }

    /**
     * Refuse to run when the tests would touch the application's own database.
     *
     * RefreshDatabase runs `migrate:fresh`, so a suite pointed at the real database
     * destroys it. The guard runs in createApplication() and again in setUpTraits()
     * so it fires *before* RefreshDatabase gets the chance.
     *
     * The rule is a relationship, not a name: the test connection must not be the
     * database the application itself is configured to use. A literal database name
     * here would only be true on the machine it was written on, and would force every
     * concurrent run onto one database — and since RefreshDatabase drops the schema,
     * two runs sharing a database destroy each other, surfacing as "Base table or
     * view not found" in classes the branch never touched.
     */
    private function guardTestingDatabase($app): void
    {
        if (! $app->environment('testing')) {
            throw new RuntimeException(
                "Tests must run with APP_ENV=testing, got [{$app->environment()}]."
            );
        }

        $connection = $app['config']->get('database.default');
        // Resolve URL overrides too, without opening the PDO connection.
        $config = $app['db']->connection($connection)->getConfig();
        $database = $config['database'] ?? null;
        $driver = $config['driver'] ?? null;

        if ($driver === 'sqlite' && $database === ':memory:') {
            return;
        }

        $application = $this->applicationDatabaseName($app);

        if ($application !== null && strcasecmp((string) $database, $application) === 0) {
            throw new RuntimeException(
                "Tests must not run against the application database, got [{$connection}/{$database}]. "
                // Not .env.testing: phpunit.xml's <env> is set before Dotenv runs, and
                // Dotenv does not overwrite an existing value, so a DB_DATABASE there
                // never reaches the connection. An exported variable does.
                .'Run with DB_DATABASE=<your_test_db> php artisan test, or change the default in phpunit.xml.'
            );
        }
    }

    /**
     * The database the application itself is configured to use, or null if none is.
     *
     * Read from the .env file rather than from config(): by the time a test runs,
     * phpunit.xml has already overridden DB_DATABASE, so comparing the test connection
     * against config() would compare it against itself and never fire.
     *
     * DB_URL is honoured too — Laravel lets a URL carry the database name, and reading
     * only DB_DATABASE would leave a .env that uses a URL silently unprotected, which
     * is the worst kind of guard: one that looks present and is not.
     *
     * Returns null when there is no .env or it names no database — a CI container, for
     * instance — in which case there is no application database to protect, and the
     * APP_ENV=testing check above remains the guard.
     */
    private function applicationDatabaseName($app): ?string
    {
        // Deliberately NOT environmentFilePath(): when APP_ENV=testing and a .env.testing
        // exists, Laravel repoints that to .env.testing, so the guard would read the test
        // file and never see the application's own database — the mere presence of a
        // .env.testing would silently switch the protection off while still looking on.
        $path = rtrim((string) $app->environmentPath(), '/').'/.env';

        if (! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $database = $this->environmentValue($contents, 'DB_DATABASE');

        if ($database !== null) {
            return $database;
        }

        $url = $this->environmentValue($contents, 'DB_URL');

        if ($url === null) {
            return null;
        }

        $fromUrl = trim((string) parse_url($url, PHP_URL_PATH), '/');

        return $fromUrl === '' ? null : $fromUrl;
    }

    /**
     * Read one key out of raw .env contents, without booting Dotenv.
     */
    private function environmentValue(string $contents, string $key): ?string
    {
        // `export FOO=bar` is a legal Dotenv line; without the optional export the guard
        // would go inert on a .env that uses it — silently, which is the failure mode.
        if (! preg_match('/^[ \t]*(?:export[ \t]+)?'.preg_quote($key, '/').'[ \t]*=[ \t]*(.*)$/m', $contents, $matches)) {
            return null;
        }

        $value = trim($matches[1]);

        // Strip an inline comment from an unquoted value, then any surrounding quotes.
        if ($value !== '' && $value[0] !== '"' && $value[0] !== "'") {
            $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
        }

        $value = trim($value, "\"'");

        return $value === '' ? null : $value;
    }

    protected function setUpTraits()
    {
        $this->guardTestingDatabase($this->app);

        try {
            return parent::setUpTraits();
        } catch (QueryException $exception) {
            throw $this->explainUnreachableTestDatabase($exception);
        }
    }

    /**
     * LF-100306: quando a base de dados de testes não responde, cada teste que a usa
     * rebenta no RefreshDatabase com o mesmo «Connection refused». Numa suite inteira
     * isso tem a forma de um colapso: os testes Unit (que não tocam a DB) passam todos,
     * e depois todas as classes Feature ficam vermelhas em bloco — o que foi lido como
     * estado deixado pelos Unit no processo. Não era: era o `.env` da aplicação (que não
     * diz DB_HOST/DB_PORT) a mandar a ligação mysql para 127.0.0.1:3306, onde não há nada.
     *
     * Só as falhas de LIGAÇÃO são reescritas (o servidor não responde, recusa as
     * credenciais, ou a base não existe); qualquer outro erro de SQL sai intacto, porque
     * esse é do teste e não do ambiente.
     */
    protected function explainUnreachableTestDatabase(QueryException $exception): Throwable
    {
        if (! preg_match('/\[(1045|1049|2002|2005)\]/', $exception->getMessage(), $code)) {
            return $exception;
        }

        $connection = $exception->getConnectionName();
        $config = $this->app['config']->get("database.connections.{$connection}", []);
        $where = ($config['host'] ?? '?').':'.($config['port'] ?? '?').'/'.($config['database'] ?? '?');

        return new RuntimeException(
            "A base de dados de testes não está acessível em [{$connection}] {$where} (erro {$code[1]}). "
            .'Isto é ambiente, não o teste: exporta DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD e '
            .'DB_DATABASE da DB de testes antes de php artisan test — o .env da aplicação não os '
            .'traz. Numa suite inteira este erro repete-se em todas as classes que usam a DB '
            .'(LF-100306).',
            0,
            $exception
        );
    }
}
