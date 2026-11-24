<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\MidaTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MidaTestDatabase::configureWorker($app);
Http::preventStrayRequests();
Notification::fake();
config(['session.driver' => 'array', 'cache.stores.mail_guard' => ['driver' => 'array']]);
auth()->loginUsingId($input['user_id']);

$lockSeen = false;
$tokens = [];
DB::connection()->beforeExecuting(function ($sql) use ($input): void {
    if (str_contains(strtolower($sql), 'for update') && str_contains($sql, '`'.$input['table'].'`')) {
        file_put_contents($input['attempted'], 'attempted');
    }
});
DB::listen(function ($query) use ($input, &$lockSeen, &$tokens): void {
    if (preg_match('/^update.*(?:proposal_rgpd_consents|real_estate_rgpd_consents).*`token`/is', $query->sql)) {
        $tokens[] = $query->bindings[0];
    }
    if ($lockSeen || ! str_contains(strtolower($query->sql), 'for update')
        || ! str_contains($query->sql, '`'.$input['table'].'`')) {
        return;
    }
    $lockSeen = true;
    file_put_contents($input['locked'], json_encode(['connection_id' => DB::selectOne('SELECT CONNECTION_ID() AS id')->id]));
    if ($input['hold']) {
        $deadline = microtime(true) + 60;
        while (! is_file($input['release'])) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timed out at the synthetic rotation barrier.');
            }
            usleep(10000);
        }
    }
});

try {
    $request = Request::create($input['url'], 'PATCH', $input['data']);
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    $notices = [];
    Notification::sent(new \Illuminate\Notifications\AnonymousNotifiable, $input['notification'],
        function ($notification, $channels, $notifiable) use (&$notices) {
            $notices[] = ['email' => $notifiable->routes['mail'] ?? null,
                'data' => $notification->toArray($notifiable)['data']];

            return true;
        });
    file_put_contents($input['result'], json_encode(['status' => $response->getStatusCode(),
        'tokens' => $tokens, 'notices' => $notices], JSON_THROW_ON_ERROR));
    $kernel->terminate($request, $response);
    exit($response->getStatusCode() === 302 ? 0 : 1);
} catch (Throwable $exception) {
    file_put_contents($input['result'], json_encode(['error' => get_class($exception).': '.$exception->getMessage()]));
    throw $exception;
}
