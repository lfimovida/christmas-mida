<?php

namespace Tests\Feature;

use App\Services\RgpdConsentWithdrawalService as Withdrawal;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class RgpdWithdrawalConcurrencyTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertFalse(app()->configurationIsCached());
        $this->assertContains(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1']);
        $this->assertSame('test_lf_seguros', DB::connection()->getConfig('database'));
        $this->assertSame('test_lf_seguros', DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                DB::disconnect('mida_lifecycle_gate');
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    public function test_two_real_callers_record_one_withdrawal_without_rewriting_evidence(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'withdrawal-concurrency@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($user, 'LF-WITHDRAWAL-CONCURRENT', 'Synthetic Concurrent');
        $directory = storage_path('framework/testing/withdrawal-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($directory);
        $env = ['APP_ENV' => 'testing', 'APP_BASE_PATH' => base_path(), 'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'test_lf_seguros', 'DB_URL' => '', 'MIDA_EXPECTED_TEST_DATABASE' => 'test_lf_seguros',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SENTRY_LARAVEL_DSN' => ''];
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'] as $key => $field) {
            $env[$key] = (string) DB::connection()->getConfig($field);
        }
        $workers = [];
        foreach ([1, 2] as $number) {
            $input = ['operation' => 'withdraw', 'hold' => $number === 1, 'consent_id' => $consent->id,
                'nif' => '245678913', 'ip' => '192.0.2.'.$number, 'ready' => $directory.'/'.$number.'.ready',
                'result' => $directory.'/'.$number.'.result', 'release' => $directory.'/release',
                'storage_root' => $directory.'/storage-'.$number];
            file_put_contents($directory.'/'.$number.'.json', json_encode($input, JSON_THROW_ON_ERROR));
            $workers[$number] = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaRoundThreeConcurrencyWorker.php'),
                $directory.'/'.$number.'.json'], base_path(), $env, timeout: 25);
        }
        try {
            $workers[1]->start();
            $this->waitForBarrier($workers[1], $directory.'/1.ready');
            $this->assertNull($consent->fresh()->rejected_at);
            $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
            $workers[2]->start();
            $this->waitForBarrier($workers[2], $directory.'/2.ready');
            $first = json_decode(file_get_contents($directory.'/1.ready'), true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode(file_get_contents($directory.'/2.ready'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame($first['connection_id'], $second['connection_id']);
            $this->assertTrue($workers[2]->isRunning());
            $this->assertFileDoesNotExist($directory.'/2.result');
            file_put_contents($directory.'/release', 'release');
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
            $one = json_decode(file_get_contents($directory.'/1.result'), true, flags: JSON_THROW_ON_ERROR);
            $two = json_decode(file_get_contents($directory.'/2.result'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(Withdrawal::RESULT_OK, $one['result']);
            $this->assertContains($two['result'], [Withdrawal::RESULT_ALREADY_WITHDRAWN, Withdrawal::RESULT_PENDING_ERASURE]);
            $this->assertSame('192.0.2.1', $consent->fresh()->rejected_ip);
            $this->assertNotNull($consent->fresh()->rejected_at);
            $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
            $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->count());
            $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
            $at = $consent->fresh()->rejected_at->toDateTimeString();
            $this->assertSame(Withdrawal::RESULT_ALREADY_WITHDRAWN,
                Withdrawal::withdraw($consent->fresh(), '245678913', Request::create('/synthetic', 'POST')));
            $this->assertSame($at, $consent->fresh()->rejected_at->toDateTimeString());
            $this->assertSame('192.0.2.1', $consent->fresh()->rejected_ip);
            $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->count());
        } finally {
            file_put_contents($directory.'/release', 'release');
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->wait();
                }
            }
            File::deleteDirectory($directory);
        }
    }

    private function waitForBarrier(Process $worker, string $path): void
    {
        $deadline = microtime(true) + 8;
        while (! is_file($path) && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(10000);
            clearstatcache(true, $path);
        }
        $this->assertFileExists($path, 'Worker exit '.($worker->getExitCode() ?? 'running').': '.$worker->getErrorOutput().$worker->getOutput());
    }
}
