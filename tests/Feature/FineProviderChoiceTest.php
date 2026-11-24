<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\FireworksProvider;
use App\Services\Mida\MidaProviderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100612 (decisão André, 04/11; omissão Azure desde 05/11) — com
 * MIDA_FINE_PROVIDER=fireworks a FINE lê-se no Fireworks (DeepSeek V4.1 Flash), com limite de resposta e tempo próprios; quando o
 * Fireworks falha (resposta cortada, erro HTTP, tempo esgotado, JSON inválido)
 * a mesma leitura repete-se no Azure. MIDA_FINE_PROVIDER=azure (a omissão), ou sem
 * chave do Fireworks, é o Azure de antes. fine_extractions.ai_provider guarda quem leu.
 */
class FineProviderChoiceTest extends TestCase
{
    use RefreshDatabase;

    private const FIREWORKS = 'api.fireworks.ai/*';

    private const AZURE = 'example.openai.azure.com/*';

    private const FINE_JSON = '{"fields":{"mutuante":{"value":"Banco Teste","confidence":0.9},"montante_credito":{"value":150000,"confidence":0.9},"prazo_meses":{"value":360,"confidence":0.9},"prestacao":{"value":624.34,"confidence":0.9}}}';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mida.azure.endpoint' => 'https://example.openai.azure.com',
            'services.mida.azure.api_key' => 'test-key',
            'services.mida.azure.deployment' => 'gpt-test',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.mida.fireworks.api_key' => 'fw-test-key',
            'services.mida.fireworks.base_url' => 'https://api.fireworks.ai/inference/v1',
            'services.mida.fireworks.model' => 'accounts/fireworks/models/deepseek-v4p1-flash',
            'services.mida.fine_provider' => 'fireworks',
            'services.fine.max_tokens' => 4000,
            'services.fine.fireworks_max_tokens' => 12000,
            'services.fine.fireworks_timeout_seconds' => 60,
            'services.fine.request_timeout_seconds' => 150,
            'services.fine.tokens_per_minute' => 0,
            'services.fine.ocr_enabled' => false,
        ]);
    }

    private static function ok(string $content = self::FINE_JSON, string $finish = 'stop')
    {
        return Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => $finish]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150],
        ]);
    }

    /** A readable FINE text through a pdftotext stub; $pages pages split by form feeds. */
    private function stubPdf(int $pages = 1, int $charsPerPage = 0): string
    {
        $dir = sys_get_temp_dir() . '/fine_provider_' . uniqid();
        mkdir($dir);
        $page = 'FINE Ficha de Informação Normalizada Europeia. Mutuante: Banco Teste. Montante do empréstimo 150 000 euros, '
            . 'prazo de 360 meses, TAN 2,9 %, spread 0,05 %, indexante Euribor a 12 meses, prestação de 624,34 euros por mês. ';
        if ($charsPerPage > 0) {
            $page = str_pad($page, $charsPerPage, 'taxa de juro do crédito para o mutuário. ');
        }
        file_put_contents($dir . '/text.txt', implode("\f", array_fill(0, $pages, $page)));
        file_put_contents($dir . '/pdftotext.sh', "#!/bin/bash\ncat " . escapeshellarg($dir . '/text.txt') . "\n");
        chmod($dir . '/pdftotext.sh', 0755);
        config(['services.fine.pdftotext_bin' => $dir . '/pdftotext.sh']);
        file_put_contents($dir . '/in.pdf', '%PDF-1.4 dummy');

        return $dir . '/in.pdf';
    }

    /** @return array{fireworks: list<array>, azure: list<array>} the request bodies per provider */
    private function sent(): array
    {
        $out = ['fireworks' => [], 'azure' => []];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            $out[str_contains($request->url(), 'fireworks.ai') ? 'fireworks' : 'azure'][] = $request->data();
        }

        return $out;
    }

    public function test_fireworks_reads_the_fine_by_default_with_its_own_output_limit(): void
    {
        Http::fake([self::FIREWORKS => self::ok(), self::AZURE => self::ok()]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('fireworks', $result['ai_provider']);
        $this->assertEquals(150000, $result['extracted']['montante_credito']['value'] ?? null);
        $sent = $this->sent();
        $this->assertCount(1, $sent['fireworks']);
        $this->assertCount(0, $sent['azure'], 'o Azure só lê quando o Fireworks falha');
        $this->assertSame(12000, $sent['fireworks'][0]['max_tokens'], 'o limite próprio do Fireworks, não o FINE_MAX_TOKENS do Azure');
        $this->assertSame('accounts/fireworks/models/deepseek-v4p1-flash', $sent['fireworks'][0]['model']);
        $this->assertSame(['type' => 'json_object'], $sent['fireworks'][0]['response_format']);
    }

    public function test_the_shipped_default_is_azure_even_with_an_empty_env(): void
    {
        $orig = getenv('MIDA_FINE_PROVIDER');
        try {
            foreach ([null, ''] as $value) {
                if ($value === null) {
                    unset($_ENV['MIDA_FINE_PROVIDER'], $_SERVER['MIDA_FINE_PROVIDER']);
                    putenv('MIDA_FINE_PROVIDER');
                } else {
                    $_ENV['MIDA_FINE_PROVIDER'] = $_SERVER['MIDA_FINE_PROVIDER'] = $value;
                    putenv('MIDA_FINE_PROVIDER=' . $value);
                }
                $config = require config_path('services.php');
                // André 05/11: Azure por omissão (mais rápido nas FINEs reais); o
                // Fireworks liga-se com MIDA_FINE_PROVIDER=fireworks.
                $this->assertSame('azure', $config['mida']['fine_provider']);
                $this->assertSame(12000, $config['fine']['fireworks_max_tokens']);
                $this->assertSame(60, $config['fine']['fireworks_timeout_seconds']);
            }
        } finally {
            unset($_ENV['MIDA_FINE_PROVIDER'], $_SERVER['MIDA_FINE_PROVIDER']);
            $orig === false ? putenv('MIDA_FINE_PROVIDER') : putenv('MIDA_FINE_PROVIDER=' . $orig);
        }
    }

    public function test_the_fireworks_call_has_a_60_second_timeout_and_one_attempt(): void
    {
        [$provider, $fallback] = $this->providersOf(app(FineExtractionService::class));

        $this->assertInstanceOf(FireworksProvider::class, $provider);
        $this->assertSame(60, $this->prop($provider, 'requestTimeoutSeconds'));
        $this->assertSame(1, $this->prop($provider, 'rateLimitMaxAttempts'));
        $this->assertInstanceOf(AzureOpenAIProvider::class, $fallback);
        $this->assertNotInstanceOf(FireworksProvider::class, $fallback);
        $this->assertSame(4000, $this->prop($fallback, 'maxTokens'), 'o Azure fica com o FINE_MAX_TOKENS de sempre');
        $this->assertSame(150, $this->prop($fallback, 'requestTimeoutSeconds'));
    }

    // ------------------------------------------- LF-101134: Azure first --

    private const MISTRAL = 'api.mistral.ai/*';

    /** Azure reads the FINE; Mistral is MIDA_FINE_FALLBACK (André 23/11). */
    private function azureFirstMistralSecond(): void
    {
        config([
            'services.mida.fine_provider' => 'azure',
            'services.mida.fine_fallback' => 'mistral',
            'services.mida.mistral.api_key' => 'mistral-test-key',
            'services.mida.mistral.base_url' => 'https://api.mistral.ai/v1',
            'services.mida.mistral.model' => 'mistral-medium-latest',
            // One Azure attempt: the retries before giving up are the provider's own, tested elsewhere.
            'services.fine.rate_limit_max_attempts' => 1,
            'services.fine.rate_limit_budget_seconds' => 0,
        ]);
    }

    /** @return array{azure: int, mistral: int, fireworks: int} */
    private function calls(): array
    {
        $n = ['azure' => 0, 'mistral' => 0, 'fireworks' => 0];
        foreach (Http::recorded() as [$request]) {
            $url = $request->url();
            $n[str_contains($url, 'mistral.ai') ? 'mistral' : (str_contains($url, 'fireworks.ai') ? 'fireworks' : 'azure')]++;
        }

        return $n;
    }

    public function test_azure_answering_never_calls_the_fallback(): void
    {
        $this->azureFirstMistralSecond();
        Http::fake([self::AZURE => self::ok(), self::MISTRAL => self::ok(), self::FIREWORKS => self::ok()]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure', $result['ai_provider']);
        $this->assertSame(['azure' => 1, 'mistral' => 0, 'fireworks' => 0], $this->calls());
    }

    public static function azureFailures(): array
    {
        return [
            '5xx' => [fn () => Http::response(['error' => ['message' => 'internal']], 503)],
            '429' => [fn () => Http::response(['error' => ['message' => 'rate limited']], 429, ['Retry-After' => '30'])],
            'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 150001 milliseconds')],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('azureFailures')]
    public function test_an_azure_failure_is_read_again_on_the_fallback(\Closure $azure): void
    {
        $this->azureFirstMistralSecond();
        Http::fake(function (Request $request) use ($azure) {
            return str_contains($request->url(), 'mistral.ai') ? self::ok() : $azure();
        });

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('mistral_fallback', $result['ai_provider']);
        $this->assertEquals(150000, $result['extracted']['montante_credito']['value'] ?? null);
        $this->assertSame(1, $this->calls()['mistral']);
        $mistral = collect(Http::recorded())->first(fn ($pair) => str_contains($pair[0]->url(), 'mistral.ai'))[0]->data();
        $this->assertSame('mistral-medium-latest', $mistral['model']);
        $this->assertSame(12000, $mistral['max_tokens'], 'the open-provider options, not the Azure ones');
    }

    /**
     * LF-101134 a1 (t40, MED) — FINE_TOKENS_PER_MINUTE is the slice of AZURE's
     * deployment. Azure gets a 429 on part 1 (its window is full: the very case
     * the fallback is for), so Mistral reads part 1 again and parts 2 and 3:
     * none of them waits for, or reserves in, Azure's window. Before the fix
     * every Mistral part was paced like an Azure one (~60 s each, or the FINE
     * stopped half read at the deadline).
     */
    public function test_after_an_azure_429_the_mistral_parts_are_not_paced_by_azures_quota(): void
    {
        $this->azureFirstMistralSecond();
        config(['services.fine.tokens_per_minute' => 1500, 'services.fine.chunk_max_chars' => 1000,
            'services.fine.skip_repayment_tables' => false, 'services.fine.part_min_seconds' => 0,
            'services.fine.total_budget_seconds' => 0]);
        \Illuminate\Support\Facades\Cache::forget('fine:tokens-per-minute-window');
        Http::fake(function (Request $request) {
            return str_contains($request->url(), 'mistral.ai')
                ? self::ok()
                : Http::response(['error' => ['message' => 'rate limited']], 429, ['Retry-After' => '30']);
        });
        $sleeps = new \ArrayObject();
        [$provider, $fallback] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);
        $this->assertSame(['azure', 'mistral'], [$provider->name(), $fallback?->name()]);
        $service = new FineExtractionService($provider, new FineFieldMapper(), fn (float $s) => $sleeps->append($s), $fallback);

        $result = $service->extractFromPdf($this->stubPdf(pages: 3, charsPerPage: 900));

        $this->assertSame('mistral_fallback', $result['ai_provider']);
        $this->assertSame(3, $result['coverage']['parts_read'] ?? null, 'every part was read');
        // Azure's own 429 retries on part 1 are the provider's (tested elsewhere); Mistral reads all three.
        $this->assertSame(3, $this->calls()['mistral']);
        $this->assertSame([], $sleeps->getArrayCopy(), 'no FINE_TOKENS_PER_MINUTE wait while Mistral reads');
        $window = (array) \Illuminate\Support\Facades\Cache::get('fine:tokens-per-minute-window', []);
        $this->assertCount(1, $window, 'only the Azure attempt of part 1 sits in Azure\'s window');
    }

    public function test_without_the_env_an_azure_failure_is_still_the_error(): void
    {
        config(['services.mida.fine_provider' => 'azure', 'services.mida.fine_fallback' => 'azure',
            'services.mida.mistral.api_key' => 'mistral-test-key', 'services.fine.rate_limit_max_attempts' => 1]);
        Http::fake([self::AZURE => Http::response(['error' => ['message' => 'internal']], 503), self::MISTRAL => self::ok()]);

        try {
            app(FineExtractionService::class)->extractFromPdf($this->stubPdf());
            $this->fail('the Azure error must reach the caller, as before LF-101134');
        } catch (\Throwable $e) {
            $this->assertSame(0, $this->calls()['mistral']);
        }
    }

    public function test_a_cut_fireworks_answer_is_read_again_on_azure(): void
    {
        Http::fake([
            self::FIREWORKS => self::ok('{"fields":{"montante_cred', 'length'),
            self::AZURE => self::ok(),
        ]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $sent = $this->sent();
        $this->assertCount(1, $sent['fireworks']);
        $this->assertCount(1, $sent['azure']);
        $this->assertSame(4000, $sent['azure'][0]['max_tokens']);
        $this->assertSame($sent['fireworks'][0]['messages'], $sent['azure'][0]['messages'], 'a MESMA leitura');
    }

    public function test_a_fireworks_http_error_is_read_again_on_azure(): void
    {
        Http::fake([
            self::FIREWORKS => Http::response(['error' => ['message' => 'internal']], 500),
            self::AZURE => self::ok(),
        ]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertCount(1, $this->sent()['azure']);
    }

    public function test_a_fireworks_429_does_not_wait_and_goes_to_azure(): void
    {
        Http::fake([
            self::FIREWORKS => Http::response(['error' => ['message' => 'rate limited']], 429, ['Retry-After' => '30']),
            self::AZURE => self::ok(),
        ]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertCount(1, $this->sent()['fireworks'], 'uma só tentativa no Fireworks');
    }

    public function test_a_fireworks_timeout_is_read_again_on_azure(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'fireworks.ai')) {
                throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds');
            }

            return self::ok();
        });

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertCount(1, $this->sent()['azure']);
    }

    public function test_an_invalid_fireworks_json_is_read_again_on_azure(): void
    {
        Http::fake([
            self::FIREWORKS => self::ok('isto não é JSON nenhum'),
            self::AZURE => self::ok(),
        ]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertCount(1, $this->sent()['azure']);
    }

    public function test_a_document_that_is_not_a_fine_does_not_go_to_azure(): void
    {
        // Um JSON válido sem nenhum campo-chave é uma resposta, não uma falha do Fireworks.
        Http::fake([self::FIREWORKS => self::ok('{"fields":{"mutuante":{"value":null,"confidence":0}}}'), self::AZURE => self::ok()]);

        $service = app(FineExtractionService::class);
        try {
            $service->extractFromPdf($this->stubPdf());
            $this->fail('expected NOT_A_FINE');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::NOT_A_FINE_MESSAGE, $e->getMessage());
        }
        $this->assertCount(0, $this->sent()['azure']);
        $this->assertSame('fireworks', $service->providerUsed());
    }

    public function test_when_both_fail_the_azure_error_reaches_the_gc(): void
    {
        Http::fake([
            self::FIREWORKS => self::ok('{"fields":', 'length'),
            self::AZURE => self::ok('{"fields":', 'length'),
        ]);

        $service = app(FineExtractionService::class);
        try {
            $service->extractFromPdf($this->stubPdf());
            $this->fail('expected the truncation error');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::TRUNCATED_MESSAGE, $e->getMessage());
        }
        $this->assertSame('azure_fallback', $service->providerUsed());
        $this->assertCount(1, $this->sent()['azure'], 'o Azure lê uma vez, não em ciclo');
    }

    public function test_the_azure_flag_forces_azure(): void
    {
        config(['services.mida.fine_provider' => 'azure']);
        Http::fake([self::FIREWORKS => self::ok(), self::AZURE => self::ok()]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure', $result['ai_provider']);
        $this->assertCount(0, $this->sent()['fireworks']);
        [$provider, $fallback] = $this->providersOf(app(FineExtractionService::class));
        $this->assertNotInstanceOf(FireworksProvider::class, $provider);
        $this->assertNull($fallback);
    }

    public function test_without_a_fireworks_key_the_fine_goes_to_azure(): void
    {
        config(['services.mida.fireworks.api_key' => '']);
        Http::fake([self::FIREWORKS => self::ok(), self::AZURE => self::ok()]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf());

        $this->assertSame('azure', $result['ai_provider']);
        $this->assertCount(0, $this->sent()['fireworks']);
    }

    public function test_without_azure_configured_a_fireworks_failure_is_the_error(): void
    {
        config(['services.mida.azure.endpoint' => '', 'services.mida.azure.api_key' => '']);
        Http::fake([self::FIREWORKS => self::ok('{"fields":', 'length')]);

        $this->expectExceptionMessage(FineExtractionService::TRUNCATED_MESSAGE);
        app(FineExtractionService::class)->extractFromPdf($this->stubPdf());
    }

    public function test_the_factory_declares_the_fine_on_its_own_switch(): void
    {
        $this->assertSame('fine', MidaProviderFactory::CONSUMERS[FineExtractionService::class]);
        $this->assertSame('services.mida.fine_provider', MidaProviderFactory::FEATURES['fine']);
        // The report about the FINE did not move with it (LF-1846: its own feature, Azure by default).
        $this->assertSame('fine_report', MidaProviderFactory::CONSUMERS[\App\Services\Fine\FineReportWriter::class]);
        $this->assertSame('azure', MidaProviderFactory::settings('fine_report')['provider']);
    }

    /**
     * The FINE_TOKENS_PER_MINUTE slice is Azure's quota: a long FINE read by
     * Fireworks never waits for it. The same FINE on Azure does (so the check
     * is not vacuous), and after a fallback the Azure parts are paced again.
     */
    public function test_no_per_minute_wait_while_fireworks_reads(): void
    {
        config(['services.fine.tokens_per_minute' => 1500, 'services.fine.chunk_max_chars' => 1000,
            'services.fine.skip_repayment_tables' => false, 'services.fine.part_min_seconds' => 0,
            'services.fine.total_budget_seconds' => 0]);
        Http::fake([self::FIREWORKS => self::ok(), self::AZURE => self::ok()]);
        $pdf = $this->stubPdf(pages: 3, charsPerPage: 900);

        $run = function (array $options) use ($pdf): array {
            $sleeps = new \ArrayObject();
            \Illuminate\Support\Facades\Cache::forget('fine:tokens-per-minute-window');
            [$provider, $fallback] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);
            $service = new FineExtractionService($options['fireworks'] ? $provider : $fallback, new FineFieldMapper(),
                fn (float $s) => $sleeps->append($s), $options['fireworks'] ? $fallback : null);
            $result = $service->extractFromPdf($pdf);
            $this->assertSame(3, $result['coverage']['parts_read'] ?? null, 'the three parts were read');

            return [$result, $sleeps->getArrayCopy()];
        };

        [$fw, $fwSleeps] = $run(['fireworks' => true]);
        $this->assertSame('fireworks', $fw['ai_provider']);
        $this->assertSame([], $fwSleeps, 'no FINE_TOKENS_PER_MINUTE wait on Fireworks');

        [$az, $azSleeps] = $run(['fireworks' => false]);
        $this->assertSame('azure', $az['ai_provider']);
        $this->assertNotEmpty($azSleeps, 'the same FINE on Azure is paced');
    }

    public function test_after_a_fallback_the_later_parts_stay_on_azure(): void
    {
        config(['services.fine.chunk_max_chars' => 1000, 'services.fine.skip_repayment_tables' => false,
            'services.fine.part_min_seconds' => 0, 'services.fine.total_budget_seconds' => 0]);
        Http::fake([
            self::FIREWORKS => self::ok('{"fields":', 'length'),
            self::AZURE => self::ok(),
        ]);

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf(pages: 3, charsPerPage: 900));

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $sent = $this->sent();
        $this->assertCount(1, $sent['fireworks'], 'only part 1 tried Fireworks');
        $this->assertCount(3, $sent['azure']);
    }

    /**
     * Review #879 (MED) — a part's duration is the call that answered, not the
     * failed Fireworks attempt before it: otherwise partSeconds() thinks every
     * part takes as long as the timeout and later parts are skipped.
     * Fireworks fails after 6.5 s on part 1; with a 12 s budget the old
     * duration (6.5 s + 6.5 s > 12) dropped part 2, the real one (~0 s) reads it.
     */
    public function test_a_slow_fireworks_failure_does_not_skip_the_next_part(): void
    {
        config(['services.fine.chunk_max_chars' => 1000, 'services.fine.skip_repayment_tables' => false,
            'services.fine.part_min_seconds' => 0, 'services.fine.total_budget_seconds' => 12]);
        $fireworksCalls = new \ArrayObject();
        Http::fake(function (Request $request) use ($fireworksCalls) {
            if (str_contains($request->url(), 'fireworks.ai')) {
                $fireworksCalls->append(1);
                usleep(6_500_000);
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return self::ok();
        });

        $result = app(FineExtractionService::class)->extractFromPdf($this->stubPdf(pages: 2, charsPerPage: 900));

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertSame(2, $result['coverage']['parts_read'], 'part 2 was still read');
        $this->assertCount(1, $fireworksCalls, 'only part 1 tried Fireworks');
        $this->assertCount(2, $this->sent()['azure']);
    }

    /**
     * Review #879 (MED) — the Azure deployment is shared: when Fireworks fails
     * and Azure reads part 1, that read takes its FINE_TOKENS_PER_MINUTE slot,
     * so part 2 waits for the window (one wait). Before the fix part 1 reserved
     * nothing and part 2 went straight in (no wait).
     */
    public function test_the_azure_retry_of_a_part_takes_its_per_minute_reservation(): void
    {
        config(['services.fine.tokens_per_minute' => 1500, 'services.fine.chunk_max_chars' => 1000,
            'services.fine.skip_repayment_tables' => false, 'services.fine.part_min_seconds' => 0,
            'services.fine.total_budget_seconds' => 0]);
        \Illuminate\Support\Facades\Cache::forget('fine:tokens-per-minute-window');
        Http::fake([self::FIREWORKS => self::ok('{"fields":', 'length'), self::AZURE => self::ok()]);
        $sleeps = new \ArrayObject();
        [$provider, $fallback] = MidaProviderFactory::forFine(['maxTokens' => 4000], ['maxTokens' => 12000]);
        $service = new FineExtractionService($provider, new FineFieldMapper(), fn (float $s) => $sleeps->append($s), $fallback);

        $result = $service->extractFromPdf($this->stubPdf(pages: 2, charsPerPage: 900));

        $this->assertSame('azure_fallback', $result['ai_provider']);
        $this->assertSame(2, $result['coverage']['parts_read']);
        $this->assertCount(1, $sleeps, 'part 2 waited for the slot that the Azure retry of part 1 reserved');
    }

    /** Review #879 (LOW) — the failed Fireworks time does not eat the 90 s window for the images after OCR. */
    public function test_the_failed_fireworks_time_does_not_count_against_the_images_window(): void
    {
        config(['services.fine.vision_after_ocr_seconds' => 90]);
        $service = app(FineExtractionService::class);
        $check = new \ReflectionMethod($service, 'assertTimeForImages');
        $wasted = new \ReflectionProperty($service, 'wastedSeconds');

        $wasted->setValue($service, 60.0);
        $check->invoke($service, microtime(true) - 120); // 120 s elapsed, 60 of them a failed Fireworks call
        $this->addToAssertionCount(1);

        $wasted->setValue($service, 0.0);
        $this->expectExceptionMessage(FineExtractionService::UNREADABLE_PDF_MESSAGE);
        $check->invoke($service, microtime(true) - 120);
    }

    /** Review #879 (LOW) — a failure before any model call records no provider. */
    public function test_a_failure_before_any_model_call_records_no_provider(): void
    {
        Http::fake();
        $dir = sys_get_temp_dir() . '/fine_provider_fail_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/pdftotext.sh', "#!/bin/bash\nexit 1\n");
        chmod($dir . '/pdftotext.sh', 0755);
        config(['services.fine.pdftotext_bin' => $dir . '/pdftotext.sh']);
        [$gc, $proposal] = $this->process();

        $this->actingAs($gc)->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ])->assertStatus(422);

        $row = FineExtraction::sole();
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->ai_provider);
        Http::assertNothingSent();
    }

    public function test_the_prompt_says_which_instalment_to_read(): void
    {
        $prompt = (new \ReflectionMethod(FineExtractionService::class, 'systemPrompt'))->invoke(app(FineExtractionService::class));

        // LF-100612 (André, 05/11): the instalment is read WITH the stamp duty on the interest.
        $this->assertStringContainsString('COM o Imposto do Selo sobre os juros', $prompt);
        $this->assertStringContainsString('usa a segunda (a com imposto)', $prompt);
        $this->assertStringNotContainsString('SEM o Imposto do Selo', $prompt);
        $this->assertStringNotContainsString('usa a primeira', $prompt);
    }

    public function test_the_analysis_records_which_provider_read_the_fine(): void
    {
        Http::fake([
            self::FIREWORKS => Http::sequence()->push(['error' => ['message' => 'x']], 500)->pushResponse(self::ok()),
            self::AZURE => self::ok(),
        ]);
        $this->stubPdf();
        [$gc, $proposal] = $this->process();

        $this->actingAs($gc)->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ])->assertOk();
        $this->actingAs($gc)->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ])->assertOk();

        $this->assertSame(['azure_fallback', 'fireworks'], FineExtraction::orderBy('id')->pluck('ai_provider')->all());
    }

    public function test_a_failed_analysis_records_who_failed(): void
    {
        Http::fake([self::FIREWORKS => self::ok('{"fields":', 'length'), self::AZURE => Http::response(['error' => ['message' => 'x']], 500)]);
        $this->stubPdf();
        [$gc, $proposal] = $this->process();

        $this->actingAs($gc)->postJson(route('process.analyze-fine', $proposal->id), [
            'fine' => UploadedFile::fake()->create('fine.pdf', 10, 'application/pdf'),
        ])->assertStatus(422);

        $row = FineExtraction::sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame('azure_fallback', $row->ai_provider);
    }

    /** @return array{0: User, 1: Proposal} */
    private function process(): array
    {
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config(['services.fine.enabled' => true]);
        Storage::fake('private');

        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');
        $creator = User::factory()->create();
        $creator->assignRole('Consultant');
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first() ?? tap(new ProposalStatus(), fn ($s) => $s->forceFill([
            'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
        ])->save());
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $creator->id,
            'credit_manager_id' => $gc->id, 'stage' => 'Novo', 'priority' => 'media',
        ]);

        return [$gc, $proposal];
    }

    /** @return array{0: mixed, 1: mixed} */
    private function providersOf(FineExtractionService $service): array
    {
        return [$this->prop($service, 'provider'), $this->prop($service, 'fallbackProvider')];
    }

    private function prop(object $object, string $name): mixed
    {
        $class = new \ReflectionClass($object);
        while (! $class->hasProperty($name) && $class->getParentClass()) {
            $class = $class->getParentClass();
        }

        return $class->getProperty($name)->getValue($object);
    }
}
