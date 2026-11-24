<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1919 option 1 — the HYBRID voice engine: gpt-realtime listens and thinks
 * with text output, the chain's Azure pt-PT neural voice speaks it. André 20/11:
 * every voice choice is a setting (no code change to switch), defaults = today.
 * Each test below flips ONE setting and shows what it changes.
 *
 * NOTA: precisa de MySQL/MariaDB, como os outros testes de feature da Mida.
 */
class MidaRealtimeHybridTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private User $user;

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
        Http::fake([
            'https://lf-teste.openai.azure.com/openai/v1/realtime/client_secrets' => Http::response(['value' => 'ek_teste', 'expires_at' => now()->getTimestamp() + 60]),
            '*/sts/v1.0/issueToken' => Http::response('token-azure-speech-de-teste'),
        ]);

        config()->set('services.mida.enabled', true);
        config()->set('services.mida.voice_roles', 'CEO');
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode(['CEO']), 'type' => 'json']);
        config()->set('services.mida.speech.key', 'chave-speech-de-teste');
        config()->set('services.mida.speech.region', 'swedencentral');
        config()->set('services.mida.speech.voice', 'pt-PT-RaquelNeural');
        // t44 a1: the speech token takes the voice from Definições Gerais / the catalogue first;
        // with neither, the env voice above is the chain's voice.
        config()->set('services.mida.speech.voices', []);
        GeneralSetting::where('key', 'mida_speech_voice')->delete();
        config()->set('services.mida.realtime.endpoint', 'https://lf-teste.openai.azure.com/');
        config()->set('services.mida.realtime.api_key', 'chave-realtime-de-teste');
        config()->set('services.mida.realtime.deployment', 'gpt-realtime-2.1');
        config()->set('services.mida.realtime.voice', 'marin');
        config()->set('services.mida.realtime.engine', 'hybrid');
        config()->set('services.mida.realtime.speech', 'azure');
        config()->set('services.mida.realtime.hybrid_azure_voice', '');

        $this->user = $this->staff('CEO', 'rt-hybrid@synthetic.test');
    }

    /** The body Azure received for the last session minted. */
    private function sentSession(): array
    {
        $sent = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/realtime/client_secrets'));
        $this->assertNotEmpty($sent, 'a session was minted');

        return $sent->last()[0]->data()['session'];
    }

    private function mint()
    {
        return $this->actingAs($this->user)->postJson('/web-api/mida/realtime/session')->assertOk();
    }

    public function test_hybrid_asks_the_model_for_text_only_and_tells_the_browser_azure_speaks(): void
    {
        $this->mint()->assertJsonPath('speech', 'azure');

        $session = $this->sentSession();
        $this->assertSame(['text'], $session['output_modalities']);
        $this->assertArrayNotHasKey('output', $session['audio'], 'no realtime voice in hybrid + azure');
        $this->assertArrayHasKey('input', $session['audio'], 'the model still listens');
        $this->assertNotEmpty($session['tools'] ?? [], 'and still runs the role\'s tools');
    }

    public function test_realtime_speech_setting_gives_the_model_its_own_voice_back(): void
    {
        config()->set('services.mida.realtime.speech', 'realtime');

        $this->mint()->assertJsonPath('speech', 'realtime');

        $session = $this->sentSession();
        $this->assertSame(['audio'], $session['output_modalities']);
        $this->assertSame('marin', $session['audio']['output']['voice']);
    }

    public function test_hybrid_without_azure_speech_configured_falls_back_to_the_models_voice(): void
    {
        config()->set('services.mida.speech.key', null);

        $this->mint()->assertJsonPath('speech', 'realtime');
        $this->assertSame(['audio'], $this->sentSession()['output_modalities']);
    }

    public function test_engine_realtime_is_unchanged_the_model_speaks(): void
    {
        config()->set('services.mida.realtime.engine', 'realtime');

        $this->mint()->assertJsonPath('speech', 'realtime');
        $this->assertSame(['audio'], $this->sentSession()['output_modalities']);
    }

    public static function chainEngines(): array
    {
        return [['speech'], ['chain'], [''], ['hibrido']];
    }

    #[DataProvider('chainEngines')]
    public function test_anything_but_realtime_or_hybrid_is_todays_chain(string $engine): void
    {
        config()->set('services.mida.realtime.engine', $engine);

        $this->actingAs($this->user)->postJson('/web-api/mida/realtime/session')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_realtime_voice_and_deployment_settings_reach_azure(): void
    {
        config()->set('services.mida.realtime.speech', 'realtime');
        config()->set('services.mida.realtime.voice', 'cedar');
        config()->set('services.mida.realtime.deployment', 'gpt-realtime-outra');

        $this->mint()->assertJsonPath('voice', 'cedar');

        $session = $this->sentSession();
        $this->assertSame('cedar', $session['audio']['output']['voice']);
        $this->assertSame('gpt-realtime-outra', $session['model']);
    }

    public function test_the_transcription_model_and_accent_instructions_reach_azure_in_hybrid(): void
    {
        config()->set('services.mida.realtime.transcription_model', 'gpt-4o-transcribe-outro');
        // LF-1919 FAIL 1: with the Speech key the browser transcribes by default; this test pins the Azure OpenAI path.
        config()->set('services.mida.realtime.user_transcription', 'realtime');
        config()->set('services.mida.realtime.instructions_extra', 'SOTAQUE_DE_LISBOA_TESTE');

        $this->mint()->assertJsonPath('transcription', true);

        $session = $this->sentSession();
        $this->assertSame('gpt-4o-transcribe-outro', $session['audio']['input']['transcription']['model']);
        $this->assertStringEndsWith(' SOTAQUE_DE_LISBOA_TESTE', $session['instructions']);
    }

    public function test_the_hybrid_azure_voice_setting_changes_the_voice_the_browser_speaks_with(): void
    {
        $this->actingAs($this->user)->postJson('/web-api/mida/speech/token')->assertOk()->assertJsonPath('voice', 'pt-PT-RaquelNeural');

        config()->set('services.mida.realtime.hybrid_azure_voice', 'pt-PT-FernandaNeural');
        Cache::flush();
        $this->actingAs($this->user)->postJson('/web-api/mida/speech/token')->assertOk()
            ->assertJsonPath('voice', 'pt-PT-FernandaNeural')
            ->assertJsonPath('style', null);
    }

    public function test_the_hybrid_azure_voice_is_ignored_outside_hybrid_and_when_it_is_not_a_voice_name(): void
    {
        config()->set('services.mida.realtime.engine', 'speech');
        config()->set('services.mida.realtime.hybrid_azure_voice', 'pt-PT-FernandaNeural');
        $this->actingAs($this->user)->postJson('/web-api/mida/speech/token')->assertOk()->assertJsonPath('voice', 'pt-PT-RaquelNeural');

        config()->set('services.mida.realtime.engine', 'hybrid');
        config()->set('services.mida.realtime.hybrid_azure_voice', '"><script>');
        Cache::flush();
        $this->actingAs($this->user)->postJson('/web-api/mida/speech/token')->assertOk()->assertJsonPath('voice', 'pt-PT-RaquelNeural');
    }

    public function test_the_page_prop_turns_on_for_hybrid(): void
    {
        $this->actingAs($this->user)->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('midaRealtime', true));

        config()->set('services.mida.realtime.engine', 'speech');
        $this->actingAs($this->user)->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('midaRealtime', false));
    }
}
