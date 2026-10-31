<?php

/**
 * Offline Laravel harness for the MIDA HTTP qualification run.
 *
 * This file is deliberately inert unless LF_MIDA_INTEGRATED_OFFLINE=1.  It
 * never loads workspace .env files and refuses non-loopback worker/database settings.
 * CLI commands provision synthetic fixtures, run allowlisted jobs or inspect the private test data.
 */

declare(strict_types=1);

$root = realpath(__DIR__.'/../../..');
if ($root === false || !is_file($root.'/artisan')) {
    throw new RuntimeException('invalid Laravel worktree');
}

function integrated_fail(string $message): never { fwrite(STDERR, "integrated-laravel: {$message}\n"); exit(2); }
if (getenv('LF_MIDA_INTEGRATED_OFFLINE') !== '1') {
    integrated_fail('set LF_MIDA_INTEGRATED_OFFLINE=1 explicitly');
}

foreach (['bootstrap/cache/config.php'] as $forbidden) {
    if (is_file($root.'/'.$forbidden)) {
        integrated_fail("refusing environment/config file: {$forbidden}");
    }
}
if (PHP_SAPI === 'cli-server') {
    $public = realpath($root.'/public');
    $file = realpath($public.(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
    if ($file && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file) && pathinfo($file, PATHINFO_EXTENSION) !== 'php') return false;
}

$defaults = [
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('S', 32)),
    'APP_URL' => PHP_SAPI === 'cli' && ($argv[2] ?? '') === 'queue:work' ? 'http://127.0.0.1:8434' : 'http://127.0.0.1:8431', 'SESSION_DRIVER' => 'file',
    'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3416',
    'DB_DATABASE' => 'test_lf_seguros', 'DB_USERNAME' => 'root',
    'DB_PASSWORD' => 'synthetic-qualification-only',
    'MIDA_MEET_WORKER_URL' => 'http://127.0.0.1:8432',
    'MIDA_MEET_WORKER_TOKEN' => 'test-worker-token-not-a-secret',
    'MIDA_MEET_INVITES' => '0', 'MIDA_ENABLED' => 'false',
    'DB_URL' => '', 'DATABASE_URL' => '', 'CACHE_STORE' => 'file', 'QUEUE_WORKER_RUNNING' => 'true',
    'LOG_CHANNEL' => 'single', 'SENTRY_LARAVEL_DSN' => '', 'SENTRY_DSN' => '',
    'TELESCOPE_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'BCRYPT_ROUNDS' => '4',
    'RECALL_API_KEY' => '', 'MIDA_AZURE_API_KEY' => '', 'MIDA_AZURE_KEY' => '',
    'MIDA_SPEECH_KEY' => '', 'MIDA_IMAP_PASSWORD' => '', 'IMAP_PASSWORD' => '', 'SMTP_PASSWORD' => '',
];
$run = $root.'/.local-validation/integrated';
foreach (['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'] as $cache) {
    $defaults['APP_'.$cache.'_CACHE'] = '.local-validation/integrated/'.strtolower($cache).'.php';
}
$defaults['APP_BASE_PATH'] = $root;
foreach ($defaults as $key => $value) {
    putenv("{$key}={$value}");
    $_SERVER[$key] = $_ENV[$key] = $value;
}
foreach (['framework/sessions', 'framework/cache/data', 'framework/views', 'logs', 'app/private'] as $dir) {
    if (!is_dir($run.'/storage/'.$dir)) mkdir($run.'/storage/'.$dir, 0700, true);
}

foreach (['APP_URL', 'MIDA_MEET_WORKER_URL'] as $key) {
    $host = parse_url((string) getenv($key), PHP_URL_HOST);
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) integrated_fail("{$key} must be loopback");
}
if (getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3416' || getenv('DB_DATABASE') !== 'test_lf_seguros') {
    integrated_fail('database identity is not the private qualification database');
}

require $root.'/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['App\\' => '/app/', 'Tests\\' => '/tests/', 'Database\\' => '/database/'] as $prefix => $path) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.$path.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) require_once $file;
            return;
        }
    }
}, true, true);
$app = require $root.'/bootstrap/app.php';
// A real local Recall key may now exist in the worktree. Do not move/read it:
// give Laravel an explicitly empty environment directory before bootstrapping.
$offlineEnv = $run.'/empty-environment';
if (! is_dir($offlineEnv)) mkdir($offlineEnv, 0700, true);
foreach (['.env', '.env.testing'] as $forbidden) {
    if (is_file($offlineEnv.'/'.$forbidden)) integrated_fail('offline environment directory must be empty');
}
$app->useEnvironmentPath($offlineEnv);
$app->useStoragePath($run.'/storage');
$app->instance('request', PHP_SAPI === 'cli-server' ? Illuminate\Http\Request::capture() : Illuminate\Http\Request::create($defaults['APP_URL']));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('RECALL_API_KEY') !== '' || $app->environmentPath() !== $offlineEnv) integrated_fail('real environment must not enter the offline harness');

// Confirm the effective connection, after Laravel has resolved configuration,
// before any command capable of writing schema or data is allowed.
$db = $app['config']->get('database.connections.mysql', []);
if (($db['host'] ?? null) !== '127.0.0.1' || (string) ($db['port'] ?? '') !== '3416' || ($db['database'] ?? null) !== 'test_lf_seguros') {
    integrated_fail('effective Laravel database connection is not the private qualification database');
}
try {
    $pdo = $app['db']->connection('mysql')->getPdo();
    $actual = $pdo->query('SELECT DATABASE() AS db, @@port AS port, @@datadir datadir')->fetch(PDO::FETCH_ASSOC);
    if (!$app->environment('testing') || $app['config']->get('database.default') !== 'mysql'
        || ($actual['db'] ?? null) !== 'test_lf_seguros' || (string) ($actual['port'] ?? '') !== '3416'
        || realpath(rtrim($actual['datadir'], '\\/')) !== realpath($root.'/.local-validation/mysql-data')) integrated_fail('connected database identity mismatch');
} catch (Throwable $e) {
    integrated_fail('private qualification database is unavailable');
}
Illuminate\Support\Facades\Http::globalRequestMiddleware(static function ($request) {
    if ($request->getUri()->getHost() !== '127.0.0.1' || $request->getUri()->getPort() !== 8432) integrated_fail('non-worker HTTP refused');
    return $request;
});

// The harness must never deliver mail while still exercising Laravel's real
// notification code and route stack.
Illuminate\Support\Facades\Mail::fake();
\Tests\Fixtures\MidaMeetingNotificationFake::install();

use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

$command = PHP_SAPI === 'cli-server' ? 'serve' : ($argv[1] ?? 'help');
if ($command === 'serve') {
    $request = Illuminate\Http\Request::capture();
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
    return;
}

if ($command === 'bootstrap') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    echo Artisan::output();
    exit(0);
}

if ($command === 'seed') {
    foreach (['CEO', 'SuperAdmin', 'Consultant', 'CreditManager'] as $role) Role::findOrCreate($role, 'web');
    foreach (['CEO' => 'ceo', 'SuperAdmin' => 'superadmin', 'Consultant' => 'consultant', 'CreditManager' => 'creditmanager'] as $role => $name) {
        $user = User::firstOrCreate(['email' => "{$name}@synthetic.test"], ['name' => "Synthetic {$role}", 'password' => 'synthetic-qualification-only', 'email_verified_at' => now()]);
        $user->syncRoles([$role]);
        echo $role.' '. $user->id ."\n";
    }
    exit(0);
}

if ($command === 'price') {
    foreach ([['recall', 'bot', 'web_gpu', 'second'], ['recall', 'bot', 'web_4_core', 'second'],
        ['azure_speech', 'tts', 'synthetic-e2e-voice', 'character'],
        ['azure_openai', 'chat', 'synthetic-e2e-chat', 'input_token'], ['azure_openai', 'chat', 'synthetic-e2e-chat', 'output_token']] as [$provider, $service, $model, $unit]) {
        MeetingFinance::provision(new Tariff($provider, $service, $model, $unit, 'EUR', '0.01', provenance: 'synthetic-e2e', version: 'synthetic-v1'));
    }
    Artisan::call('mida-meetings:estimate-costs');
    echo Artisan::output();
    exit(0);
}

if ($command === 'price-stt') {
    MeetingFinance::provision(new Tariff('azure_speech', 'stt', 'streaming', 'second', 'EUR', '0.01', provenance: 'synthetic-e2e', version: 'synthetic-v1'));
    Artisan::call('mida-meetings:estimate-costs');
    echo Artisan::output();
    exit(0);
}

if ($command === 'reconcile') {
    $version = ($argv[2] ?? '1') === '2' ? 2 : 1;
    $summary = app(App\Services\MidaMeet\Finance\FinancialSummary::class);
    $local = $summary->aggregate($summary->month(MidaMeeting::query(), now('UTC')->format('Y-m')));
    $records = [];
    foreach ($local['lines'] as $i => $line) {
        $amount = $line['amount'];
        if ($version === 2 && $line['measurement']['provider'] === 'recall') $amount = App\Services\MidaMeet\Finance\Decimal::add($amount, '0.03');
        $records[] = ['kind' => 'invoice', 'provider' => $line['measurement']['provider'], 'account' => 'mida-meetings', 'service' => $line['measurement']['service'],
            'external_id' => 'synthetic-invoice-'.$i, 'version' => $version, 'from' => $local['from'], 'until' => $local['until'],
            'currency' => $line['currency'], 'payload' => ['amount' => $amount, 'complete' => true, 'reason' => $version === 2 ? 'provider_adjustment' : null]];
        if ($line['measurement']['provider'] === 'recall') {
            $quantity = $line['quantity'];
            $records[] = ['kind' => 'usage', 'provider' => 'recall', 'account' => 'mida-meetings', 'service' => 'bot', 'external_id' => 'synthetic-usage',
                'version' => 1, 'from' => $local['from'], 'until' => $local['until'], 'currency' => 'EUR', 'payload' => ['quantity' => $quantity, 'unit' => 'second',
                    'complete' => true, 'observed' => $quantity, 'estimated' => $quantity, 'billable' => $quantity, 'billed' => $quantity, 'eligible' => $quantity]];
        }
    }
    foreach ([['limit', '*', '*', 'EUR', ['threshold' => '0.01', 'basis' => 'estimated']],
        ['credit', 'recall', 'bot', null, ['granted' => '5', 'balance' => '5', 'unit' => 'hour', 'balance_status' => 'synthetic_confirmed', 'conditions' => 'Synthetic only; no real account entitlement']]] as [$kind, $provider, $service, $currency, $payload]) {
        $records[] = compact('kind', 'provider', 'service', 'currency', 'payload') + ['account' => 'mida-meetings', 'external_id' => 'synthetic-'.$kind,
            'version' => 1, 'from' => $local['from'], 'until' => $local['until']];
    }
    (new App\Services\MidaMeet\Finance\SyntheticBillingImport)->import(json_encode(['schema_version' => 1, 'synthetic' => true, 'source' => 'fixture://integrated', 'records' => $records], JSON_THROW_ON_ERROR));
    Artisan::call('mida-finance:offline', ['--from' => $local['from'], '--until' => $local['until']]);
    echo Artisan::output();
    exit(0);
}

if ($command === 'artisan') {
    $args = array_slice($argv, 2);
    if ($args === []) integrated_fail('artisan requires a command');
    if (!in_array($args[0], ['queue:work', 'mida-meetings:sync', 'mida-meetings:estimate-costs', 'mida-meetings:purge', 'schedule:list'], true)) integrated_fail('command not permitted');
    $status = $app->make(Illuminate\Contracts\Console\Kernel::class)->handle(new Symfony\Component\Console\Input\ArgvInput(array_merge(['artisan'], $args)), new Symfony\Component\Console\Output\ConsoleOutput);
    exit($status);
}

if ($command === 'inspect') {
    $allowed = ['meetings', 'events', 'usagequotes', 'receipts', 'released', 'counts', 'jobs'];
    $kind = $argv[2] ?? 'counts';
    if (!in_array($kind, $allowed, true)) integrated_fail('inspect target not allowed');
    $table = ['meetings' => 'mida_meetings', 'events' => 'mida_meeting_events', 'usagequotes' => 'mida_meeting_quotes', 'jobs' => 'jobs'][$kind] ?? null;
    if ($kind === 'counts') {
        $out = [];
        foreach (['meetings' => MidaMeeting::class] as $label => $model) $out[$label] = $model::count();
    } elseif ($kind === 'receipts' || $kind === 'released') {
        $out = MidaMeeting::query()->get(['id', 'uuid', 'generation', 'title', 'status', 'bot_id', 'usage', 'artifact_receipts', 'recording_path', 'transcript_path', 'worker_released_at'])->map(function ($meeting) use ($kind) {
            $row = $meeting->toArray();
            if ($kind === 'released') return array_intersect_key($row, array_flip(['id', 'uuid', 'generation', 'status', 'worker_released_at']));
            foreach ($meeting->artifact_receipts ?? [] as $artifact => $receipt) {
                if (isset($receipt['path'])) $row['copied_sha256'][$artifact] = hash_file('sha256', Illuminate\Support\Facades\Storage::disk('local')->path($receipt['path']));
            }
            return $row;
        })->all();
    } else {
        $columns = match ($kind) {
            'meetings' => ['id', 'uuid', 'generation', 'title', 'status', 'bot_id', 'usage', 'minutes', 'artifact_receipts', 'worker_released_at'],
            'events' => ['id', 'meeting_id', 'kind', 'speaker', 'text'],
            'usagequotes' => ['id', 'meeting_id', 'meeting_uuid', 'status', 'cost_status', 'measurements', 'quote'],
            'jobs' => ['id', 'queue', 'attempts'],
        };
        $out = Illuminate\Support\Facades\DB::table($table)->select($columns)->limit(500)->get()->map(fn ($row) => (array) $row)->all();
    }
    echo json_encode($out, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
    exit(0);
}

integrated_fail('usage: bootstrap|seed|artisan <command>|inspect [meetings|events|usagequotes|receipts|released|counts|jobs]|serve');
