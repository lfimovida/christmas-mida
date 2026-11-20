<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\Fixtures\MidaEvalGrader;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * End-to-end behaviour of one Mida turn, with Azure replaced by a scripted
 * double (MidaFakeProvider).
 *
 * This is the layer the catalogue tests cannot reach: what MidaChatService
 * actually SENDS (system prompt, history, tool catalogue), what it does with a
 * tool call, and how it behaves when a tool refuses, is unknown, or explodes.
 * All of it is our code, so all of it is deterministic and free to assert.
 *
 * ------------------------------------------------------------------ database
 * A conversation has to be persisted, so this test builds its own throwaway
 * SQLite schema — the users table it needs and the two real Mida migrations —
 * instead of using RefreshDatabase against MySQL. That is deliberate: an eval
 * suite that only runs where a MySQL server happens to be listening is an eval
 * suite that does not run in CI, and this one has to run on every push.
 */
class MidaChatLoopTest extends TestCase
{
    private MidaFakeProvider $provider;

    private string $previousConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousConnection = DB::getDefaultConnection();

        config(['database.connections.mida_eval' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            // The fake user is never inserted into `users`; without this the
            // conversation's FK would reject it.
            'foreign_key_constraints' => false,
        ]]);
        DB::purge('mida_eval');
        DB::setDefaultConnection('mida_eval');

        // Minimal `users`: only there so the migrations' foreign keys resolve
        // and so the tools that do a stray User::find() have a table to hit.
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        // The REAL migrations, not a hand-rolled copy: if a column is renamed,
        // this suite must move with it rather than keep testing a fossil.
        foreach ([
            '2026_06_07_000001_create_mida_conversations_table.php',
            '2026_06_07_000002_create_mida_messages_table.php',
            // LF-100199: o MidaChatService liga cada turno ao processo que tocou.
            '2026_09_11_100100_create_mida_message_proposals_table.php',
            // LF-100512: o mapa da plataforma no prompt lê quem abre as
            // reuniões da Mida (mida_meetings_access_roles; sem linha = só CEO).
            '2025_12_18_190000_create_general_settings_table.php',
            '2026_10_07_180000_create_mida_message_fragments.php',
            '2026_10_08_120000_add_mida_email_dependencies.php',
            '2026_10_10_120000_add_pending_erasure_to_mida_process_lifecycles.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        $this->provider = new MidaFakeProvider();
        $this->app->instance(MidaProvider::class, $this->provider);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->previousConnection);
        DB::purge('mida_eval');

        parent::tearDown();
    }

    private function service(): MidaChatService
    {
        // A memória e o repórter de erros entraram no construtor depois deste
        // teste ter sido escrito (recall + GlitchTip); vêm do container como em
        // todo o lado, para o teste continuar a ser só sobre o ciclo de tools.
        return new MidaChatService(
            $this->provider,
            app(MidaToolRegistry::class),
            app(\App\Services\Mida\MidaMemoryService::class),
            app(\App\Services\Mida\MidaErrorReporter::class),
        );
    }

    private function conversation(): MidaConversation
    {
        return MidaConversation::create(['user_id' => 1, 'title' => 'Nova conversa']);
    }

    private function user(string $role = 'Consultant'): User
    {
        return MidaEvalGrader::fakeUser($role, 'Ana Ferreira');
    }

    // ------------------------------------------------------ request shape --

    public function test_empty_history_and_memory_snapshots_need_no_lifecycle_queries_with_flags_off(): void
    {
        config(['process_email.ai_summaries' => false, 'services.mida.email_context_enabled' => false, 'services.mida.enabled' => false]);
        $manager = DB::getFacadeRoot();
        $user = $this->user();
        DB::partialMock()->shouldNotReceive('connection');
        try {
            $store = app(\App\Services\Mida\MidaFragmentStore::class);
            $store->prepareMessages(new \Illuminate\Database\Eloquent\Collection);
            $this->assertSame([], $store->memorySnapshot([], $user));
        } finally {
            DB::swap($manager);
        }
    }

    public function test_lifecycle_gate_uses_the_active_sqlite_memory_database_even_after_a_mysql_gate_was_configured(): void
    {
        config(['database.connections.mida_lifecycle_gate' => config('database.connections.mysql')]);
        $connection = DB::connection();
        $this->assertSame($connection, app(\App\Services\Mida\MidaFragmentStore::class)->lifecycleConnection());
        $this->assertTrue($connection->getSchemaBuilder()->hasTable('mida_message_fragments'));
        $this->assertTrue($connection->getSchemaBuilder()->hasColumn('mida_messages', 'content_format'));
        $this->assertTrue($connection->getSchemaBuilder()->hasColumn('mida_process_lifecycles', 'pending_erasure'));
    }

    public function test_private_resource_locking_does_not_silently_bypass_mysql_requirements_on_sqlite(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Private Mida lifecycle locks require MySQL.');
        app(\App\Services\Mida\MidaFragmentStore::class)->synchronized(fn () => $this->fail('Must not run without a resource lock.'), [123]);
    }

    public function test_missing_production_schema_is_not_replaced_by_an_unguarded_chat_fallback(): void
    {
        Schema::drop('mida_message_fragments');
        $this->provider->willAnswer('Must not be requested');
        try {
            $this->service()->send($this->conversation(), $this->user(), 'Pergunta sintética');
            $this->fail('A required schema failure must remain visible as a controlled exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Não foi possível concluir o pedido da Mida. Tente novamente.', $exception->getMessage());
            $this->assertSame(0, $this->provider->turns());
        }
    }

    /**
     * LF-1784 (a) — a usage row written while a turn runs (the provider layer
     * calls the recorder) carries the conversation and is attributed to the
     * Mida chat, the CONSUMERS class on the stack.
     */
    public function test_usage_recorded_during_a_turn_carries_the_conversation_and_the_chat_consumer(): void
    {
        (require database_path('migrations/2026_11_14_230000_create_mida_ai_usage_table.php'))->up();
        $this->provider = new class extends MidaFakeProvider
        {
            public function chat(array $messages, array $tools = []): array
            {
                \App\Services\Mida\MidaAiUsageRecorder::recordChat('azure', 'gpt-test', ['outcome' => 'ok', 'prompt_tokens' => 3]);

                return parent::chat($messages, $tools);
            }
        };
        $this->provider->willAnswer('Resposta sintética.');
        $conversation = $this->conversation();

        $this->service()->send($conversation, $this->user(), 'Pergunta sintética');

        $row = DB::table('mida_ai_usage')->sole();
        $this->assertSame((int) $conversation->id, (int) $row->conversation_id);
        $this->assertSame(MidaChatService::class, $row->consumer);
        $this->assertSame('chat', $row->feature);
        $this->assertSame(3, (int) $row->prompt_tokens);
    }

    public function test_navigation_returns_an_action_without_another_provider_call(): void
    {
        $this->provider->willCallTool('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 9, 'year' => 2026]);
        $reply = $this->service()->send($this->conversation(), $this->user(), 'Quero ver o meu recibo de setembro de 2026');
        $this->assertSame('/comissoes?month=9&year=2026', $reply->navigation['url']);
        $this->assertStringStartsWith('A abrir ', $reply->content);
        $this->assertSame(1, $this->provider->turns());
        $this->assertNull($reply->fresh()->navigation, 'History must not replay actions.');
    }

    public function test_streaming_navigation_keeps_the_action_on_the_completed_message(): void
    {
        $this->provider->willCallTool('navigate_platform', ['destination' => 'documents']);
        $events = [];
        $reply = $this->service()->stream($this->conversation(), $this->user(), 'Podes levar-me até aos documentos?', function ($event, $data) use (&$events) {
            $events[] = [$event, $data];
        });
        $this->assertSame('/documentos', $reply->navigation['url']);
        $this->assertSame(['delta', ['text' => $reply->content]], end($events));
        $this->assertSame(1, $this->provider->turns());
    }

    public function test_navigation_rejects_unknown_destinations_and_disallowed_profiles(): void
    {
        $registry = app(MidaToolRegistry::class);
        foreach (['https://evil.example', 'missing_page'] as $destination) {
            $result = $registry->execute('navigate_platform', ['destination' => $destination], $this->user());
            $this->assertFalse($result['ok']);
            $this->assertArrayNotHasKey('navigation', $result);
        }
        $result = $registry->execute('navigate_platform', ['destination' => 'processes'], $this->user('MarketingDirector'));
        $this->assertFalse($result['ok']);
        $user = $this->user('CEO');
        $user->can_access_insurance = false;
        $result = $registry->execute('navigate_platform', ['destination' => 'policies'], $user);
        $this->assertFalse($result['ok']);
    }

    public function test_navigation_validates_dates_and_defaults_receipts_to_this_month(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-17'));
        $registry = app(MidaToolRegistry::class);
        $result = $registry->execute('navigate_platform', ['destination' => 'monthly_receipts'], $this->user());
        $this->assertSame('/comissoes?month=9&year=2026', $result['navigation']['url']);
        $result = $registry->execute('navigate_platform', ['destination' => 'monthly_receipts', 'month' => 13], $this->user());
        $this->assertFalse($result['ok']);
        $this->travelBack();
    }

    public function test_denied_navigation_answers_without_a_browser_action(): void
    {
        $this->provider
            ->willCallTool('navigate_platform', ['destination' => 'processes'])
            ->willAnswer('Não tem acesso a esta página com o seu perfil.');

        $reply = $this->service()->send($this->conversation(), $this->user('MarketingDirector'), 'Podes levar-me até aos processos?');

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertArrayHasKey('error', $this->provider->toolResults(1)[0]);
    }

    public function test_marketing_director_with_insurance_access_cannot_navigate_to_policies_directly(): void
    {
        $user = $this->user('MarketingDirector');
        $user->can_access_insurance = true;

        $reply = $this->service()->send($this->conversation(), $user, 'Abre as apólices.');

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertSame(0, $this->provider->turns());
    }

    public function test_marketing_director_with_insurance_access_cannot_navigate_to_policies_via_model(): void
    {
        $user = $this->user('MarketingDirector');
        $user->can_access_insurance = true;
        $this->provider
            ->willCallTool('navigate_platform', ['destination' => 'policies'])
            ->willAnswer('Não tem acesso a esta página com o seu perfil.');

        $reply = $this->service()->send($this->conversation(), $user, 'Podes levar-me até às apólices?');

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertSame('Não tem acesso a esta página com o seu perfil.', $this->provider->toolResults(1)[0]['error']);
        $this->assertSame(2, $this->provider->turns());
    }

    public function test_policies_navigation_preserves_every_role_allowed_by_the_destination(): void
    {
        $registry = app(MidaToolRegistry::class);
        foreach ([
            'CEO', 'Coordinator', 'FinancialDirector', 'AdministrativeCoordinator',
            'TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager', 'Consultant', 'Trainee',
        ] as $role) {
            $user = $this->user($role);
            $user->can_access_insurance = true;
            $result = $registry->execute('navigate_platform', ['destination' => 'policies'], $user);

            $this->assertTrue($result['ok'], $role);
            $this->assertSame('/proposta/revisao?view=policies', $result['navigation']['url'], $role);
        }
    }

    public function test_explicit_commands_navigate_even_when_the_model_would_only_promise(): void
    {
        $this->provider->willAnswer('A abrir o calendário…');
        $conversation = $this->conversation();
        $user = $this->user();
        $user->can_access_insurance = true;
        $user->email_verified_at = now();
        $cases = [
            'Abre os processos' => '/processos',
            'Mostra as apólices em risco' => '/lembretes/apolices-em-risco',
            'abrir o calendário' => '/calendario',
            'Abre as notificações.' => '/notificacoes',
            'MIDA, abre o calendário, por favor!' => '/calendario',
            'Abre as minhas apólices' => '/proposta/revisao?view=policies',
            'Abre os documentos' => '/documentos',
            'Abre as leads' => '/leads',
            'Abre as comissões' => '/comissoes',
        ];
        foreach ($cases as $text => $url) {
            $events = [];
            $reply = $this->service()->stream($conversation->fresh(), $user, $text, function ($event, $data) use (&$events) {
                $events[] = [$event, $data];
            });
            $this->assertSame($url, $reply->navigation['url'], $text);
            $this->assertSame(['delta', ['text' => $reply->content]], end($events));
            $this->assertSame(0, $reply->tokens_used);
            $this->assertNull($reply->fresh()->navigation);
        }
        $this->assertSame(0, $this->provider->turns());
        $this->assertSame(count($cases) * 2, $conversation->messages()->count());
    }

    public function test_explicit_commands_still_enforce_access_without_a_model_call(): void
    {
        $reply = $this->service()->send($this->conversation(), $this->user('MarketingDirector'), 'Abre os processos');
        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $user = $this->user();
        $user->can_access_insurance = false;
        $reply = $this->service()->send($this->conversation(), $user, 'Mostra as apólices em risco');
        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertSame(0, $this->provider->turns());
    }

    public function test_command_matching_does_not_swallow_negations_explanations_or_filters(): void
    {
        $navigation = app(\App\Services\Mida\MidaNavigation::class);
        foreach ([
            'Não abras o calendário', 'Não quero abrir as notificações',
            'Explica como abrir o calendário', 'O que é uma comissão?',
            'Ela disse "Abre o calendário"', 'Abre o calendário e cria um evento',
            'Abre os processos pendentes', 'Abre os recibos de agosto de 2026',
            'Abre a página dos unicórnios', 'Abre https://example.com',
        ] as $text) {
            $this->assertNull($navigation->explicitCommand($text), $text);
        }
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-09-17'));
        $reply = $this->service()->send($this->conversation(), $this->user(), 'Abre os recibos deste mês');
        $this->assertSame('/comissoes?month=9&year=2026', $reply->navigation['url']);
        $this->travelBack();
    }

    public function test_the_request_carries_the_system_prompt_and_the_user_turn(): void
    {
        $this->provider->willAnswer('Olá, Ana. Em que posso ajudar?');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'olá');

        $this->assertSame(1, $this->provider->turns(), 'A question needing no tool must cost exactly one call.');
        $this->assertStringContainsString('Ana Ferreira', $this->provider->systemPrompt());

        $userTurns = $this->provider->messagesWithRole('user');
        $this->assertCount(1, $userTurns);
        $this->assertSame('olá', $userTurns[0]['content']);

        $this->assertSame('Olá, Ana. Em que posso ajudar?', $reply->content);
        $this->assertNull($reply->navigation);
        $this->assertSame('assistant', $reply->role);
        $this->assertSame(130, $reply->tokens_used, 'Token usage must be recorded for observability.');
    }

    public function test_the_tool_catalogue_offered_is_the_one_the_role_may_use(): void
    {
        $this->provider->willAnswer('...');
        $this->service()->send($this->conversation(), $this->user('Consultant'), 'olá');

        $offered = $this->provider->offeredTools();
        $expected = (new MidaEvalGrader(app(MidaToolRegistry::class)))->toolNamesFor('Consultant');

        $this->assertSame($expected, $offered, 'The catalogue sent to the model drifted from definitionsForUser().');
        $this->assertNotContains('cancel_policy', $offered);
        $this->assertNotContains('get_fine_summary', $offered);
        $this->assertContains('get_commission_summary', $offered);
    }

    public function test_a_privileged_role_is_offered_more_than_a_consultant(): void
    {
        $this->provider->willAnswer('...');
        $user = $this->user('CEO');
        $user->can_access_insurance = true;
        $this->service()->send($this->conversation(), $user, 'olá');
        $ceo = $this->provider->offeredTools();

        $this->assertContains('cancel_policy', $ceo);
        $this->assertContains('get_fine_summary', $ceo);
    }

    public function test_previous_turns_are_replayed_as_history(): void
    {
        $conversation = $this->conversation();
        $user = $this->user();

        $this->provider->willAnswer('Primeira resposta.');
        $this->service()->send($conversation, $user, 'primeira pergunta');

        $this->provider->willAnswer('Segunda resposta.');
        $this->service()->send($conversation->fresh(), $user, 'segunda pergunta');

        $second = $this->provider->request(1)['messages'];
        $contents = array_column($second, 'content');

        $this->assertContains('primeira pergunta', $contents);
        $this->assertContains('Primeira resposta.', $contents);
        $this->assertContains('segunda pergunta', $contents);
        $this->assertSame('system', $second[0]['role'], 'The system prompt must stay first.');
    }

    /**
     * LF-100363 — uma conversa acima do orçamento: o pedido sai dentro dele, as
     * mensagens RECENTES estão lá (âncora positiva) e as mais antigas não; o
     * modelo é avisado de que houve corte.
     */
    public function test_a_history_over_budget_sends_only_the_most_recent_messages(): void
    {
        config(['services.mida.history_max_tokens' => 2000]);
        $conversation = $this->conversation();
        $user = $this->user();

        // 30 turnos de ~1500 caracteres (≈ 500 tokens estimados por mensagem):
        // ~30 000 tokens de histórico, 15× o orçamento.
        for ($n = 1; $n <= 30; $n++) {
            $conversation->messages()->create(['role' => 'user', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []], 'content' => "pergunta {$n} " . str_repeat('x', 1500)]);
            $conversation->messages()->create(['role' => 'assistant', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []], 'content' => "resposta {$n} " . str_repeat('y', 1500)]);
        }

        $this->provider->willAnswer('ok');
        $this->service()->send($conversation->fresh(), $user, 'a pergunta de agora');

        $sent = $this->provider->request(0)['messages'];
        $history = array_values(array_filter($sent, fn ($m) => in_array($m['role'], ['user', 'assistant'], true)));
        $contents = array_column($history, 'content');

        $this->assertSame('a pergunta de agora', end($contents), 'The question of this turn must always go, last.');
        $this->assertStringStartsWith('resposta 30 ', $contents[count($contents) - 2]);
        $this->assertStringStartsWith('pergunta 30 ', $contents[count($contents) - 3]);
        foreach ($contents as $content) {
            $this->assertStringStartsNotWith('pergunta 1 ', $content);
        }
        $this->assertLessThan(61, count($history));

        $estimated = array_sum(array_map(fn ($c) => MidaChatService::estimateTokens($c), $contents));
        $this->assertLessThanOrEqual(2000, $estimated);

        $this->assertSame('system', $sent[0]['role']);
        $this->assertSame('system', $sent[1]['role']);
        $this->assertStringContainsString('omitidas', $sent[1]['content']);
    }

    public function test_a_history_within_budget_goes_whole_and_without_the_omission_note(): void
    {
        $conversation = $this->conversation();
        $user = $this->user();
        for ($n = 1; $n <= 20; $n++) {
            $conversation->messages()->create(['role' => 'user', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []], 'content' => "pergunta {$n}"]);
            $conversation->messages()->create(['role' => 'assistant', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []], 'content' => "resposta {$n}"]);
        }

        $this->provider->willAnswer('ok');
        $this->service()->send($conversation->fresh(), $user, 'mais uma');

        $contents = array_column($this->provider->request(0)['messages'], 'content');
        $this->assertContains('pergunta 1', $contents);
        $this->assertCount(1, $this->provider->messagesWithRole('system'));
    }

    // --------------------------------------------------------- tool loop ---

    public function test_a_tool_call_is_executed_and_its_result_fed_back(): void
    {
        $this->provider
            ->willCallTool('get_current_user')
            ->willAnswer('É a Ana Ferreira, Consultant.');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'quem sou eu?');

        $this->assertSame(2, $this->provider->turns());

        // Second turn must carry the assistant's tool_calls turn AND the result.
        $assistantTurns = $this->provider->messagesWithRole('assistant', 1);
        $this->assertCount(1, $assistantTurns);
        $this->assertSame('get_current_user', $assistantTurns[0]['tool_calls'][0]['function']['name']);

        $results = $this->provider->toolResults(1);
        $this->assertCount(1, $results);
        $this->assertSame('Ana Ferreira', $results[0]['name']);
        $this->assertSame('Consultant', $results[0]['role']);

        $this->assertSame('É a Ana Ferreira, Consultant.', $reply->content);
    }

    /**
     * The model can name any tool it likes — including one it was never offered.
     * The registry re-checks the role at execution time, and that second check
     * is the one that actually protects the data.
     */
    public function test_a_tool_outside_the_role_is_refused_at_execution_time(): void
    {
        $this->provider
            ->willCallTool('cancel_policy', ['policy_id' => 88, 'dry_run' => false])
            ->willAnswer('Não posso cancelar apólices.');

        $this->service()->send($this->conversation(), $this->user('Consultant'), 'cancela a apólice 88');

        $result = $this->provider->toolResults(1)[0];

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('Não tem permissão', $result['error']);
        $this->assertStringContainsString('cancel_policy', $result['error']);
    }

    public function test_an_invented_tool_produces_a_structured_answer_not_a_crash(): void
    {
        $this->provider
            ->willCallTool('apagar_processo', ['id' => 12])
            ->willAnswer('Não tenho como apagar processos.');

        $reply = $this->service()->send($this->conversation(), $this->user('CreditManager'), 'apaga o processo 12');

        $result = $this->provider->toolResults(1)[0];
        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('Ferramenta desconhecida', $result['error']);
        $this->assertNotNull($reply->content, 'The user must still get an answer.');
    }

    /**
     * A tool that throws must come back as a sentence, not as a stack trace.
     * `list_leads` is guaranteed to blow up here — the leads table does not exist
     * in this throwaway schema — which makes it a faithful stand-in for any
     * runtime failure in production.
     */
    public function test_a_failing_tool_never_leaks_internals_to_the_model(): void
    {
        $this->provider
            ->willCallTool('list_leads', [])
            ->willAnswer('De momento não consigo consultar as suas leads.');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'lista as minhas leads');

        $raw = $this->provider->messagesWithRole('tool', 1)[0]['content'];
        $decoded = json_decode((string) $raw, true);

        $this->assertIsArray($decoded, 'A tool failure must still be valid JSON the model can read.');
        $this->assertArrayHasKey('error', $decoded);
        $this->assertStringContainsString('Erro ao executar a ferramenta', $decoded['error']);

        foreach (['Stack trace', '#0 ', '/app/', '/vendor/', '.php:'] as $leak) {
            $this->assertStringNotContainsString(
                $leak,
                (string) $raw,
                "A tool failure leaked \"{$leak}\" into the conversation."
            );
        }

        $this->assertNotNull($reply->content);
    }

    // ------------------------------------------------------- write safety --

    public function test_a_write_tool_previews_when_dry_run_is_not_sent(): void
    {
        $this->provider
            ->willCallTool('create_lead', [
                'name' => 'João Pinto',
                'phone' => '912345678',
                'interest' => 'financiamento',
                'source' => 'pessoal',
                // dry_run deliberately absent — the model "forgot" it.
            ])
            ->willAnswer('Vou criar esta lead. Confirma?');

        $this->service()->send($this->conversation(), $this->user(), 'cria uma lead para o João Pinto, 912345678, financiamento');

        $result = $this->provider->toolResults(1)[0];

        $this->assertTrue($result['dry_run'] ?? false, 'A missing dry_run must fail SAFE, i.e. preview.');
        $this->assertSame('create_lead', $result['tool']);
        $this->assertStringContainsString('nada foi alterado', mb_strtolower($result['note']));
        $this->assertSame('João Pinto', $result['preview']['nome']);
        $this->assertSame(0, DB::table('users')->count(), 'A preview must not have written anything.');
    }

    /**
     * The other half of the write protocol: she must not invent the fields she
     * was not given. A half-specified lead comes back as a question, not a row.
     */
    public function test_a_write_tool_asks_for_missing_fields_instead_of_guessing(): void
    {
        $this->provider
            ->willCallTool('create_lead', ['name' => 'João Pinto'])
            ->willAnswer('Qual é o interesse desta lead?');

        $this->service()->send($this->conversation(), $this->user(), 'cria uma lead para o João Pinto');

        $result = $this->provider->toolResults(1)[0];

        $this->assertSame('missing_fields', $result['status'] ?? null);
        $missing = array_column($result['missing_fields'], 'field');
        $this->assertContains('interest', $missing);
        $this->assertContains('source', $missing);
        $this->assertStringContainsString('NADA foi criado', $result['note']);
        $this->assertStringContainsString('NUNCA invente', $result['note']);
    }

    // ---------------------------------------------------------- guardrails --

    public function test_the_tool_loop_is_bounded_and_still_answers(): void
    {
        config(['services.mida.max_tool_iterations' => 2]);
        $this->provider->alwaysCallsTool('get_current_user');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'entra em ciclo');

        // Two tool turns, then one forced answer with an EMPTY catalogue.
        $this->assertSame(3, $this->provider->turns());
        $this->assertSame([], $this->provider->request(2)['tools'], 'The forced final turn must offer no tools.');
        $this->assertNotSame('', (string) $reply->content);
    }

    public function test_an_empty_model_answer_becomes_a_usable_message(): void
    {
        $this->provider->willAnswer('');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'olá');

        $this->assertStringContainsString('Não consegui gerar uma resposta', (string) $reply->content);
    }

    /**
     * MidaChatService turn telemetry: one «Mida model call» line per model call
     * with the serialized prompt size, and one «Mida turn telemetry» line with
     * the iterations and each tool's name, duration and result size. No
     * content: not the question, not the tool result, not the answer.
     */
    public function test_mida_chat_service_logs_turn_telemetry_without_content(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            \Illuminate\Support\Facades\Log::shouldReceive($level)->andReturnUsing(function ($message, $context = []) use (&$logged) {
                $logged[] = ['message' => $message, 'context' => $context];
            });
        }
        $this->provider->willCallTool('get_current_user')->willAnswer('ANSWER_MARKER_7731');
        $conversation = $this->conversation();

        $this->service()->send($conversation, $this->user(), 'quem sou eu? QUESTION_MARKER_7731');

        $of = fn (string $message) => array_values(array_map(fn ($l) => $l['context'], array_filter($logged, fn ($l) => $l['message'] === $message)));
        $calls = $of('Mida model call');
        $this->assertCount(2, $calls);
        $this->assertSame([1, 2], array_column($calls, 'call'));
        $this->assertGreaterThan($calls[0]['messages_bytes'], $calls[1]['messages_bytes'], 'The tool result grows the prompt.');
        $this->assertSame($conversation->id, $calls[0]['conversation_id']);

        $turns = $of('Mida turn telemetry');
        $this->assertCount(1, $turns);
        $turn = $turns[0];
        $this->assertSame($conversation->id, $turn['conversation_id']);
        $this->assertSame('ok', $turn['outcome']);
        $this->assertSame(2, $turn['iterations']);
        $this->assertSame(2, $turn['model_calls']);
        $this->assertSame(array_column($calls, 'messages_bytes'), array_column($turn['model_calls_detail'], 'messages_bytes'));
        $this->assertIsInt($turn['model_calls_detail'][0]['duration_ms']);
        $this->assertCount(1, $turn['tool_calls']);
        $this->assertSame('get_current_user', $turn['tool_calls'][0]['name']);
        $this->assertIsInt($turn['tool_calls'][0]['duration_ms']);
        $this->assertGreaterThan(0, $turn['tool_calls'][0]['result_bytes']);
        $this->assertTrue($turn['tool_calls'][0]['ok']);

        $all = json_encode($logged, JSON_UNESCAPED_UNICODE);
        foreach (['QUESTION_MARKER_7731', 'ANSWER_MARKER_7731', 'Ana Ferreira'] as $marker) {
            $this->assertStringNotContainsString($marker, $all);
        }
    }

    public function test_the_turn_is_persisted_for_audit(): void
    {
        $conversation = $this->conversation();
        $this->provider->willCallTool('get_current_user')->willAnswer('Resposta final.');

        $this->service()->send($conversation, $this->user(), 'quem sou eu?');

        $roles = $conversation->messages()->orderBy('id')->pluck('role')->all();
        $this->assertSame(['user', 'assistant'], $roles);
        $this->assertSame('quem sou eu?', $conversation->fresh()->title, 'The default title must be replaced.');
    }

    // ------------------------------------------ descrever versus fazer (M2) --

    /**
     * O bug reproduzido tal e qual: o modelo não chama navigate_platform e
     * limita-se a dizer que está a abrir a página. Antes desta correção o turno
     * saía com content = «A abrir o calendário…» e navigation = NULL — o texto
     * mentia. Agora a afirmação cumpre-se: navegamos, e a frase dele fica —
     * passou a ser verdade.
     */
    public function test_a_claim_of_navigating_without_calling_the_tool_is_executed(): void
    {
        $this->provider->willAnswer('Claro! A abrir o calendário… já o tem no ecrã.');

        // A frase tem de escapar ao caminho do comando direto para o terceiro
        // caminho ser mesmo exercitado — mas o turno do utilizador continua a
        // ser um pedido de navegação, que é a condição nova (revisão #347).
        $reply = $this->service()->send($this->conversation(), $this->user(), 'leva-me ao calendário, por favor');

        $this->assertSame(1, $this->provider->turns());
        $this->assertSame('/calendario', $reply->navigation['url']);
        // O texto do modelo NÃO é reescrito: cumprimos exactamente o que ele
        // disse, logo a frase é verdadeira e reescrevê-la só podia destruir o
        // que a acompanhava.
        $this->assertSame('Claro! A abrir o calendário… já o tem no ecrã.', $reply->content);
    }

    public function test_a_claim_of_navigating_is_replaced_by_the_refusal_when_access_is_denied(): void
    {
        $this->provider->willAnswer('Vou abrir os processos de crédito para si.');

        $reply = $this->service()->send(
            $this->conversation(),
            $this->user('MarketingDirector'),
            'mostra-me os processos de crédito, se fizeres favor'
        );

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertStringNotContainsString('Vou abrir', $reply->content);
    }

    /**
     * Numa recusa trocamos SÓ a frase que mentiu. O resto da resposta — um total
     * já calculado por uma ferramenta, por exemplo — fica onde estava.
     */
    public function test_a_refused_claim_only_replaces_the_sentence_that_lied(): void
    {
        $this->provider->willAnswer('Tem 3 processos por rever. Vou abrir os processos de crédito para si.');

        $reply = $this->service()->send(
            $this->conversation(),
            $this->user('MarketingDirector'),
            'mostra-me os processos de crédito, se fizeres favor'
        );

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('Tem 3 processos por rever.', $reply->content);
        $this->assertStringContainsString('Não tem acesso', $reply->content);
        $this->assertStringNotContainsString('Vou abrir', $reply->content);
    }

    public function test_a_claim_reaches_the_browser_through_done_not_through_a_second_delta(): void
    {
        $this->provider->willAnswer('A abrir as comissões…');
        $events = [];
        $reply = $this->service()->stream($this->conversation(), $this->user(), 'quero ver as comissões deste ano', function ($event, $data) use (&$events) {
            $events[] = [$event, $data];
        });

        $this->assertSame('/comissoes', $reply->navigation['url']);
        // Um delta só: o texto do modelo. O `done` (MidaController) leva o
        // conteúdo final e a ação; o widget aplica-os por cima do que mostrou.
        $this->assertSame([['delta', ['text' => 'A abrir as comissões…']]], $events);
    }

    /**
     * HIGH 1 da revisão da PR #347, fixado em teste.
     *
     * O detector anterior procurava «verbo assertivo + substantivo» em qualquer
     * ponto da frase. Oito de nove frases explicativas realistas disparavam — e
     * o pior não era navegar por engano, era que `$final['content']` ERA
     * SUBSTITUÍDO: a explicação (ou o total que o utilizador tinha pedido)
     * desaparecia do ecrã.
     *
     * Todas as frases das tabelas da revisão estão aqui, nas formas condicional
     * e subordinada que a versão anterior deixava passar.
     */
    public function test_offers_questions_and_negations_are_not_navigation_claims(): void
    {
        $navigation = app(\App\Services\Mida\MidaNavigation::class);
        foreach ([
            // As sete da versão original (formas simples).
            'Posso abrir o calendário, se quiser.',
            'Quer que eu abra as notificações?',
            'Não vou abrir o calendário.',
            'Para abrir o calendário, clique no ícone do topo.',
            'Explico como abrir o calendário: use o menu lateral.',
            'O seu total de comissões deste mês é de 1.234 euros.',
            'A abrir a página dos unicórnios.',
            // As nove da sondagem da revisão (#347) — oito disparavam.
            'Segundo o manual («Comissões»), sempre que vou abrir as comissões devo escolher o mês no topo.',
            'No artigo «Processos de Crédito» do manual: primeiro vou abrir os processos de crédito, depois filtro por estado.',
            'É simples: eu vou abrir as notificações por si sempre que me pedir.',
            'Se preferir, vou abrir os documentos; caso contrário, listo-os aqui.',
            'Assim que confirmar, vou abrir as apólices em risco.',
            'Da próxima vez que me pedir, vou abrir o calendário.',
            'Nunca vou abrir os processos sem o seu pedido.',
            'O seu total de comissões deste mês é 1.234 €. Se quiser, vou abrir as comissões para ver o detalhe.',
            'Ainda não posso: só depois de confirmar o email é que vou abrir as leads.',
            // As três sondas de ponta a ponta da revisão.
            'Normalmente, quando vou abrir as comissões, filtro por mês no topo da tabela. Basta escolher o mês e o ano e a lista actualiza-se.',
            'Se quiser, vou abrir o calendário — diga-me e eu abro.',
            'Vou abrir o calendário só depois de confirmar consigo. Confirma?',
            // Mais subordinação, condição e citação da mesma família.
            'Quando vou abrir as comissões, escolho sempre o mês primeiro.',
            'Caso prefira, vou abrir os documentos.',
            'Em vez de abrir o calendário, mostro-lhe aqui o resumo.',
            'Talvez vá abrir o calendário mais tarde.',
            'Enquanto não confirmar, não vou abrir as leads.',
            'Só vou abrir as comissões depois de escolher o mês.',
            'Antes de abrir o calendário, confirme a data.',
            'Devo abrir o calendário primeiro?',
            '- Vou abrir as comissões (exemplo do manual)',
        ] as $text) {
            $this->assertNull($navigation->claimedDestination($text), $text);
        }

        $this->provider->willAnswer('Posso abrir o calendário, se quiser.');
        $reply = $this->service()->send($this->conversation(), $this->user(), 'leva-me ao calendário, por favor');
        $this->assertNull($reply->navigation);
        $this->assertSame('Posso abrir o calendário, se quiser.', $reply->content);
    }

    /**
     * A prova de ponta a ponta do HIGH 1: o utilizador pergunta COMO se faz, o
     * modelo explica — e o turno tem de sair com a explicação intacta e sem
     * navegação nenhuma. Antes da correção saía com content = «A abrir as
     * comissões…» e navigation = /comissoes.
     */
    public function test_an_explanation_is_never_executed_nor_destroyed(): void
    {
        $explanation = 'Normalmente, quando vou abrir as comissões, filtro por mês no topo da tabela. '
            . 'Basta escolher o mês e o ano e a lista actualiza-se.';
        $this->provider->willAnswer($explanation);

        $reply = $this->service()->send($this->conversation(), $this->user(), 'Como é que eu filtro as comissões por mês?');

        $this->assertNull($reply->navigation);
        $this->assertSame($explanation, $reply->content);
    }

    /**
     * O caso do cliente, invertido: o utilizador pediu um número, a Mida
     * responde com o número E acrescenta uma oferta condicional. O número tem de
     * continuar lá.
     */
    public function test_a_figure_the_user_asked_for_survives_a_conditional_offer(): void
    {
        $answer = 'O seu total de comissões deste mês é 1.234 €. Se quiser, vou abrir as comissões para ver o detalhe.';
        $this->provider->willAnswer($answer);

        $reply = $this->service()->send($this->conversation(), $this->user(), 'Quanto é o total das comissões deste mês?');

        $this->assertNull($reply->navigation);
        $this->assertStringContainsString('1.234 €', $reply->content);
        $this->assertSame($answer, $reply->content);
    }

    /**
     * O segundo travão, isolado: mesmo uma afirmação bem formada não é executada
     * quando o turno do utilizador não pede navegação nenhuma. O texto dele fica
     * exactamente como veio — preferimos não navegar a apagar a resposta.
     */
    public function test_a_claim_is_not_executed_when_the_user_did_not_ask_to_navigate(): void
    {
        $this->provider->willAnswer('A abrir o calendário…');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'e agora?');

        $this->assertNull($reply->navigation);
        $this->assertSame('A abrir o calendário…', $reply->content);
    }

    /** O turno do utilizador: o que conta como pedido de navegação e o que não conta. */
    public function test_only_a_navigation_request_from_the_user_can_close_a_claim(): void
    {
        $navigation = app(\App\Services\Mida\MidaNavigation::class);
        foreach ([
            'leva-me ao calendário, por favor',
            'abre-me o calendário agora',
            'mostra-me os processos de crédito, se fizeres favor',
            'quero ver as comissões deste ano',
            'Quero saber o total do meu recibo.',
            'podes abrir-me as comissões?',
            'gostaria de aceder ao centro de leads',
        ] as $text) {
            $this->assertTrue($navigation->navigationRequest($text), $text);
        }
        foreach ([
            'Como é que eu filtro as comissões por mês?',
            'Quanto é o total das comissões?',
            'Qual é o link das comissões?',
            'Porque é que as comissões estão a zero?',
            'e agora?',
            'e o calendário?',
            'olá',
            'obrigado',
            'quero perceber como funcionam as comissões',
        ] as $text) {
            $this->assertFalse($navigation->navigationRequest($text), $text);
        }
    }

    /**
     * 2.ª volta da revisão da #347, o achado mais sério: o travão do turno do
     * utilizador pergunta SE ele quis navegar, nunca PARA ONDE.
     *
     * Como a detecção olha para qualquer destino do catálogo, bastava a Mida
     * usar um verbo ambíguo (`carregar`, `aceder`, `navegar`) sobre OUTRO
     * substantivo para o utilizador pedir um ecrã e aterrar noutro — pior do que
     * não navegar. A correcção não é podar verbos (custava 3 das 18 detecções e
     * não fechava a classe): é exigir que o destino afirmado seja um dos que o
     * utilizador nomeou.
     */
    public function test_a_claim_about_another_screen_is_never_fulfilled(): void
    {
        foreach ([
            'abre-me as comissões' => 'A carregar os documentos do recibo para o servidor. Depois mostro-lhe as comissões.',
            'leva-me aos processos' => 'Acedo-lhe ao calendário do cliente para confirmar a data. Já a seguir vou aos processos.',
            'mostra-me as comissões' => 'Vou navegar para as apólices consigo ao telefone. As comissões ficam para depois.',
        ] as $question => $answer) {
            $this->provider->willAnswer($answer);
            $reply = $this->service()->send($this->conversation(), $this->user(), $question);

            $this->assertNull($reply->navigation, $question);
            // E não navegar nunca pode custar o texto do modelo.
            $this->assertSame($answer, $reply->content, $question);
        }
    }

    /** Pedir o mesmo ecrã continua a cumprir-se, verbo ambíguo incluído. */
    public function test_a_claim_about_the_screen_that_was_asked_for_is_fulfilled(): void
    {
        $this->provider->willAnswer('A carregar os documentos…');
        $reply = $this->service()->send($this->conversation(), $this->user(), 'mostra-me os documentos, por favor');
        $this->assertSame('/documentos', $reply->navigation['url']);

        // «recibos» e «comissões» são o mesmo ecrã: pedir um autoriza o outro.
        $this->provider->willAnswer('A abrir os recibos deste mês…');
        $reply = $this->service()->send($this->conversation(), $this->user(), 'leva-me às comissões, por favor');
        $this->assertStringStartsWith('/comissoes', $reply->navigation['url']);
    }

    /**
     * A mudança de comportamento que isto traz, escrita para quem validar no
     * browser não a apresentar como regressão: «as apólices» e «as apólices em
     * risco» são DOIS destinos do catálogo. Pedir um e a Mida afirmar o outro
     * deixa de navegar. É o lado seguro — ela propôs um ecrã diferente do
     * pedido — mas é um caso a menos que funciona.
     */
    public function test_two_distinct_catalogue_destinations_do_not_satisfy_each_other(): void
    {
        $user = $this->user('CEO');
        $user->can_access_insurance = true;

        $this->provider->willAnswer('A abrir as apólices em risco…');
        $reply = $this->service()->send($this->conversation(), $user, 'abre-me as apólices, por favor');

        $this->assertNull($reply->navigation);
        $this->assertSame('A abrir as apólices em risco…', $reply->content);
    }

    /**
     * MEDIUM A: uma navegação por turno, logo a segunda afirmação não pode ficar
     * de pé — era o «descrever versus fazer» a voltar pela porta que abrimos
     * para o fechar. Cumpre-se a que o utilizador pediu; a outra é substituída.
     */
    public function test_a_second_claim_does_not_survive_a_fulfilled_one(): void
    {
        $this->provider->willAnswer('A abrir o calendário. Vou abrir também os processos de crédito.');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'abre-me o calendário, por favor');

        $this->assertSame('/calendario', $reply->navigation['url']);
        $this->assertSame('A abrir o calendário. Só abro uma página de cada vez.', $reply->content);
    }

    /** E não pode ficar de pé a seguir a uma recusa: lia-se como auto-contradição. */
    public function test_a_second_claim_does_not_survive_a_refusal(): void
    {
        $this->provider->willAnswer('A abrir os processos de crédito. Vou abrir também o calendário.');

        $reply = $this->service()->send(
            $this->conversation(),
            $this->user('MarketingDirector'),
            'abre-me os processos, por favor'
        );

        $this->assertNull($reply->navigation);
        $this->assertSame('Não tem acesso a esta página com o seu perfil. Não abri nenhuma página.', $reply->content);
    }

    /**
     * Mas uma frase de verbo ambíguo NÃO é reescrita, mesmo depois de termos
     * agido: «A carregar os documentos para o servidor» não é uma promessa de
     * navegação, e apagá-la seria destruir texto do utilizador por engano.
     * Detectar de mais custa uma navegação a menos; reescrever de mais custa
     * texto.
     */
    public function test_an_ambiguous_verb_sentence_is_never_rewritten(): void
    {
        $answer = 'A abrir o calendário. A carregar os documentos do recibo para o servidor.';
        $this->provider->willAnswer($answer);

        $reply = $this->service()->send($this->conversation(), $this->user(), 'abre-me o calendário, por favor');

        $this->assertSame('/calendario', $reply->navigation['url']);
        $this->assertSame($answer, $reply->content);
    }

    /**
     * O bónus do MEDIUM A: o divisor de frases cortava no `…` e deixava o
     * fragmento seguinte, em minúscula, órfão a seguir à recusa —
     * «Não tem acesso a esta página com o seu perfil. já o tem no ecrã.».
     * O número sobrevivia (era o ponto), mas o português ficava partido à vista.
     */
    public function test_a_refusal_does_not_leave_broken_prose_behind(): void
    {
        $this->provider->willAnswer('Tem 7 processos pendentes. A abrir os processos de crédito… já o tem no ecrã.');

        $reply = $this->service()->send(
            $this->conversation(),
            $this->user('MarketingDirector'),
            'abre-me os processos, por favor'
        );

        $this->assertNull($reply->navigation);
        $this->assertSame('Tem 7 processos pendentes. Não tem acesso a esta página com o seu perfil.', $reply->content);
    }

    /**
     * O travão 1 sozinho, isolado do travão 2.
     *
     * Aqui o utilizador NOMEIA o ecrã (o travão do destino deixa passar) e a
     * afirmação é uma oração principal limpa (os travões 3 e 4 deixam passar) —
     * só que ele perguntou COMO se abre, não pediu que se abrisse. É o custo
     * declarado do travão 1, e é a única coisa entre a explicação e uma
     * navegação que ninguém pediu.
     */
    public function test_an_instruction_question_never_fulfils_a_claim_about_the_same_screen(): void
    {
        $this->provider->willAnswer('A abrir as comissões…');

        $reply = $this->service()->send($this->conversation(), $this->user(), 'Como abro as comissões?');

        $this->assertNull($reply->navigation);
        $this->assertSame('A abrir as comissões…', $reply->content);
    }

    /** O turno do utilizador: que destinos nomeia, e a sinonímia recibos/comissões. */
    public function test_the_user_turn_names_which_destinations_are_open_to_a_claim(): void
    {
        $navigation = app(\App\Services\Mida\MidaNavigation::class);
        foreach ([
            'abre-me as comissões' => ['commissions', 'monthly_receipts'],
            'Quero saber o total do meu recibo.' => ['monthly_receipts', 'commissions'],
            'leva-me aos processos' => ['processes'],
            'abre-me o calendário' => ['calendar'],
            'abre-me as apólices' => ['policies'],
            'abre-me as apólices em risco' => ['at_risk_policies', 'policies'],
            'gostaria de aceder ao centro de leads' => ['leads'],
            'olá, tudo bem?' => [],
        ] as $text => $expected) {
            $found = $navigation->requestedDestinations($text);
            sort($found);
            sort($expected);
            $this->assertSame($expected, $found, $text);
        }
    }

    public function test_a_claim_naming_a_destination_is_recognised_in_its_many_forms(): void
    {
        $navigation = app(\App\Services\Mida\MidaNavigation::class);
        foreach ([
            'Claro! A abrir o calendário… já o tem no ecrã.' => 'calendar',
            'Vou abrir as comissões para si.' => 'commissions',
            'Já abri os documentos.' => 'documents',
            'Estou a redirecionar para as apólices em risco.' => 'at_risk_policies',
            'Vou levá-lo às leads.' => 'leads',
            'A abrir a página dos processos de crédito…' => 'processes',
            'A abrir os recibos deste mês…' => 'monthly_receipts',
            'Não abri as leads. Vou abrir o calendário.' => 'calendar',
            'Estou já a abrir o calendário.' => 'calendar',
            'A abrir o CALENDÁRIO.' => 'calendar',
            'a abrir o calendario' => 'calendar',
            'Encontrei 3 processos. A abrir os processos de crédito…' => 'processes',
            // MEDIUM 2 da revisão #347: morfologia verbal de PT-PT que escapava.
            'Vou abrir-lhe o calendário.' => 'calendar',
            'A mostrar-lhe o calendário.' => 'calendar',
            'Vou mostrar-lhe o calendário.' => 'calendar',
            'A redirecioná-lo para o calendário.' => 'calendar',
            'A encaminhá-lo para o calendário.' => 'calendar',
            'Vou já abrir o calendário.' => 'calendar',
            'Estou a abrir já o calendário.' => 'calendar',
            'A abrir, de imediato, o calendário.' => 'calendar',
            'Abrindo o calendário.' => 'calendar',
            'Abrirei o calendário.' => 'calendar',
            'Vamos abrir o calendário.' => 'calendar',
            'Levo-o ao calendário.' => 'calendar',
            // `navegar` é o verbo que dá nome à feature e ao bloco do prompt.
            'Vou navegar para o calendário.' => 'calendar',
            'Estou a navegar para o calendário.' => 'calendar',
            'A aceder ao calendário.' => 'calendar',
            'Vou aceder ao calendário.' => 'calendar',
            'A carregar o calendário.' => 'calendar',
            // «Centro de Leads» é o nome do cartão na homepage.
            'A abrir o Centro de Leads…' => 'leads',
            'Vou abrir o centro de leads.' => 'leads',
        ] as $text => $destination) {
            $this->assertSame($destination, $navigation->claimedDestination($text), $text);
        }

        // O que continua de fora, por escrito: a Mida responde em pt-PT.
        $this->assertNull($navigation->claimedDestination('Opening the calendar now.'));
    }

    // ------------------------ o que o browser vê durante o stream vs o que fica --

    /**
     * O preâmbulo do modelo chega ao browser; a confirmação que persiste é a do
     * servidor. Se os dois nomearem sítios diferentes, o utilizador lê X durante
     * o stream e aterra em Y.
     *
     * Este caminho NUNCA tinha corrido em teste nenhum: o MidaFakeProvider não
     * implementava MidaStreamingProvider, por isso o MidaChatService caía sempre
     * no ramo de fallback e o chatStream() real era território por cobrir. Com o
     * duplo streamable, a divergência passa a ser visível — e este teste fixa o
     * contrato que a torna recuperável: os deltas são PROVISÓRIOS, quem manda é
     * o conteúdo final (o `done` do MidaController, que o widget aplica por
     * cima do que já mostrou).
     *
     * A voz segue a mesma regra desde a revisão da #347 (MEDIUM 5): o preâmbulo
     * já foi dito em voz alta quando a correção chega, mas no `done` o widget
     * compara `data.content` com o texto acumulado e, se diferirem, cala a fila
     * e fala o que o servidor decidiu — a recusa nunca fica só escrita. Fixado
     * em tests/js/midaWidgetNavigationWiring.test.mjs.
     */
    public function test_a_model_preamble_streams_before_the_server_built_confirmation(): void
    {
        $this->provider->willCallToolAfterSaying(
            'Vou abrir o dashboard comercial.',
            'navigate_platform',
            ['destination' => 'calendar']
        );

        $events = [];
        $reply = $this->service()->stream($this->conversation(), $this->user(), 'leva-me lá', function ($event, $data) use (&$events) {
            $events[] = [$event, $data];
        });

        $this->assertSame(1, $this->provider->streamedTurns, 'O turno tem de passar mesmo por chatStream(), não pelo fallback.');

        $deltas = array_column(array_values(array_filter($events, fn ($e) => $e[0] === 'delta')), 1);
        $this->assertSame([
            ['text' => 'Vou abrir o dashboard comercial.'],
            ['text' => 'A abrir o calendário…'],
        ], $deltas);

        // A divergência, escrita: o que o browser acumulou durante o stream não é
        // o que fica na conversa, e nomeia um sítio que não é o destino.
        $streamed = implode('', array_column($deltas, 'text'));
        $this->assertStringContainsString('dashboard comercial', $streamed);
        $this->assertSame('A abrir o calendário…', $reply->content);
        $this->assertStringNotContainsString('dashboard comercial', $reply->content);
        $this->assertSame('/calendario', $reply->navigation['url']);
    }

    // ------------------------------------- a guarda transitória de navegação --

    /**
     * `MidaMessage::$navigation` é uma propriedade PHP normal, não um atributo:
     * não há coluna `navigation` e a ação não pode ser reproduzida a partir do
     * histórico. Retirar a declaração deixava a suite verde e partia duas coisas
     * de uma vez — o Eloquent passava a tratá-la como atributo, a ação entrava no
     * toArray() (e portanto no JSON da mensagem) e o primeiro save() seguinte
     * rebentava com «no such column: navigation». As duas asserções abaixo são o
     * que faltava para essa mutação morrer.
     */
    public function test_the_navigation_action_never_becomes_a_persisted_attribute(): void
    {
        $this->provider->willCallTool('navigate_platform', ['destination' => 'documents']);
        $reply = $this->service()->send($this->conversation(), $this->user(), 'Podes levar-me até aos documentos?');

        $this->assertSame('/documentos', $reply->navigation['url']);
        $this->assertArrayNotHasKey('navigation', $reply->toArray());
        $reply->save();   // uma coluna inventada faria isto rebentar
        $this->assertNull($reply->fresh()->navigation);
    }

    // --------------------------------------- audiência do Centro de Leads (M1) --

    /**
     * A rota /leads só exige email confirmado, mas em 17/09/2026 o produto
     * decidiu que crédito, marketing e academia não veem o cartão «Centro de
     * Leads». A Mida abria /leads justamente para esses perfis: não é fuga de
     * dados (o LeadController filtra por estrutura), é a assistente a oferecer um
     * ecrã que a plataforma acabou de esconder.
     */
    public function test_leads_navigation_matches_the_audience_of_the_lead_centre_card(): void
    {
        $registry = app(MidaToolRegistry::class);
        foreach (\App\Services\Mida\MidaNavigation::LEAD_CENTRE_ROLES as $role) {
            $user = $this->user($role);
            $user->email_verified_at = now();
            $result = $registry->execute('navigate_platform', ['destination' => 'leads'], $user);
            $this->assertTrue($result['ok'], $role);
            $this->assertSame('/leads', $result['navigation']['url'], $role);
        }

        foreach (['CreditManager', 'MarketingDirector', 'Trainee'] as $role) {
            $user = $this->user($role);
            $user->email_verified_at = now();
            $result = $registry->execute('navigate_platform', ['destination' => 'leads'], $user);
            $this->assertFalse($result['ok'], $role);
            $this->assertArrayNotHasKey('navigation', $result);
            // A rota /leads só exige email confirmado: dizer «não tem acesso»
            // seria falso (o URL colado à mão funciona). A recusa fala do ecrã.
            $this->assertSame('Esse ecrã não faz parte do seu perfil.', json_decode($result['content'], true)['error'], $role);
        }
    }

    /**
     * LF-100154 — o `verified` da rota passou a valer (User implementa
     * MustVerifyEmail): sem email confirmado a rota manda para /verificar-email
     * e a Mida recusa, dizendo porquê; confirmado, abre.
     */
    public function test_leads_navigation_follows_the_verified_middleware(): void
    {
        // A verificação só é exigida com o tipo `email_verification` ligado
        // nas Definições de Email (User::hasVerifiedEmail); esta base sqlite
        // mínima não tem essas tabelas, por isso cria-se só o necessário.
        Schema::create('email_notification_types', function (Blueprint $table) {
            $table->id();
            $table->string('key');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('email_notification_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('email_notification_type_id');
            $table->boolean('is_enabled')->default(true);
            $table->boolean('mail_enabled')->nullable();
        });
        $typeId = DB::table('email_notification_types')->insertGetId(['key' => 'email_verification', 'is_active' => true]);
        DB::table('email_notification_settings')->insert(['email_notification_type_id' => $typeId, 'is_enabled' => true, 'mail_enabled' => true]);

        $user = $this->user('Consultant');
        $user->email_verified_at = null;
        $result = app(MidaToolRegistry::class)->execute('navigate_platform', ['destination' => 'leads'], $user);

        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('navigation', $result);
        $this->assertStringContainsString('Confirme primeiro o seu endereço de email', json_decode($result['content'], true)['error']);

        $user->email_verified_at = now();
        $result = app(MidaToolRegistry::class)->execute('navigate_platform', ['destination' => 'leads'], $user);

        $this->assertTrue($result['ok']);
        $this->assertSame('/leads', $result['navigation']['url']);
    }

    // ------------------------------------------- o mês tem de ser um inteiro --

    /**
     * A regra `integer` do Laravel aceita ' 9 ' — o FILTER_VALIDATE_INT tolera
     * espaços — e a string ia crua para o query string: /comissoes?month=%209%20.
     */
    public function test_a_month_with_surrounding_whitespace_becomes_a_real_integer(): void
    {
        $result = app(MidaToolRegistry::class)->execute(
            'navigate_platform',
            ['destination' => 'commissions', 'month' => ' 9 ', 'year' => ' 2026 '],
            $this->user()
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('/comissoes?month=9&year=2026', $result['navigation']['url']);
        $this->assertSame('as comissões (09/2026)', $result['navigation']['label']);
    }
}
