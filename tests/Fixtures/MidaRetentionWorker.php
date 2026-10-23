<?php

// Only the synthetic retention tests may invoke this subprocess.
$base = getenv('APP_BASE_PATH');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_DATABASE') !== 'test_lf_seguros' || getenv('LF_LOCAL_SYNTHETIC_ONLY') !== '1'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost', '::1'], true) || ! $base) {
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
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
if (! $app->environment('testing') || $app->configurationIsCached() || $db->getDriverName() !== 'mysql'
    || $db->getConfig('database') !== 'test_lf_seguros'
    || $db->selectOne('SELECT DATABASE() AS db')->db !== 'test_lf_seguros') {
    exit(21);
}
Illuminate\Support\Facades\Http::preventStrayRequests();
$app['config']->set('services.mida.retention_days', 90);
$code = Illuminate\Support\Facades\Artisan::call('mida:prune-private-history');
echo Illuminate\Support\Facades\Artisan::output();
exit($code);
