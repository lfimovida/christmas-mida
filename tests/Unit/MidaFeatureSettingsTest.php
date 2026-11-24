<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaFallbackProvider;
use App\Services\Mida\MidaProviderFactory;
use App\Services\Mida\OpenAiCompatibleProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-1846 — every feature picks provider + model + fallback by setting.
 *
 * Unit, no database: the factory is built against config and HTTP is faked.
 * The expectations are written here, apart from the factory (the test is the
 * spec). Defaults must equal what main resolved before the card: Azure for
 * every consumer, no fallback, the same deployment.
 */
class MidaFeatureSettingsTest extends TestCase
{
    private const CHAT_FEATURES = [
        'chat', 'email_summary', 'ticket_drafts', 'fine', 'triage', 'real_estate_text',
        'fine_report', 'browser', 'vision_cc', 'vision_accounting',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mida.azure', [
            'endpoint' => 'https://example-openai.azure.com',
            'api_key' => 'azure-test-key',
            'deployment' => 'gpt-test',
            'api_version' => '2024-10-21',
            'embedding_deployment' => 'emb',
        ]);
        config()->set('services.mida.fireworks', [
            'api_key' => 'fw-test-key',
            'base_url' => 'https://api.fireworks.test/inference/v1',
            'model' => 'accounts/fireworks/models/default-fw',
            'fallback_model' => '',
            'timeout' => 60, 'stream_timeout' => 120, 'connect_timeout' => 10,
        ]);
        config()->set('services.mida.mistral', [
            'api_key' => 'mistral-test-key',
            'base_url' => 'https://api.mistral.ai/v1',
            'model' => 'mistral-small-latest',
            'timeout' => 60, 'stream_timeout' => 120, 'connect_timeout' => 10,
        ]);
        config()->set('services.mida.fallback_azure', false);
        // Start every feature from the shipped defaults, whatever the test env says.
        foreach (self::CHAT_FEATURES + ['embeddings' => 'embeddings', 'images' => 'images'] as $feature) {
            $key = $feature === 'chat' ? 'provider' : $feature.'_provider';
            config()->set('services.mida.'.$key, 'azure');
            config()->set('services.mida.'.$feature.'_model', '');
            config()->set('services.mida.'.$feature.'_fallback', $feature === 'fine' ? 'azure' : 'none');
        }
        Http::preventStrayRequests();
    }

    private function ok(string $text = 'ok'): array
    {
        return [
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ];
    }

    private function set(string $feature, string $provider, string $model = '', ?string $fallback = null): void
    {
        $key = $feature === 'chat' ? 'provider' : $feature.'_provider';
        config()->set('services.mida.'.$key, $provider);
        config()->set('services.mida.'.$feature.'_model', $model);
        if ($fallback !== null) {
            config()->set('services.mida.'.$feature.'_fallback', $fallback);
        }
    }

    // ------------------------------------------------------------ defaults --

    /** With nothing set, every consumer resolves exactly what main resolved: a bare Azure on the same deployment. */
    public function test_defaults_resolve_every_consumer_to_plain_azure_as_on_main(): void
    {
        foreach (MidaProviderFactory::CONSUMERS as $consumer => $feature) {
            if (in_array($feature, MidaProviderFactory::NON_CHAT_FEATURES, true)) {
                $this->assertSame('azure', MidaProviderFactory::settings($feature)['provider'], $consumer);

                continue;
            }
            $provider = MidaProviderFactory::forConsumer($consumer, new AzureOpenAIProvider);

            $this->assertSame(AzureOpenAIProvider::class, $provider::class, $consumer.' is no longer a bare Azure provider');
            $this->assertSame('gpt-test', $provider->model(), $consumer);
        }
    }

    /** The shipped config defaults (no env at all): Azure everywhere, no model, no fallback (FINE keeps Azure). */
    public function test_shipped_config_defaults_match_the_behaviour_before_the_card(): void
    {
        $mida = (require config_path('services.php'))['mida'];

        foreach (self::CHAT_FEATURES + ['embeddings' => 'embeddings', 'images' => 'images'] as $feature) {
            $key = $feature === 'chat' ? 'provider' : $feature.'_provider';
            $this->assertSame('azure', $mida[$key], $feature);
            $this->assertSame('', $mida[$feature.'_model'], $feature);
            $this->assertSame($feature === 'fine' ? 'azure' : 'none', $mida[$feature.'_fallback'], $feature);
        }
        $this->assertSame('https://api.mistral.ai/v1', $mida['mistral']['base_url']);
        $this->assertNull($mida['mistral']['api_key'], 'no key in code');
    }

    public function test_every_chat_consumer_follows_only_its_own_feature(): void
    {
        foreach (MidaProviderFactory::CONSUMERS as $consumer => $feature) {
            if ($feature === MidaProviderFactory::AZURE_ONLY || in_array($feature, MidaProviderFactory::NON_CHAT_FEATURES, true)) {
                continue;
            }
            $this->set($feature, 'mistral', "model-{$feature}");

            $provider = MidaProviderFactory::forConsumer($consumer, new AzureOpenAIProvider);
            $this->assertSame('mistral', $provider->name(), $consumer);
            $this->assertSame("model-{$feature}", $provider->model(), $consumer);

            // Every other feature is untouched.
            foreach (self::CHAT_FEATURES as $other) {
                if ($other !== $feature) {
                    $this->assertSame('azure', MidaProviderFactory::settings($other)['provider'], "{$feature} moved {$other}");
                }
            }
            $this->set($feature, 'azure');
        }
    }

    public function test_features_without_a_chat_client_are_resolvable_but_not_buildable(): void
    {
        $this->set('embeddings', 'mistral', 'embed-x');
        $this->assertSame(['provider' => 'mistral', 'model' => 'embed-x', 'fallback' => 'none'], MidaProviderFactory::settings('embeddings'));

        $this->expectException(InvalidArgumentException::class);
        MidaProviderFactory::forFeature('embeddings');
    }

    // ------------------------------------------------------- model reaches client --

    public function test_two_fireworks_features_use_two_different_models(): void
    {
        $this->set('triage', 'fireworks', 'accounts/fireworks/models/model-a');
        $this->set('browser', 'fireworks', 'accounts/fireworks/models/model-b');
        $this->set('chat', 'fireworks'); // no model: FIREWORKS_MODEL
        Http::fake(['api.fireworks.test/*' => Http::response($this->ok())]);

        MidaProviderFactory::forFeature('triage')->chat([['role' => 'user', 'content' => 'x']]);
        MidaProviderFactory::forFeature('browser')->chat([['role' => 'user', 'content' => 'x']]);
        MidaProviderFactory::forFeature('chat')->chat([['role' => 'user', 'content' => 'x']]);

        $models = [];
        Http::assertSentCount(3);
        Http::assertSent(function (Request $r) use (&$models) {
            $models[] = $r['model'];

            return str_starts_with($r->url(), 'https://api.fireworks.test/inference/v1/chat/completions');
        });
        $this->assertSame([
            'accounts/fireworks/models/model-a',
            'accounts/fireworks/models/model-b',
            'accounts/fireworks/models/default-fw',
        ], $models);
    }

    public function test_an_azure_feature_can_use_another_deployment(): void
    {
        $this->set('vision_cc', 'azure', 'gpt-vision-x');
        Http::fake(['example-openai.azure.com/*' => Http::response($this->ok())]);

        $provider = MidaProviderFactory::forFeature('vision_cc');
        $this->assertSame('gpt-vision-x', $provider->model());
        $provider->chat([['role' => 'user', 'content' => 'x']]);
        MidaProviderFactory::forFeature('triage')->chat([['role' => 'user', 'content' => 'x']]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/deployments/gpt-vision-x/chat/completions'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/deployments/gpt-test/chat/completions'));
    }

    public function test_the_academy_cc_reader_follows_the_vision_cc_setting(): void
    {
        // t40 a1 MED: the Academy reader extends the shared one; both move with MIDA_VISION_CC_*.
        $this->set('vision_cc', 'mistral', 'mistral-small-latest');
        $reader = app(\App\Services\Academy\CitizenCardReader::class);
        $provider = (new \ReflectionProperty(\App\Services\CitizenCard\CitizenCardReader::class, 'provider'))->getValue($reader);

        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $provider);
        $this->assertSame('mistral', $provider->name());
        $this->assertSame('mistral-small-latest', $provider->model());
    }

    public function test_email_summary_cache_key_and_stored_model_follow_the_feature_model(): void
    {
        // t40 a1 MED: a Mistral summary must never be keyed (and served) as the Azure deployment's.
        $identity = fn () => (new \ReflectionMethod(\App\Services\ProcessEmail\EmailAiSummarizer::class, 'providerIdentity'))
            ->invoke(app(\App\Services\ProcessEmail\EmailAiSummarizer::class));

        $this->assertSame(['azure', 'https://example-openai.azure.com', 'gpt-test', '2024-10-21'], $identity(), 'Azure keeps the old key');

        $this->set('email_summary', 'azure', 'gpt-mail');
        $this->assertSame(['azure', 'https://example-openai.azure.com', 'gpt-mail', '2024-10-21'], $identity());

        $this->set('email_summary', 'mistral', 'mistral-small-latest');
        $this->assertSame(['mistral', 'https://api.mistral.ai/v1', 'mistral-small-latest', null], $identity());
    }

    // ------------------------------------------------------------ mistral --

    public function test_mistral_is_the_openai_compatible_client_on_its_url_and_its_own_key(): void
    {
        $this->set('real_estate_text', 'mistral', 'mistral-large-latest');
        Http::fake(['api.mistral.ai/*' => Http::response($this->ok())]);

        $provider = MidaProviderFactory::forFeature('real_estate_text', ['maxTokens' => 300, 'temperature' => 0.0]);
        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $provider);
        $this->assertNotInstanceOf(FireworksProvider::class, $provider);

        $provider->chat([['role' => 'user', 'content' => 'x']]);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.mistral.ai/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer mistral-test-key')
            && ! $r->hasHeader('api-key')
            && $r['model'] === 'mistral-large-latest'
            && $r['max_tokens'] === 300);
    }

    public function test_mistral_without_model_uses_its_default_and_without_a_key_fails_closed(): void
    {
        $this->set('browser', 'mistral');
        $this->assertSame('mistral-small-latest', MidaProviderFactory::forFeature('browser')->model());

        config()->set('services.mida.mistral.api_key', '');
        config()->set('services.mida.fallback_azure', true);
        Http::fake();
        try {
            MidaProviderFactory::forFeature('browser')->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Mistral', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_openai_compatible_takes_its_own_block(): void
    {
        config()->set('services.mida.openai_compatible', ['api_key' => 'oc-key', 'base_url' => 'https://gpu.example.test/v1/', 'model' => 'own-model']);
        $this->set('triage', 'openai_compatible');
        Http::fake(['gpu.example.test/*' => Http::response($this->ok())]);

        $provider = MidaProviderFactory::forFeature('triage');
        $provider->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('openai_compatible', $provider->name());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://gpu.example.test/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer oc-key') && $r['model'] === 'own-model');
    }

    // ------------------------------------------------------------ fallback --

    public function test_fallback_none_is_the_default_and_adds_no_leg(): void
    {
        $this->assertNotInstanceOf(MidaFallbackProvider::class, MidaProviderFactory::forFeature('triage'));

        $this->set('triage', 'fireworks', '', 'none');
        $this->assertSame(['fireworks'], $this->legNames(MidaProviderFactory::forFeature('triage')));
        $this->set('triage', 'mistral', '', 'none');
        $this->assertNotInstanceOf(MidaFallbackProvider::class, MidaProviderFactory::forFeature('triage'));
    }

    public function test_fallback_names_another_provider(): void
    {
        $this->set('triage', 'azure', '', 'mistral');
        $this->assertSame(['azure', 'mistral'], $this->legNames(MidaProviderFactory::forFeature('triage')));

        $this->set('browser', 'mistral', '', 'fireworks');
        $this->assertSame(['mistral', 'fireworks'], $this->legNames(MidaProviderFactory::forFeature('browser')));

        // Azure as a fallback only because the variable names it.
        $this->set('real_estate_text', 'fireworks', '', 'azure');
        $this->assertSame(['fireworks', 'azure'], $this->legNames(MidaProviderFactory::forFeature('real_estate_text')));
    }

    public function test_the_legacy_chat_azure_fallback_still_works_and_is_not_doubled(): void
    {
        $this->set('chat', 'fireworks');
        config()->set('services.mida.fallback_azure', true);
        $this->assertSame(['fireworks', 'azure'], $this->legNames(MidaProviderFactory::forFeature('chat')));

        config()->set('services.mida.chat_fallback', 'azure');
        $this->assertSame(['fireworks', 'azure'], $this->legNames(MidaProviderFactory::forFeature('chat')), 'one Azure leg, not two');

        config()->set('services.mida.chat_fallback', 'mistral');
        $this->assertSame(['fireworks', 'azure', 'mistral'], $this->legNames(MidaProviderFactory::forFeature('chat')));
    }

    public function test_a_failing_primary_hands_over_to_the_named_fallback_only(): void
    {
        $this->set('triage', 'fireworks', '', 'mistral');
        Http::fake([
            'api.fireworks.test/*' => Http::response(['error' => ['message' => 'down']], 503),
            'api.mistral.ai/*' => Http::response($this->ok('from mistral')),
            'example-openai.azure.com/*' => Http::response($this->ok('from azure')),
        ]);

        $answer = MidaProviderFactory::forFeature('triage', ['rateLimitMaxAttempts' => 1, 'sleeper' => fn () => null])
            ->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('from mistral', $answer['content']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'azure'));
    }

    // ---------------------------------------------------------------- FINE --

    public function test_the_fine_reads_on_its_model_with_azure_as_second_read_by_default(): void
    {
        $this->set('fine', 'mistral', 'mistral-large-latest');
        [$first, $second] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);

        $this->assertSame('mistral', $first->name());
        $this->assertSame('mistral-large-latest', $first->model());
        $this->assertSame(AzureOpenAIProvider::class, $second::class);

        config()->set('services.mida.fine_fallback', 'none');
        $this->assertNull(MidaProviderFactory::forFine([], [])[1]);

        config()->set('services.mida.mistral.api_key', '');
        [$first, $second] = MidaProviderFactory::forFine([], []);
        $this->assertSame(AzureOpenAIProvider::class, $first::class, 'no key: the FINE stays on Azure, as before');
        $this->assertNull($second);
    }

    /** LF-101134 — Azure reading: an open provider named in MIDA_FINE_FALLBACK reads again. */
    public function test_with_azure_reading_the_fine_an_open_fallback_reads_again(): void
    {
        // Shipped defaults (provider azure, fallback azure): exactly as before, no second read.
        [$first, $second] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);
        $this->assertSame(AzureOpenAIProvider::class, $first::class);
        $this->assertNull($second);

        config()->set('services.mida.fine_fallback', 'mistral');
        [$first, $second] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);
        $this->assertSame(AzureOpenAIProvider::class, $first::class);
        $this->assertSame('mistral', $second?->name());
        $this->assertSame('mistral-small-latest', $second->model(), 'its own default model (MISTRAL_MODEL)');

        // A typo in the provider still means Azure, and the fallback still applies.
        config()->set('services.mida.fine_provider', 'azzure');
        $this->assertSame('mistral', MidaProviderFactory::forFine([], [])[1]?->name());
        config()->set('services.mida.fine_provider', 'azure');

        foreach (['none', 'azure', '', 'nonsense'] as $value) {
            config()->set('services.mida.fine_fallback', $value);
            $this->assertNull(MidaProviderFactory::forFine([], [])[1], "fallback [{$value}]: Azure alone, as before");
        }

        // No key for the named fallback: no second read (never a provider that cannot answer).
        config()->set('services.mida.fine_fallback', 'mistral');
        config()->set('services.mida.mistral.api_key', '');
        $this->assertNull(MidaProviderFactory::forFine([], [])[1]);
    }

    /** Fireworks chosen but without its key: Azure reads, and an open fallback still backs it. */
    public function test_a_fine_moved_to_azure_for_a_missing_key_keeps_an_open_fallback(): void
    {
        $this->set('fine', 'fireworks', '', 'mistral');
        config()->set('services.mida.fireworks.api_key', '');

        [$first, $second] = MidaProviderFactory::forFine([], []);
        $this->assertSame(AzureOpenAIProvider::class, $first::class);
        $this->assertSame('mistral', $second?->name());

        config()->set('services.mida.fine_fallback', 'fireworks');
        $this->assertNull(MidaProviderFactory::forFine([], [])[1], 'the keyless provider is never the second read either');
    }

    /** @return list<string> */
    private function legNames(object $provider): array
    {
        return $provider instanceof MidaFallbackProvider
            ? array_map(fn ($leg) => $leg->name(), $provider->legs())
            : [$provider->name()];
    }
}
