<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Mida\Contracts\MidaProvider;
use Tests\TestCase;

/**
 * Guards the fix for LF-100065: real bank FINEs run 18–29 pages / ~50k–125k
 * chars and the offer table, seguros (Secção 8) and reembolso antecipado
 * (Secção 9) sit deep in the document. The old hard 24 000-char cap dropped
 * those tail sections; the limit is now FINE_MAX_CHARS (default 200 000) so the
 * whole document reaches the model.
 *
 * LF-1524 — FINE_MAX_CHARS is now only the safety cap on the WHOLE text; a text
 * longer than FINE_CHUNK_MAX_CHARS is read in several requests, so these tests
 * look at every request the model got, not only the last one.
 */
class FineExtractionTruncationTest extends TestCase
{
    /** Records the text the service actually sent to the model. */
    private function recordingProvider(): array
    {
        $captured = new \stdClass();
        $captured->userContent = null;
        $captured->all = '';

        $provider = new class($captured) implements MidaProvider {
            public function __construct(private \stdClass $captured)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'user') {
                        $this->captured->userContent = $m['content'];
                        $this->captured->all .= "\n" . $m['content'];
                    }
                }

                return [
                    // LF-100211 (S1): uma FINE tem pelo menos um campo-chave.
                    'content' => '{"fields":{"montante_credito":{"value":150000,"confidence":0.9}}}',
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

        return [$provider, $captured];
    }

    /**
     * Point the service's pdftotext at a stub that emits a synthetic long FINE
     * with markers at the very start and ~150 000 chars deep (Secção 9 depth).
     * Returns the absolute path of a dummy readable "PDF".
     */
    private function stubLongFine(int $deepOffset = 150000): string
    {
        $dir = sys_get_temp_dir() . '/fine_trunc_' . uniqid();
        mkdir($dir);

        $fixture = $dir . '/text.txt';
        // EARLY_MARKER near the top, DEEP_MARKER past the old 24k cap.
        $head = "EARLY_MARKER Secção 1 Mutuante\n";
        $filler = str_repeat('preenchimento do documento ', (int) ($deepOffset / 27));
        $body = $head . $filler . "\nDEEP_MARKER_SECAO9 reembolso antecipado\n" . str_repeat('cauda ', 2000);
        file_put_contents($fixture, $body);

        $stub = $dir . '/pdftotext.sh';
        file_put_contents($stub, "#!/bin/bash\ncat " . escapeshellarg($fixture) . "\n");
        chmod($stub, 0755);

        config(['services.fine.pdftotext_bin' => $stub]);

        // A readable dummy file for the is_readable() guard; the stub ignores it.
        $pdf = $dir . '/input.pdf';
        file_put_contents($pdf, '%PDF-1.4 dummy');

        return $pdf;
    }

    public function test_full_long_fine_reaches_the_model_at_default_limit(): void
    {
        config(['services.fine.max_chars' => 200000]);
        [$provider, $captured] = $this->recordingProvider();
        $pdf = $this->stubLongFine();

        $service = new FineExtractionService($provider, new FineFieldMapper());
        $service->extractFromPdf($pdf);

        $this->assertNotNull($captured->userContent);
        $this->assertStringContainsString('EARLY_MARKER', $captured->all);
        // The deep Secção 9 marker (past the old 24k cap) must survive.
        $this->assertStringContainsString('DEEP_MARKER_SECAO9', $captured->all);
    }

    public function test_low_limit_still_drops_the_deep_section(): void
    {
        // Prove the cap is load-bearing: at the old 24k the deep marker is lost.
        config(['services.fine.max_chars' => 24000]);
        [$provider, $captured] = $this->recordingProvider();
        $pdf = $this->stubLongFine();

        $service = new FineExtractionService($provider, new FineFieldMapper());
        $service->extractFromPdf($pdf);

        $this->assertStringContainsString('EARLY_MARKER', $captured->all);
        $this->assertStringNotContainsString('DEEP_MARKER_SECAO9', $captured->all);
    }
}
