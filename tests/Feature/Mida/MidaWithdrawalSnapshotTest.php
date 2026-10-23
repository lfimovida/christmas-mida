<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaToolEvidence;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaWithdrawalSnapshotTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', config('database.default'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertContains(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1']);
        $this->assertSame('test_lf_seguros', DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_repeatable_read_cannot_restore_query_receipt_bytes_after_another_process_finished_cleanup(): void
    {
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        $owner = $this->staff('CEO', 'withdrawal-snapshot@synthetic.test');
        [$proposal] = $this->creditProcess($owner, 'LF-WITHDRAWAL-SNAPSHOT', 'Synthetic Snapshot Alpha');
        $evidence = app(MidaToolEvidence::class);
        $target = $evidence->capture('search_user_manual', ['query' => 'Synthetic Snapshot Alpha'], ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $independent = $evidence->capture('search_user_manual', ['query' => 'Independent general instructions'], ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa']);
        $message = $chat->messages()->create(['role' => 'assistant']);
        $store = app(MidaFragmentStore::class);
        $this->assertSame(2, $store->write($message, [
            ['content' => 'PRIVATE_SNAPSHOT_QUERY', 'tool_evidence' => [$target]],
            ['content' => 'INDEPENDENT_SNAPSHOT_QUERY', 'tool_evidence' => [$independent]],
        ], $owner, []));
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $this->assertContains(hash('sha256', $target), $plan['argument_receipts']);
        $workerEnv = ['APP_ENV' => 'testing', 'APP_BASE_PATH' => base_path(), 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'test_lf_seguros', 'DB_URL' => ''];
        foreach (['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'] as $key => $field) {
            $workerEnv[$key] = (string) DB::connection()->getConfig($field);
        }
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        try {
            // Materialize an old consistent snapshot without holding row locks.
            $this->assertSame('PRIVATE_SNAPSHOT_QUERY', DB::table('mida_message_fragments')->where('message_id', $message->id)->where('position', 0)->value('content'));
            $this->assertStringContainsString($target, DB::table('mida_messages')->where('id', $message->id)->value('tool_calls'));
            $store->beginWithdrawal($proposal->id, $plan);
            $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaWithdrawalPurgeWorker.php'), (string) $proposal->id], base_path(), $workerEnv, timeout: 30);
            $this->assertSame(0, $worker->run(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertNull(DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $proposal->id)->value('pending_erasure'));
            $this->assertContains(hash('sha256', $target), (new MidaFragmentStore)->pendingWithdrawalReceiptHashes());
            $this->assertFalse($evidence->valid([$target], $owner));
            // The main transaction still sees old physical bytes on an ordinary
            // SELECT. Rendering must use coherent current reads instead.
            $this->assertSame('PRIVATE_SNAPSHOT_QUERY', DB::table('mida_message_fragments')->where('message_id', $message->id)->where('position', 0)->value('content'));
            $this->assertSame('INDEPENDENT_SNAPSHOT_QUERY', $message->fresh()->content);
            $this->assertSame('INDEPENDENT_SNAPSHOT_QUERY', $store->readMessages($chat->messages()->get(), fn () => $message->fresh()->content, $owner));
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'PRIVATE_SNAPSHOT_QUERY']);
        $late = $chat->messages()->create(['role' => 'assistant', 'tool_calls' => ['tool_evidence' => [$target]]]);
        $this->assertSame(0, $store->write($late, [['content' => 'STALE_PROVIDER_BYTES', 'tool_evidence' => [$target]]], $owner, []));
        $this->assertStringNotContainsString($target, json_encode($late->fresh()->tool_calls));
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $late->id, 'content' => 'STALE_PROVIDER_BYTES']);
    }
}
