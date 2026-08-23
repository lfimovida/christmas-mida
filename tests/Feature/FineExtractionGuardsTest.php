<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Regression guards (MED-4) for the two HIGH root-cause bugs folded into the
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

    public function test_empty_pdftotext_bin_env_resolves_to_pdftotext_at_config_level(): void
    {
        // Reproduce docker-compose's `FINE_PDFTOTEXT_BIN: ${FINE_PDFTOTEXT_BIN}`
        // expanding to "" when the var is unset: present but empty across every
        // adapter env() reads from.
        $orig = [
            'env' => $_ENV['FINE_PDFTOTEXT_BIN'] ?? null,
            'server' => $_SERVER['FINE_PDFTOTEXT_BIN'] ?? null,
            'getenv' => getenv('FINE_PDFTOTEXT_BIN'),
        ];

        try {
            $_ENV['FINE_PDFTOTEXT_BIN'] = '';
            $_SERVER['FINE_PDFTOTEXT_BIN'] = '';
            putenv('FINE_PDFTOTEXT_BIN=');

            // Re-evaluate the config file so the env() expression runs against the
            // empty value — asserting the RESOLUTION point, not the cached config.
            $config = require config_path('services.php');

            $this->assertSame(
                'pdftotext',
                $config['fine']['pdftotext_bin'],
                'An empty FINE_PDFTOTEXT_BIN must fall back to the pdftotext binary on PATH, not "".'
            );
        } finally {
            // Restore every adapter to its original state.
            if ($orig['env'] === null) {
                unset($_ENV['FINE_PDFTOTEXT_BIN']);
            } else {
                $_ENV['FINE_PDFTOTEXT_BIN'] = $orig['env'];
            }
            if ($orig['server'] === null) {
                unset($_SERVER['FINE_PDFTOTEXT_BIN']);
            } else {
                $_SERVER['FINE_PDFTOTEXT_BIN'] = $orig['server'];
            }
            if ($orig['getenv'] === false) {
                putenv('FINE_PDFTOTEXT_BIN');
            } else {
                putenv('FINE_PDFTOTEXT_BIN=' . $orig['getenv']);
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
