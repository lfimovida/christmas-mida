<?php

$base = getenv('APP_BASE_PATH');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || ! preg_match('/^test_[a-zA-Z0-9_]+$/D', (string) getenv('LF_TEST_DATABASE'))
    || getenv('DB_DATABASE') !== getenv('LF_TEST_DATABASE')
    || getenv('LF_LOCAL_SYNTHETIC_ONLY') !== '1' || ! $base) {
    exit(20);
}
$config = json_decode((string) getenv('LF_TEST_DB_CONFIG'), true);
$identity = json_decode((string) getenv('LF_TEST_DB_IDENTITY'), true);
if (! is_array($config) || ! is_array($identity)
    || ($config['driver'] ?? null) !== 'mysql'
    || ($config['database'] ?? null) !== getenv('LF_TEST_DATABASE')
    || ($identity['db'] ?? null) !== getenv('LF_TEST_DATABASE')
    || (string) ($config['host'] ?? '') !== (string) getenv('DB_HOST')
    || (string) ($config['port'] ?? '') !== (string) getenv('DB_PORT')
    || (string) ($identity['port'] ?? '') !== (string) getenv('DB_PORT')
    || getenv('DB_URL') !== '' || (string) getenv('DATABASE_URL') !== '') {
    exit(20);
}
require $base.'/vendor/autoload.php';

$app = require $base.'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    exit(21);
}
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once __DIR__.'/MidaTestDatabase.php';
Tests\Support\MidaTestDatabase::configureWorker($app);
Illuminate\Support\Facades\Http::preventStrayRequests();

use App\Http\Controllers\Admin\MidaVisualAssetsController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

if (($argv[1] ?? '') !== 'activate') {
    exit(2);
}

$connection = DB::connection();
$actual = (array) $connection->selectOne('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port, @@datadir AS datadir');
if ($actual !== json_decode((string) getenv('LF_TEST_DB_IDENTITY'), true, flags: JSON_THROW_ON_ERROR)) {
    throw new RuntimeException('Unsafe worker database');
}

config()->set('services.mida.visual_assets_enabled', true);
config()->set('filesystems.disks.private.root', $argv[2]);
Storage::forgetDisk('private');
config()->set('session.driver', 'array');

$user = User::findOrFail((int) $argv[3]);
$release = (int) $argv[4];
$gate = $argv[5];
$ready = $argv[6];

$connection->beforeExecuting(function ($query) use ($gate, $ready): void {
    if (str_contains(strtolower($query), 'mida_visual_active') && str_contains(strtolower($query), 'for update')) {
        file_put_contents($ready, 'ready');
        $deadline = microtime(true) + 40;
        while (! is_file($gate) && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (! is_file($gate)) {
            throw new RuntimeException('Activation barrier timeout');
        }
    }
});

$connection->listen(function ($query): void {
    if (str_contains(strtolower($query->sql), 'mida_visual_active') && str_contains(strtolower($query->sql), 'for update')) {
        usleep(250000);
    }
});

$request = Request::create('/admin/mida-assets/'.$release.'/activate', 'POST', ['expected_revision' => 1]);
$request->setUserResolver(fn () => $user);
$request->setLaravelSession(app('session')->driver());

try {
    $response = (new MidaVisualAssetsController)->activate($request, $release);
    echo json_encode(['status' => $response->getStatusCode(), 'release' => $release], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $exception) {
    echo json_encode(['status' => 500, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR), PHP_EOL;
}
