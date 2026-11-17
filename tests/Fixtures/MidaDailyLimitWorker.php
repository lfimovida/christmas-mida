<?php

// LF-100651 — a separate process (own DB connection) spends Mida daily turns.
// Run only against a confirmed disposable database. Args: user id, attempts,
// gate file (all workers start when it appears). Prints the turns it got.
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
$attempts = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
$gate = (string) ($argv[3] ?? '');
if (! $id || ! $attempts || $gate === '') {
    exit(22);
}
$user = App\Models\User::findOrFail($id);
$app['db']->connection()->select('SELECT 1');
touch($gate.'.ready.'.getmypid());
$deadline = microtime(true) + 30;
while (! is_file($gate) && microtime(true) < $deadline) {
    usleep(1000);
}
$granted = 0;
for ($i = 0; $i < $attempts; $i++) {
    if (App\Support\MidaDailyLimit::consume($user)) {
        $granted++;
    }
}
echo json_encode(['granted' => $granted]);
