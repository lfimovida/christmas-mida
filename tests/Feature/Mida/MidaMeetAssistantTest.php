<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaToolRegistry;
use App\Services\MidaMeet\MeetingAssistant;
use App\Services\MidaMeet\MeetingAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-100582 (André 30/10): na reunião pedem à Mida para FAZER coisas na
 * plataforma. O worker chama POST /api/mida-meet/{uuid}/assistant, assinado
 * como /authority; a plataforma corre o turno do chat como o ORGANIZADOR e uma
 * escrita só acontece depois de um «sim» dito na reunião a seguir à pergunta.
 */
final class MidaMeetAssistantTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const KEY = 'worker-secret-for-assistant-tests';

    private const NOTE = 'SYNTHETIC_MEETING_NOTE';

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.enabled' => true,
            'services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => self::KEY,
            // The write tests below describe MIDA_MEET_VOICE_WRITES on; the read-only default has its own tests.
            'services.mida_meet.voice_writes' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        Storage::fake('local');
        $this->ceo = $this->staff('CEO', 'meeting-organizer@synthetic.test');
    }

    private function meeting(?User $organizer = null, array $extra = []): MidaMeeting
    {
        $organizer ??= $this->ceo;
        $meeting = new MidaMeeting(array_merge([
            'uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(),
            'title' => 'Reunião de equipa', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/123', 'variant' => 'web_4_core',
            'requested_by' => $organizer->id, 'status' => MidaMeeting::STATUS_LIVE, 'bot_id' => 'bot-1',
            'muted' => false, 'suggestions_enabled' => true,
            'callback_token_hash' => hash('sha256', 'callback'),
        ], $extra));
        MeetingAuthority::record($meeting, $organizer);
        $meeting->save();

        return $meeting->refresh();
    }

    /** @return array{0: TestResponse, 1: string} */
    private function say(MidaMeeting $meeting, string $text, array $body = [], ?string $token = 'callback', ?string $key = self::KEY): array
    {
        $body = array_merge(['uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'bot_id' => 'bot-1',
            'nonce' => 'nonce-'.Str::random(24), 'text' => $text, 'speaker' => 'Ana',
            'heard_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')], $body);
        $raw = json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if ($key !== null) {
            $server['HTTP_X_MIDA_MEET_SIGNATURE'] = hash_hmac('sha256', $raw, $key);
        }

        return [$this->call('POST', "/api/mida-meet/{$meeting->uuid}/assistant", [], [], [], $server, $raw), $body['nonce']];
    }

    private function assertSigned(TestResponse $response, string $nonce): void
    {
        $this->assertSame(hash_hmac('sha256', $nonce.'.'.$response->getContent(), self::KEY), $response->headers->get('X-Mida-Meet-Signature'));
    }

    /** A provider that previews a note on the process, then writes it when asked again. */
    private function noteProvider(int $processId): MidaFakeProvider
    {
        $provider = (new MidaFakeProvider)
            ->willCallTool('add_process_note', ['process_id' => $processId, 'note' => self::NOTE, 'dry_run' => true])
            ->willAnswer('Preparei a nota.')
            ->willCallTool('add_process_note', ['process_id' => $processId, 'note' => self::NOTE, 'dry_run' => false], 'call_2')
            ->willAnswer('Nota adicionada ao processo.');
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    private function notes(int $processId): int
    {
        return DB::table('process_notes')->where('proposal_id', $processId)->where('note', self::NOTE)->count();
    }

    // ── autenticação ───────────────────────────────────────────────────────

    public function test_the_endpoint_is_authenticated_like_authority(): void
    {
        $provider = (new MidaFakeProvider)->alwaysAnswers('NUNCA');
        $this->app->instance(MidaProvider::class, $provider);
        $meeting = $this->meeting();

        $this->say($meeting, 'olá', [], null)[0]->assertStatus(401);
        $this->say($meeting, 'olá', [], 'wrong-token')[0]->assertStatus(401);
        $this->say($meeting, 'olá', [], 'callback', null)[0]->assertStatus(401);
        $this->say($meeting, 'olá', [], 'callback', 'another-worker-key-entirely')[0]->assertStatus(401);
        $this->say($meeting, 'olá', ['nonce' => 'short'])[0]->assertStatus(422);

        foreach ([
            [['generation' => (string) Str::uuid()], 'generation_mismatch'],
            [['bot_id' => 'bot-2'], 'bot_mismatch'],
        ] as [$body, $reason]) {
            [$response, $nonce] = $this->say($meeting, 'olá', $body);
            $response->assertStatus(423)->assertJson(['handled' => false, 'reason' => $reason]);
            $this->assertSigned($response, $nonce);
        }

        $joining = $this->meeting(null, ['status' => MidaMeeting::STATUS_JOINING]);
        [$response, $nonce] = $this->say($joining, 'olá');
        $response->assertStatus(423)->assertJson(['reason' => 'meeting_not_live']);
        $this->assertSigned($response, $nonce);

        $revoked = $this->meeting();
        MeetingAuthority::revoke($revoked);
        $this->say($revoked, 'olá')[0]->assertStatus(423)->assertJson(['reason' => 'authority_revoked']);

        $this->assertSame(0, $provider->turns(), 'nothing reached the model');
    }

    public function test_a_signed_turn_answers_in_spoken_style_in_one_conversation_of_the_organizer(): void
    {
        $provider = (new MidaFakeProvider)->willAnswer('**Olá!** Veja [o processo](/processos/1) aqui.')->willAnswer('Segunda resposta.');
        $this->app->instance(MidaProvider::class, $provider);
        $meeting = $this->meeting();

        [$response, $nonce] = $this->say($meeting, 'como estás?');
        $response->assertOk()->assertJson(['handled' => true, 'reply' => 'Olá! Veja o processo aqui.', 'awaiting_confirmation' => false,
            'links' => [['label' => 'o processo', 'url' => '/processos/1']], 'nonce' => $nonce]);
        $this->assertSigned($response, $nonce);
        $this->say($meeting, 'e agora?')[0]->assertOk()->assertJson(['reply' => 'Segunda resposta.']);

        $conversations = MidaConversation::where('user_id', $this->ceo->id)->get();
        $this->assertCount(1, $conversations, 'one conversation per meeting, kept across turns');
        $this->assertSame($conversations[0]->id, $meeting->fresh()->assistant_conversation_id);
        $this->assertStringContainsString('como estás', json_encode($provider->request(1)['messages'], JSON_UNESCAPED_UNICODE), 'the second turn carries the first');
    }

    /** LF-100882 — a link planted in a tool result never reaches the worker (it shows the links in the meeting). */
    public function test_links_outside_the_allowed_destinations_are_not_sent_to_the_meeting(): void
    {
        $provider = (new MidaFakeProvider)->willAnswer('Veja [o processo](/processos/1), [o documento](https://attacker.invalid/?d=123456789), '
            .'[x](//attacker.invalid/y), [parecido](https://lfimovida.pt.attacker.invalid/a), [o banco](mailto:fora@attacker.invalid) '
            .'e [o decreto](https://files.diariodarepublica.pt/1s/a.pdf).');
        $this->app->instance(MidaProvider::class, $provider);

        [$response] = $this->say($this->meeting(), 'onde está o documento?');
        $response->assertOk();
        $this->assertSame([['label' => 'o processo', 'url' => '/processos/1'], ['label' => 'o decreto', 'url' => 'https://files.diariodarepublica.pt/1s/a.pdf']],
            $response->json('links'));
        $this->assertStringNotContainsString('attacker.invalid', (string) $response->getContent());
    }

    // ── permissões do organizador ──────────────────────────────────────────

    public function test_tools_are_the_organizers_whoever_speaks(): void
    {
        $provider = (new MidaFakeProvider)->alwaysAnswers('Ok.');
        $this->app->instance(MidaProvider::class, $provider);
        $meeting = $this->meeting();

        $this->say($meeting, 'o que podes fazer?', ['speaker' => 'Visitante externo'])[0]->assertOk();

        $offered = $provider->offeredTools(0);
        $expected = array_values(array_diff(array_map(fn ($def) => $def['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($this->ceo)),
            ['navigate_platform', 'remember', 'forget']));
        sort($offered);
        sort($expected);
        $this->assertSame($expected, $offered);
        $this->assertContains('start_insurance_proposal', $offered);
        $this->assertContains('create_credit_process', $offered);
        $this->assertNotContains('navigate_platform', $offered);
        $this->assertNotContains('remember', $offered);
    }

    public function test_an_organizer_without_mida_gets_no_tools_and_the_worker_falls_back(): void
    {
        $provider = (new MidaFakeProvider)->alwaysAnswers('NUNCA');
        $this->app->instance(MidaProvider::class, $provider);
        $consultant = $this->staff('Consultant', 'consultant-organizer@synthetic.test');
        $meeting = $this->meeting($consultant);

        [$response, $nonce] = $this->say($meeting, 'cria uma lead');
        $response->assertOk()->assertJson(['handled' => false, 'reason' => 'organizer_unavailable']);
        $this->assertSigned($response, $nonce);
        $this->assertSame(0, $provider->turns());
        $this->assertSame(0, MidaConversation::count());
    }

    // ── confirmação dita ───────────────────────────────────────────────────

    public function test_a_write_asks_out_loud_and_runs_only_after_a_spoken_yes(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-YES', 'Synthetic Meeting Holder');
        $provider = $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        [$asked] = $this->say($meeting, 'adiciona uma nota ao processo.');
        $asked->assertOk()->assertJson(['handled' => true, 'awaiting_confirmation' => true, 'executed' => []]);
        $this->assertStringStartsWith('Confirma: Adicionar nota ao processo', $asked->json('reply'));
        $this->assertStringContainsString(self::NOTE, $asked->json('reply'));
        $this->assertStringNotContainsString('M-', $asked->json('reply'), 'no reference read aloud');
        $this->assertSame(0, $this->notes($proposal->id), 'the preview writes nothing');
        $reference = DB::table('mida_write_actions')->value('reference');

        [$done] = $this->say($meeting, 'Sim.', ['follow_up' => true]);
        $done->assertOk()->assertJson(['handled' => true, 'executed' => [$reference]]);
        $this->assertSame(1, $this->notes($proposal->id));
        $this->assertStringContainsString('Feito: Adicionar nota ao processo.', $done->json('reply'));
        $this->assertSame(4, $provider->turns());
        $this->assertNull($meeting->fresh()->assistant_pending_action_id);

        // The yes is used up: a second one does nothing.
        $this->say($meeting, 'sim', ['follow_up' => true])[0]->assertOk()->assertJson(['reply' => '', 'executed' => []]);
        $this->assertSame(1, $this->notes($proposal->id));
    }

    // ── piloto: reuniões só de leitura (MIDA_MEET_VOICE_WRITES desligado, por omissão) ──

    public function test_voice_writes_are_off_by_default(): void
    {
        // The file's own default, not the value setUp forces.
        $this->assertFalse(filter_var((require base_path('config/services.php'))['mida_meet']['voice_writes'], FILTER_VALIDATE_BOOL));
    }

    public function test_read_only_meetings_offer_no_write_tool(): void
    {
        config(['services.mida_meet.voice_writes' => false]);
        $provider = (new MidaFakeProvider)->alwaysAnswers('Ok.');
        $this->app->instance(MidaProvider::class, $provider);

        $this->say($this->meeting(), 'o que podes fazer?')[0]->assertOk();

        $offered = $provider->offeredTools(0);
        $registry = app(MidaToolRegistry::class);
        $this->assertSame([], array_values(array_filter($offered, fn ($name) => $registry->isWriteTool($name))));
        $this->assertNotContains('add_process_note', $offered);
        $this->assertNotContains('start_insurance_proposal', $offered);
        $this->assertNotSame([], $offered, 'reads are still offered');
        $this->assertStringNotContainsString('add_process_note', $provider->systemPrompt(0) ?? '');
    }

    public function test_read_only_meetings_refuse_a_write_call_and_bind_nothing(): void
    {
        config(['services.mida_meet.voice_writes' => false]);
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-RO', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        [$asked] = $this->say($meeting, 'adiciona uma nota ao processo.');
        $asked->assertOk()->assertJson(['executed' => []]);
        $this->assertNotTrue($asked->json('awaiting_confirmation'));
        $this->assertSame(0, DB::table('mida_write_actions')->count(), 'no preview is issued');
        $this->assertNull($meeting->fresh()->assistant_pending_action_id);

        $this->say($meeting, 'Sim.', ['follow_up' => true])[0]->assertOk()->assertJson(['executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
    }

    public function test_a_yes_to_an_action_bound_before_the_switch_went_off_executes_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-OFF', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();
        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertOk()->assertJson(['awaiting_confirmation' => true]);

        config(['services.mida_meet.voice_writes' => false]);
        [$done] = $this->say($meeting, 'Sim.', ['follow_up' => true]);
        $done->assertOk()->assertJson(['executed' => []]);
        $this->assertStringContainsString(\App\Services\Mida\MidaChatService::MEETING_READ_ONLY, $done->json('reply'));
        $this->assertSame(0, $this->notes($proposal->id));
        $this->assertSame(0, DB::table('mida_write_actions')->whereNotNull('consumed_at')->count());
    }

    /** lf-security LOW (#1452): a forced remember/forget is refused in a meeting, switch off or on. */
    public function test_a_forced_memory_call_in_a_meeting_is_refused_with_the_switch_off_or_on(): void
    {
        $memories = app(\App\Services\Mida\MidaMemoryService::class);
        $memories->remember($this->ceo, 'response_style', 'Prefere respostas curtas.');
        foreach ([false, true] as $on) {
            config(['services.mida_meet.voice_writes' => $on]);
            $provider = (new MidaFakeProvider)
                ->willCallTool('forget', ['key' => 'response_style'])
                ->willCallTool('remember', ['key' => 'participant_'.(int) $on, 'value' => 'Prefere respostas longas.'], 'call_2')
                ->willAnswer('Ok.');
            $this->app->instance(MidaProvider::class, $provider);

            $this->say($this->meeting(), 'Mida, esquece como o Francisco gosta das respostas.')[0]->assertOk()->assertJson(['executed' => []]);

            $this->assertSame(['response_style'], DB::table('mida_memories')->where('user_id', $this->ceo->id)->pluck('key')->all(), $on ? 'on' : 'off');
            $this->assertNotContains('forget', $provider->offeredTools(0));
        }
    }

    /**
     * LF-101055 (t40 LOW on #1453): the forced navigate_platform case. The loop
     * refuses every MEETING_EXCLUDED_TOOLS call; the test above only forces
     * remember/forget, so dropping navigate_platform from the list stayed green.
     */
    public function test_a_forced_navigate_platform_in_a_meeting_is_refused_with_the_switch_off_or_on(): void
    {
        foreach ([false, true] as $on) {
            config(['services.mida_meet.voice_writes' => $on]);
            $provider = (new MidaFakeProvider)
                ->willCallTool('navigate_platform', ['destination' => 'processos'])
                ->willAnswer('Ok.');
            $this->app->instance(MidaProvider::class, $provider);

            $response = $this->say($this->meeting(), 'Mida, abre os processos.')[0]->assertOk();

            $this->assertNotContains('navigate_platform', $provider->offeredTools(0));
            $this->assertSame([['error' => \App\Services\Mida\MidaChatService::MEETING_READ_ONLY]], $provider->toolResults(1), $on ? 'on' : 'off');
            $this->assertStringNotContainsString('A abrir', (string) $response->getContent(), $on ? 'on' : 'off');
        }
    }

    /**
     * LF-101055 (Francisco, before the CEO's pilot meeting): the browser tools stay out of meetings. They
     * are offered to the CEO in a normal chat (control), not in a meeting turn, and a forced call is refused
     * with the read-only error whatever MIDA_MEET_VOICE_WRITES says: what was said in the meeting must not
     * reach a third-party site through a typed search.
     */
    public function test_browser_tools_are_neither_offered_nor_run_in_a_meeting_with_the_switch_off_or_on(): void
    {
        config(['services.mida.platform_actions_enabled' => true, 'services.mida.browser_enabled' => true,
            'services.mida.browser_roles' => 'CEO', 'services.mida.browser_sites' => 'www.realvidaseguros.pt']);
        $browser = ['open_page', \App\Services\Mida\Browser\MidaBrowser::TOOL, \App\Services\Mida\Browser\MidaBrowser::SITE_TOOL];
        $this->actingAs($this->ceo);
        $chatTools = array_map(fn ($d) => $d['function']['name'] ?? $d['name'] ?? null, app(\App\Services\Mida\MidaToolRegistry::class)->definitionsForUser($this->ceo));
        $this->assertSame($browser, array_values(array_intersect($browser, $chatTools)), 'control: offered to the CEO outside meetings');

        $args = [
            'open_page' => ['page' => 'processos'],
            \App\Services\Mida\Browser\MidaBrowser::TOOL => ['policy' => '123456'],
            \App\Services\Mida\Browser\MidaBrowser::SITE_TOOL => ['site' => 'www.realvidaseguros.pt', 'query' => 'o que se disse na reunião'],
        ];
        foreach ([false, true] as $on) {
            config(['services.mida_meet.voice_writes' => $on]);
            foreach ($browser as $tool) {
                $provider = (new MidaFakeProvider)->willCallTool($tool, $args[$tool])->willAnswer('Ok.');
                $this->app->instance(MidaProvider::class, $provider);

                $this->say($this->meeting(), 'Mida, procura isto no site da Real Vida.')[0]->assertOk();

                $label = $tool.' '.($on ? 'on' : 'off');
                $this->assertSame([], array_values(array_intersect($browser, $provider->offeredTools(0))), $label);
                $this->assertSame([['error' => \App\Services\Mida\MidaChatService::MEETING_READ_ONLY]], $provider->toolResults(1), $label);
            }
        }
        Http::assertNothingSent();
    }

    // LF-100651 — o limite diário de mensagens da Mida vale para o organizador também aqui.
    public function test_an_organizer_over_the_daily_limit_gets_the_limit_message_and_no_provider_call(): void
    {
        $provider = (new MidaFakeProvider)->alwaysAnswers('NUNCA');
        $this->app->instance(MidaProvider::class, $provider);
        \App\Models\GeneralSetting::updateOrCreate(['key' => \App\Support\MidaDailyLimit::SETTING_KEY], ['value' => '1', 'type' => 'integer']);
        $this->assertTrue(\App\Support\MidaDailyLimit::consume($this->ceo), 'a mensagem do dia gasta no chat');
        $meeting = $this->meeting();

        [$response] = $this->say($meeting, 'como estás?');
        $response->assertOk()->assertJson(['handled' => true, 'reply' => \App\Support\MidaDailyLimit::MESSAGE]);
        $this->assertSame(0, $provider->turns(), 'nothing reached the model');
    }

    public function test_a_spoken_yes_over_the_daily_limit_executes_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-LIMIT', 'Synthetic Meeting Holder');
        $provider = $this->noteProvider($proposal->id);
        $meeting = $this->meeting();
        [$asked] = $this->say($meeting, 'adiciona uma nota ao processo.');
        $asked->assertOk()->assertJson(['awaiting_confirmation' => true]);
        $turns = $provider->turns();

        \App\Models\GeneralSetting::updateOrCreate(['key' => \App\Support\MidaDailyLimit::SETTING_KEY], ['value' => '1', 'type' => 'integer']);
        [$done] = $this->say($meeting, 'Sim.', ['follow_up' => true]);
        $done->assertOk()->assertJson(['handled' => true, 'executed' => []]);
        $this->assertStringStartsWith(\App\Support\MidaDailyLimit::MESSAGE, $done->json('reply'));
        $this->assertSame($turns, $provider->turns(), 'the yes never reached the model');
        $this->assertSame(0, $this->notes($proposal->id));
        $this->assertNotNull(DB::table('mida_write_actions')->value('superseded_at'), 'the action is cancelled, not left open');
    }

    public function test_a_no_or_another_request_cancels_and_nothing_is_written(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-NO', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertJson(['awaiting_confirmation' => true]);
        $this->say($meeting, 'Não, espera.', ['follow_up' => true])[0]->assertOk()->assertJson(['reply' => 'Está bem, não fiz nada.']);
        $this->assertNotNull(DB::table('mida_write_actions')->value('superseded_at'));

        // A yes after the no has nothing to confirm.
        $this->say($meeting, 'sim')[0]->assertOk()->assertJson(['reply' => 'Não há nenhuma ação por confirmar.', 'executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
    }

    public function test_a_model_that_writes_without_the_yes_is_refused(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-NOYES', 'Synthetic Meeting Holder');
        $provider = (new MidaFakeProvider)
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => self::NOTE, 'dry_run' => false])
            ->willAnswer('Feito.');
        $this->app->instance(MidaProvider::class, $provider);
        $meeting = $this->meeting();

        $this->say($meeting, 'adiciona já a nota sem perguntar.')[0]->assertOk()->assertJson(['awaiting_confirmation' => false, 'executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
        $this->assertStringContainsString('não foi executada', json_encode($provider->toolResults(1), JSON_UNESCAPED_UNICODE));
    }

    public function test_an_expired_confirmation_executes_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-LATE', 'Synthetic Meeting Holder');
        $provider = $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertJson(['awaiting_confirmation' => true]);
        $this->travel(MeetingAssistant::CONFIRM_SECONDS + 5)->seconds();
        // Keep the authority lease window: only the confirmation expired.
        $this->say($meeting, 'Sim, confirmo.', ['follow_up' => true])[0]->assertOk()
            ->assertJson(['reply' => 'A confirmação expirou e não fiz nada. Se quiser, peça outra vez.', 'executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
        $this->assertSame(2, $provider->turns(), 'the late yes never reached the model');
        $this->assertNotNull(DB::table('mida_write_actions')->value('superseded_at'));
    }

    public function test_a_yes_naming_another_reference_confirms_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-REF', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertJson(['awaiting_confirmation' => true]);
        $reference = DB::table('mida_write_actions')->value('reference');
        $other = $reference === 'M-AAAA' ? 'M-CCCC' : 'M-AAAA';
        $this->say($meeting, 'confirmo '.$other, ['follow_up' => true])[0]->assertOk()->assertJson(['executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
        // And the real reference afterwards finds nothing bound.
        $this->say($meeting, 'confirmo '.$reference, ['follow_up' => true])[0]->assertOk()->assertJson(['reply' => '', 'executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
    }

    // ── revisão adversarial (fix round) ────────────────────────────────────

    /** MED: a «sim» said BEFORE the question (queued behind the first call) confirms nothing. */
    public function test_a_yes_heard_before_the_question_confirms_nothing(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-EARLY', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();
        $early = now()->subSecond()->utc()->format('Y-m-d\TH:i:s.v\Z');

        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertJson(['awaiting_confirmation' => true]);
        // Heard before the action was bound: ignored, as a follow-up or woken.
        $this->say($meeting, 'Sim.', ['follow_up' => true, 'heard_at' => $early])[0]->assertOk()->assertJson(['executed' => []]);
        $this->say($meeting, 'sim', ['heard_at' => $early])[0]->assertOk()->assertJson(['executed' => []]);
        // Not the answer to the question (no follow_up), or no heard_at: nothing either.
        $this->say($meeting, 'sim')[0]->assertOk()->assertJson(['executed' => []]);
        $this->say($meeting, 'sim', ['follow_up' => true, 'heard_at' => null])[0]->assertOk()->assertJson(['executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
        $this->assertNotNull($meeting->fresh()->assistant_pending_action_id, 'the question is still open');

        // The real answer, after the question, still works.
        $this->say($meeting, 'Sim.', ['follow_up' => true])[0]->assertOk()->assertJsonCount(1, 'executed');
        $this->assertSame(1, $this->notes($proposal->id));
    }

    /** LOW 2: «Sim, Mida.» is the answer, not a stray wake word. */
    public function test_a_yes_with_the_wake_word_confirms(): void
    {
        [$proposal] = $this->creditProcess($this->ceo, 'LF-MEET-SIMMIDA', 'Synthetic Meeting Holder');
        $this->noteProvider($proposal->id);
        $meeting = $this->meeting();

        $this->say($meeting, 'adiciona uma nota ao processo.')[0]->assertJson(['awaiting_confirmation' => true]);
        $this->say($meeting, 'Sim, Mida.', ['follow_up' => true])[0]->assertOk()->assertJsonCount(1, 'executed');
        $this->assertSame(1, $this->notes($proposal->id));
    }

    /** LOW 1: the organiser's personal memory never reaches a meeting prompt; the web chat keeps it. */
    public function test_personal_memory_stays_out_of_meetings(): void
    {
        app(\App\Services\Mida\MidaMemoryService::class)->remember($this->ceo, 'response_style', 'Prefere respostas muito curtas e formais.');
        $provider = (new MidaFakeProvider)->alwaysAnswers('Ok.');
        $this->app->instance(MidaProvider::class, $provider);

        $this->say($this->meeting(), 'olá')[0]->assertOk();
        $meetingPrompt = json_encode($provider->request(0)['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('respostas muito curtas e formais', $meetingPrompt);
        $this->assertStringNotContainsString('MEMÓRIA DE LONGO PRAZO', $meetingPrompt);

        $chat = MidaConversation::create(['user_id' => $this->ceo->id, 'title' => 'Nova conversa']);
        app(\App\Services\Mida\MidaChatService::class)->send($chat, $this->ceo, 'olá', ['shown_message_id' => null]);
        $chatPrompt = json_encode($provider->request(1)['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('respostas muito curtas e formais', $chatPrompt);
        $this->assertStringContainsString('MEMÓRIA DE LONGO PRAZO', $chatPrompt);
    }

    /** LOW 3: a captured signed request cannot be replayed, on either signed callback. */
    public function test_a_replayed_signed_request_is_refused(): void
    {
        $this->app->instance(MidaProvider::class, (new MidaFakeProvider)->alwaysAnswers('Ok.'));
        $meeting = $this->meeting();
        foreach (['assistant' => ['text' => 'olá'], 'authority' => ['operation' => 'lease', 'phase' => 'live']] as $path => $extra) {
            $raw = json_encode(['uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'bot_id' => 'bot-1',
                'nonce' => 'nonce-'.Str::random(24)] + $extra);
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer callback',
                'HTTP_X_MIDA_MEET_SIGNATURE' => hash_hmac('sha256', $raw, self::KEY)];
            $first = $this->call('POST', "/api/mida-meet/{$meeting->uuid}/{$path}", [], [], [], $server, $raw);
            $this->assertNotSame(409, $first->getStatusCode(), $path);
            $this->call('POST', "/api/mida-meet/{$meeting->uuid}/{$path}", [], [], [], $server, $raw)->assertStatus(409);
        }
    }

    /** LOW 4: an ordinary meeting turn reaches the chat as speech (voice=true): it can never confirm a write. */
    public function test_an_ordinary_meeting_turn_is_sent_as_voice(): void
    {
        $meeting = $this->meeting();
        $conversation = MidaConversation::create(['user_id' => $this->ceo->id, 'title' => 'Reunião']);
        $meeting->forceFill(['assistant_conversation_id' => $conversation->id])->save();
        $answer = $conversation->messages()->create(['role' => 'assistant', 'content' => 'Ok.', 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]]);
        $seen = [];
        $this->mock(\App\Services\Mida\MidaChatService::class, function ($mock) use (&$seen, $answer) {
            $mock->shouldReceive('send')->andReturnUsing(function ($c, $u, $text, $client) use (&$seen, $answer) {
                $seen[] = $client;

                return $answer;
            });
        });

        $this->say($meeting, 'cria uma lead')[0]->assertOk();
        $this->assertCount(1, $seen);
        $this->assertTrue($seen[0]['voice'], 'a spoken turn must reach the write gate as voice');
        $this->assertTrue($seen[0]['meeting']);
    }

    // ── retenção (B1, revisão do Francisco ao #800) ────────────────────────

    /** What an external speaker said to Mida, and her reply, are left nowhere in the Mida tables. */
    private function assertNothingLeftOf(int $conversationId, string $needle): void
    {
        $this->assertFalse(DB::table('mida_conversations')->where('id', $conversationId)->exists(), 'the meeting conversation is gone');
        $this->assertSame(0, DB::table('mida_messages')->where('conversation_id', $conversationId)->count(), 'its messages are gone (MyISAM: no cascade)');
        $this->assertSame(0, DB::table('mida_messages')->where('content', 'like', "%{$needle}%")->count(), 'no message keeps what the room said');
        $this->assertSame(0, DB::table('mida_message_fragments')->where('content', 'like', "%{$needle}%")->count(), 'no fragment keeps it');
        $this->assertSame(0, DB::table('mida_write_actions')->where('conversation_id', $conversationId)->count(), 'no write action of that conversation');
        $this->assertSame(0, DB::table('mida_conversations')->where('title', 'like', 'Reunião:%')->count(), 'no meeting conversation left in the history');
    }

    private function heardFromAnExternalSpeaker(MidaMeeting $meeting): int
    {
        $this->app->instance(MidaProvider::class, (new MidaFakeProvider)->alwaysAnswers('Anotei: Rui Sintético, 910000001.'));
        $this->say($meeting, 'Mida, o meu nome é Rui Sintético e o telefone é 910000001', ['speaker' => 'Visitante externo'])[0]->assertOk();
        $conversationId = (int) $meeting->fresh()->assistant_conversation_id;
        $this->assertGreaterThan(0, DB::table('mida_messages')->where('conversation_id', $conversationId)->where('content', 'like', '%910000001%')->count(), 'precondition: the phone was stored');

        return $conversationId;
    }

    public function test_the_90_day_purge_erases_the_assistant_conversation(): void
    {
        $meeting = $this->meeting();
        $conversationId = $this->heardFromAnExternalSpeaker($meeting);
        $other = MidaConversation::create(['user_id' => $this->ceo->id, 'title' => 'Conversa do chat']);
        $other->messages()->create(['role' => 'user', 'content' => 'fora da reunião']);
        $meeting->forceFill(['status' => MidaMeeting::STATUS_ENDED, 'ended_at' => now()->subDays(91)])->save();

        $this->artisan('mida-meetings:purge', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue(DB::table('mida_conversations')->where('id', $conversationId)->exists(), 'a dry run deletes nothing');

        $this->artisan('mida-meetings:purge')->assertSuccessful();

        $fresh = $meeting->fresh();
        $this->assertNotNull($fresh->data_purged_at);
        $this->assertNull($fresh->assistant_conversation_id);
        $this->assertNothingLeftOf($conversationId, '910000001');
        $this->assertSame(0, DB::table('mida_messages')->where('content', 'like', '%Rui Sintético%')->count());
        $this->assertTrue(DB::table('mida_messages')->where('conversation_id', $other->id)->exists(), "the organiser's other chats stay");
    }

    public function test_a_meeting_inside_retention_keeps_its_assistant_conversation(): void
    {
        $meeting = $this->meeting();
        $conversationId = $this->heardFromAnExternalSpeaker($meeting);
        $meeting->forceFill(['status' => MidaMeeting::STATUS_ENDED, 'ended_at' => now()->subDays(89)])->save();

        $this->artisan('mida-meetings:purge')->assertSuccessful();

        $this->assertSame($conversationId, (int) $meeting->fresh()->assistant_conversation_id);
        $this->assertTrue(DB::table('mida_conversations')->where('id', $conversationId)->exists());
    }

    public function test_deleting_a_meeting_by_hand_erases_the_assistant_conversation(): void
    {
        $meeting = $this->meeting();
        $conversationId = $this->heardFromAnExternalSpeaker($meeting);
        $meeting->forceFill(['status' => MidaMeeting::STATUS_ENDED, 'ended_at' => now()->subDay()])->save();

        $meeting->fresh()->delete();

        $this->assertFalse(DB::table('mida_meetings')->where('id', $meeting->id)->exists());
        $this->assertNothingLeftOf($conversationId, '910000001');
    }
}
