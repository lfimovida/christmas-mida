<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaDrePdfExtractor;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class MidaDrePdfExtractorTest extends TestCase
{
    public function test_extractor_invokes_configured_pdftotext_and_returns_normalized_pages(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dre-extractor-');
        file_put_contents($path, '%PDF-1.7');
        config(['services.mida.dre.pdftotext_bin' => 'custom-pdftotext']);
        Process::fake(['*' => Process::result(output: file_get_contents(base_path('tests/Fixtures/dre/extracted.txt')))]);

        try {
            $result = (new MidaDrePdfExtractor)->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(2, $result['page_count']);
        $this->assertStringContainsString('Artigo 2.º', $result['text']);
        Process::assertRan(fn ($process) => $process->command === [
            'custom-pdftotext', '-layout', '-enc', 'UTF-8', $path, '-',
        ]);
    }

    public function test_normalization_preserves_portuguese_and_articles_while_removing_running_noise(): void
    {
        $pages = explode("\f", file_get_contents(base_path('tests/Fixtures/dre/extracted.txt')));
        $text = (new MidaDrePdfExtractor)->normalizePages($pages);

        $this->assertStringContainsString('transposição', $text);
        $this->assertStringContainsString('Constituição', $text);
        $this->assertStringContainsString('Artigo 1.º', $text);
        $this->assertStringContainsString('Artigo 2.º', $text);
        $this->assertStringNotContainsString('Diário da República, 1.ª série', $text);
        $this->assertStringNotContainsString('N.º 183', $text);
    }

    public function test_eli_pdf_uses_reading_order_and_delimits_dl_81_c(): void
    {
        $result = $this->extractFixture('shared-eli-dl.txt', 'Decreto-Lei n.º 81-C/2017');

        $this->assertStringStartsWith('Decreto-Lei n.º 81-C/2017', $result['text']);
        $this->assertStringContainsString('atividade de intermediário de crédito', $result['text']);
        $this->assertStringNotContainsString('emissão de valores mobiliários ao portador', $result['text']);
        Process::assertRan(fn ($process) => ! in_array('-layout', $process->command, true));
    }

    public function test_eli_pdf_delimits_lei_83_between_adjacent_acts_deterministically(): void
    {
        $result = $this->extractFixture('shared-eli-law.txt', 'Lei n.º 83/2017');
        $chunker = new MidaDocumentChunker;

        $this->assertStringStartsWith('Lei n.º 83/2017', $result['text']);
        $this->assertStringContainsString('branqueamento de capitais e ao financiamento do terrorismo', $result['text']);
        $this->assertStringNotContainsString('exploração de hidrocarbonetos', $result['text']);
        $this->assertStringNotContainsString('Lei n.º 84/2017', $result['text']);
        $this->assertSame($chunker->chunk($result['text']), $chunker->chunk($result['text']));
    }

    public function test_eli_pdf_fails_closed_when_expected_identifier_is_missing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Identificador DRE não encontrado');

        $this->extractFixture('shared-eli-law.txt', 'Lei n.º 999/2017');
    }

    public function test_long_legal_sentence_starting_with_article_is_content_not_a_heading(): void
    {
        $sentence = 'artigo 17.º, no n.º 5 do artigo 20.º, no n.º 5 do artigo 29.º e nas correspondentes disposições regulamentares; '.str_repeat('texto legal ', 20);
        $chunks = (new MidaDocumentChunker)->chunk($sentence);

        $this->assertNotEmpty($chunks);
        $this->assertNull($chunks[0]['heading']);
        $this->assertStringContainsString('correspondentes disposições regulamentares', $chunks[0]['content']);
    }

    /** @return array{text: string, page_count: int} */
    private function extractFixture(string $fixture, string $identifier): array
    {
        $path = tempnam(sys_get_temp_dir(), 'dre-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::result(output: file_get_contents(base_path("tests/Fixtures/dre/{$fixture}")))]);

        try {
            return (new MidaDrePdfExtractor)->extract($path, $identifier);
        } finally {
            @unlink($path);
        }
    }
}
