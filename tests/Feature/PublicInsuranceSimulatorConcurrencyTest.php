<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulateController;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\MidaTestDatabase;
use Tests\Support\ProcessReadiness;
use Tests\TestCase;

class PublicInsuranceSimulatorConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = parent::createApplication();
        MidaTestDatabase::confirm($app);

        return $app;
    }

    public function test_only_one_process_can_use_the_last_public_slot(): void
    {
        $testId = 'lf100805-'.bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.$testId;
        File::makeDirectory($directory);
        $workers = [];
        $lock = null;
        $prefix = $testId.':';
        $cacheConnection = 'public_insurance_test_cache';
        // Cache writes must commit immediately so the worker connections can see them.
        config(["database.connections.{$cacheConnection}" => DB::connection()->getConfig()]);

        try {
            $store = Cache::build([
                'driver' => 'database',
                'connection' => $cacheConnection,
                'table' => 'cache',
                'lock_table' => 'cache_locks',
                'lock_lottery' => [0, 100],
                'prefix' => $prefix,
            ]);
            $limiter = new RateLimiter($store);
            $key = SimulateController::PUBLIC_INSURER_CALLS_KEY;
            $limit = SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR;
            $limiter->increment($key, 3600, $limit - 1);
            $this->assertSame($limit - 1, $limiter->attempts($key));

            $environment = MidaTestDatabase::workerEnvironment(app()) + [
                'APP_CONFIG_CACHE' => $directory.'/config.php',
                'LOG_CHANNEL' => 'null',
            ];

            foreach (['203.0.113.10', '203.0.113.11'] as $ip) {
                $worker = new Process(
                    [PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/PublicInsuranceSimulatorWorker.php'), $directory, $ip, $prefix],
                    base_path(),
                    $environment,
                    timeout: 60,
                );
                $worker->start();
                $workers[] = $worker;
            }

            foreach ($workers as $worker) {
                ProcessReadiness::waitFor($worker, 'READY');
            }

            // Hold the real DB lock until both workers reach the acquisition query.
            $lock = $store->lock($key.':lock', 15);
            $this->assertTrue($lock->get());
            File::put($directory.'/start', '');
            foreach ($workers as $worker) {
                ProcessReadiness::waitFor($worker, 'LOCK_REQUESTED');
            }
            $this->assertTrue($lock->release());
            $lock = null;

            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
                $lines = explode("\n", trim($worker->getOutput()));
                $payload = end($lines);
                $results[] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            }

            $this->assertEqualsCanonicalizing([
                ['status' => 200, 'contacted_insurer' => true, 'quotes' => 1],
                ['status' => 503, 'contacted_insurer' => false, 'quotes' => 0],
            ], $results);
            $this->assertSame($limit, $limiter->attempts($key));
            $this->assertTrue($store->get($key.':warned'), 'The second worker must hit the global cap after acquiring the lock.');
        } finally {
            $lock?->release();
            foreach ($workers as $worker) {
                $worker->stop();
            }
            foreach (['cache', 'cache_locks'] as $table) {
                DB::connection($cacheConnection)->table($table)->where('key', 'like', $prefix.'%')->delete();
            }
            DB::purge($cacheConnection);
            if (dirname(realpath($directory) ?: '') === realpath(sys_get_temp_dir())) {
                File::deleteDirectory($directory);
            }
        }
    }
}
