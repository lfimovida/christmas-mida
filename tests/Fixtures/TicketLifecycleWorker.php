<?php

// LF-100391 PR-4: a second process (own DB connection) for the lifecycle races.
//   command <startAt>          runs tickets:close-unanswered-mida from that microtime on
//   hold-reply <id> <seconds>  the author's comment under the row lock, held that long first
//   reply <id>                 the author's comment as the controller does it (refused if closed)
// Run only against a confirmed disposable database.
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
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require_once __DIR__.'/../Support/MidaTestDatabase.php';
try {
    Tests\Support\MidaTestDatabase::configureWorker($app);
} catch (Throwable) {
    exit(21);
}

use App\Models\SupportTicket;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? '';
$db = $app['db']->connection();
$db->statement('SET SESSION innodb_lock_wait_timeout = 15');

if ($mode === 'command') {
    while (microtime(true) < (float) ($argv[2] ?? 0)) {
        usleep(1000);
    }
    $exit = $kernel->call('tickets:close-unanswered-mida');
    echo "EXIT {$exit}\n";
    exit(0);
}

$id = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (! $id || ! in_array($mode, ['hold-reply', 'reply'], true)) {
    exit(22);
}
$result = DB::transaction(function () use ($id, $mode, $argv) {
    $ticket = SupportTicket::whereKey($id)->lockForUpdate()->firstOrFail();
    if ($mode === 'hold-reply') {
        echo "HOLDING\n";
        flush();
        usleep((int) ((float) ($argv[3] ?? 1) * 1_000_000));
    }
    if ($ticket->isClosed()) {
        return 'REFUSED';
    }
    // SupportTicketController::comment(), author branch.
    $ticket->comments()->create(['user_id' => $ticket->user_id, 'body' => 'Resposta sintética do autor.']);
    TicketEscalation::fromHumanAction($ticket, TicketEscalation::AUTHOR_COMMENT);
    $ticket->invalidateMidaAutomation();
    $ticket->touch();

    return 'REPLIED';
});
echo "{$result}\n";
