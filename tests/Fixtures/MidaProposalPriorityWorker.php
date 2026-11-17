<?php

// A platform change from another connection: set one synthetic process's
// priority. Run only against a confirmed disposable database.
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
$priority = $argv[2] ?? '';
$db = $app['db']->connection();
if ($id && $priority === 'hold') {
    // Hold the process row (as a platform transaction or a withdrawal does) for N seconds.
    $seconds = max(1, min(20, (int) ($argv[3] ?? 3)));
    $db->beginTransaction();
    $db->table('proposals')->where('id', $id)->lockForUpdate()->first(['id']);
    echo "HELD\n";
    sleep($seconds);
    $db->commit();
    echo "RELEASED\n";
    exit(0);
}
if ($id && in_array($priority, ['lead-phone', 'lead-assigned_consultant_id'], true)) {
    // A platform change to one field of a synthetic lead that no preview shows.
    $column = substr($priority, 5);
    $value = (string) ($argv[3] ?? '');
    if ($value === '' || ($column === 'assigned_consultant_id' && ! ctype_digit($value))) {
        exit(22);
    }
    echo ($db->table('leads')->where('id', $id)->update([$column => $value]) === 1 ? 'UPDATED' : 'MISSING')."\n";
    exit(0);
}
if (! $id || ! in_array($priority, ['alta', 'media', 'baixa'], true)) {
    exit(22);
}
$db->statement('SET SESSION innodb_lock_wait_timeout = 1');
try {
    $db->table('proposals')->where('id', $id)->update(['priority' => $priority]);
    echo "UPDATED\n";
} catch (Illuminate\Database\QueryException $e) {
    echo ((int) ($e->errorInfo[1] ?? 0)) === 1205 ? "LOCK_TIMEOUT\n" : "ERROR\n";
}
exit(0);
