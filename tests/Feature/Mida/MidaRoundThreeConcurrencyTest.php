<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaRoundThreeConcurrencyTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        // Run before the trait can migrate/truncate, rather than only checking
        // the destination inside the test body after a destructive setup.
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertFalse(app()->configurationIsCached());
        $this->assertContains(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1']);
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            // Committed fixtures must never pollute the next transactional test.
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    public static function operations(): array
    {
        return [['read', 'InnoDB'], ['write', 'InnoDB'], ['read', 'MyISAM'], ['write', 'MyISAM']];
    }

    #[DataProvider('operations')]
    public function test_real_subprocess_serializes_erasure_and_allows_independent_operations(string $operation, string $engine): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->assertFalse(app()->configurationIsCached());
        // Shared MyISAM tables are necessary for a genuine second-connection
        // probe: TEMPORARY tables would be invisible to the child. This only
        // alters empty, disposable test tables, rebuilt by the next test.
        $tables = ['mida_messages', 'mida_conversations', 'mida_message_fragments', 'mida_message_proposals'];
        foreach ($tables as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        if ($engine === 'MyISAM') {
            Schema::table('mida_messages', fn ($table) => $table->dropForeign(['conversation_id']));
            Schema::table('mida_conversations', fn ($table) => $table->dropForeign(['user_id']));
            foreach ($tables as $table) {
                DB::statement('ALTER TABLE `'.$table.'` ENGINE=MyISAM');
            }
        }
        foreach ($tables as $table) {
            $this->assertSame($engine, DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->engine);
        }
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        $this->setUpProcessEmail();
        $owner = $this->staff('CEO', 'concurrent-a@synthetic.test');
        $other = $this->staff('CEO', 'concurrent-b@synthetic.test');
        [$a, , $consent] = $this->creditProcess($owner, 'LF-CONCURRENT-A', 'Synthetic Alpha');
        [$b] = $this->creditProcess($other, 'LF-CONCURRENT-B', 'Synthetic Beta');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
        $otherChat = MidaConversation::create(['user_id' => $other->id, 'title' => 'Consulta de processos']);
        $store = app(MidaFragmentStore::class);
        $old = $store->snapshot([$a->id], $owner);
        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $prefix = $directory.'/mida-r3-'.bin2hex(random_bytes(8));
        $paths = [$prefix.'.json', $prefix.'.ready', $prefix.'.release'];
        file_put_contents($paths[0], json_encode(['user_id' => $owner->id, 'conversation_id' => $chat->id, 'process_id' => $a->id,
            'operation' => $operation, 'ready' => $paths[1], 'release' => $paths[2]], JSON_THROW_ON_ERROR));
        $workerEnv = ['APP_ENV' => 'testing', 'APP_BASE_PATH' => base_path(), 'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) DB::connection()->getConfig('database'), 'DB_URL' => '',
            'MIDA_EXPECTED_TEST_DATABASE' => (string) DB::connection()->getConfig('database')];
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'] as $key => $field) {
            $workerEnv[$key] = (string) DB::connection()->getConfig($field);
        }
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaRoundThreeConcurrencyWorker.php'), $paths[0]], base_path(), $workerEnv, timeout: 20);
        try {
            $worker->start();
            $deadline = microtime(true) + 8;
            while (! is_file($paths[1]) && $worker->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
                clearstatcache(true, $paths[1]);
            }
            $this->assertFileExists($paths[1], 'Worker exit '.($worker->getExitCode() ?? 'running').': '.$worker->getErrorOutput().$worker->getOutput());
            $child = json_decode(file_get_contents($paths[1]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $child['connection_id']);
            $start = microtime(true);
            $independent = $otherChat->messages()->create(['role' => 'assistant']);
            $this->assertSame(1, $store->write($independent, [['proposal_id' => $b->id, 'content' => 'INDEPENDENT_CONCURRENT_B']], $other, $store->snapshot([$b->id], $other)));
            $independentMs = (microtime(true) - $start) * 1000;
            $this->assertLessThan(1500, $independentMs);
            try {
                if ($operation === 'read') {
                    $store->beginErasure($a);
                } else {
                    $store->purge($a->id);
                }
                $this->fail('An active private operation must exclude competing erasure.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Mida lifecycle lock unavailable.', $e->getMessage());
            }
            file_put_contents($paths[2], 'release');
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            if ($operation === 'read') {
                Schema::disableForeignKeyConstraints();
                try {
                    $this->actingAs($owner)->delete(route('process.delete', $a->id))->assertSuccessful();
                } finally {
                    Schema::enableForeignKeyConstraints();
                }
                $this->assertDatabaseMissing('proposals', ['id' => $a->id]);
            } else {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, \Illuminate\Http\Request::create('/synthetic'));
                $this->assertDatabaseHas('proposals', ['id' => $a->id, 'stage' => 'Recusado RGPD']);
            }
            $late = $chat->messages()->create(['role' => 'assistant']);
            $this->assertSame(0, $store->write($late, [['proposal_id' => $a->id, 'content' => 'LATE_PRIVATE_WRITE']], $owner, $old));
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SYNTHETIC_WORKER_FRAGMENT']);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'LATE_PRIVATE_WRITE']);
            $this->assertSame('INDEPENDENT_CONCURRENT_B', $independent->fresh()->content);
            fwrite(STDOUT, json_encode(['concurrent_operation' => $operation, 'engine' => $engine, 'independent_ms' => round($independentMs), 'two_real_connections' => true]).PHP_EOL);
        } finally {
            file_put_contents($paths[2], 'release');
            if ($worker->isRunning()) {
                $worker->wait();
            }
            foreach ($paths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
