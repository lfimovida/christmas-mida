<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MidaWorkerEnvironmentGuardTest extends TestCase
{
    #[TestWith(['MidaRetentionWorker.php'])]
    #[TestWith(['MidaWithdrawalPurgeWorker.php'])]
    #[TestWith(['MidaRoundThreeConcurrencyWorker.php'])]
    public function test_workers_refuse_cached_configuration_before_bootstrapping_providers(string $worker): void
    {
        $cache = tempnam(app()->bootstrapPath('cache'), 'mida-worker-cache-');
        // Intentionally unusable configuration: loading it would make bootstrap
        // fail. The worker must exit before requiring this or opening a DB.
        file_put_contents($cache, '<?php throw new RuntimeException("Cache must never be loaded");');
        $database = 'test_worker_guard_'.getmypid().'_'.bin2hex(random_bytes(4));
        try {
            $process = new Process([PHP_BINARY, base_path('tests/Fixtures/'.$worker)], base_path(), [
                'APP_ENV' => 'testing', 'APP_BASE_PATH' => base_path(),
                'APP_CONFIG_CACHE' => 'bootstrap/cache/'.basename($cache),
                'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $database,
                'LF_TEST_DATABASE' => $database, 'LF_LOCAL_SYNTHETIC_ONLY' => '1',
            ]);
            $this->assertSame(21, $process->run(), $process->getErrorOutput());
            $this->assertSame('', $process->getErrorOutput());
        } finally {
            unlink($cache);
        }
    }
}
