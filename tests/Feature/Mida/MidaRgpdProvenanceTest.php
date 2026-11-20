<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Models\ProposalRgpdConsent;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaRgpdProvenanceTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['services.mida.enabled' => true, 'process_email.enabled' => false]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => '["CEO"]', 'type' => 'json']);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public static function endpoints(): array
    {
        return [['withdraw'], ['process.delete'], ['proposal.delete-funding'], ['second-holder']];
    }

    private function rememberedMemory($user): MidaMemory
    {
        // Exercise a real, registered write rather than implicitly trusting an
        // opaque database row on recall. The synthetic name is an erasure anchor.
        $result = app(\App\Services\Mida\MidaMemoryService::class)->remember(
            $user, 'working_note', 'Synthetic Holder Alpha prefere manhãs.',
        );
        $this->assertTrue($result['ok']);

        return $result['memory'];
    }

    public function test_failed_mida_cleanup_can_retry_with_myisam_consent_rows(): void
    {
        DB::statement('CREATE TEMPORARY TABLE f01_consent_shape LIKE proposal_rgpd_consents');
        try {
            $shape = array_values((array) DB::selectOne('SHOW CREATE TABLE f01_consent_shape'))[1];
            // CREATE TEMPORARY does not commit; ALTER ENGINE would destroy the
            // RefreshDatabase transaction/savepoints even for a temporary table.
            $shape = preg_replace('/^CREATE(?: TEMPORARY)? TABLE `f01_consent_shape`/', 'CREATE TEMPORARY TABLE `proposal_rgpd_consents`', $shape);
            DB::statement(str_replace('ENGINE=InnoDB', 'ENGINE=MyISAM', $shape));
        } finally {
            DB::statement('DROP TEMPORARY TABLE f01_consent_shape');
        }
        try {
            [$user, $a, $b, $consent, $chat] = $this->scenario();
            $old = $chat->messages()->create(['role' => 'assistant', 'content' => 'PRIVATE_BEFORE_FAILURE']);
            DB::table('mida_message_proposals')->insert(['mida_message_id' => $old->id, 'proposal_id' => $a->id]);
            app(\App\Services\Mida\MidaFragmentStore::class)->snapshot([$a->id], $user);
            // Force cleanup to fail after the independent revocation has committed.
            DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT PRIMARY KEY) ENGINE=MyISAM');
            try {
                $this->assertSame(\App\Services\RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE,
                    \App\Services\RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, \Illuminate\Http\Request::create('/synthetic')));
                $this->assertNotNull($consent->fresh()->rejected_at);
                $this->assertTrue(\App\Services\RgpdConsentWithdrawalService::hasPendingErasure($a->id));
                $this->assertSame('Recusado RGPD', $a->fresh()->stage);
                $this->assertSame('Removido', $old->fresh()->content);
                $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_process_lifecycles')->where('proposal_id', $a->id)->value('revoked'));
            } finally {
                DB::statement('DROP TEMPORARY TABLE mida_message_fragments');
            }
            $this->assertSame(\App\Services\RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE,
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent->fresh(), $consent->client_nif, \Illuminate\Http\Request::create('/synthetic')));
            \App\Services\RgpdConsentWithdrawalService::reconcileWithdrawal($a->id);
            $this->assertFalse(\App\Services\RgpdConsentWithdrawalService::hasPendingErasure($a->id));
            $this->assertSame(\App\Services\RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN,
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent->fresh(), '245678913', \Illuminate\Http\Request::create('/synthetic')));
            $this->assertNotNull($consent->fresh()->rejected_at);
            $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
            $this->assertDatabaseHas('mida_messages', ['id' => $old->id, 'content' => 'Removido']);
        } finally {
            DB::statement('DROP TEMPORARY TABLE proposal_rgpd_consents');
        }
    }

    public function test_source_free_writer_revalidates_after_withdrawal_between_validation_and_insert(): void
    {
        [$owner, $proposal, , , $chat] = $this->scenario();
        $evidence = app(\App\Services\Mida\MidaToolEvidence::class);
        $target = $evidence->capture('search_user_manual', ['query' => 'Synthetic Holder Alpha'], ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $independent = $evidence->capture('search_user_manual', ['query' => 'Independent general guide'], ['ok' => true, 'content' => '{"passages":[]}'], $owner, $evidence->manualStamp());
        $message = $chat->messages()->create(['role' => 'assistant', 'tool_calls' => ['tool_evidence' => [$target, $independent]]]);
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $published = false;
        DB::connection()->beforeExecuting(function ($query) use ($store, $proposal, $message, $target, &$published): void {
            if (! $published && str_starts_with(strtolower($query), 'insert into `mida_message_fragments`')) {
                $published = true;
                $store->beginWithdrawal($proposal->id, ['argument_message_ids' => [$message->id], 'argument_receipts' => [hash('sha256', $target)]]);
            }
        });
        $this->assertSame(1, $store->write($message, [
            ['content' => 'LATE_REVOKED_PRIVATE_QUERY', 'tool_evidence' => [$target]],
            ['content' => 'INDEPENDENT_VALID_QUERY', 'tool_evidence' => [$independent]],
        ], $owner, []));
        $this->assertTrue($published);
        $this->assertStringNotContainsString($target, json_encode($message->fresh()->tool_calls));
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'LATE_REVOKED_PRIVATE_QUERY']);
        $this->assertSame('INDEPENDENT_VALID_QUERY', $message->fresh()->content);
    }

    private function scenario(): array
    {
        $user = $this->staff('CEO', 'provenance@synthetic.test');
        [$a,,$consent] = $this->creditProcess($user, 'LF-PROVENANCE-A', 'Synthetic Holder Alpha');
        [$b] = $this->creditProcess($user, 'LF-PROVENANCE-B', 'Synthetic Holder Beta');
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);

        return [$user, $a, $b, $consent, $chat];
    }

    private function purgeEndpoint(string $endpoint, $user, $a, $consent): void
    {
        if ($endpoint === 'second-holder') {
            $consent = ProposalRgpdConsent::create([
                'proposal_id' => $a->id, 'client_name' => 'Synthetic Second Holder', 'client_email' => 'second@synthetic.test',
                'client_nif' => '245678914', 'token' => bin2hex(random_bytes(16)), 'signed_at' => now(), 'sent_at' => now(),
            ]);
        }
        if (in_array($endpoint, ['withdraw', 'second-holder'], true)) {
            $this->confirmRgpdWithdrawalWithNif();
            $this->post(route('public.rgpd.reject', $consent->token), ['nif' => $consent->client_nif])->assertRedirect();
            $this->assertNotNull($consent->fresh()->rejected_at);
        } else {
            Schema::disableForeignKeyConstraints();
            try {
                $this->actingAs($user)->delete(route($endpoint, $a->id))->assertSuccessful();
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        }
    }

    private function provider($a, $b, ?\Closure $during = null): object
    {
        $fake = new class($a->id, $b->id, $during) implements MidaProvider
        {
            public int $calls = 0;

            public function __construct(private int $a, private int $b, private ?\Closure $during) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                $final = fn ($text) => ['content' => $text, 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
                if ($this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [
                        ['id' => 'a', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->a])],
                        ['id' => 'b', 'name' => 'get_process', 'arguments' => json_encode(['id' => $this->b])],
                        ['id' => 'general', 'name' => 'get_current_user', 'arguments' => '{}'],
                    ], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                if ($this->calls === 2) {
                    if ($this->during) {
                        ($this->during)();
                        $this->during = null;
                    }

                    return $final('SHARED_PRIVATE_A_B');
                }

                throw new \LogicException('Unexpected per-process provider call.');
            }
        };
        $this->app->instance(MidaProvider::class, $fake);

        return $fake;
    }

    #[DataProvider('endpoints')]
    public function test_real_purge_preserves_b_general_and_redacts_indivisible_history(string $endpoint): void
    {
        [$user,$a,$b,$consent,$chat] = $this->scenario();
        $fake = $this->provider($a, $b);
        $answer = app(MidaChatService::class)->send($chat, $user, 'ORIGINAL_MIXED_A_B');
        $this->assertSame('fragments', $answer->getRawOriginal('content_format'));
        $this->assertNull($answer->getRawOriginal('content'));
        $this->assertStringContainsString('SHARED_PRIVATE_A_B', $answer->content);
        $this->assertStringContainsString('LF-PROVENANCE-B', $answer->content);
        $this->assertSame(2, $fake->calls);
        $this->assertSame([$a->id, $b->id], array_map('intval', array_keys($answer->tool_calls['fragment_sources'][0]['process_versions'])));
        $legacy = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_A_B_INDIVISIBLE']);
        $single = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_A_ONLY']);
        foreach ([$a->id, $b->id] as $id) {
            DB::table('mida_message_proposals')->insert(['mida_message_id' => $legacy->id, 'proposal_id' => $id]);
        }
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $single->id, 'proposal_id' => $a->id]);
        $this->purgeEndpoint($endpoint, $user, $a, $consent);
        $this->assertSame($this->survivingSources($user, $b), $answer->fresh()->content);
        $this->assertSame('Removido', $legacy->fresh()->content);
        $this->assertSame('Removido', $single->fresh()->content);
        $this->assertSame('Removido', $chat->messages()->where('role', 'user')->first()->content);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $answer->id, 'proposal_id' => $b->id]);
        $history = $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$chat->id)->assertOk()->getContent();
        foreach (['LF-PROVENANCE-A', 'LEGACY_A_B_INDIVISIBLE', 'ORIGINAL_MIXED_A_B', 'SHARED_PRIVATE_A_B'] as $secret) {
            $this->assertStringNotContainsString($secret, $history);
        }
        $this->assertStringContainsString('LF-PROVENANCE-B', $history);
    }

    #[DataProvider('endpoints')]
    public function test_provider_in_flight_cannot_restore_a_question_or_mapping(string $endpoint): void
    {
        [$user,$a,$b,$consent,$chat] = $this->scenario();
        $this->provider($a, $b, fn () => $this->purgeEndpoint($endpoint, $user, $a, $consent));
        $answer = app(MidaChatService::class)->send($chat, $user, 'LATE_ORIGINAL_MIXED_A_B');
        $this->assertSame($this->survivingSources($user, $b), $answer->content);
        $this->assertSame('Removido', $chat->messages()->where('role', 'user')->first()->content);
        $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SHARED_PRIVATE_A_B']);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
        $this->assertDatabaseHas('mida_message_proposals', ['mida_message_id' => $answer->id, 'proposal_id' => $b->id]);
    }

    public function test_real_myisam_chat_tables_do_not_require_cascade_or_rollback_for_no_resurrection(): void
    {
        DB::statement('CREATE TEMPORARY TABLE mida_conversations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, title VARCHAR(255) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        DB::statement('CREATE TEMPORARY TABLE mida_messages (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, conversation_id BIGINT UNSIGNED NOT NULL, role VARCHAR(32) NOT NULL, content LONGTEXT NULL, content_format VARCHAR(16) NOT NULL DEFAULT "legacy", tokens_used INT NULL, tool_calls LONGTEXT NULL, tool_call_id VARCHAR(255) NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        DB::statement('CREATE TEMPORARY TABLE mida_message_fragments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL, position INT UNSIGNED NOT NULL, proposal_id BIGINT UNSIGNED NULL, content LONGTEXT NULL, state VARCHAR(16) NOT NULL, lifecycle_version BIGINT UNSIGNED NULL, email_dependencies LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, UNIQUE KEY message_position (message_id, position)) ENGINE=MyISAM');
        try {
            foreach (['mida_conversations', 'mida_messages', 'mida_message_fragments'] as $table) {
                $this->assertStringContainsString('ENGINE=MyISAM', array_values((array) DB::selectOne('SHOW CREATE TABLE '.$table))[1]);
            }
            [$user,$a,$b,$consent,$chat] = $this->scenario();
            $this->provider($a, $b, fn () => $this->purgeEndpoint('withdraw', $user, $a, $consent));
            $answer = app(MidaChatService::class)->send($chat, $user, 'MYISAM_MIXED_QUESTION');
            $this->assertSame($this->survivingSources($user, $b), $answer->content);
            $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
            $this->assertDatabaseMissing('mida_message_fragments', ['content' => 'SHARED_PRIVATE_A_B']);
            $this->assertSame('Removido', $chat->messages()->where('role', 'user')->first()->content);
            $this->purgeEndpoint('withdraw', $user, $b, $b->proposalRgpdConsents()->first());
            $this->assertSame($user->name, $answer->fresh()->content);
            $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $b->id]);
        } finally {
            foreach (['mida_message_fragments', 'mida_messages', 'mida_conversations'] as $table) {
                DB::statement('DROP TEMPORARY TABLE '.$table);
            }
        }
    }

    #[DataProvider('endpoints')]
    public function test_memory_only_response_cannot_survive_purge_during_generation(string $endpoint): void
    {
        [$user, $a, $b, $consent, $linked] = $this->scenario();
        $old = $linked->messages()->create(['role' => 'assistant', 'content' => 'OLD_A']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $old->id, 'proposal_id' => $a->id]);
        $memory = $this->rememberedMemory($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $fake = new class(fn () => $this->purgeEndpoint($endpoint, $user, $a, $consent)) implements MidaProvider
        {
            public function __construct(private \Closure $during) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                if (! str_contains($messages[0]['content'], 'Synthetic Holder Alpha')) {
                    throw new \LogicException('Synthetic memory missing from prompt.');
                }
                ($this->during)();

                return ['content' => 'MEMORY_PRIVATE_A', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $fake);
        $answer = app(MidaChatService::class)->send($chat, $user, 'MEMORY_MIXED_QUESTION');
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $this->assertSame('Removido', $answer->content);
        $this->assertSame('Removido', $chat->messages()->where('role', 'user')->first()->content);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'MEMORY_PRIVATE_A']);
    }

    #[DataProvider('endpoints')]
    public function test_completed_memory_response_and_opaque_legacy_are_redacted_but_b_fragments_survive(string $endpoint): void
    {
        [$user, $a, $b, $consent, $linked] = $this->scenario();
        $this->provider($a, $b);
        $partitioned = app(MidaChatService::class)->send($linked, $user, 'MIXED_PROCESSES');
        $memory = $this->rememberedMemory($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $legacy = $chat->messages()->create(['role' => 'assistant', 'content' => 'LEGACY_OPAQUE_MEMORY_A_B']);
        $fake = new class implements MidaProvider
        {
            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                return ['content' => 'COMPLETED_MEMORY_A_B', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $fake);
        $answer = app(MidaChatService::class)->send($chat, $user, 'ORIGINAL_MEMORY_QUESTION');
        $this->assertSame('COMPLETED_MEMORY_A_B', $answer->content);
        $this->assertSame([$memory->id], $answer->tool_calls['memory_ids']);
        $unrelated = MidaConversation::create(['user_id' => $user->id, 'title' => 'General legitimate title']);
        $unrelated->messages()->create(['role' => 'assistant', 'content' => 'GENERAL_UNRELATED', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]]);
        $this->purgeEndpoint($endpoint, $user, $a, $consent);
        $this->assertSame('Removido', $answer->fresh()->content);
        $this->assertSame('Removido', $legacy->fresh()->content);
        $this->assertSame('Removido', $chat->messages()->where('role', 'user')->first()->content);
        $this->assertSame($this->survivingSources($user, $b), $partitioned->fresh()->content);
        $this->assertSame('General legitimate title', $unrelated->fresh()->title);
        $this->assertSame('GENERAL_UNRELATED', $unrelated->messages()->first()->content);
    }

    private function survivingSources($user, $process): string
    {
        // LF-101078: rows carry the screen's priority label («Média»), not the code.
        return implode(' — ', [$process->number, $process->stage, \App\Services\Mida\MidaToolRegistry::priorityLabel($process->priority)])."\n\n".$user->name;
    }

    public function test_memory_history_is_fail_closed_after_durable_revocation_before_cleanup(): void
    {
        [$user, $a, $b, $consent, $chat] = $this->scenario();
        $memory = $this->rememberedMemory($user);
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $snapshot = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
        $answer = $store->legacyTurn($chat, $user, 'PRIVATE_QUESTION', 'UNSCRUBBED_PRIVATE_MEMORY', 1, $snapshot);
        // Simulate process failure after the autocommit fence but before content cleanup.
        DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->update(['revoked' => true, 'version' => 2]);
        $this->assertSame('UNSCRUBBED_PRIVATE_MEMORY', $answer->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $answer->fresh()->content);
        $history = $this->actingAs($user)->getJson('/web-api/mida/conversations/'.$chat->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('UNSCRUBBED_PRIVATE_MEMORY', $history);
        $this->assertStringNotContainsString('PRIVATE_QUESTION', $history);
        $this->assertStringNotContainsString('memory_versions', $history);
    }

    public function test_memory_tombstone_survives_rollback_with_myisam_messages(): void
    {
        DB::statement('CREATE TEMPORARY TABLE mida_messages (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, conversation_id BIGINT UNSIGNED NOT NULL, role VARCHAR(32) NOT NULL, content LONGTEXT NULL, content_format VARCHAR(16) NOT NULL DEFAULT "legacy", tokens_used INT NULL, tool_calls LONGTEXT NULL, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL) ENGINE=MyISAM');
        try {
            [$user, $a, $b, $consent, $chat] = $this->scenario();
            $memory = $this->rememberedMemory($user);
            $store = app(\App\Services\Mida\MidaFragmentStore::class);
            $snapshot = $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user);
            DB::beginTransaction();
            $store->mutateMemories([$memory->id], fn () => $memory->delete());
            DB::rollBack();
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
            $answer = $store->legacyTurn($chat, $user, 'STALE_MEMORY_QUESTION', 'STALE_MEMORY_ANSWER', 1, $snapshot);
            $this->assertSame('Removido', $answer->content);
            $this->assertDatabaseMissing('mida_messages', ['content' => 'STALE_MEMORY_ANSWER']);
        } finally {
            DB::statement('DROP TEMPORARY TABLE mida_messages');
        }
    }

    public static function cachedContexts(): array
    {
        return ['memory-source' => [true], 'process-context' => [false]];
    }

    public function test_process_data_cannot_be_memorized_before_the_final_message_mapping_exists(): void
    {
        [$user, $a, $b, $consent, $chat] = $this->scenario();
        $fake = new class($a->id, function () use ($user, $a, $consent) {
            $this->assertDatabaseMissing('mida_memories', ['value' => 'Synthetic Holder Alpha prefere manhãs.']);
            $this->purgeEndpoint('withdraw', $user, $a, $consent);
        }) implements MidaProvider
        {

            private int $calls = 0;

            public function __construct(private int $process, private \Closure $during) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                if ($this->calls < 3) {
                    $name = $this->calls === 1 ? 'get_process' : 'remember';
                    $args = $this->calls === 1 ? ['id' => $this->process] : ['key' => 'working_note', 'value' => 'Synthetic Holder Alpha prefere manhãs.'];

                    return ['content' => '', 'tool_calls' => [['id' => $name, 'name' => $name, 'arguments' => json_encode($args)]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                ($this->during)();

                return ['content' => 'SHARED_MEMORY_PRIVATE_A', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $fake);
        $answer = app(MidaChatService::class)->send($chat, $user, 'GET_AND_REMEMBER_A');
        $this->assertStringContainsString('Não guardo memórias a partir de dados de processos.', $answer->content);
        $this->assertStringNotContainsString('SHARED_MEMORY_PRIVATE_A', $answer->content);
        $this->assertDatabaseMissing('mida_message_proposals', ['proposal_id' => $a->id]);
    }

    public function test_new_memory_tool_result_is_fenced_before_the_next_provider_answer(): void
    {
        [$user, $a, $b, $consent, $linked] = $this->scenario();
        $old = $linked->messages()->create(['role' => 'assistant', 'content' => 'OLD_A']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $old->id, 'proposal_id' => $a->id]);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $fake = new class(fn () => $this->purgeEndpoint('withdraw', $user, $a, $consent)) implements MidaProvider
        {
            private int $calls = 0;

            public function __construct(private \Closure $during) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                if (++$this->calls === 1) {
                    return ['content' => '', 'tool_calls' => [['id' => 'remember', 'name' => 'remember', 'arguments' => json_encode(['key' => 'working_note', 'value' => 'Synthetic Holder Alpha prefere manhãs.'])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
                }
                ($this->during)();

                return ['content' => 'NEW_MEMORY_TOOL_PRIVATE_A', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $fake);
        $answer = app(MidaChatService::class)->send($chat, $user, 'REMEMBER_SYNTHETIC_NAME');
        $this->assertSame('Removido', $answer->content);
        $this->assertDatabaseMissing('mida_memories', ['value' => 'Synthetic Holder Alpha prefere manhãs.']);
        $this->assertDatabaseMissing('mida_messages', ['content' => 'NEW_MEMORY_TOOL_PRIVATE_A']);
    }

    #[DataProvider('cachedContexts')]
    public function test_tool_from_revoked_prompt_cannot_recreate_the_memory(bool $memorySource): void
    {
        [$user, $a, $b, $consent, $linked] = $this->scenario();
        $old = $linked->messages()->create(['role' => 'assistant', 'content' => 'OLD_A']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $old->id, 'proposal_id' => $a->id]);
        if ($memorySource) {
            $this->rememberedMemory($user);
        }
        $chat = $memorySource ? MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']) : $linked;
        $fake = new class(fn () => $this->purgeEndpoint('withdraw', $user, $a, $consent)) implements MidaProvider
        {
            public function __construct(private \Closure $during) {}

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                ($this->during)();

                return ['content' => '', 'tool_calls' => [['id' => 'late-memory', 'name' => 'remember', 'arguments' => json_encode(['key' => 'working_note', 'value' => 'Synthetic Holder Alpha prefere manhãs.'])]], 'finish_reason' => 'tool_calls', 'total_tokens' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $fake);
        try {
            app(MidaChatService::class)->send($chat, $user, 'Neste processo, guarda a preferência.');
            $this->fail('A tool from a revoked prompt must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('O contexto da Mida deixou de estar disponível.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertDatabaseMissing('mida_memories', ['value' => 'Synthetic Holder Alpha prefere manhãs.']);
    }
}
