<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

/** Explicit disposable database contract shared by a test process and its workers. */
final class MidaTestDatabase
{
    public static function confirm(Application $app): void
    {
        $expected = getenv('LF_TEST_DATABASE');
        if (! $app->environment('testing') || $app->configurationIsCached()
            || ! is_string($expected) || ! preg_match('/^test_[a-zA-Z0-9_]+$/D', $expected)) {
            throw new RuntimeException('Set LF_TEST_DATABASE to the explicitly allocated disposable test database; cached configuration is forbidden.');
        }
        $db = $app['db']->connection();
        if ($db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== $expected
            || $db->selectOne('SELECT DATABASE() AS db')->db !== $expected) {
            throw new RuntimeException('Configured and connected databases must equal LF_TEST_DATABASE.');
        }
    }

    public static function workerEnvironment(Application $app): array
    {
        self::confirm($app);
        $config = $app['db']->connection()->getConfig();
        // Export the resolved connection, including socket, charset and PDO/TLS
        // options. A child must not re-resolve a stale URL or implicit .env value.
        unset($config['url']);
        $env = [
            'APP_ENV' => 'testing',
            'APP_BASE_PATH' => $app->basePath(),
            'LF_TEST_DATABASE' => (string) getenv('LF_TEST_DATABASE'),
            'LF_TEST_DB_CONFIG' => json_encode($config, JSON_THROW_ON_ERROR),
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'LF_LOCAL_SYNTHETIC_ONLY' => '1',
            'MIDA_RETENTION_PURGE_ENABLED' => config('services.mida.retention_purge_enabled') === true ? 'true' : 'false',
            'MAIL_MAILER' => 'array',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_DATABASE' => 'database', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password', 'DB_SOCKET' => 'unix_socket'] as $key => $field) {
            $env[$key] = (string) ($config[$field] ?? '');
        }

        return $env;
    }

    public static function configureWorker(Application $app): void
    {
        if (getenv('APP_ENV') !== 'testing' || getenv('LF_LOCAL_SYNTHETIC_ONLY') !== '1'
            || $app->configurationIsCached() || getenv('DB_URL') !== '') {
            throw new RuntimeException('Unsafe subprocess environment.');
        }
        $config = json_decode((string) getenv('LF_TEST_DB_CONFIG'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($config) || ($config['driver'] ?? null) !== 'mysql'
            || ($config['database'] ?? null) !== getenv('LF_TEST_DATABASE')) {
            throw new RuntimeException('Missing explicit subprocess test connection.');
        }
        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql', $config);
        $app['db']->purge('mysql');
        self::confirm($app);
    }
}
