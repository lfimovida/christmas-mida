<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\External\MidaExternalPdfExtractor;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class MidaExternalPdfExtractorTest extends TestCase
{
    public function test_extraction_preserves_portuguese_and_removes_repeated_headers(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        config(['services.mida.external.pdftotext_bin' => 'custom-pdftotext']);
        Process::fake(['*' => Process::result(output: "AUTORIDADE OFICIAL\nArtigo 1.º\nInformação regulatória portuguesa com proteção do consumidor.\fAUTORIDADE OFICIAL\nArtigo 2.º\nOrientação aplicável à mediação imobiliária e ao crédito.")]);

        try {
            $result = (new MidaExternalPdfExtractor)->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(2, $result['page_count']);
        $this->assertStringContainsString('proteção', $result['text']);
        $this->assertStringContainsString('Artigo 2.º', $result['text']);
        $this->assertStringNotContainsString('AUTORIDADE OFICIAL', $result['text']);
        Process::assertRan(fn ($process) => $process->command === ['custom-pdftotext', '-layout', '-enc', 'UTF-8', $path, '-']);
    }
}
