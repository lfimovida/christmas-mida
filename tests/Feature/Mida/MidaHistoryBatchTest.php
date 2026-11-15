<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaHistoryBatchTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    public static function distinctProcesses(): array
    {
        return [[1], [22]];
    }

    #[DataProvider('distinctProcesses')]
    public function test_batch_history_preserves_visibility_with_fewer_mysql_queries(int $processCount): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('CEO', 'history@synthetic.test');
        [$process] = $this->creditProcess($user, 'LF-HISTORY', 'Synthetic History');
        $processes = [$process];
        for ($i = 1; $i < $processCount; $i++) {
            [$other] = $this->creditProcess($user, 'LF-HISTORY-'.$i, 'Synthetic History '.$i);
            $processes[] = $other;
        }
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Consulta de processos']);
        $store = app(MidaFragmentStore::class);
        $snapshot = $store->snapshot(array_map(fn ($p) => $p->id, $processes), $user);
        for ($i = 0; $i < 22; $i++) {
            $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
            $store->write($message, [['proposal_id' => $processes[$i % $processCount]->id, 'content' => 'Synthetic row '.$i]], $user, $snapshot);
        }
        $before = $this->queries();
        $unbatched = $chat->messages()->orderBy('id')->get()->pluck('content')->all();
        $unbatchedQueries = $this->queries() - $before;
        $before = $this->queries();
        $messages = $chat->messages()->orderBy('id')->get();
        $batched = $store->readMessages($messages, fn () => $messages->pluck('content')->all());
        $batchedQueries = $this->queries() - $before;
        $this->assertSame($unbatched, $batched);
        // 19 before B4. Inside a caller's transaction (RefreshDatabase opens
        // one) the private section adds two statements per batch, never per
        // row: save-and-switch-off snapshot isolation, and restore it.
        // LF-252 adds one more per batch (the partial-withdrawal lookup in
        // withdrawnProcessIds): 22 with 1 process and with 22, so still flat.
        $this->assertLessThan(23, $batchedQueries);
        $this->assertGreaterThan($batchedQueries * 4, $unbatchedQueries);

        config(['services.mida.enabled' => true]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["CEO"]', 'type' => 'json']);
        $this->actingAs($user);
        $before = $this->queries();
        $response = $this->getJson('/web-api/mida/conversations/'.$chat->id)->assertOk();
        $showQueries = $this->queries() - $before;
        $this->assertSame($batched, array_column($response->json('messages'), 'content'));
        $this->assertLessThan(40, $showQueries);
        fwrite(STDOUT, json_encode(['history_rows' => 22, 'distinct_processes' => $processCount, 'queries_unbatched' => $unbatchedQueries, 'queries_batch' => $batchedQueries, 'queries_show' => $showQueries]).PHP_EOL);

        $store->purge($process->id);
        $this->assertSame('Removido', $messages->first()->refresh()->content);
    }

    private function queries(): int
    {
        // Count both physical connections even while private query events are muted.
        return (int) DB::selectOne("SHOW SESSION STATUS LIKE 'Questions'")->Value
            + (int) DB::connection('mida_lifecycle_gate')->selectOne("SHOW SESSION STATUS LIKE 'Questions'")->Value;
    }

    public function test_batch_access_uses_each_owner_and_the_existing_role_scope(): void
    {
        $this->setUpProcessEmail();
        $ceo = $this->staff('CEO', 'ceo@synthetic.test');
        $other = $this->staff('Consultant', 'consultant@synthetic.test');
        [$process] = $this->creditProcess($ceo, 'LF-BATCH-ISOLATION', 'Synthetic Holder');
        $store = app(MidaFragmentStore::class);
        $store->snapshot([$process->id], $ceo);
        $messages = new \Illuminate\Database\Eloquent\Collection;
        foreach ([$ceo, $other] as $owner) {
            $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);
            $message = $chat->messages()->create(['role' => 'assistant', 'content' => 'PRIVATE_PROCESS']);
            DB::table('mida_message_proposals')->insert(['mida_message_id' => $message->id, 'proposal_id' => $process->id]);
            $messages->push($message);
            $registry = app(\App\Services\Mida\MidaToolRegistry::class);
            $this->assertSame($registry->canReadProcess($owner, $process->id), in_array($process->id, $registry->readableProcessIds($owner, [$process->id]), true));
        }
        $this->assertSame(['PRIVATE_PROCESS', 'Removido'], $store->readMessages($messages, fn () => $messages->pluck('content')->all()));
        \Spatie\Permission\Models\Role::findOrCreate('Inactive', 'web');
        $ceo->syncRoles(['Inactive']);
        $fresh = \App\Models\MidaMessage::whereIn('id', $messages->modelKeys())->orderBy('id')->get();
        $this->assertSame(['Removido', 'Removido'], $store->readMessages($fresh, fn () => $fresh->pluck('content')->all()));
        // Batched content is a view; authorization does not erase persisted bytes.
        $this->assertSame(['PRIVATE_PROCESS', 'PRIVATE_PROCESS'], DB::table('mida_messages')->whereIn('id', $messages->modelKeys())->orderBy('id')->pluck('content')->all());
    }
}
