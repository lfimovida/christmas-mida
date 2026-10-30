<?php

// Only the synthetic retention tests may invoke this subprocess.
$base = getenv('APP_BASE_PATH');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || ! getenv('LF_TEST_DATABASE') || getenv('DB_DATABASE') !== getenv('LF_TEST_DATABASE')
    || getenv('LF_LOCAL_SYNTHETIC_ONLY') !== '1' || ! $base) {
    exit(20);
}
$loader = require $base.'/vendor/autoload.php';
foreach ($loader->getClassMap() as $class => $path) {
    if (str_starts_with($class, 'App\\')) {
        $candidate = $base.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($candidate)) {
            $loader->addClassMap([$class => $candidate]);
        }
    }
}
$loader->setPsr4('App\\', $base.'/app');
$app = require $base.'/bootstrap/app.php';
if ($app->configurationIsCached()) {
    exit(21);
}
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require_once __DIR__.'/../Support/MidaTestDatabase.php';
try {
    Tests\Support\MidaTestDatabase::configureWorker($app);
} catch (Throwable) {
    exit(21);
}
Illuminate\Support\Facades\Http::preventStrayRequests();
$app['config']->set('services.mida.retention_days', 90);
$code = Illuminate\Support\Facades\Artisan::call('mida:prune-private-history');
echo Illuminate\Support\Facades\Artisan::output();
exit($code);
