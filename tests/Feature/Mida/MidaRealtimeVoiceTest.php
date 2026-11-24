<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Notifications\AcademyContractReadyNotification;
use App\Services\Mida\MidaRealtimeSession;
use App\Services\Mida\MidaWriteGate;
use App\Support\VisualDesignerAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1919 — Mida's voice through Azure OpenAI gpt-realtime (MIDA_VOICE_ENGINE=realtime).
 *
 * The two endpoints the browser uses: the ephemeral session (the resource key
 * never leaves the server; the session carries Mida's prompt, the pt-PT rule and
 * only the tools the role is offered) and the tool runner (the chat's registry
 * path; a write is only ever previewed, whatever the model asked).
 *
 * NOTA: precisa de MySQL/MariaDB, como os outros testes de feature da Mida.
 */
class MidaRealtimeVoiceTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const RESOURCE_KEY = 'chave-do-recurso-NUNCA-no-browser';

    private const EPHEMERAL = 'ek_efemera_de_teste';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Cache::flush();
        Mail::fake();
        Storage::fake('private');
        Storage::fake('public');
        Http::preventStrayRequests();
        Role::findOrCreate(VisualDesignerAccess::ROLE, 'web');

        config()->set('services.mida.enabled', true);
        config()->set('services.mida.voice_roles', 'CEO,FinancialDirector,'.VisualDesignerAccess::ROLE);
        // «Quem vê a Mida»: the default (CEO, SuperAdmin, MarketingDirector, 3D Designer) leaves FinancialDirector out.
        \App\Models\GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'],
            ['value' => json_encode(['CEO', 'FinancialDirector', VisualDesignerAccess::ROLE]), 'type' => 'json']);
        config()->set('services.mida.realtime.engine', 'realtime');
        config()->set('services.mida.realtime.endpoint', 'https://lf-teste.openai.azure.com/');
        config()->set('services.mida.realtime.api_key', self::RESOURCE_KEY);
        config()->set('services.mida.realtime.deployment', 'gpt-realtime-2.1');
        config()->set('services.mida.realtime.voice', 'cedar');
        config()->set('services.mida.realtime.transcription_model', '');
    }

    private function fakeAzure(?int $expiresAt = null): void
    {
        Http::fake([
            'https://lf-teste.openai.azure.com/openai/v1/realtime/client_secrets' => Http::response(array_filter([
                'value' => self::EPHEMERAL,
                'expires_at' => $expiresAt,
                'session' => ['type' => 'realtime'],
            ], fn ($v) => $v !== null)),
        ]);
    }

    private function notify(User $user, int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => AcademyContractReadyNotification::class,
                'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                'data' => json_encode(['message' => 'Sintética '.$i]), 'read_at' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ------------------------------------------------------------- the gate --

    public function test_with_the_engine_on_speech_both_endpoints_answer_404_and_azure_is_never_called(): void
    {
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-off@synthetic.test');

        foreach (['speech', '', 'real-time'] as $engine) {
            config()->set('services.mida.realtime.engine', $engine);
            $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertNotFound();
            $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', ['name' => 'get_current_user', 'arguments' => '{}', 'call_id' => 'c1'])
                ->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_a_role_without_the_voice_is_refused_like_the_speech_token(): void
    {
        $this->fakeAzure();
        $user = $this->staff('Consultant', 'rt-novoice@synthetic.test');

        $this->actingAs($user)->postJson('/web-api/mida/speech/token')->assertNotFound();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertNotFound();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', ['name' => 'get_current_user', 'arguments' => '{}', 'call_id' => 'c1'])
            ->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_without_endpoint_or_key_the_session_is_404_not_a_call_to_azure(): void
    {
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-nokey@synthetic.test');
        config()->set('services.mida.realtime.api_key', '');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_page_prop_follows_the_engine(): void
    {
        $user = $this->staff('CEO', 'rt-prop@synthetic.test');

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn ($page) => $page->where('midaRealtime', true));

        config()->set('services.mida.realtime.engine', 'speech');
        $this->actingAs($user)->get(route('profile.edit'))
            ->assertInertia(fn ($page) => $page->where('midaRealtime', false));
    }

    // ---------------------------------------------------------- the session --

    public function test_the_session_sends_the_ga_shape_with_pt_pt_instructions_and_the_roles_tools(): void
    {
        // expires_in is computed from the clock: unfrozen, a second boundary between
        // the fake and the assertion gave 59 (suite on #1543 848bb82, 21/11, box swapping).
        $this->freezeTime();
        $this->fakeAzure(now()->getTimestamp() + 60);
        $user = $this->staff('FinancialDirector', 'rt-session@synthetic.test');

        $response = $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();

        Http::assertSent(function (HttpRequest $request) {
            $session = $request->data()['session'] ?? [];
            $tools = array_column($session['tools'] ?? [], 'name');

            return $request->url() === 'https://lf-teste.openai.azure.com/openai/v1/realtime/client_secrets'
                && $request->method() === 'POST'
                && ! str_contains($request->url(), 'api-version')
                && $request->header('api-key') === [self::RESOURCE_KEY]
                && $session['type'] === 'realtime'
                && $session['model'] === 'gpt-realtime-2.1'
                && $session['output_modalities'] === ['audio']
                && $session['audio']['input']['turn_detection'] === ['type' => 'server_vad']
                && ! isset($session['audio']['input']['transcription'])
                && $session['audio']['output'] === ['voice' => 'cedar', 'format' => ['type' => 'audio/pcm', 'rate' => 24000]]
                && str_contains($session['instructions'], 'telemóvel')
                && str_contains($session['instructions'], 'estou a fazer')
                && str_contains($session['instructions'], 'Português Europeu')
                // The flat realtime tool shape, and only what the role is offered by voice.
                && in_array('mark_notification_read', $tools, true)
                && ! in_array('remember', $tools, true)
                && ! in_array('navigate_platform', $tools, true)
                && ! in_array('get_process_email_context', $tools, true)
                && collect($session['tools'])->every(fn ($t) => $t['type'] === 'function' && ! isset($t['function']) && isset($t['parameters']));
        });

        // LF-101111: the session's own id (random), then the rest exactly.
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', (string) $response->json('session_id'));
        $this->assertTrue(MidaRealtimeSession::knownSession($user, $response->json('session_id')));
        $json = $response->json();
        unset($json['session_id']);
        $this->assertEquals([
            'client_secret' => self::EPHEMERAL,
            'expires_at' => now()->getTimestamp() + 60,
            'expires_in' => 60,
            'calls_url' => 'https://lf-teste.openai.azure.com/openai/v1/realtime/calls',
            'voice' => 'cedar',
            'turn_detection' => 'server_vad',
            'transcription' => false,
            'user_transcription' => 'realtime',
            'speech' => 'realtime',
            'connect_timeout_ms' => 15000,
            'tool_timeout_ms' => 60000,
            'fallback' => 'speech',
            'lipsync' => ['silence' => 0.015, 'low' => 0.04, 'mid' => 0.08, 'high' => 0.14],
        ], $json);
        $this->assertSame(['client_secret', 'expires_at', 'expires_in', 'calls_url', 'voice', 'session_id', 'turn_detection', 'transcription', 'user_transcription', 'speech', 'connect_timeout_ms', 'tool_timeout_ms', 'fallback', 'lipsync'], array_keys($response->json()));
        $this->assertStringNotContainsString(self::RESOURCE_KEY, $response->getContent());
    }

    public function test_the_resource_key_never_reaches_the_browser_or_the_log_even_when_azure_refuses(): void
    {
        $user = $this->staff('CEO', 'rt-refused@synthetic.test');
        Http::fake(['*' => Http::response(['error' => ['code' => 'DeploymentNotFound', 'message' => 'key '.self::RESOURCE_KEY]], 404)]);
        \Illuminate\Support\Facades\Log::spy();

        $response = $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503)
            ->assertJsonPath('fallback', 'speech');
        $this->assertStringNotContainsString(self::RESOURCE_KEY, $response->getContent());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            return $message === 'Mida realtime session request failed'
                && ! str_contains(json_encode($context), self::RESOURCE_KEY)
                && ($context['code'] ?? null) === 'DeploymentNotFound';
        });

        // Nor in any page prop.
        $this->fakeAzure();
        $page = $this->actingAs($user)->get(route('profile.edit'));
        $this->assertStringNotContainsString(self::RESOURCE_KEY, $page->getContent());
    }

    public function test_configured_knobs_reach_azure_and_the_browser(): void
    {
        $this->freezeTime(); // expires_in 120 is clock-derived too (t40 a1 LOW on #1591)
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-knobs@synthetic.test');
        config()->set('services.mida.realtime.turn_detection', 'server_vad');
        config()->set('services.mida.realtime.vad_threshold', '0.6');
        config()->set('services.mida.realtime.vad_prefix_padding_ms', '250');
        config()->set('services.mida.realtime.vad_silence_ms', '700');
        config()->set('services.mida.realtime.max_output_tokens', '800');
        config()->set('services.mida.realtime.secret_ttl', '120');
        config()->set('services.mida.realtime.instructions_extra', 'EXTRA_DE_TESTE');
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-transcribe-lf');
        config()->set('services.mida.realtime.user_transcription', 'realtime');
        config()->set('services.mida.realtime.fallback', 'none');
        config()->set('services.mida.realtime.tool_timeout', '30');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk()
            ->assertJsonPath('fallback', 'none')
            ->assertJsonPath('tool_timeout_ms', 30000)
            ->assertJsonPath('expires_in', 120);

        Http::assertSent(function (HttpRequest $request) {
            $body = $request->data();
            $session = $body['session'];

            return $body['expires_after'] === ['anchor' => 'created_at', 'seconds' => 120]
                && $session['audio']['input']['turn_detection'] === ['type' => 'server_vad', 'threshold' => 0.6, 'prefix_padding_ms' => 250, 'silence_duration_ms' => 700]
                && $session['audio']['input']['transcription'] === ['model' => 'gpt-4o-transcribe-lf', 'language' => 'pt']
                && $session['max_output_tokens'] === 800
                && str_ends_with($session['instructions'], ' EXTRA_DE_TESTE');
        });
    }

    public function test_a_missing_expiry_assumes_the_shortest_life(): void
    {
        $this->fakeAzure();
        $this->freezeTime();
        $user = $this->staff('CEO', 'rt-noexp@synthetic.test');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk()
            ->assertJsonPath('expires_in', MidaRealtimeSession::ASSUMED_TTL);
    }

    public function test_the_designer_session_offers_only_her_tools(): void
    {
        $this->fakeAzure();
        $designer = $this->staff(VisualDesignerAccess::ROLE, 'rt-designer@synthetic.test');

        $this->actingAs($designer)->postJson('/web-api/mida/realtime/session')->assertOk();

        Http::assertSent(function (HttpRequest $request) {
            $tools = array_column($request->data()['session']['tools'] ?? [], 'name');
            sort($tools);
            $expected = array_values(array_diff(VisualDesignerAccess::MIDA_TOOLS, MidaRealtimeSession::excludedTools()));
            sort($expected);

            return $tools === $expected;
        });
    }

    // ------------------------------------------------------------- the tool --

    public function test_a_tool_the_role_is_not_offered_is_refused(): void
    {
        $designer = $this->staff(VisualDesignerAccess::ROLE, 'rt-designer-tool@synthetic.test');

        $this->actingAs($designer)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'list_processes', 'arguments' => '{}', 'session_id' => MidaRealtimeSession::markSession($designer), 'call_id' => 'call_x',
        ])->assertOk()
            ->assertJsonPath('call_id', 'call_x')
            ->assertJsonPath('ok', false)
            ->assertJsonPath('output', json_encode(['error' => "Não tem permissão para usar a ferramenta 'list_processes'."], JSON_UNESCAPED_UNICODE));

        // An excluded tool is refused too, even for a role the chat offers it to.
        $ceo = $this->staff('CEO', 'rt-ceo-remember@synthetic.test');
        $this->actingAs($ceo)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'remember', 'arguments' => json_encode(['value' => 'x']), 'session_id' => MidaRealtimeSession::markSession($ceo), 'call_id' => 'call_y',
        ])->assertOk()->assertJsonPath('ok', false);
        $this->assertSame(0, DB::table('mida_memories')->where('user_id', $ceo->id)->count());
    }

    public function test_a_read_tool_runs_through_the_registry(): void
    {
        $user = $this->staff('CEO', 'rt-read@synthetic.test');

        $res = $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'get_current_user', 'arguments' => '{}', 'session_id' => MidaRealtimeSession::markSession($user), 'call_id' => 'call_1',
        ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('write_preview', false);

        $this->assertStringContainsString('rt-read@synthetic.test', $res->json('output'));
    }

    public function test_a_write_tool_returns_its_preview_and_never_executes_even_with_dry_run_false(): void
    {
        $user = $this->staff('FinancialDirector', 'rt-write@synthetic.test');
        $this->notify($user, 3);

        $res = $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'mark_notification_read',
            'arguments' => json_encode(['all' => true, 'dry_run' => false]),
            'session_id' => MidaRealtimeSession::markSession($user),
            'call_id' => 'call_w',
        ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('write_preview', true);

        $output = json_decode($res->json('output'), true);
        $this->assertTrue($output['dry_run']);
        $this->assertFalse($output['executed']);
        $this->assertSame(MidaRealtimeSession::VOICE_WRITE_NOTICE, $output['notice']);
        $this->assertSame(3, $user->unreadNotifications()->count(), 'nothing changed');
        // No pending action either: a voice preview can never be confirmed later.
        $this->assertSame(0, DB::table('mida_write_actions')->where('user_id', $user->id)->count());
    }

    /** LF-1953 part 3: a voice preview inside the person's conversation. @return array{0: User, 1: \App\Models\MidaConversation, 2: array<string, mixed>} */
    private function voicePreviewInConversation(): array
    {
        $user = $this->staff('FinancialDirector', 'rt-tap@synthetic.test');
        $this->notify($user, 3);
        $conversation = \App\Models\MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $sid = MidaRealtimeSession::markSession($user);
        // The spoken ask, saved by the widget's turn saver as the person's turn (LF-101111).
        $this->actingAs($user)->postJson('/web-api/mida/conversations/'.$conversation->id.'/realtime-turns', [
            'role' => 'user', 'content' => 'Marca todas as minhas notificações como lidas.', 'session_id' => $sid,
        ])->assertOk()->assertJsonPath('saved', true);
        $res = $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'mark_notification_read',
            'arguments' => json_encode(['all' => true, 'dry_run' => false]),
            'session_id' => $sid,
            'call_id' => 'call_tap',
            'conversation_id' => $conversation->id,
        ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('write_preview', true);

        return [$user, $conversation, $res->json()];
    }

    public function test_a_voice_preview_in_the_persons_conversation_is_shown_with_confirmar_and_executes_nothing(): void
    {
        [$user, $conversation, $json] = $this->voicePreviewInConversation();

        $reference = $json['action']['reference'];
        $this->assertMatchesRegularExpression('/^M-[A-Z0-9]{4}$/', $reference);
        // The block is the server's, saved as Mida's message in that conversation and presented.
        $message = \App\Models\MidaMessage::findOrFail($json['action']['message_id']);
        $this->assertSame((int) $conversation->id, (int) $message->conversation_id);
        $this->assertSame('assistant', $message->role);
        $this->assertStringContainsString('**Ação por confirmar ('.$reference.'):', $message->content);
        $this->assertSame($message->content, $json['action']['content']);
        // t44 a1 MED-1: untrusted like the typed answer carrying the same block (the remember guard).
        $this->assertTrue($message->tool_calls['untrusted_content'] ?? null);
        $row = DB::table('mida_write_actions')->where('user_id', $user->id)->sole();
        $this->assertSame($reference, $row->reference);
        $this->assertNotNull($row->presented_at);
        $this->assertNull($row->consumed_at);
        // The model is told to point at the button, never that «sim» works.
        $output = json_decode($json['output'], true);
        $this->assertFalse($output['executed']);
        // t44 a1 LOW-2: the very block the gate renders and hashes for the typed path, byte for byte.
        $this->assertSame(MidaWriteGate::block('mark_notification_read', $reference, $output['preview']), $message->content);
        $this->assertSame(MidaWriteGate::keyed(hash('sha256', $message->content)), $row->block_hash);
        $this->assertSame(sprintf(MidaRealtimeSession::VOICE_TAP_NOTICE, $reference, $reference, $reference), $output['notice']);
        $this->assertSame(3, $user->unreadNotifications()->count(), 'voice without the tap writes nothing');
    }

    public function test_the_tap_confirms_the_written_way_once_and_a_spoken_confirmation_never_does(): void
    {
        [$user, $conversation, $json] = $this->voicePreviewInConversation();
        $reference = $json['action']['reference'];
        $write = ['all' => true, 'dry_run' => false];
        $provider = new \Tests\Fixtures\MidaFakeProvider;
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);
        $provider->willCallTool('mark_notification_read', $write, 'call_spoken')->willAnswer('SPOKEN')
            ->willCallTool('mark_notification_read', $write, 'call_tap')->willAnswer('DONE')
            ->willCallTool('mark_notification_read', $write, 'call_again')->willAnswer('AGAIN');
        $chat = app(\App\Services\Mida\MidaChatService::class);
        $this->actingAs($user);

        // A confirmation that arrives as speech (the widget's voice mark) never executes.
        $chat->send($conversation->fresh(), $user, 'confirmo '.$reference, ['voice' => true]);
        $this->assertSame(3, $user->fresh()->unreadNotifications()->count(), 'spoken: nothing written');

        // The tap sends «confirmo M-XXXX» as a written turn of the same conversation: it runs, once.
        $chat->send($conversation->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(0, $user->fresh()->unreadNotifications()->count(), 'the tap executes');

        $this->notify($user, 2);
        $chat->send($conversation->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(2, $user->fresh()->unreadNotifications()->count(), 'a used confirmation runs nothing');
    }

    /**
     * Francisco's fran-int run (M-964J): a voice preview of ONE notification, then «confirmo M-XXXX»
     * typed. The block holds no notification id, so the model could not rebuild the call («Não
     * tenho aqui o detalhe da ação pendente»). The turn now carries the exact call to make.
     */
    public function test_a_typed_confirmation_of_a_one_notification_voice_preview_gets_the_exact_call(): void
    {
        $user = $this->staff('FinancialDirector', 'rt-typed@synthetic.test');
        $id = (string) Str::uuid();
        DB::table('notifications')->insert(['id' => $id, 'type' => \App\Notifications\ProcessNoteAddedNotification::class,
            'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => json_encode(['title' => 'Nova nota no processo de financiamento #12']), 'read_at' => null,
            'created_at' => '2026-11-20 10:01:38', 'updated_at' => now()]);
        $conversation = \App\Models\MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $sid = MidaRealtimeSession::markSession($user);
        $json = $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'mark_notification_read', 'arguments' => json_encode(['notification_id' => $id]),
            'session_id' => $sid, 'call_id' => 'call_one', 'conversation_id' => $conversation->id,
        ])->assertOk()->assertJsonPath('write_preview', true)->json();
        $reference = $json['action']['reference'];
        // LOWs: the bell's title and a pt-PT date, never the class name or a raw timestamp.
        $this->assertStringContainsString('Nova nota no processo de financiamento #12', $json['action']['content']);
        $this->assertStringContainsString('20/11/2026', $json['action']['content']);
        $this->assertStringNotContainsString('ProcessNoteAddedNotification', $json['action']['content']);
        $this->assertStringContainsString("\n\nNada foi alterado.", $json['action']['content']);

        $provider = new \Tests\Fixtures\MidaFakeProvider;
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);
        $provider->willCallTool('mark_notification_read', ['notification_id' => $id, 'dry_run' => false], 'call_typed')->willAnswer('FEITO');
        app(\App\Services\Mida\MidaChatService::class)->send($conversation->fresh(), $user, 'confirmo '.$reference);

        $hint = collect($provider->messagesWithRole('system', 0))->pluck('content')->first(fn ($c) => str_contains((string) $c, 'confirmou a ação '.$reference));
        $this->assertNotNull($hint, 'the model is told which call the confirmed preview was issued for');
        $this->assertStringContainsString('mark_notification_read', $hint);
        $this->assertStringContainsString($id, $hint);
        $this->assertNotNull(DB::table('notifications')->where('id', $id)->value('read_at'), 'the typed confirmation executes');
    }

    public function test_no_call_hint_for_speech_another_reference_or_a_cancelled_preview(): void
    {
        [$user, $conversation, $json] = $this->voicePreviewInConversation();
        $reference = $json['action']['reference'];
        $provider = new \Tests\Fixtures\MidaFakeProvider;
        $this->app->instance(\App\Services\Mida\Contracts\MidaProvider::class, $provider);
        $provider->alwaysAnswers('X');
        $chat = app(\App\Services\Mida\MidaChatService::class);
        $this->actingAs($user);
        $hinted = fn (int $turn) => collect($provider->messagesWithRole('system', $turn))->contains(fn ($m) => str_contains((string) ($m['content'] ?? $m), 'confirmou a ação'));

        $chat->send($conversation->fresh(), $user, 'confirmo '.$reference, ['voice' => true]);
        $this->assertFalse($hinted(0), 'speech never gets it');
        $chat->send($conversation->fresh(), $user, 'confirmo M-ZZZZ');
        $this->assertFalse($hinted(1), 'not a pending reference');
        $chat->send($conversation->fresh(), $user, 'afinal não, deixa estar');   // cancels the pending action
        $chat->send($conversation->fresh(), $user, 'confirmo '.$reference);
        $this->assertFalse($hinted($provider->turns() - 1), 'a cancelled preview gives nothing');
    }

    /** t43 a2 LOW on #1663: each condition of confirmationHint() is held by a test. */
    public function test_the_call_hint_needs_a_presented_unexpired_action_of_this_conversation(): void
    {
        [$user, $conversation, $json] = $this->voicePreviewInConversation();
        $gate = app(\App\Services\Mida\MidaWriteGate::class);
        $text = 'confirmo '.$json['action']['reference'];
        $row = fn () => DB::table('mida_write_actions')->where('reference', $json['action']['reference']);
        $this->assertNotNull($gate->confirmationHint($text, $user, (int) $conversation->id), 'control');

        $presented = $row()->value('presented_at');
        $row()->update(['presented_at' => null]);
        $this->assertNull($gate->confirmationHint($text, $user, (int) $conversation->id), 'not presented');
        $row()->update(['presented_at' => $presented]);

        $other = \App\Models\MidaConversation::create(['user_id' => $user->id, 'title' => 'Outra']);
        $this->assertNull($gate->confirmationHint($text, $user, (int) $other->id), 'another conversation');

        $row()->update(['expires_at' => now()->subMinute()]);
        $this->assertNull($gate->confirmationHint($text, $user, (int) $conversation->id), 'expired');
    }

    /** t43 a2 LOW on #1663: pruning an orphan action forgets its kept call. */
    public function test_pruning_an_orphan_forgets_its_kept_call(): void
    {
        [, $conversation, $json] = $this->voicePreviewInConversation();
        $id = (int) DB::table('mida_write_actions')->where('reference', $json['action']['reference'])->value('id');
        $this->assertNotNull(\Illuminate\Support\Facades\Cache::get('mida.write_action.args.'.$id));
        DB::table('mida_conversations')->where('id', $conversation->id)->delete();   // MyISAM-style: no cascade
        app(\App\Services\Mida\MidaWriteGate::class)->prune();

        $this->assertSame(0, DB::table('mida_write_actions')->where('id', $id)->count());
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('mida.write_action.args.'.$id));
    }

    public function test_a_voice_tool_call_into_someone_elses_conversation_is_refused_and_registers_nothing(): void
    {
        $user = $this->staff('FinancialDirector', 'rt-tap-a@synthetic.test');
        $other = $this->staff('FinancialDirector', 'rt-tap-b@synthetic.test');
        $this->notify($user, 2);
        $theirs = \App\Models\MidaConversation::create(['user_id' => $other->id, 'title' => 'Nova conversa']);

        $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'mark_notification_read', 'arguments' => json_encode(['all' => true]),
            'session_id' => MidaRealtimeSession::markSession($user), 'call_id' => 'call_x', 'conversation_id' => $theirs->id,
        ])->assertForbidden();
        $this->assertSame(0, DB::table('mida_write_actions')->count());
        $this->assertSame(0, \App\Models\MidaMessage::where('conversation_id', $theirs->id)->count());
        $this->assertSame(2, $user->unreadNotifications()->count());
    }

    /** DEV 23/11: «ajudar você» (pt-BR) and «ouvi-la» / «encaminhá-lo» in one conversation. */
    public function test_the_pt_pt_rule_bans_the_brazilian_object_voce_and_gendered_pronouns_about_the_person(): void
    {
        $rule = MidaRealtimeSession::EUROPEAN_PORTUGUESE_RULE;
        $this->assertStringContainsString('nunca «ajudar você», «para você»', $rule);
        $this->assertStringContainsString('evite pronomes com género sobre ela («ouvi-la», «encaminhá-lo»', $rule);
    }

    public function test_a_tool_call_needs_a_session_this_person_minted(): void
    {
        $user = $this->staff('CEO', 'rt-tool-sid@synthetic.test');
        $other = $this->staff('CEO', 'rt-tool-sid-other@synthetic.test');
        $othersSid = MidaRealtimeSession::markSession($other);

        $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'get_current_user', 'arguments' => '{}', 'call_id' => 'c1',
        ])->assertUnprocessable();
        foreach (['inventada', str_repeat('a', 32), $othersSid] as $sid) {
            $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
                'name' => 'get_current_user', 'arguments' => '{}', 'call_id' => 'c1', 'session_id' => $sid,
            ])->assertNotFound();
        }
    }

    public function test_invalid_arguments_are_a_tool_error_not_a_500(): void
    {
        $user = $this->staff('CEO', 'rt-badargs@synthetic.test');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'get_current_user', 'arguments' => '{not json', 'session_id' => MidaRealtimeSession::markSession($user), 'call_id' => 'call_b',
        ])->assertOk()->assertJsonPath('ok', false);
    }

    // ------------------------------------------------------ circuit breaker --

    public function test_consecutive_mint_failures_open_the_breaker_without_spending_the_daily_limit(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 3);
        config()->set('services.mida.realtime.breaker_cooldown', 300);
        $user = $this->staff('CEO', 'rt-breaker@synthetic.test');
        Http::fake(['*' => Http::response(['error' => ['code' => 'ServiceUnavailable']], 503)]);

        foreach (range(1, 3) as $_) {
            $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503)->assertJsonPath('fallback', 'speech');
        }
        Http::assertSentCount(3);
        $this->assertSame(3, \App\Support\MidaDailyLimit::usedToday($user));
        $this->assertSame('open', (new \App\Services\Mida\MidaRealtimeBreaker)->state());

        // Open: answered at once, Azure not called, the limit not spent.
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503)
            ->assertJsonPath('fallback', 'speech')->assertJsonMissingPath('client_secret');
        Http::assertSentCount(3);
        $this->assertSame(3, \App\Support\MidaDailyLimit::usedToday($user));
    }

    public function test_after_the_cooldown_one_probe_and_a_good_mint_closes_it(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 1);
        config()->set('services.mida.realtime.breaker_cooldown', 60);
        $user = $this->staff('CEO', 'rt-probe@synthetic.test');
        $this->freezeTime();
        Http::fakeSequence('https://lf-teste.openai.azure.com/*')
            ->push(['error' => ['code' => 'Down']], 500)
            ->push(['value' => self::EPHEMERAL, 'expires_at' => now()->getTimestamp() + 60]);

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503);
        Http::assertSentCount(1);

        $this->travel(60)->seconds();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk()
            ->assertJsonPath('client_secret', self::EPHEMERAL);
        Http::assertSentCount(2);
        $this->assertSame('closed', (new \App\Services\Mida\MidaRealtimeBreaker)->state());
        $this->assertSame(0, (new \App\Services\Mida\MidaRealtimeBreaker)->failures());
    }

    public function test_the_breaker_fallback_follows_the_config(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 1);
        config()->set('services.mida.realtime.fallback', 'none');
        $user = $this->staff('CEO', 'rt-breaker-none@synthetic.test');
        Http::fake(['*' => Http::response([], 500)]);

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503)->assertJsonPath('fallback', 'none');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertStatus(503)->assertJsonPath('fallback', 'none');
        Http::assertSentCount(1);
    }

    // ----------------------------------------------------- browser reports --

    public function test_a_webrtc_failure_report_needs_a_minted_session_and_counts_once_per_person(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 3);
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-report@synthetic.test');
        $breaker = new \App\Services\Mida\MidaRealtimeBreaker;

        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertNotFound();
        $this->assertSame(0, $breaker->failures(), 'no session minted: nothing counted');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'nope'])->assertStatus(422);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertOk()->assertJsonPath('counted', true);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertOk()->assertJsonPath('counted', false);
        $this->assertSame(1, $breaker->failures());
        $this->assertSame('closed', $breaker->state(), 'one person cannot open it alone');
    }

    /**
     * LF-1919 FAIL 1 (t34 23/11): the DEV transcription deployment never existed, so the person's
     * words never came back. With the Azure Speech key the browser transcribes them (pt-PT) and
     * Azure OpenAI is asked for no transcription, even with a transcription model configured;
     * MIDA_USER_TRANSCRIPTION=realtime brings that model back.
     */
    public function test_the_browser_transcribes_the_person_where_the_speech_key_exists(): void
    {
        $this->fakeAzure(now()->getTimestamp() + 60);
        $user = $this->staff('FinancialDirector', 'rt-user-speech@synthetic.test');
        config()->set('services.mida.speech.key', 'chave-speech-de-teste');
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-mini-transcribe');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk()
            ->assertJsonPath('user_transcription', 'speech')
            ->assertJsonPath('transcription', true);
        Http::assertSent(fn (HttpRequest $request) => ! isset($request->data()['session']['audio']['input']['transcription']));

        config()->set('services.mida.realtime.user_transcription', 'realtime');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk()
            ->assertJsonPath('user_transcription', 'realtime');
        Http::assertSent(fn (HttpRequest $request) => ($request->data()['session']['audio']['input']['transcription'] ?? null) === ['model' => 'gpt-4o-mini-transcribe', 'language' => 'pt']);

        // The browser cannot invent transcription usage while it transcribes itself.
        config()->set('services.mida.realtime.user_transcription', 'speech');
        $this->assertFalse(app(MidaRealtimeSession::class)->recordUsage(['input_token_details' => ['audio_tokens' => 50]], 'transcription'));
    }

    /** t34 23/11 (DEV FAIL 1): why a transcription failed reaches the log, and never opens the breaker. */
    public function test_a_transcription_failure_is_logged_with_azures_reason_and_never_counted(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 1);
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-transcribe@synthetic.test');
        $breaker = new \App\Services\Mida\MidaRealtimeBreaker;
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();

        \Illuminate\Support\Facades\Log::spy();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', [
            'kind' => 'transcription_failed', 'code' => 'DeploymentNotFound', 'message' => 'The API deployment for this resource does not exist.',
        ])->assertOk()->assertJsonPath('counted', false);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('Mida realtime transcription failed', ['code' => 'DeploymentNotFound', 'message' => 'The API deployment for this resource does not exist.'])->once();
        $this->assertSame(0, $breaker->failures(), 'a transcription failure is not a broken session');
        $this->assertSame('closed', $breaker->state());

        $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'transcription_failed', 'message' => str_repeat('x', 301)])->assertStatus(422);
    }

    public function test_reports_from_three_people_open_the_breaker(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 3);
        $this->fakeAzure();
        $users = collect(range(1, 3))->map(fn ($i) => $this->staff('CEO', "rt-report{$i}@synthetic.test"));

        foreach ($users as $user) {
            $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();
        }
        foreach ($users as $user) {
            $this->actingAs($user)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertJsonPath('counted', true);
        }
        Http::assertSentCount(3);
        $this->actingAs($users[0])->postJson('/web-api/mida/realtime/session')->assertStatus(503);
        Http::assertSentCount(3);
    }

    public function test_report_and_usage_are_off_with_the_engine_on_speech_or_for_a_role_without_voice(): void
    {
        $this->fakeAzure();
        $ceo = $this->staff('CEO', 'rt-off2@synthetic.test');
        $this->actingAs($ceo)->postJson('/web-api/mida/realtime/session')->assertOk();

        config()->set('services.mida.realtime.engine', 'speech');
        $this->actingAs($ceo)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertNotFound();
        $this->actingAs($ceo)->postJson('/web-api/mida/realtime/usage', ['usage' => ['output_token_details' => ['audio_tokens' => 1]]])->assertNotFound();

        config()->set('services.mida.realtime.engine', 'realtime');
        $consultant = $this->staff('Consultant', 'rt-off3@synthetic.test');
        $this->actingAs($consultant)->postJson('/web-api/mida/realtime/report', ['kind' => 'webrtc_failed'])->assertNotFound();
        $this->actingAs($consultant)->postJson('/web-api/mida/realtime/usage', ['usage' => ['output_token_details' => ['audio_tokens' => 1]]])->assertNotFound();
        $this->assertSame(0, DB::table('mida_ai_usage')->where('kind', 'realtime')->count());
    }

    // ---------------------------------------------------------------- usage --

    public function test_usage_needs_a_minted_session(): void
    {
        $user = $this->staff('CEO', 'rt-usage-nosession@synthetic.test');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['usage' => ['output_token_details' => ['audio_tokens' => 10]]])
            ->assertNotFound();
        $this->assertSame(0, DB::table('mida_ai_usage')->where('kind', 'realtime')->count());
    }

    public function test_usage_is_recorded_clamped_split_and_client_reported_under_the_deployment(): void
    {
        config()->set('services.mida.realtime.usage_max_tokens', 5000);
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-usage@synthetic.test');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();

        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['usage' => [
            'total_tokens' => 999999999,
            'input_token_details' => ['text_tokens' => 120, 'audio_tokens' => 300, 'cached_tokens_details' => ['text_tokens' => 900, 'audio_tokens' => 50]],
            'output_token_details' => ['text_tokens' => -4, 'audio_tokens' => 999999],
        ]])->assertOk()->assertJsonPath('recorded', true);

        $row = DB::table('mida_ai_usage')->where('kind', 'realtime')->sole();
        $this->assertSame('gpt-realtime-2.1', $row->model);
        $this->assertSame('azure', $row->provider);
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertSame(MidaRealtimeSession::class, $row->consumer);
        $this->assertSame(1, (int) $row->client_reported);
        $this->assertSame([120, 300, 50, 0, 5000], [(int) $row->input_text_tokens, (int) $row->input_audio_tokens,
            (int) $row->cached_audio_tokens, (int) $row->output_text_tokens, (int) $row->output_audio_tokens]);
        $this->assertSame(420, (int) $row->prompt_tokens, 'recomputed from the parts, never the client total');
        $this->assertSame(5000, (int) $row->completion_tokens);
        $this->assertSame(170, (int) $row->cached_tokens, 'cached text capped at its input (120) + 50 audio');
    }

    /** Francisco 23/11 (#1580): the transcription model's tokens were never counted. */
    public function test_transcription_usage_is_recorded_under_the_transcription_model(): void
    {
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-transcribe-lf');
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-usage-transcribe@synthetic.test');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();

        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['kind' => 'transcription', 'usage' => [
            'input_token_details' => ['text_tokens' => 0, 'audio_tokens' => 120],
            'output_token_details' => ['text_tokens' => 14],
        ]])->assertOk()->assertJsonPath('recorded', true);

        $row = DB::table('mida_ai_usage')->where('kind', 'realtime')->sole();
        $this->assertSame('gpt-4o-transcribe-lf', $row->model, 'never under the realtime deployment');
        $this->assertSame([120, 14], [(int) $row->input_audio_tokens, (int) $row->output_text_tokens]);
        $this->assertSame(1, (int) $row->client_reported);

        // No transcription model configured: nothing to attribute it to, nothing recorded.
        config()->set('services.mida.realtime.transcription_model', '');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['kind' => 'transcription', 'usage' => [
            'input_token_details' => ['audio_tokens' => 50],
        ]])->assertOk()->assertJsonPath('recorded', false);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['kind' => 'other', 'usage' => [
            'input_token_details' => ['audio_tokens' => 50],
        ]])->assertStatus(422);
        $this->assertSame(1, DB::table('mida_ai_usage')->where('kind', 'realtime')->count());
    }

    public function test_empty_or_invalid_usage_records_nothing(): void
    {
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-usage-empty@synthetic.test');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();

        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', [])->assertStatus(422);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['usage' => 'x'])->assertStatus(422);
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', ['usage' => ['output_token_details' => ['audio_tokens' => 'NaN']]])
            ->assertOk()->assertJsonPath('recorded', false);
        $this->assertSame(0, DB::table('mida_ai_usage')->where('kind', 'realtime')->count());
    }

    public function test_usage_reports_are_throttled_per_person(): void
    {
        config()->set('services.mida.realtime.usage_rate_per_minute', 2);
        $this->fakeAzure();
        $user = $this->staff('CEO', 'rt-usage-throttle@synthetic.test');
        $this->actingAs($user)->postJson('/web-api/mida/realtime/session')->assertOk();
        $body = ['usage' => ['output_token_details' => ['audio_tokens' => 10]]];

        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', $body)->assertOk();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', $body)->assertOk();
        $this->actingAs($user)->postJson('/web-api/mida/realtime/usage', $body)->assertStatus(429);
        $this->assertSame(2, DB::table('mida_ai_usage')->where('kind', 'realtime')->count());
    }
}
