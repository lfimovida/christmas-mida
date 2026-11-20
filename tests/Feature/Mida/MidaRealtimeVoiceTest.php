<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Notifications\AcademyContractReadyNotification;
use App\Services\Mida\MidaRealtimeSession;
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

        $response->assertExactJson([
            'client_secret' => self::EPHEMERAL,
            'expires_at' => now()->getTimestamp() + 60,
            'expires_in' => 60,
            'calls_url' => 'https://lf-teste.openai.azure.com/openai/v1/realtime/calls',
            'voice' => 'cedar',
            'turn_detection' => 'server_vad',
            'connect_timeout_ms' => 15000,
            'tool_timeout_ms' => 60000,
            'fallback' => 'speech',
            'lipsync' => ['silence' => 0.015, 'low' => 0.04, 'mid' => 0.08, 'high' => 0.14],
        ]);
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
            'name' => 'list_processes', 'arguments' => '{}', 'call_id' => 'call_x',
        ])->assertOk()
            ->assertJsonPath('call_id', 'call_x')
            ->assertJsonPath('ok', false)
            ->assertJsonPath('output', json_encode(['error' => "Não tem permissão para usar a ferramenta 'list_processes'."], JSON_UNESCAPED_UNICODE));

        // An excluded tool is refused too, even for a role the chat offers it to.
        $ceo = $this->staff('CEO', 'rt-ceo-remember@synthetic.test');
        $this->actingAs($ceo)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'remember', 'arguments' => json_encode(['value' => 'x']), 'call_id' => 'call_y',
        ])->assertOk()->assertJsonPath('ok', false);
        $this->assertSame(0, DB::table('mida_memories')->where('user_id', $ceo->id)->count());
    }

    public function test_a_read_tool_runs_through_the_registry(): void
    {
        $user = $this->staff('CEO', 'rt-read@synthetic.test');

        $res = $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'get_current_user', 'arguments' => '{}', 'call_id' => 'call_1',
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

    public function test_invalid_arguments_are_a_tool_error_not_a_500(): void
    {
        $user = $this->staff('CEO', 'rt-badargs@synthetic.test');

        $this->actingAs($user)->postJson('/web-api/mida/realtime/tool', [
            'name' => 'get_current_user', 'arguments' => '{not json', 'call_id' => 'call_b',
        ])->assertOk()->assertJsonPath('ok', false);
    }
}
