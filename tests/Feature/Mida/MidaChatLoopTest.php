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

    protected function setUp(): void
    {
        parent::setUp();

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
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        $this->provider = new MidaFakeProvider();
        $this->app->instance(MidaProvider::class, $this->provider);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection(config('database.default'));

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
        $this->service()->send($this->conversation(), $this->user('CEO'), 'olá');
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

    public function test_the_turn_is_persisted_for_audit(): void
    {
        $conversation = $this->conversation();
        $this->provider->willCallTool('get_current_user')->willAnswer('Resposta final.');

        $this->service()->send($conversation, $this->user(), 'quem sou eu?');

        $roles = $conversation->messages()->orderBy('id')->pluck('role')->all();
        $this->assertSame(['user', 'assistant'], $roles);
        $this->assertSame('quem sou eu?', $conversation->fresh()->title, 'The default title must be replaced.');
    }
}
