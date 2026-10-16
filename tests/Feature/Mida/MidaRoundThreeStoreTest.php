<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/** Regression coverage for resource-scoped lifecycle locks and fragment unions. */
class MidaRoundThreeStoreTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    private function resources(): array
    {
        $owner = $this->staff('CEO', 'store-r3@synthetic.test');
        $other = $this->staff('CEO', 'store-r3-other@synthetic.test');
        [$a] = $this->creditProcess($owner, 'LF-STORE-R3-A', 'Synthetic Alpha');
        [$b] = $this->creditProcess($other, 'LF-STORE-R3-B', 'Synthetic Beta');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Consulta de processos']);

        return [$owner, $other, $a, $b, $chat];
    }

    private function lockName(string $kind, int $id): string
    {
        return 'mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':'.$kind.':'.$id;
    }

    public function test_independent_process_locks_are_distinct_and_release_after_failure(): void
    {
        config(['database.connections.mida_round_three_probe' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('mida_round_three_probe');
        config(['database.connections.mida_round_three_probe_b' => config('database.connections.'.config('database.default'))]);
        $probeB = DB::connection('mida_round_three_probe_b');
        $hash = substr(hash('sha256', (string) config('database.connections.'.config('database.default').'.database')), 0, 16);
        $a = 'mida-rgpd:'.$hash.':process:101';
        $b = 'mida-rgpd:'.$hash.':process:102';
        try {
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$a])->acquired);
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$b])->acquired);
            $this->assertNotSame((int) $probe->selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $probeB->selectOne('SELECT CONNECTION_ID() AS id')->id);
            $this->assertSame(0, (int) $probeB->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$a])->acquired);
            $probe->select('SELECT RELEASE_LOCK(?)', [$b]);
            $probe->select('SELECT RELEASE_LOCK(?)', [$a]);
            $this->assertSame(1, (int) $probeB->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$a])->acquired);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$a]);
            $probe->select('SELECT RELEASE_LOCK(?)', [$b]);
            $probeB->select('SELECT RELEASE_LOCK(?)', [$a]);
            DB::purge('mida_round_three_probe');
            DB::purge('mida_round_three_probe_b');
        }
    }

    public function test_independent_store_operations_do_not_wait_for_another_process_and_user(): void
    {
        [$owner, $other, $a, $b] = $this->resources();
        config(['database.connections.r3_contention' => config('database.connections.mysql')]);
        $probe = DB::connection('r3_contention');
        $names = [$this->lockName('process', $a->id), $this->lockName('user', $owner->id)];
        $store = app(MidaFragmentStore::class);
        try {
            foreach ($names as $name) {
                $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
            }
            $start = microtime(true);
            $this->assertArrayHasKey($b->id, $store->snapshot([$b->id], $other));
            $independentWait = microtime(true) - $start;
            $this->assertLessThan(1.5, $independentWait);
            $start = microtime(true);
            try {
                $store->snapshot([$a->id], $owner);
                $this->fail('A competing process writer must wait and time out.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Mida lifecycle lock unavailable.', $e->getMessage());
            }
            $blockedWait = microtime(true) - $start;
            $this->assertGreaterThan(1.5, $blockedWait);
            $this->assertLessThan(4, $blockedWait);
            fwrite(STDOUT, json_encode(['independent_wait_ms' => round($independentWait * 1000), 'blocked_wait_ms' => round($blockedWait * 1000)]).PHP_EOL);
        } finally {
            foreach (array_reverse($names) as $name) {
                $probe->select('SELECT RELEASE_LOCK(?)', [$name]);
            }
            DB::purge('r3_contention');
        }
    }

    public function test_partial_acquisition_and_emitter_failure_release_all_resource_locks(): void
    {
        [$owner, , $a, $b, $chat] = $this->resources();
        config(['database.connections.r3_release' => config('database.connections.mysql')]);
        $probe = DB::connection('r3_release');
        $store = app(MidaFragmentStore::class);
        $keys = [$this->lockName('process', $a->id), $this->lockName('process', $b->id)];
        sort($keys, SORT_STRING);
        try {
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$keys[1]])->acquired);
            try {
                $store->snapshot([$b->id, $a->id], $owner);
                $this->fail('The second resource is busy.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Mida lifecycle lock unavailable.', $e->getMessage());
            }
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$keys[0]])->acquired);
            foreach ($keys as $key) {
                $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            }
            $versions = $store->snapshot([$a->id, $b->id], $owner);
            try {
                $store->emitValidated($chat, $owner, $versions, [], function () use ($probe, $keys): void {
                    foreach ($keys as $key) {
                        $this->assertSame(0, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
                    }
                    throw new \RuntimeException('Synthetic disconnected emitter');
                });
                $this->fail('Expected emitter cancellation.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Synthetic disconnected emitter', $e->getMessage());
            }
            foreach (array_merge($keys, [$this->lockName('user', $owner->id)]) as $key) {
                $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
                $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            }
        } finally {
            foreach ($keys as $key) {
                $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            }
            DB::purge('r3_release');
        }
    }

    public static function engines(): array
    {
        return [['InnoDB'], ['MyISAM']];
    }

    public function test_a_shared_message_rewrite_coordinates_old_sources_on_a_second_connection(): void
    {
        [$owner, , $a, $b, $chat] = $this->resources();
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$a->id, $b->id], $owner);
        $message = $chat->messages()->create(['role' => 'assistant']);
        $store->write($message, [['proposal_ids' => [$a->id, $b->id], 'content' => 'SHARED_PRIVATE']], $owner, $versions);
        config(['database.connections.r3_rewrite' => config('database.connections.mysql')]);
        $probe = DB::connection('r3_rewrite');
        $aLock = $this->lockName('process', $a->id);
        try {
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$aLock])->acquired);
            try {
                $store->write($message, [['proposal_id' => $b->id, 'content' => 'B_REPLACEMENT']], $owner, [$b->id => $versions[$b->id]]);
                $this->fail('Rewriting B must not remove A discovery while A erasure owns its lock.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Mida lifecycle lock unavailable.', $e->getMessage());
            }
            $this->assertDatabaseHas('mida_message_fragments', ['message_id' => $message->id, 'content' => 'SHARED_PRIVATE']);
            $probe->select('SELECT RELEASE_LOCK(?)', [$aLock]);
            $this->assertSame(1, $store->write($message, [['proposal_id' => $b->id, 'content' => 'B_REPLACEMENT']], $owner, [$b->id => $versions[$b->id]]));
            $store->purge($a->id);
            $this->assertSame('B_REPLACEMENT', $message->fresh()->content);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$aLock]);
            DB::purge('r3_rewrite');
        }
    }

    public function test_second_connection_fence_hides_union_before_cleanup_and_stale_models_cannot_restore_bytes(): void
    {
        [$owner, , $a, $b, $chat] = $this->resources();
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$a->id, $b->id], $owner);
        $message = $chat->messages()->create(['role' => 'assistant']);
        $store->write($message, [['proposal_ids' => [$a->id, $b->id], 'content' => 'UNION_PRIVATE'], ['proposal_id' => $b->id, 'content' => 'INDEPENDENT_B']], $owner, $versions);
        $legacy = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_PRIVATE']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $legacy->id, 'proposal_id' => $a->id]);
        $stale = $chat->messages()->get();
        config(['database.connections.r3_external_fence' => config('database.connections.mysql')]);
        $probe = DB::connection('r3_external_fence');
        $key = $this->lockName('process', $a->id);
        try {
            $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $probe->selectOne('SELECT CONNECTION_ID() AS id')->id);
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
            $probe->table('mida_process_lifecycles')->where('proposal_id', $a->id)->update(['revoked' => true, 'version' => $versions[$a->id] + 1]);
            $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            $this->assertDatabaseHas('mida_message_fragments', ['content' => 'UNION_PRIVATE']);
            $store->prepareMessages($stale);
            $this->assertSame(['INDEPENDENT_B', 'Removido'], $stale->pluck('content')->all());
            $store->purge($a->id);
            $store->prepareMessages($stale);
            $this->assertSame(['INDEPENDENT_B', 'Removido'], $stale->pluck('content')->all());
            $store->emitMessage($message, $owner, fn ($fresh) => $this->assertSame('INDEPENDENT_B', $fresh->content));
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'UNION_PRIVATE']);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$key]);
            DB::purge('r3_external_fence');
        }
    }

    #[DataProvider('engines')]
    public function test_union_purge_and_stale_memory_writers_preserve_independent_fragments(string $engine): void
    {
        [$owner, , $a, $b, $chat] = $this->resources();
        if ($engine === 'MyISAM') {
            DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL, position INT UNSIGNED NOT NULL, proposal_id BIGINT UNSIGNED NULL, content LONGTEXT NULL, state VARCHAR(16) NOT NULL, lifecycle_version BIGINT UNSIGNED NULL, email_dependencies LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY message_position (message_id, position)) ENGINE=MyISAM');
        }
        try {
            $store = app(MidaFragmentStore::class);
            $snapshots = $store->snapshot([$a->id, $b->id], $owner);
            $memory = MidaMemory::create(['user_id' => $owner->id, 'key' => 'response_style', 'value' => 'Synthetic preference', 'source' => 'stated']);
            $memoryVersions = $store->memorySnapshot([$memory->only('id', 'key', 'value')], $owner);
            $message = $chat->messages()->create(['role' => 'assistant']);
            $fragments = [['content' => ''], ['content' => 'PRIVATE_UNION', 'proposal_ids' => [$a->id, $b->id], 'memory_versions' => $memoryVersions], ['content' => 'PRIVATE_B', 'proposal_id' => $b->id], ['content' => 'GENERAL']];
            $this->assertSame(3, $store->write($message, $fragments, $owner, $snapshots));
            $this->assertSame("PRIVATE_UNION\n\nPRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $store->purge($a->id);
            $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_UNION']);
            $this->assertSame(2, $store->write($message, $fragments, $owner, $snapshots));
            $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
            $memoryMessage = $chat->messages()->create(['role' => 'assistant']);
            $memoryFragments = [['content' => 'MEMORY_PRIVATE', 'memory_versions' => $memoryVersions], ['content' => 'B_ONLY', 'proposal_id' => $b->id]];
            $this->assertSame(2, $store->write($memoryMessage, $memoryFragments, $owner, $snapshots));
            $store->mutateMemories([$memory->id], fn () => $memory->delete());
            $this->assertSame('B_ONLY', $memoryMessage->fresh()->content);
            $this->assertSame(1, $store->write($memoryMessage, $memoryFragments, $owner, $snapshots));
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'MEMORY_PRIVATE']);
            $rows = $chat->messages()->get();
            $store->prepareMessages($rows);
            $this->assertSame(["PRIVATE_B\n\nGENERAL", 'B_ONLY'], $rows->pluck('content')->all());
        } finally {
            if ($engine === 'MyISAM') {
                DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
            }
        }
    }
}
