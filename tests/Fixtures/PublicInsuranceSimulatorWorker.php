<?php

use App\Http\Controllers\SimulateController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Support\FakesRealVida;
use Tests\Support\MidaTestDatabase;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('LF_LOCAL_SYNTHETIC_ONLY') !== '1' || ! is_dir($argv[1] ?? '')
    || ! preg_match('/^lf100805-[0-9a-f]{16}:$/D', $argv[3] ?? '')) {
    exit(1);
}

$base = dirname(__DIR__, 2);
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    exit(1);
}
$app->make(Kernel::class)->bootstrap();
MidaTestDatabase::configureWorker($app);

$prefix = $argv[3];
$cacheConnection = 'public_insurance_test_cache';
config([
    "database.connections.{$cacheConnection}" => DB::connection()->getConfig(),
    'cache.default' => 'database',
    'cache.limiter' => 'database',
    'cache.stores.database' => [
        'driver' => 'database',
        'connection' => $cacheConnection,
        'table' => 'cache',
        'lock_table' => 'cache_locks',
        'lock_lottery' => [0, 100],
        'prefix' => $prefix,
    ],
    'services.real_vida.vp.username' => 'test',
    'services.real_vida.vp.password' => 'test',
]);
Cache::purge('database');
RateLimiter::swap(new Illuminate\Cache\RateLimiter(Cache::store('database')));

$lockKey = $prefix.SimulateController::PUBLIC_INSURER_CALLS_KEY.':lock';
$requested = false;
DB::connection($cacheConnection)->beforeExecuting(function (string $query, array $bindings) use ($lockKey, &$requested): void {
    if (! $requested && str_starts_with($query, 'insert into') && str_contains($query, 'cache_locks')
        && in_array($lockKey, $bindings, true)) {
        $requested = true;
        fwrite(STDOUT, "LOCK_REQUESTED\n");
    }
});

$worker = new class
{
    use FakesRealVida;

    public function simulate(string $directory, string $ip): array
    {
        $this->fakeRealVida();
        $request = Request::create('/publico/simular/vida-pleno', 'POST', $this->vpPayload(), server: ['REMOTE_ADDR' => $ip]);

        fwrite(STDOUT, "READY\n");
        $deadline = microtime(true) + 50;
        while (! is_file($directory.'/start')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out waiting to start the simulation.');
            }
            usleep(1000);
        }

        // The simulation row is disposable. The separate cache connection still commits the reservation.
        DB::beginTransaction();
        try {
            $response = app(SimulateController::class)->simulateVPPublic($request);
        } finally {
            DB::rollBack();
        }

        return [
            'status' => $response->getStatusCode(),
            'contacted_insurer' => Http::recorded()->isNotEmpty(),
            'quotes' => Http::recorded(fn ($request) => Str::is(self::VP_QUOTE, $request->url()))->count(),
        ];
    }
};

fwrite(STDOUT, json_encode($worker->simulate($argv[1], $argv[2]), JSON_THROW_ON_ERROR));
