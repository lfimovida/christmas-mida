<?php

namespace Tests\Feature\Mida;

use App\Http\Middleware\RestrictMidaEventAccount;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\MidaDigest\MidaDigestService;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Support\MidaEventMode;
use App\Support\MidaHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-1737 — a Mida no jantar de Natal da L&F (27/11): o «modo evento».
 *
 * Atrás de MIDA_EVENT_MODE_ENABLED (desligado por omissão) e só para as contas
 * de MIDA_EVENT_ACCOUNTS. A conta do evento fala em voz alta a uma sala cheia,
 * por isso a Mida não tem NENHUMA ferramenta da plataforma, seja qual for o
 * papel da conta: só greet_guest, que não escreve nada e só mostra o nome no
 * palco. Sem memórias.
 */
class MidaEventModeTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_EMAIL = 'evento-natal@synthetic.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['CEO', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config([
            'services.mida.enabled' => true,
            'services.mida.event_mode_enabled' => false,
            'services.mida.event_accounts' => self::EVENT_EMAIL,
            'services.mida.event_fallback_video_url' => '',
        ]);
    }

    private function user(string $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** A conta do evento é CEO de propósito: o papel com MAIS ferramentas. */
    private function eventAccount(): User
    {
        return $this->user('CEO', self::EVENT_EMAIL);
    }

    /** A conta do evento como deve ser criada: o papel mais baixo (Consultant, sem estrutura). */
    private function minimalEventAccount(): User
    {
        return $this->user('Consultant', self::EVENT_EMAIL);
    }

    private function on(): void
    {
        config(['services.mida.event_mode_enabled' => true]);
    }

    /** @return string[] */
    private function toolNames(User $user): array
    {
        return array_map(fn ($def) => $def['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($user));
    }

    private function prompt(User $user): string
    {
        return MidaSystemPrompt::build($user, app(MidaToolRegistry::class)->availableWriteTools($user));
    }

    // ------------------------------------------------------------ flag off --

    public function test_with_the_flag_off_the_routes_are_gone_and_nothing_changes(): void
    {
        $event = $this->eventAccount();
        $other = $this->user('CEO', 'nao-listado@synthetic.test');

        // Fora da lista: a página não existe.
        $this->actingAs($other)->get('/mida/evento')->assertNotFound();
        $this->actingAs($other)->getJson('/mida/evento/ligacao')->assertNotFound();
        // Na lista: a conta só pode sair (RestrictMidaEventAccount).
        $this->actingAs($event)->getJson('/mida/evento/ligacao')->assertForbidden();

        $this->assertFalse(MidaEventMode::forUser($event));
        $this->assertStringNotContainsString(MidaEventMode::PROMPT_MARKER, $this->prompt($event));
        $names = $this->toolNames($event);
        $this->assertNotContains('greet_guest', $names);
        $this->assertContains('list_processes', $names);
        $this->assertContains('remember', $names);
    }

    // ---------------------------------------------------- other accounts --

    public function test_an_account_off_the_list_gets_404_and_keeps_its_normal_mida(): void
    {
        $this->on();
        $ceo = $this->user('CEO', 'outro-ceo@synthetic.test');

        $this->actingAs($ceo)->get('/mida/evento')->assertNotFound();
        $this->actingAs($ceo)->getJson('/mida/evento/ligacao')->assertNotFound();

        $this->assertFalse(MidaEventMode::forUser($ceo));
        $names = $this->toolNames($ceo);
        $this->assertNotContains('greet_guest', $names);
        $this->assertContains('list_processes', $names);
        $this->assertContains('remember', $names);
        $this->assertStringNotContainsString(MidaEventMode::PROMPT_MARKER, $this->prompt($ceo));
    }

    public function test_the_list_matches_emails_case_insensitively_and_ignores_blanks(): void
    {
        $this->on();
        config(['services.mida.event_accounts' => ' , EVENTO-NATAL@Synthetic.test ,,']);

        $this->assertTrue(MidaEventMode::forUser($this->eventAccount()));
        $this->assertFalse(MidaEventMode::forUser(null));

        config(['services.mida.event_accounts' => '']);
        $this->assertFalse(MidaEventMode::forUser(User::where('email', self::EVENT_EMAIL)->first()));
    }

    public function test_without_mida_access_the_event_account_also_gets_404(): void
    {
        $this->on();
        config(['services.mida.enabled' => false]);

        $this->actingAs($this->eventAccount())->get('/mida/evento')->assertNotFound();
    }

    // ------------------------------------------------------ event account --

    public function test_the_event_account_gets_the_page_with_its_props(): void
    {
        $this->on();
        config(['services.mida.event_fallback_video_url' => 'https://videos.example.test/mida-ensaio.mp4']);

        $event = $this->eventAccount();
        $this->actingAs($event)->get('/mida/evento')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Mida/Evento')
                ->where('fallbackVideoUrl', 'https://videos.example.test/mida-ensaio.mp4')
                ->where('suppressMidaMount', true)
                ->where('suppressCookieBanner', true)
                ->has('healthUrl'));

        $this->actingAs($event)->getJson('/mida/evento/ligacao')->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_reload_mid_game_brings_the_stage_back_and_only_for_its_own_conversation(): void
    {
        // André 27/11, «if we refresh we lose the team».
        $this->on();
        \App\Support\MidaEventGames::flush();
        config(['services.mida.event_games' => '']);
        $event = $this->eventAccount();
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        \App\Support\MidaEventGames::addPoints($conversation->id, 'Vendam-me isto!', [['name' => 'Equipa 2', 'points' => 3]]);
        $end = (int) floor(microtime(true) * 1000) + 120_000;
        $teams = 'Equipa 1: Ana e Rui. Equipa 2: Eva e Luís. Equipa 3: Zé e Inês.';

        $this->actingAs($event)->postJson('/mida/evento/palco', [
            'conversation_id' => $conversation->id, 'game' => 'vendam-me-isto', 'timer_end' => $end,
            'guests' => [['name' => 'Ana', 'area' => 'Crédito'], ['name' => ''], 'x'], 'teams' => $teams,
        ])->assertOk();

        // The reload: the page gets the same conversation, game, countdown, names, teams and board.
        $this->actingAs($event)->get('/mida/evento')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Mida/Evento')
                ->has('stageUrl')
                ->where('savedStage.conversation_id', $conversation->id)
                ->where('savedStage.game', 'vendam-me-isto')
                ->where('savedStage.timer_end', $end)
                ->where('savedStage.guests', [['name' => 'Ana', 'area' => 'Crédito']])
                ->where('savedStage.teams', $teams)
                ->where('savedStage.board.scores.0.name', 'Equipa 2')
                ->where('savedStage.board.scores.0.points', 3));

        // Someone else's conversation, an unknown game and a far-future countdown are never kept.
        $other = MidaConversation::create(['user_id' => $this->user('CEO', 'outro@synthetic.test')->id, 'title' => 'x']);
        $saved = $this->actingAs($event)->postJson('/mida/evento/palco', ['conversation_id' => $other->id, 'game' => 'hack', 'timer_end' => PHP_INT_MAX])
            ->assertOk()->json('stage');
        $this->assertSame([null, null, null], [$saved['conversation_id'], $saved['game'], $saved['timer_end']]);
        $this->actingAs($event)->get('/mida/evento')->assertInertia(fn ($page) => $page->where('savedStage', null));

        // «Recomeçar do zero»: a saved stage is forgotten.
        $this->actingAs($event)->postJson('/mida/evento/palco', ['conversation_id' => $conversation->id])->assertOk();
        $this->actingAs($event)->get('/mida/evento')->assertInertia(fn ($page) => $page->where('savedStage.conversation_id', $conversation->id));
        $this->actingAs($event)->postJson('/mida/evento/palco', ['reset' => true])->assertOk()->assertJson(['stage' => null]);
        $this->actingAs($event)->get('/mida/evento')->assertInertia(fn ($page) => $page->where('savedStage', null)->has('stageBuild'));
    }

    public function test_a_new_build_starts_with_a_clean_stage(): void
    {
        // t34: tests on the prod account before an update never carry into the dinner.
        $this->on();
        $event = $this->eventAccount();
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        \App\Support\MidaEventStage::save($event, ['conversation_id' => $conversation->id]);
        $this->assertNotNull(\App\Support\MidaEventStage::restore($event));
        $manifest = public_path('build/manifest.json');
        $before = file_get_contents($manifest);
        try {
            file_put_contents($manifest, $before.' ');
            $this->assertNull(\App\Support\MidaEventStage::restore($event));
        } finally {
            file_put_contents($manifest, $before);
        }
        $this->assertNotNull(\App\Support\MidaEventStage::restore($event));
    }

    public function test_the_stage_route_is_404_for_other_accounts(): void
    {
        $this->on();
        $ceo = $this->user('CEO', 'outro-ceo@synthetic.test');
        $this->actingAs($ceo)->postJson('/mida/evento/palco', ['conversation_id' => 1])->assertNotFound();
    }

    public function test_a_fallback_url_that_is_not_http_is_never_offered(): void
    {
        $this->on();
        foreach (['javascript:alert(1)', 'ftp://x.test/v.mp4', '   ', '//x.test/v.mp4'] as $bad) {
            config(['services.mida.event_fallback_video_url' => $bad]);
            $this->assertSame('', MidaEventMode::fallbackVideoUrl(), $bad);
        }
    }

    public function test_the_returned_assistant_message_can_still_be_saved_after_a_turn(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $this->actingAs($event);
        $provider = (new MidaFakeProvider)
            ->willCallTool('greet_guest', ['name' => 'Ana', 'area' => 'Crédito'])
            ->willAnswer('Muito prazer, Ana!');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        $assistant = app(MidaChatService::class)->send($conversation, $event, 'Eu sou a Ana', ['shown_message_id' => null, 'voice' => true]);

        // `guests` é só da resposta: não pode virar atributo (1054 Unknown column).
        $this->assertArrayNotHasKey('guests', $assistant->getAttributes());
        $assistant->tokens_used = 1;
        $this->assertTrue($assistant->save());
    }

    public function test_the_event_account_has_exactly_greet_guest_and_no_memory(): void
    {
        $this->on();
        $event = $this->eventAccount();

        $this->assertTrue(MidaEventMode::forUser($event));
        $this->assertSame(['greet_guest'], $this->toolNames($event));
        $this->assertSame([], app(MidaToolRegistry::class)->availableWriteTools($event));

        $prompt = $this->prompt($event);
        $this->assertStringContainsString(MidaEventMode::PROMPT_MARKER, $prompt);
        $this->assertStringContainsString('«Mida, eu sou… e trabalho em…»', $prompt);
        $this->assertStringNotContainsString('MEMÓRIA DE LONGO PRAZO', $prompt);
        $this->assertStringNotContainsString('list_processes', $prompt);
        $this->assertStringNotContainsString('search_product_docs', $prompt);
    }

    public function test_the_origin_story_stays_available_in_event_mode(): void
    {
        $this->on();
        config(['services.mida.origin_story' => true]);

        $this->assertStringContainsString('A SUA ORIGEM', $this->prompt($this->eventAccount()));
    }

    public function test_a_platform_tool_the_model_names_anyway_is_refused(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $registry = app(MidaToolRegistry::class);

        foreach (['list_processes', 'list_leads', 'get_commission_summary', 'list_policies', 'remember', 'navigate_platform', 'get_current_user'] as $tool) {
            $this->assertFalse($registry->mayUseTool($tool, $event), $tool);
            $result = $registry->execute($tool, [], $event);
            $this->assertFalse($result['ok'], $tool);
        }
    }

    public function test_greet_guest_is_offered_to_nobody_else(): void
    {
        $this->on();
        $ceo = $this->user('CEO', 'outro@synthetic.test');

        $this->assertFalse(app(MidaToolRegistry::class)->mayUseTool('greet_guest', $ceo));
        $this->assertFalse(app(MidaToolRegistry::class)->execute('greet_guest', ['name' => 'Ana', 'area' => 'Crédito'], $ceo)['ok']);
    }

    public function test_greet_guest_writes_nothing(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $result = app(MidaToolRegistry::class)->execute('greet_guest', ['name' => '  Ana  ', 'area' => 'Crédito'], $event);

        $this->assertTrue($result['ok']);
        $this->assertSame(['name' => 'Ana', 'area' => 'Crédito'], $result['guest']);
        $this->assertSame([], $writes);
    }

    public function test_greet_guest_refuses_an_empty_or_oversized_name(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $registry = app(MidaToolRegistry::class);

        $this->assertFalse($registry->execute('greet_guest', ['name' => '   '], $event)['ok']);
        $this->assertFalse($registry->execute('greet_guest', ['name' => str_repeat('a', 61)], $event)['ok']);
        $ok = $registry->execute('greet_guest', ['name' => 'Rui', 'area' => str_repeat('b', 200)], $event);
        $this->assertTrue($ok['ok']);
        $this->assertSame(80, mb_strlen($ok['guest']['area']));
    }

    public function test_a_turn_offers_only_greet_guest_and_returns_the_chip(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $this->actingAs($event);
        $provider = (new MidaFakeProvider)
            ->willCallTool('greet_guest', ['name' => 'Ana', 'area' => 'Crédito'])
            ->willAnswer('Muito prazer, Ana!');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);
        $memories = DB::table('mida_memories')->count();

        $assistant = app(MidaChatService::class)->send($conversation, $event, 'Eu sou a Ana e trabalho no Crédito', ['shown_message_id' => null, 'voice' => true]);

        $this->assertSame(['greet_guest'], $provider->offeredTools(0));
        $this->assertStringContainsString(MidaEventMode::PROMPT_MARKER, $provider->systemPrompt(0));
        $this->assertSame([['name' => 'Ana', 'area' => 'Crédito']], $assistant->guests);
        $this->assertSame('Muito prazer, Ana!', $assistant->content);
        $this->assertSame($memories, DB::table('mida_memories')->count());
    }

    public function test_a_page_claim_from_the_browser_never_reaches_the_event_prompt(): void
    {
        $this->on();
        config(['services.mida.platform_actions_enabled' => true]);
        $event = $this->eventAccount();
        $this->actingAs($event);
        $provider = (new MidaFakeProvider)->willAnswer('Olá!');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        // Um registo que esta conta PODE ler (a lead é dela): sem a guarda do
        // modo evento, MidaPageContext resolvia-o e a referência ia ao modelo.
        $lead = Lead::create(['name' => 'Cliente Sintético', 'phone' => '910000000', 'source' => 'pessoal',
            'interest' => 'seguro', 'status' => 'novo', 'owner_id' => $event->id, 'assigned_consultant_id' => $event->id]);
        $this->assertNotNull(app(\App\Services\Mida\MidaPageContext::class)->resolve($event, ['path' => '/leads/'.$lead->id, 'record' => ['type' => 'lead', 'id' => $lead->id]])['record'] ?? null,
            'premissa: fora do modo evento esta conta veria o registo da página');

        app(MidaChatService::class)->send($conversation, $event, 'Olá', ['shown_message_id' => null, 'voice' => true,
            'page' => ['path' => '/leads/'.$lead->id, 'record' => ['type' => 'lead', 'id' => $lead->id]]]);

        $system = implode("\n", array_map(fn ($m) => (string) $m['content'], $provider->messagesWithRole('system')));
        $this->assertStringNotContainsString('CONTEXTO DA PÁGINA', $system);
        $this->assertStringNotContainsString($lead->reference(), $system);
        $this->assertStringNotContainsString('(id '.$lead->id.')', $system);
        // A reply with no points never calls the games referee (MidaEventGames::mayScore).
        $this->assertSame(1, $provider->turns());
    }

    public function test_a_tool_the_registry_lets_through_is_still_never_offered_in_event_mode(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $this->actingAs($event);
        // Um registo que deixa passar uma ferramenta da plataforma (um engano
        // futuro em userMayUse): o filtro do MidaChatService tira-a na mesma.
        $leaky = new class(app(\App\Services\Mida\MidaKnowledgeService::class), app(\App\Services\Mida\MidaDreSearchService::class), app(\App\Services\Mida\MidaExternalSearchService::class), app(\App\Services\Mida\MidaMemoryService::class), app(\App\Services\Mida\MidaErrorReporter::class)) extends MidaToolRegistry
        {
            public function definitionsForUser(User $user): array
            {
                return [...parent::definitionsForUser($user), ['type' => 'function', 'function' => [
                    'name' => 'list_processes', 'description' => 'x', 'parameters' => ['type' => 'object', 'properties' => new \stdClass],
                ]]];
            }
        };
        $this->app->instance(MidaToolRegistry::class, $leaky);
        $provider = (new MidaFakeProvider)->willAnswer('Olá!');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        app(MidaChatService::class)->send($conversation, $event, 'Olá', ['shown_message_id' => null, 'voice' => true]);

        $this->assertSame(['greet_guest'], $provider->offeredTools(0));
    }

    public function test_the_stream_sends_a_guest_event(): void
    {
        $this->on();
        $event = $this->eventAccount();
        $provider = (new MidaFakeProvider)
            ->willCallTool('greet_guest', ['name' => 'Rui', 'area' => 'Seguros'])
            ->willAnswer('Olá, Rui!');
        $this->app->instance(MidaProvider::class, $provider);
        $conversation = MidaConversation::create(['user_id' => $event->id, 'title' => 'Nova conversa']);

        $body = $this->actingAs($event)->post("/web-api/mida/conversations/{$conversation->id}/messages/stream", ['message' => 'Eu sou o Rui'])
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("event: guest\ndata: {\"name\":\"Rui\",\"area\":\"Seguros\"}", $body);
        $this->assertStringContainsString('"guests":[{"name":"Rui","area":"Seguros"}]', $body);
    }

    public function test_the_daily_digest_is_empty_for_the_event_account(): void
    {
        $this->on();
        $event = $this->eventAccount();
        // Um resumo que NÃO está vazio para esta conta: só a guarda do
        // MidaDigestController o pode esvaziar.
        $this->app->instance(MidaDigestService::class, new class extends MidaDigestService
        {
            public function forUser(User $user): array
            {
                return [['key' => 'leads', 'text' => '3 leads sem contacto', 'url' => '/leads', 'severity' => 'warning']];
            }
        });
        $this->assertNotSame([], app(MidaDigestService::class)->forUser($event), 'premissa');

        // A rota está fora das rotas do evento (403); a guarda do controlador
        // vê-se com o middleware de fora.
        $this->actingAs($event)->getJson('/web-api/mida/digest')->assertForbidden();
        $this->withoutMiddleware(RestrictMidaEventAccount::class)
            ->actingAs($event)->getJson('/web-api/mida/digest')->assertOk()->assertExactJson(['items' => []]);
    }

    // --------------------------------------- the account itself (HIGH a/b/c) --

    public function test_a_minimal_role_event_account_sees_mida_with_voice_and_avatar(): void
    {
        $this->on();
        config(['services.mida.speech.key' => 'chave-de-teste', 'services.mida.voice_roles' => 'none', 'services.mida.avatar_roles' => 'none']);
        $event = $this->minimalEventAccount();

        $this->actingAs($event)->get('/mida/evento')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Mida/Evento')
                ->where('eventVoice', true)
                ->where('eventAvatar', true)
                ->where('midaEnabled', true));
        $this->assertSame(['greet_guest'], $this->toolNames($event));

        // Fora da lista, o mesmo papel continua sem Mida (lista por omissão).
        $consultant = $this->user('Consultant', 'consultor@synthetic.test');
        $this->assertFalse(\App\Support\MidaAccess::forUser($consultant));
        $this->assertFalse(\App\Support\MidaAccess::voiceForUser($consultant));
    }

    public function test_the_event_account_reaches_the_routes_the_event_page_needs(): void
    {
        $this->on();
        $event = $this->minimalEventAccount();

        $this->actingAs($event)->get('/mida/evento')->assertOk();
        $this->actingAs($event)->getJson('/mida/evento/ligacao')->assertOk();
        $this->actingAs($event)->getJson('/sessao/utilizador')->assertOk();
        $this->actingAs($event)->postJson('/web-api/mida/conversations')->assertSuccessful();
        $id = MidaConversation::where('user_id', $event->id)->value('id');
        $this->assertNotNull($id);
        $this->app->instance(MidaProvider::class, (new MidaFakeProvider)->willAnswer('Olá!'));
        $this->actingAs($event)->postJson("/web-api/mida/conversations/{$id}/messages", ['message' => 'Olá'])->assertOk();
    }

    public function test_the_event_account_is_sent_back_from_any_other_page_and_refused_elsewhere(): void
    {
        $this->on();
        $event = $this->minimalEventAccount();

        $this->actingAs($event)->get(route('leads.index'))->assertRedirect(route('mida.event.show'));
        $this->actingAs($event)->get('/')->assertRedirect(route('mida.event.show'));
        $this->actingAs($event)->getJson(route('leads.index'))->assertForbidden();
        $this->actingAs($event)->getJson('/web-api/mida/conversations')->assertForbidden();
        $this->actingAs($event)->post('/admin/mida/historia', ['text' => 'intruso'])->assertForbidden();
        $this->actingAs($event)->getJson('/api/news')->assertForbidden();
        $this->assertAuthenticatedAs($event);
    }

    public function test_a_ceo_event_account_cannot_touch_the_mida_history(): void
    {
        $this->on();
        Storage::fake('local');
        // Com o papel CEO, o role:CEO|SuperAdmin deixaria passar: a recusa é do confinamento.
        $event = $this->eventAccount();

        $this->actingAs($event)->get(route('admin.mida.history.edit'))->assertRedirect(route('mida.event.show'));
        $this->actingAs($event)->post(route('admin.mida.history.update'), ['text' => 'reescrito'])->assertForbidden();
        $this->actingAs($event)->post(route('admin.mida.history.update'), ['text' => 'x', 'photo' => \Illuminate\Http\UploadedFile::fake()->image('a.jpg')])->assertForbidden();
        $this->assertSame('', MidaHistory::text());
        $this->assertFalse(MidaHistory::hasPhoto());
    }

    public function test_with_the_flag_off_a_listed_account_can_only_log_out(): void
    {
        $event = $this->minimalEventAccount();
        $this->assertTrue(MidaEventMode::isListedAccount($event));
        $this->assertFalse(MidaEventMode::forUser($event));

        $this->actingAs($event)->get('/mida/evento')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($event)->get(route('leads.index'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($event)->getJson('/web-api/mida/digest')->assertForbidden();
        $this->actingAs($event)->post('/admin/mida/historia', ['text' => 'intruso'])->assertForbidden();
        $this->actingAs($event)->postJson('/web-api/mida/conversations')->assertForbidden();
        $this->assertSame(0, MidaConversation::where('user_id', $event->id)->count());

        $this->actingAs($event)->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_a_normal_ceo_is_never_touched_by_the_confinement(): void
    {
        foreach ([true, false] as $flag) {
            config(['services.mida.event_mode_enabled' => $flag]);
            $ceo = $this->user('CEO', "ceo-{$flag}@synthetic.test");

            $this->assertFalse(MidaEventMode::isListedAccount($ceo));
            $response = $this->actingAs($ceo)->get(route('leads.index'));
            $this->assertNotSame(route('mida.event.show'), $response->headers->get('Location'));
            $this->assertNotSame(route('login'), $response->headers->get('Location'));
            $this->assertNotContains($response->status(), [403], "flag={$flag}");
            $this->actingAs($ceo)->getJson('/web-api/mida/digest')->assertOk();
            $this->assertAuthenticatedAs($ceo);
        }
    }

    // ------------------------------------------------------------ LOW 5 --

    public function test_the_mida_history_stays_out_of_meeting_turns(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaHistory::TEXT_KEY], ['value' => 'No jantar de Natal conheci a equipa no Pinhão.', 'type' => 'string']);
        $ceo = $this->user('CEO', 'organizador@synthetic.test');
        $this->actingAs($ceo);

        foreach ([false => true, true => false] as $meeting => $expected) {
            $provider = (new MidaFakeProvider)->willAnswer('OK');
            $this->app->instance(MidaProvider::class, $provider);
            $conversation = MidaConversation::create(['user_id' => $ceo->id, 'title' => 'Nova conversa']);

            app(MidaChatService::class)->send($conversation, $ceo, 'Olá', ['shown_message_id' => null, 'voice' => true, 'meeting' => (bool) $meeting]);

            $this->assertSame($expected, str_contains($provider->systemPrompt(0), MidaHistory::PROMPT_MARKER), 'meeting='.var_export((bool) $meeting, true));
        }
    }
}
