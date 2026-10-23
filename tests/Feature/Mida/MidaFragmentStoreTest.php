<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaFragmentStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_gate_refreshes_stale_config_and_tracks_the_effective_active_connection(): void
    {
        $source = DB::connection();
        $original = DB::getDefaultConnection();
        config(['database.connections.mida_lifecycle_gate' => array_replace($source->getConfig(), ['database' => 'unusable_stale_database'])]);
        config(['database.connections.mida_gate_test_peer' => array_replace($source->getConfig(), ['name' => 'mida_gate_test_peer', 'prefix' => 'gate_test_'])]);
        DB::purge('mida_lifecycle_gate');
        $store = new MidaFragmentStore;
        try {
            $gate = $store->lifecycleConnection();
            $this->assertSame(array_replace($source->getConfig(), ['name' => 'mida_lifecycle_gate']), $gate->getConfig());
            $this->assertSame('mida_lifecycle_gate', $gate->getName());
            $this->assertNotSame($source->getPdo(), $gate->getPdo());
            $this->assertSame($source->selectOne('SELECT DATABASE() AS db')->db, $gate->selectOne('SELECT DATABASE() AS db')->db);
            $this->assertSame($gate, $store->lifecycleConnection());
            $sourcePdo = $source->getPdo();
            $sourceLevel = $source->transactionLevel();
            DB::disconnect('mida_lifecycle_gate');
            $this->assertNotSame($sourcePdo, $store->lifecycleConnection()->getPdo());
            $this->assertSame($sourcePdo, $source->getPdo());
            $this->assertSame($sourceLevel, $source->transactionLevel());
            DB::setDefaultConnection('mida_gate_test_peer');
            $peer = DB::connection();
            $next = $store->lifecycleConnection();
            $this->assertSame(array_replace($peer->getConfig(), ['name' => 'mida_lifecycle_gate']), $next->getConfig());
            $this->assertNotSame($gate, $next);
            $this->assertNotSame($peer->getPdo(), $next->getPdo());
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('mida_lifecycle_gate');
            DB::purge('mida_gate_test_peer');
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['mysql'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['sqlite'])]
    public function test_mysql_gate_refuses_connection_switch_while_a_private_lock_is_held(string $driver): void
    {
        $original = DB::getDefaultConnection();
        config(['database.connections.mida_gate_test_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'mida_gate_test_peer', 'driver' => $driver, 'prefix' => 'gate_test_'])]);
        $store = new MidaFragmentStore;
        try {
            $store->synchronized(function () use ($store, $original): void {
                DB::setDefaultConnection('mida_gate_test_peer');
                try {
                    $store->lifecycleConnection();
                    $this->fail('A connection switch must not release an active private lock.');
                } catch (\RuntimeException $exception) {
                    $this->assertSame('Cannot change the Mida lifecycle connection while locks are held.', $exception->getMessage());
                } finally {
                    DB::setDefaultConnection($original);
                }
            }, [123]);
            $this->assertSame(1, (int) $store->lifecycleConnection()->selectOne('SELECT 1 AS ok')->ok);
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('mida_gate_test_peer');
        }
    }

    private function fixtures(): array
    {
        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = new ProposalStatus;
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $make = fn () => Proposal::create(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'Novo', 'priority' => 'media']);
        $a = $make();
        $b = $make();
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Synthetic']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content' => null]);

        return [$user, $a, $b, $chat, $message];
    }

    public function test_selective_purge_preserves_b_general_and_conversation(): void
    {
        [$user,$a,$b,$chat,$message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id, $b->id], $user);
        $this->assertSame(3, $store->write($message, [['proposal_id' => $a->id, 'content' => 'PRIVATE_A'], ['proposal_id' => $b->id, 'content' => 'PRIVATE_B'], ['content' => 'GENERAL']], $user, $snapshot));
        $this->assertNull(DB::table('mida_messages')->where('id', $message->id)->value('content'));
        $store->purge($a->id);
        $this->assertSame("PRIVATE_B\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $b->id]);
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        $store->purge($b->id);
        $this->assertSame('GENERAL', $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_B']);
    }

    public function test_union_process_and_memory_dependencies_are_selectively_purged(): void
    {
        [$user, $a, $b, , $message] = $this->fixtures();
        $memory = \App\Models\MidaMemory::create(['user_id' => $user->id, 'key' => 'union', 'value' => 'PRIVATE', 'source' => 'stated']);
        $store = new MidaFragmentStore;
        $snapshots = $store->snapshot([$a->id, $b->id], $user);
        $memoryVersions = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $this->assertSame(3, $store->write($message, [
            ['proposal_id' => $a->id, 'proposal_ids' => [$a->id, $b->id], 'memory_versions' => $memoryVersions, 'content' => 'UNION'],
            ['proposal_id' => $b->id, 'content' => 'B'], ['content' => 'GENERAL'],
        ], $user, $snapshots));
        $store->purge($a->id);
        $this->assertSame("B\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'UNION']);
    }

    public function test_stale_writer_cannot_restore_a_or_mapping_b_remains(): void
    {
        [$user,$a,$b,$chat,$message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id, $b->id], $user);
        $store->purge($a->id);
        $this->assertSame(1, $store->write($message, [['proposal_id' => $a->id, 'content' => 'OLD_A'], ['proposal_id' => $b->id, 'content' => 'VALID_B']], $user, $snapshot));
        $this->assertSame('VALID_B', $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'OLD_A']);
    }

    public function test_deleted_conversation_rejects_writer(): void
    {
        [$user,$a,$b,$chat,$message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id], $user);
        DB::table('mida_conversations')->where('id', $chat->id)->delete();
        $this->assertSame(0, $store->write($message, [['proposal_id' => $a->id, 'content' => 'STALE']], $user, $snapshot));
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'STALE']);
    }

    public function test_conversation_deletion_cleans_fragments_and_links_under_writer_lock(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id], $user);
        $store->write($message, [['proposal_id' => $a->id, 'content' => 'PRIVATE_A']], $user, $snapshot);
        $store->deleteConversation($chat);
        $this->assertDatabaseMissing('mida_conversations', ['id' => $chat->id]);
        $this->assertDatabaseMissing('mida_messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id]);
        $this->assertDatabaseMissing('mida_message_proposals', ['mida_message_id' => $message->id]);
        $this->assertSame(0, $store->write($message, [['proposal_id' => $a->id, 'content' => 'STALE']], $user, $snapshot));
    }

    public function test_writer_and_history_revalidate_process_access_after_role_change(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id], $user);
        $store->write($message, [['proposal_id' => $a->id, 'content' => 'PREVIOUSLY_ALLOWED']], $user, $snapshot);
        Role::findOrCreate('Consultant', 'web');
        $user->syncRoles(['Consultant']);
        $this->assertSame('Removido', $message->fresh()->content);
        $late = $chat->messages()->create(['role' => 'assistant', 'content' => null]);
        $this->assertSame(0, $store->write($late, [['proposal_id' => $a->id, 'content' => 'NO_LONGER_ALLOWED']], $user, $snapshot));
        $this->assertSame('Removido', $store->question($chat, 'PRIVATE_QUESTION', $user, [$a->id], $snapshot)->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'NO_LONGER_ALLOWED']);
    }

    public function test_selective_purge_and_stale_write_with_real_myisam_fragment_storage(): void
    {
        [$user,$a,$b,$chat,$message] = $this->fixtures();
        // A connection-local temporary table exercises MyISAM without changing permanent engines.
        DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL, position INT UNSIGNED NOT NULL, proposal_id BIGINT UNSIGNED NULL, content LONGTEXT NULL, state VARCHAR(16) NOT NULL, lifecycle_version BIGINT UNSIGNED NULL, email_dependencies LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY message_position (message_id, position)) ENGINE=MyISAM');
        try {
            $schema = DB::selectOne('SHOW CREATE TABLE mida_message_fragments');
            $this->assertStringContainsString('ENGINE=MyISAM', array_values((array) $schema)[1]);
            $store = new MidaFragmentStore;
            $snapshot = $store->snapshot([$a->id, $b->id], $user);
            $store->write($message, [['proposal_id' => $a->id, 'content' => 'MYISAM_A'], ['proposal_id' => $b->id, 'content' => 'MYISAM_B']], $user, $snapshot);
            $store->purge($a->id);
            $this->assertSame('MYISAM_B', $message->fresh()->content);
            $late = $chat->messages()->create(['role' => 'assistant', 'content' => null]);
            $this->assertSame(0, $store->write($late, [['proposal_id' => $a->id, 'content' => 'STALE_MYISAM_A']], $user, $snapshot));
            $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'STALE_MYISAM_A']);
            $store->purge($b->id);
            $this->assertSame('', $store->rendered($message->id));
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
        }
    }

    public function test_legacy_history_is_hidden_after_revocation_before_cleanup_and_purge_can_retry(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $store->snapshot([$a->id], $user);
        $message->update(['content' => 'PRIVATE_LEGACY']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
        // Crash after the independent fence commits, before legacy/MyISAM cleanup.
        DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)
            ->update(['revoked' => true, 'version' => 2]);
        $this->assertSame('PRIVATE_LEGACY', DB::table('mida_messages')->where('id', $message->id)->value('content'));
        $this->assertSame('Removido', $message->fresh()->content);
        $store->purge($a->id);
        $store->purge($a->id);
        $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content' => 'Removido']);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
    }

    public function test_legacy_history_revalidates_access_without_purging_unrelated_bytes(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $message->update(['content' => 'LEGACY_PRIVATE']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
        $this->assertSame('LEGACY_PRIVATE', $message->fresh()->content);
        Role::findOrCreate('Consultant', 'web');
        $user->syncRoles(['Consultant']);
        $this->assertSame('Removido', $message->fresh()->content);
        $this->assertSame('LEGACY_PRIVATE', DB::table('mida_messages')->where('id', $message->id)->value('content'));
    }

    public function test_retried_fragment_write_is_idempotent_and_always_has_a_purge_link(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id], $user);
        $parts = [['proposal_id' => $a->id, 'content' => 'PRIVATE_A'], ['content' => 'GENERAL']];
        $store->write($message, $parts, $user, $snapshot);
        $store->write($message, $parts, $user, $snapshot);
        $this->assertSame(2, DB::table('mida_message_fragments')->where('message_id', $message->id)->count());
        $this->assertSame("PRIVATE_A\n\nGENERAL", $message->fresh()->content);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
        $store->purge($a->id);
        $store->write($message, $parts, $user, $snapshot);
        $this->assertSame('GENERAL', $message->fresh()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
    }

    public function test_partial_myisam_fragment_write_keeps_representation_and_purge_links(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id], $user);
        DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL, position INT UNSIGNED NOT NULL, proposal_id BIGINT UNSIGNED NULL, content VARCHAR(12) NULL, state VARCHAR(16) NOT NULL, lifecycle_version BIGINT UNSIGNED NULL, email_dependencies LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY message_position (message_id, position)) ENGINE=MyISAM');
        try {
            try {
                $store->write($message, [['proposal_id' => $a->id, 'content' => 'PRIVATE_A'], ['content' => str_repeat('x', 20)]], $user, $snapshot);
                $this->fail('Expected partial write failure.');
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString('PRIVATE_A', $e->getMessage());
            }
            $this->assertDatabaseHas('mida_messages', ['id' => $message->id, 'content_format' => 'fragments', 'content' => null]);
            $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
            $this->assertSame('PRIVATE_A', $message->fresh()->content);
            $store->write($message, [['proposal_id' => $a->id, 'content' => 'PRIVATE_A'], ['content' => 'GENERAL']], $user, $snapshot);
            $this->assertSame(2, DB::table('mida_message_fragments')->count());
            $store->purge($a->id);
            $this->assertSame('GENERAL', $message->fresh()->content);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'PRIVATE_A']);
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
        }
    }

    public function test_replacement_retry_removes_obsolete_fragments_and_process_links(): void
    {
        [$user, $a, $b, $chat, $message] = $this->fixtures();
        $store = new MidaFragmentStore;
        $snapshot = $store->snapshot([$a->id, $b->id], $user);
        $store->write($message, [['proposal_id' => $a->id, 'content' => 'OLD_A'], ['proposal_id' => $b->id, 'content' => 'OLD_B'], ['content' => 'OLD_GENERAL']], $user, $snapshot);
        $store->write($message, [['proposal_id' => $b->id, 'content' => 'NEW_B']], $user, $snapshot);
        $this->assertSame('NEW_B', $message->fresh()->content);
        $this->assertSame(1, DB::table('mida_message_fragments')->where('message_id', $message->id)->count());
        $this->assertDatabaseMissing('mida_message_proposals', ['mida_message_id' => $message->id, 'proposal_id' => $a->id]);
        $store->purge($a->id);
        $this->assertSame('NEW_B', $message->fresh()->content);
    }

    public function test_nested_lifecycle_mutation_excludes_a_second_mysql_connection(): void
    {
        [$user] = $this->fixtures();
        config(['database.connections.mida_lock_probe' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('mida_lock_probe');
        $name = 'mida-rgpd:'.substr(hash('sha256', config('database.connections.'.config('database.default').'.database')), 0, 16).':user:'.$user->id;
        $store = new MidaFragmentStore;
        try {
            $store->memoryTool([], $user, function () use ($store, $probe, $name): void {
                $gate = DB::connection('mida_lifecycle_gate');
                $this->assertNotSame((int) $gate->selectOne('SELECT CONNECTION_ID() AS id')->id, (int) $probe->selectOne('SELECT CONNECTION_ID() AS id')->id);
                $store->mutateMemories([], fn () => null);
                $this->assertSame(0, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
            });
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$name]);
            DB::purge('mida_lock_probe');
        }
    }

    public function test_lock_timeout_is_bounded_and_callback_failure_releases_lock(): void
    {
        [$user] = $this->fixtures();
        config(['database.connections.mida_timeout_probe' => config('database.connections.'.config('database.default'))]);
        $probe = DB::connection('mida_timeout_probe');
        $name = 'mida-rgpd:'.substr(hash('sha256', config('database.connections.'.config('database.default').'.database')), 0, 16).':user:'.$user->id;
        $store = new MidaFragmentStore;
        try {
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
            $started = microtime(true);
            try {
                $store->memoryTool([], $user, fn () => null);
                $this->fail('A competing connection must prevent acquisition.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Mida lifecycle lock unavailable.', $exception->getMessage());
                $this->assertLessThan(4, microtime(true) - $started);
                $this->assertGreaterThan(1.5, microtime(true) - $started);
            } finally {
                $probe->select('SELECT RELEASE_LOCK(?)', [$name]);
            }
            try {
                $store->memoryTool([], $user, fn () => throw new \RuntimeException('Synthetic failure'));
                $this->fail('Expected callback failure.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Synthetic failure', $exception->getMessage());
            }
            $this->assertSame(1, (int) $probe->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        } finally {
            $probe->select('SELECT RELEASE_LOCK(?)', [$name]);
            DB::purge('mida_timeout_probe');
        }
    }
}
