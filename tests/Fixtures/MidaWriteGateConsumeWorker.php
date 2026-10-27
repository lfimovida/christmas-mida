<?php

// A second process (own DB connection) tries to consume a Mida write action.
// Run only against a confirmed disposable database; the input is one id.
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
$id = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (! $id) {
    exit(22);
}
$db = $app['db']->connection();
// Wait at most one second for a row lock held by the other transaction.
$db->statement('SET SESSION innodb_lock_wait_timeout = 1');
$db->beginTransaction();
try {
    $consumed = $app->make(App\Services\Mida\MidaWriteGate::class)->consume((object) ['id' => $id]);
    // Optional: keep the row lock, like a confirmed write still running.
    $hold = (int) ($argv[2] ?? 0);
    if ($hold > 0 && $consumed) {
        echo "HOLDING\n";
        flush();
        sleep(min($hold, 10));
    }
    $db->commit();
    echo $consumed ? "CONSUMED\n" : "ALREADY_USED\n";
} catch (Illuminate\Database\QueryException $e) {
    $db->rollBack();
    // 1205: lock wait timeout. The other transaction still owns the preview.
    echo ((int) ($e->errorInfo[1] ?? 0)) === 1205 ? "LOCK_TIMEOUT\n" : "ERROR\n";
}
exit(0);
