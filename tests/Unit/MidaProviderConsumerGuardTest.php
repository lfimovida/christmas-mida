<?php

namespace Tests\Unit;

use App\Services\Mida\MidaProviderFactory;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * LF-100059 (H2 of the #761 review) — no AI consumer without a declared
 * provider choice.
 *
 * Scans app/ for every class that injects the MidaProvider contract, builds a
 * provider, or calls a model endpoint itself, and fails when one is missing
 * from MidaProviderFactory::CONSUMERS. The #761 bug was exactly that: three
 * services injected the contract and silently got the chat's provider.
 */
class MidaProviderConsumerGuardTest extends TestCase
{
    /** The providers themselves and the container wiring, not consumers. */
    private const NOT_CONSUMERS = [
        'Services/Mida/AzureOpenAIProvider.php',
        'Services/Mida/FireworksProvider.php',
        'Services/Mida/OpenAiCompatibleProvider.php',
        'Services/Mida/MidaFallbackProvider.php',
        'Services/Mida/MidaProviderFactory.php',
        'Services/Mida/MidaProviderException.php',
        'Services/Mida/Contracts/',
        'Providers/AppServiceProvider.php',
        // LF-1550 — the batch helper only receives the provider its caller
        // (EmailAiSummarizer, ProcessEmailSummarizer) resolved; it builds none.
        'Services/ProcessEmail/EmailSummaryBatcher.php',
    ];

    /** Anything that reaches a model: the contract, a provider, or a raw endpoint. */
    private const AI_MARKERS = [
        '/Contracts\\\\MidaProvider\b(?!Exception)/',
        '/\bnew\s+\\\\?(?:[\w\\\\]*\\\\)?(?:AzureOpenAIProvider|FireworksProvider|OpenAiCompatibleProvider|MidaFallbackProvider)\s*\(/',
        '/MidaProviderFactory::(?:make|forFeature|forConsumer)\s*\(/',
        // LF-1919: openai/v1/realtime — the gpt-realtime client secrets (and calls).
        '#/chat/completions|/embeddings\b|openai/deployments|openai/v1/realtime#',
    ];

    public function test_every_class_that_reaches_a_model_declares_its_provider(): void
    {
        $found = $this->consumersInApp();
        $this->assertNotEmpty($found, 'the scan found nothing — the markers are broken');

        $undeclared = array_values(array_diff($found, array_keys(MidaProviderFactory::CONSUMERS)));
        $this->assertSame([], $undeclared,
            'AI consumers without a provider choice — add them to MidaProviderFactory::CONSUMERS '
            .'(azure_only unless a decision moved that data off Azure)');

        // And the list holds no ghosts: every declared class exists and was found by the scan.
        foreach (array_keys(MidaProviderFactory::CONSUMERS) as $class) {
            $this->assertTrue(class_exists($class), "{$class} does not exist");
            $this->assertContains($class, $found, "{$class} is declared but no longer reaches a model");
        }
    }

    public function test_every_declared_feature_exists(): void
    {
        foreach (MidaProviderFactory::CONSUMERS as $class => $feature) {
            $this->assertArrayHasKey($feature, MidaProviderFactory::FEATURES, $class);
        }

        $this->expectException(\InvalidArgumentException::class);
        MidaProviderFactory::forFeature('a_feature_nobody_declared');
    }

    public function test_an_undeclared_consumer_is_refused_even_with_a_real_provider(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MidaProviderFactory::forConsumer(self::class, new \App\Services\Mida\AzureOpenAIProvider);
    }

    /**
     * LF-1846 — every feature has the three settings in config, and the four older
     * switches plus the new ones are all in FEATURES.
     */
    public function test_every_feature_has_provider_model_and_fallback_settings(): void
    {
        foreach (MidaProviderFactory::FEATURES as $feature => $key) {
            if ($key === null) {
                continue;
            }
            $this->assertNotNull(config($key), "{$feature}: {$key} is not in config/services.php");
            $this->assertNotNull(config('services.mida.'.$feature.'_model'), "{$feature}: model setting");
            $this->assertNotNull(config('services.mida.'.$feature.'_fallback'), "{$feature}: fallback setting");
        }
    }

    /**
     * Consumers whose client is not a chat provider (embeddings, images) and the
     * evals have no code path to another provider yet.
     */
    public function test_azure_only_consumers_never_build_another_provider(): void
    {
        foreach (MidaProviderFactory::CONSUMERS as $class => $feature) {
            if ($feature !== MidaProviderFactory::AZURE_ONLY && ! in_array($feature, MidaProviderFactory::NON_CHAT_FEATURES, true)) {
                continue;
            }
            $source = file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertDoesNotMatchRegularExpression(
                '/FireworksProvider|MidaFallbackProvider|MidaProviderFactory::make\s*\(|forFeature\(\s*\'(?!azure_only)/',
                $source,
                "{$class} is azure_only but can build another provider"
            );
        }
    }

    /** @return list<class-string> */
    private function consumersInApp(): array
    {
        $found = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            foreach (self::NOT_CONSUMERS as $skip) {
                if (str_starts_with($relative, $skip)) {
                    continue 2;
                }
            }
            $source = $file->getContents();
            foreach (self::AI_MARKERS as $marker) {
                if (preg_match($marker, $source)) {
                    preg_match('/^namespace\s+([\w\\\\]+);/m', $source, $ns);
                    preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $cls);
                    $this->assertNotEmpty($cls, "{$relative} reaches a model but declares no class");
                    $found[] = $ns[1].'\\'.$cls[1];

                    continue 2;
                }
            }
        }
        sort($found);

        return $found;
    }
}
