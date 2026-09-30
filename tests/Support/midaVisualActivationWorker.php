<?php

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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
$actual = $connection->selectOne('SELECT DATABASE() AS db');
if (! app()->environment('testing') || config('database.default') !== 'mysql'
    || $connection->getConfig('database') !== 'test_lf_seguros' || $actual->db !== 'test_lf_seguros') {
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
