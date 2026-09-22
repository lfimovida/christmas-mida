<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->guardTestingDatabase($app);

        return $app;
    }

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

        if ($database === 'lf_seguros' || $driver !== 'mysql' || $database !== 'test_lf_seguros') {
            throw new RuntimeException(
                "Tests must use a dedicated test database, got [{$connection}/{$database}]."
            );
        }
    }

    protected function setUpTraits()
    {
        $this->guardTestingDatabase($this->app);

        return parent::setUpTraits();
    }
}
