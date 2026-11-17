<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Regression guards (MED-4) for the HIGH root-cause bugs folded into the
 * pdftotext-fallback PR (#184):
 *
 *  (a) A present-but-empty `FINE_PDFTOTEXT_BIN` env — how docker-compose passes
 *      an unset var — must still resolve to the `pdftotext` binary on PATH, at
 *      the CONFIG resolution point. NB: FineExtractionService::pdfToText() has its
 *      OWN `?: 'pdftotext'` guard that would mask a config that wrongly resolved
 *      to "", so we assert the config value directly rather than through the
 *      service.
 *
 *  (b) pdftotext emits one FORM FEED (\x0C) per page, so a scanned / no-text-layer
 *      PDF yields text that is only \x0C characters. It must never reach the model
 *      as text (that billed a gpt-4o call that returned every field blank). Since
 *      LF-100447 such a PDF is read as page images (FineVisionFallbackTest); here
 *      the page conversion fails, so the GC gets the «sem texto legível» message
 *      and the provider is NEVER called.
 *
 *  (c) A present-but-empty `FINE_LOW_CONFIDENCE_THRESHOLD` is the same trap on the
 *      same config block, but it fails silently instead of loudly: `(float) ""` is
 *      0.0, no confidence is ever below it, and the "Rever" flag the GC relies on
 *      dies without a single error. It cannot be rescued downstream either — the
 *      controller ships the 0.0 as a real number and Detail.jsx's `?? 0.7` only
 *      catches null/undefined — so it too must be asserted at the config level.
 */
class FineExtractionGuardsTest extends TestCase
{
    /** A MidaProvider that counts how many times chat() is invoked. */
    private function countingProvider(): object
    {
        return new class implements MidaProvider {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                return [
                    'content' => '{"fields":{}}',
                    'tool_calls' => [],
                    'finish_reason' => 'stop',
                    'prompt_tokens' => 0,
                    'completion_tokens' => 0,
                    'total_tokens' => 0,
                ];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    /**
     * Re-evaluate config/services.php with $var present but empty across every
     * adapter env() reads from — reproducing docker-compose's `VAR: ${VAR}`
     * expanding to "" when the var is unset — and return the resolved `fine`
     * block. Asserting here hits the RESOLUTION point, not the cached config.
     */
    private function fineConfigWithEmptyEnv(string $var): array
    {
        $orig = [
            'env' => $_ENV[$var] ?? null,
            'server' => $_SERVER[$var] ?? null,
            'getenv' => getenv($var),
        ];

        try {
            $_ENV[$var] = '';
            $_SERVER[$var] = '';
            putenv("$var=");

            return (require config_path('services.php'))['fine'];
        } finally {
            // Restore every adapter to its original state.
            if ($orig['env'] === null) {
                unset($_ENV[$var]);
            } else {
                $_ENV[$var] = $orig['env'];
            }
            if ($orig['server'] === null) {
                unset($_SERVER[$var]);
            } else {
                $_SERVER[$var] = $orig['server'];
            }
            if ($orig['getenv'] === false) {
                putenv($var);
            } else {
                putenv("$var=" . $orig['getenv']);
            }
        }
    }

    public function test_empty_pdftotext_bin_env_resolves_to_pdftotext_at_config_level(): void
    {
        $this->assertSame(
            'pdftotext',
            $this->fineConfigWithEmptyEnv('FINE_PDFTOTEXT_BIN')['pdftotext_bin'],
            'An empty FINE_PDFTOTEXT_BIN must fall back to the pdftotext binary on PATH, not "".'
        );
    }

    public function test_empty_low_confidence_threshold_env_resolves_to_the_default_at_config_level(): void
    {
        $threshold = $this->fineConfigWithEmptyEnv('FINE_LOW_CONFIDENCE_THRESHOLD')['low_confidence_threshold'];

        $this->assertSame(
            0.7,
            $threshold,
            'An empty FINE_LOW_CONFIDENCE_THRESHOLD must fall back to 0.7, not 0.0.'
        );
        // The failure mode is silent, so pin it explicitly: at 0.0 no confidence is
        // ever below the threshold, and the GC's "Rever" flag never fires again.
        $this->assertGreaterThan(0.0, $threshold, 'A 0.0 threshold silently disables the low-confidence flag.');
    }

    /**
     * LF-100211 (R1): o Azure desconta `max_tokens` da quota por minuto antes
     * de responder — 16000 fazia uma única FINE passar os 30k TPM. O limite por
     * omissão é 4000, também com a env presente-mas-vazia.
     */
    public function test_empty_max_tokens_env_resolves_to_4000_at_config_level(): void
    {
        $fine = $this->fineConfigWithEmptyEnv('FINE_MAX_TOKENS');

        $this->assertSame(4000, $fine['max_tokens']);
        $this->assertSame(120, $this->fineConfigWithEmptyEnv('FINE_RATE_LIMIT_BUDGET_SECONDS')['rate_limit_budget_seconds']);
        $this->assertSame(5, $this->fineConfigWithEmptyEnv('FINE_RATE_LIMIT_MAX_ATTEMPTS')['rate_limit_max_attempts']);
    }

    /**
     * LF-1524 — as definições da leitura da FINE toda, com a env
     * presente-mas-vazia (docker-compose), caem nos valores por omissão.
     */
    public function test_read_everything_settings_with_empty_env_resolve_to_the_defaults(): void
    {
        $this->assertSame(150000, $this->fineConfigWithEmptyEnv('FINE_CHUNK_MAX_CHARS')['chunk_max_chars']);
        // Antes, (int) "" dava 0 = sem limite nenhum; agora o limite de segurança.
        $this->assertSame(1500000, $this->fineConfigWithEmptyEnv('FINE_MAX_CHARS')['max_chars']);
        $this->assertTrue($this->fineConfigWithEmptyEnv('FINE_SKIP_REPAYMENT_TABLES')['skip_repayment_tables']);
        $this->assertSame(240, $this->fineConfigWithEmptyEnv('FINE_TOTAL_BUDGET_SECONDS')['total_budget_seconds']);
        $this->assertSame(30, $this->fineConfigWithEmptyEnv('FINE_PART_MIN_SECONDS')['part_min_seconds']);
        $this->assertSame(100000, $this->fineConfigWithEmptyEnv('FINE_TOKENS_PER_MINUTE')['tokens_per_minute']);
        $this->assertSame(3.0, $this->fineConfigWithEmptyEnv('FINE_CHARS_PER_TOKEN')['chars_per_token']);
        $this->assertSame(40, $this->fineConfigWithEmptyEnv('FINE_MAX_UPLOAD_MB')['max_upload_mb']);
        $this->assertSame(30, $this->fineConfigWithEmptyEnv('FINE_OCR_BATCH_PAGES')['ocr_batch_pages']);
        $this->assertSame(150, $this->fineConfigWithEmptyEnv('FINE_OCR_TOTAL_BUDGET_SECONDS')['ocr_total_budget_seconds']);
    }

    /**
     * LF-100447 — as definições da leitura por imagem, com a env
     * presente-mas-vazia (docker-compose), caem nos valores por omissão; e a
     * FINE recebe um provider com o tempo limite dela, não os 60 s da Mida.
     */
    public function test_vision_settings_with_empty_env_resolve_to_the_defaults(): void
    {
        $this->assertSame('pdftoppm', $this->fineConfigWithEmptyEnv('FINE_PDFTOPPM_BIN')['pdftoppm_bin']);
        // LF-1524 — 200, o limite de segurança (era 30, e as páginas 31+ perdiam-se).
        $this->assertSame(200, $this->fineConfigWithEmptyEnv('FINE_VISION_MAX_PAGES')['vision_max_pages']);
        $this->assertSame(1024, $this->fineConfigWithEmptyEnv('FINE_VISION_SCALE_TO')['vision_scale_to']);
        $this->assertSame(150, $this->fineConfigWithEmptyEnv('FINE_REQUEST_TIMEOUT_SECONDS')['request_timeout_seconds']);
        $this->assertSame(6, $this->fineConfigWithEmptyEnv('FINE_VISION_MAX_PAGES_PER_PART')['vision_max_pages_per_part']);

        config(['services.fine.request_timeout_seconds' => 137]);
        $service = app(FineExtractionService::class);
        $provider = (new \ReflectionProperty($service, 'provider'))->getValue($service);
        $this->assertSame(137, (new \ReflectionProperty($provider, 'requestTimeoutSeconds'))->getValue($provider));
        // Âncora: a Mida continua sem tempo limite próprio (60 s).
        $mida = app(MidaProvider::class);
        $this->assertNull((new \ReflectionProperty($mida, 'requestTimeoutSeconds'))->getValue($mida));
    }

    /** Revisão L-9: um 0 explícito desliga a espera (com `?:` virava 120/5). */
    public function test_an_explicit_zero_switches_the_rate_limit_wait_off(): void
    {
        foreach (['FINE_RATE_LIMIT_BUDGET_SECONDS' => 'rate_limit_budget_seconds', 'FINE_RATE_LIMIT_MAX_ATTEMPTS' => 'rate_limit_max_attempts'] as $var => $key) {
            $orig = getenv($var);
            try {
                $_ENV[$var] = '0';
                $_SERVER[$var] = '0';
                putenv("$var=0");
                $this->assertSame(0, (require config_path('services.php'))['fine'][$key], $var);
            } finally {
                unset($_ENV[$var], $_SERVER[$var]);
                $orig === false ? putenv($var) : putenv("$var=" . $orig);
            }
        }
    }

    public function test_form_feed_only_pdf_hits_sem_ocr_guard_without_calling_the_provider(): void
    {
        $dir = sys_get_temp_dir() . '/fine_ocr_' . uniqid();
        mkdir($dir);

        // pdftotext on a scanned PDF emits nothing but one form feed per page.
        $fixture = $dir . '/text.txt';
        file_put_contents($fixture, "\x0c\x0c\x0c");

        $stub = $dir . '/pdftotext.sh';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($fixture) . "\n");
        chmod($stub, 0755);
        config(['services.fine.pdftotext_bin' => $stub]);
        // LF-100447: a dummy PDF has no pages for pdftoppm either.
        config(['services.fine.pdftoppm_bin' => '/bin/false']);

        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        $provider = $this->countingProvider();
        $service = new FineExtractionService($provider, new FineFieldMapper());

        try {
            $service->extractFromPdf($pdf);
            $this->fail('Expected a RuntimeException for a form-feed-only (scanned, no OCR) PDF whose pages cannot be rendered.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }

        $this->assertSame(0, $provider->calls, 'The provider must NOT be billed for a text-free FINE.');
    }
}
