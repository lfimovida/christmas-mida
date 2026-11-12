<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Support\MidaEventMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    public function test_with_the_flag_off_the_routes_404_and_nothing_changes(): void
    {
        $event = $this->eventAccount();

        $this->actingAs($event)->get('/mida/evento')->assertNotFound();
        $this->actingAs($event)->getJson('/mida/evento/ligacao')->assertNotFound();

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
                ->has('healthUrl'));

        $this->actingAs($event)->getJson('/mida/evento/ligacao')->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_a_fallback_url_that_is_not_http_is_never_offered(): void
    {
        $this->on();
        foreach (['javascript:alert(1)', 'ftp://x.test/v.mp4', '   ', '//x.test/v.mp4'] as $bad) {
            config(['services.mida.event_fallback_video_url' => $bad]);
            $this->assertSame('', MidaEventMode::fallbackVideoUrl(), $bad);
        }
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
        $this->assertStringContainsString('Eu sou', $prompt);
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

        app(MidaChatService::class)->send($conversation, $event, 'Olá', ['shown_message_id' => null, 'voice' => true,
            'page' => ['path' => '/leads', 'record' => null]]);

        $system = implode("\n", array_map(fn ($m) => (string) $m['content'], $provider->messagesWithRole('system')));
        $this->assertStringNotContainsString('está a ver', $system);
        $this->assertSame(1, $provider->turns());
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

        $this->actingAs($this->eventAccount())->getJson('/web-api/mida/digest')->assertOk()->assertExactJson(['items' => []]);
    }
}
