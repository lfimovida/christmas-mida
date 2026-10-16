<?php

// A subprocess participates only in the isolated, synthetic MySQL test database.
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
$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$user = App\Models\User::findOrFail($input['user_id']);
$conversation = App\Models\MidaConversation::findOrFail($input['conversation_id']);
$store = $app->make(App\Services\Mida\MidaFragmentStore::class);
$versions = $store->snapshot([$input['process_id']], $user);
$hold = function () use ($input, $db): void {
    file_put_contents($input['ready'], json_encode(['connection_id' => $db->selectOne('SELECT CONNECTION_ID() AS id')->id]));
    $deadline = microtime(true) + 12;
    while (! is_file($input['release'])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Synthetic concurrency barrier timed out.');
        }
        usleep(10000);
        clearstatcache(true, $input['release']);
    }
};
if ($input['operation'] === 'read') {
    $store->emitValidated($conversation, $user, $versions, [], $hold);
} elseif ($input['operation'] === 'write') {
    $held = false;
    // Private-query telemetry is deliberately disabled. A test-only callback
    // pauses immediately before INSERT without recording SQL or its bindings.
    $db->beforeExecuting(function ($query) use ($hold, &$held): void {
        if (! $held && str_starts_with(strtolower($query), 'insert into `mida_message_fragments`')) {
            $held = true;
            $hold();
        }
    });
    $message = $conversation->messages()->create(['role' => 'assistant']);
    $store->write($message, [['proposal_id' => $input['process_id'], 'content' => 'SYNTHETIC_WORKER_FRAGMENT']], $user, $versions);
    if (! $held) {
        exit(22);
    }
} else {
    exit(23);
}
echo "SYNTHETIC_WORKER_COMPLETE\n";
