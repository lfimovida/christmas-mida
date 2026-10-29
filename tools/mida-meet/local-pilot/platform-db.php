<?php

// Guarded local pilot commands. Never use artisan directly with the DEV .env.
declare(strict_types=1);

function pilotFail(string $stage): never
{
    fwrite(STDERR, 'PILOT_BLOCKED: '.$stage."\n");
    exit(1);
}

function pilotIdentity(PDO $pdo): void
{
    $row = $pdo->query('SELECT DATABASE() AS db, @@port AS port, @@datadir AS dir, @@bind_address AS bind_address, CURRENT_USER() AS account')->fetch(PDO::FETCH_ASSOC);
    if ($row['db'] !== 'mida_meet_pilot_local' || (int) $row['port'] !== 3310
        || rtrim(str_replace('\\', '/', $row['dir']), '/') !== 'C:/Users/franc/mida-meet-pilot-db'
        || $row['bind_address'] !== '127.0.0.1' || $row['account'] !== 'mida_meet_pilot@127.0.0.1') {
        pilotFail('connected-server-identity');
    }
    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    if (count($grants) !== 2) {
        pilotFail('grant-scope');
    }
    foreach ($grants as $grant) {
        if (! str_starts_with($grant, 'GRANT USAGE ON *.* TO ')
            && ! str_starts_with($grant, 'GRANT ALL PRIVILEGES ON `mida\\_meet\\_pilot\\_local`.* TO ')) {
            pilotFail('grant-scope');
        }
    }
}

$stage = 'static-preflight';
try {
    $mode = $argv[1] ?? '';
    if (! in_array($mode, ['--preflight', '--migrate', '--profile', '--draft', '--clone-draft', '--pilot-context', '--pilot-notice'], true) || count($argv) !== 2) {
        pilotFail('command');
    }
    $root = realpath(__DIR__.'/../../..');
    foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3310',
        'DB_DATABASE' => 'mida_meet_pilot_local', 'DB_USERNAME' => 'mida_meet_pilot', 'DB_URL' => '', 'DATABASE_URL' => '', 'DB_SOCKET' => ''] as $key => $value) {
        if (getenv($key) !== $value) {
            pilotFail('configuration-'.$key);
        }
    }
    if (is_file($root.'/bootstrap/cache/config.php') || is_file((string) getenv('APP_CONFIG_CACHE'))) {
        pilotFail('cached-config');
    }
    if (strlen(getenv('DB_PASSWORD') ?: '') < 32) {
        pilotFail('password');
    }
    $stage = 'direct-connection';
    $pdo = new PDO('mysql:host=127.0.0.1;port=3310;dbname=mida_meet_pilot_local;charset=utf8mb4', 'mida_meet_pilot', getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    pilotIdentity($pdo);
    if ($mode === '--preflight') {
        echo "PASS: direct DB preflight, exact pilot identity and schema-only grants; no Laravel bootstrap or writes.\n";
        exit(0);
    }
    $stage = 'laravel-bootstrap';
    $storage = $root.'/.local-validation/pilot-platform/storage';
    $emptyEnv = $root.'/.local-validation/pilot-platform/empty-environment';
    foreach ([$emptyEnv, dirname($storage).'/cache', $storage.'/framework/sessions', $storage.'/framework/cache/data',
        $storage.'/framework/views', $storage.'/logs', $storage.'/app/private'] as $dir) {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
    }
    if (glob($emptyEnv.'/.env*')) {
        pilotFail('empty-environment');
    }
    require $root.'/vendor/autoload.php';
    // Installed vendor is shared with another worktree; prefer this worktree's code.
    spl_autoload_register(static function (string $class) use ($root): void {
        foreach (['App\\' => '/app/', 'Database\\' => '/database/'] as $prefix => $folder) {
            if (str_starts_with($class, $prefix)) {
                $file = $root.$folder.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }

                return;
            }
        }
    }, true, true);
    $app = require $root.'/bootstrap/app.php';
    $app->useEnvironmentPath($emptyEnv);
    $app->useStoragePath($storage);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $cfg = $app['config']->get('database.connections.mysql');
    if (! $app->environment('local') || $app['config']->get('database.default') !== 'mysql'
        || $cfg['host'] !== '127.0.0.1' || (string) $cfg['port'] !== '3310' || $cfg['database'] !== 'mida_meet_pilot_local'
        || $cfg['username'] !== 'mida_meet_pilot' || ! empty($cfg['url']) || ! empty($cfg['unix_socket'])) {
        pilotFail('effective-laravel-config');
    }
    pilotIdentity($app['db']->connection()->getPdo());
    Illuminate\Support\Facades\Http::preventStrayRequests();
    Illuminate\Support\Facades\Http::fake();
    Illuminate\Support\Facades\Mail::fake();
    if (in_array($mode, ['--draft', '--clone-draft', '--pilot-context', '--pilot-notice'], true)) {
        $stage = 'pilot-session';
        $input = json_decode(stream_get_contents(STDIN, 16385), true, 32, JSON_THROW_ON_ERROR);
        $user = App\Models\User::where('email', 'francisco@mida-pilot.test')->firstOrFail();
        if (! App\Support\MidaMeetingAccess::allows($user)) {
            pilotFail('pilot-profile');
        }
        if ($mode === '--clone-draft') {
            $previous = App\Models\MidaMeeting::where('uuid', $input['uuid'] ?? '')->where('requested_by', $user->id)->firstOrFail();
            if ($previous->generation !== ($input['generation'] ?? '') || ! $previous->isFinished() || $previous->data_purged_at) {
                pilotFail('previous-pilot-not-ended');
            }
            $input = ['joinUrl' => $previous->join_url];
        }
        if (in_array($mode, ['--draft', '--clone-draft'], true)) {
            $url = $input['joinUrl'] ?? '';
            $parts = parse_url($url);
            if (! is_string($url) || strlen($url) > 2000 || ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || ! preg_match('/(^|\.)zoom\.us$/i', $parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                pilotFail('zoom-url');
            }
            $meeting = new App\Models\MidaMeeting(['uuid' => (string) Illuminate\Support\Str::uuid(),
                'title' => 'Piloto privado MIDA — conteúdo fictício', 'platform' => 'zoom', 'join_url' => $url,
                'variant' => 'web_4_core', 'status' => 'scheduled', 'requested_by' => $user->id,
                'muted' => true, 'suggestions_enabled' => false]);
            $meeting->issueCallbackToken();
            $meeting->save();
        } else {
            $meeting = App\Models\MidaMeeting::where('uuid', $input['uuid'] ?? '')->where('requested_by', $user->id)->firstOrFail();
            if ($meeting->generation !== ($input['generation'] ?? '') || $meeting->data_purged_at || $meeting->isFinished()) {
                pilotFail('pilot-generation');
            }
        }
        if ($mode === '--pilot-notice') {
            if (($input['noticeAcknowledged'] ?? null) !== true) {
                pilotFail('notice-acknowledgement');
            }
            App\Services\MidaMeet\MeetingInformation::prepare($meeting, $user, [], true);
            App\Services\MidaMeet\MeetingInformation::assertReady($meeting);
        }
        $output = ['uuid' => $meeting->uuid, 'generation' => $meeting->generation,
            'meetingUrlHash' => hash('sha256', $meeting->join_url), 'operatorProfile' => 'francisco@mida-pilot.test',
            'informationReady' => App\Services\MidaMeet\MeetingInformation::ready($meeting)];
        if ($mode === '--pilot-context' && ($input['includeLaunchContext'] ?? false) === true) {
            App\Services\MidaMeet\MeetingInformation::assertReady($meeting);
            if ($meeting->bot_id || $meeting->creation_requires_reconciliation) {
                pilotFail('creation-already-attempted');
            }
            $token = $meeting->callback_token_pending ?: Illuminate\Support\Str::random(64);
            $meeting->forceFill(['callback_token_pending' => $token, 'callback_token_hash' => hash('sha256', $token), 'status' => 'joining'])->save();
            $output['payload'] = ['uuid' => $meeting->uuid, 'generation' => $meeting->generation,
                'title' => $meeting->title, 'platform' => 'zoom', 'join_url' => $meeting->join_url, 'variant' => 'web_4_core',
                'language' => 'pt-PT', 'callback_url' => App\Services\MidaMeet\WorkerClient::callbackUrl($meeting),
                'callback_token' => $token, 'options' => ['mute' => true, 'proactive_chat' => false], 'capture_mode' => 'controlled'];
        }
        echo json_encode($output, JSON_THROW_ON_ERROR)."\n";
    } elseif ($mode === '--migrate') {
        $stage = 'migrations';
        $status = Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
        // Only migration names/status are printed, never SQL exception bodies.
        if ($status !== 0) {
            pilotFail('migration-result');
        }
        $count = $pdo->query('SELECT COUNT(*) FROM migrations')->fetchColumn();
        echo "PASS: migrations applied; {$count} migration records in the isolated pilot. No seeders/fresh/reset.\n";
    } else {
        $stage = 'synthetic-profile';
        $password = getenv('MIDA_PILOT_LOGIN_PASSWORD');
        if (strlen($password ?: '') < 32) {
            pilotFail('profile-password');
        }
        // No CEO/SuperAdmin bypass. This role has only Meetings access through
        // the existing explicit role setting in the isolated database.
        $role = App\Models\Role::findOrCreate('MidaPilot', 'web');
        $user = App\Models\User::withoutEvents(fn () => App\Models\User::firstOrCreate(
            ['email' => 'francisco@mida-pilot.test'], ['name' => 'Francisco — piloto fictício', 'password' => $password, 'email_verified_at' => now()]));
        if (! Illuminate\Support\Facades\Hash::check($password, $user->password)) {
            pilotFail('existing-profile-password');
        }
        $user->syncRoles([$role]);
        App\Models\GeneralSetting::updateOrCreate(['key' => 'mida_meetings_access_roles'], ['type' => 'json', 'value' => json_encode(['MidaPilot'])]);
        $user->unsetRelation('roles');
        if (! App\Support\MidaMeetingAccess::allows($user) || $user->hasAnyRole(['CEO', 'SuperAdmin']) || $user->getAllPermissions()->isNotEmpty()) {
            pilotFail('profile-scope');
        }
        echo "PASS: fictitious profile francisco@mida-pilot.test; MidaPilot role, no global permissions or administrative bypass.\n";
    }
} catch (Throwable $e) {
    if ($e instanceof Illuminate\Database\QueryException && isset($e->errorInfo)) {
        fwrite(STDERR, 'DB_DIAGNOSTIC: '.preg_replace('/[^A-Z0-9]/', '', (string) ($e->errorInfo[0] ?? 'UNKNOWN')).'-'.(int) ($e->errorInfo[1] ?? 0)."\n");
    }
    fwrite(STDERR, get_class($e).' at '.basename($e->getFile()).':'.$e->getLine()."\n");
    pilotFail($stage.'-code-'.(int) $e->getCode());
}
