<?php

// Run only against a confirmed disposable database; no source payload is input.
$base = getenv('APP_BASE_PATH');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'test_lf_seguros' || ! $base) {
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
if (! $app->environment('testing') || $app['config']->get('database.default') !== 'mysql' || $db->selectOne('SELECT DATABASE() AS db')->db !== 'test_lf_seguros') {
    exit(21);
}
Illuminate\Support\Facades\Http::preventStrayRequests();
$id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (! $id) {
    exit(22);
}
$completed = $app->make(App\Services\Mida\MidaFragmentStore::class)->retryWithdrawalPurge($id);
echo $completed ? "SYNTHETIC_WITHDRAWAL_PURGED\n" : "SYNTHETIC_WITHDRAWAL_PENDING\n";
exit($completed ? 0 : 23);
