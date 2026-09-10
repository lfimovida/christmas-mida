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
 *      PDF yields text that is only \x0C characters. PHP's default trim() charlist
 *      omits \x0C, so the "documento digitalizado sem OCR" guard must trim \x0C
 *      explicitly — otherwise it bills a gpt-4o call and marks the extraction
 *      completed with every field blank. We assert the guard fires (RuntimeException)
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

        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        $provider = $this->countingProvider();
        $service = new FineExtractionService($provider, new FineFieldMapper());

        try {
            $service->extractFromPdf($pdf);
            $this->fail('Expected a RuntimeException for a form-feed-only (scanned, no OCR) PDF.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('digitalizado sem OCR', $e->getMessage());
        }

        $this->assertSame(0, $provider->calls, 'The provider must NOT be billed for a text-free FINE.');
    }
}
