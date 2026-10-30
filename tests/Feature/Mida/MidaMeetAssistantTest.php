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
            'services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => self::KEY]);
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
            'nonce' => 'nonce-'.Str::random(24), 'text' => $text, 'speaker' => 'Ana'], $body);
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
        $this->say($meeting, 'confirmo '.$other)[0]->assertOk()->assertJson(['executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
        // And the real reference afterwards finds nothing bound.
        $this->say($meeting, 'confirmo '.$reference)[0]->assertOk()->assertJson(['reply' => 'Não há nenhuma ação por confirmar.', 'executed' => []]);
        $this->assertSame(0, $this->notes($proposal->id));
    }
}
