<?php

namespace Tests\Unit\Mida;

use App\Services\Fine\FineOcr;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use Closure;
use Illuminate\Support\Facades\Log;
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

    public function test_a_scanned_pdf_without_text_is_read_through_the_local_ocr(): void
    {
        // LF-1519: a Circular Informativa n.º 02/IMPIC/2020 é só imagens; pdftotext
        // devolve só quebras de página e o sync semanal falhava sempre.
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::sequence()
            ->push(Process::result(output: "\f\f\f"))
            ->push(Process::result(output: "CIRCULAR INFORMATIVA N.º 02/IMPIC/2020\nBranqueamento de capitais.\fEntidades do setor imobiliário."))]);
        $ocr = $this->createMock(FineOcr::class);
        $ocr->expects($this->once())->method('searchableText')
            ->with($path, $this->isInstanceOf(Closure::class))
            ->willReturnCallback(fn (string $pdf, Closure $toText) => $toText('/tmp/ocr.pdf'));

        try {
            $result = (new MidaExternalPdfExtractor($ocr))->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(2, $result['page_count']);
        $this->assertStringContainsString('Branqueamento de capitais.', $result['text']);
        $this->assertStringContainsString('setor imobiliário', $result['text']);
        Process::assertRan(fn ($process) => $process->command === ['pdftotext', '-layout', '-enc', 'UTF-8', '/tmp/ocr.pdf', '-']);
    }

    public function test_when_the_ocr_gives_nothing_the_text_stays_empty(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::result(output: "\f\f")]);
        $ocr = $this->createMock(FineOcr::class);
        $ocr->method('searchableText')->willReturn(null);

        try {
            $result = (new MidaExternalPdfExtractor($ocr))->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame('', $result['text'], 'o sync continua a recusar o documento');
        $this->assertSame(1, $result['page_count']);
    }

    public function test_a_pdf_with_text_never_runs_the_ocr(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::result(output: 'Orientação genérica do IMPIC.')]);
        $ocr = $this->createMock(FineOcr::class);
        $ocr->expects($this->never())->method('searchableText');

        try {
            $result = (new MidaExternalPdfExtractor($ocr))->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame('Orientação genérica do IMPIC.', $result['text']);
    }

    /** Pages $from..$to as pdftotext prints them, each with its own number in the text. */
    private static function ocrPages(int $from, int $to): string
    {
        return implode("\f", array_map(fn (int $p) => "Página digitalizada {$p}\nConteúdo {$p}.", range($from, $to)));
    }

    /**
     * FineOcr as it really behaves (LF-1524): one $toText call PER BATCH of
     * FINE_OCR_BATCH_PAGES, with that batch's searchable PDF.
     */
    private function batchedOcr(string $path, int $batches, int $pagesRead, int $pagesTotal): FineOcr
    {
        $ocr = $this->createMock(FineOcr::class);
        $ocr->expects($this->once())->method('searchableText')
            ->with($path, $this->isInstanceOf(Closure::class))
            ->willReturnCallback(function (string $pdf, Closure $toText) use ($batches) {
                $text = '';
                for ($i = 0; $i < $batches; $i++) {
                    $text .= $toText("/tmp/ocr-batch-{$i}.pdf");
                }

                return $text;
            });
        $ocr->method('pagesRead')->willReturn($pagesRead);
        $ocr->method('pagesTotal')->willReturn($pagesTotal);

        return $ocr;
    }

    public function test_a_scanned_pdf_read_in_two_batches_keeps_every_page(): void
    {
        // Revisão #844: 35 páginas em lotes 1-30 e 31-35 ficavam com page_count=5.
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::sequence()
            ->push(Process::result(output: str_repeat("\f", 34)))
            ->push(Process::result(output: self::ocrPages(1, 30)))
            ->push(Process::result(output: self::ocrPages(31, 35)))]);
        $ocr = $this->batchedOcr($path, 2, 35, 35);

        try {
            $result = (new MidaExternalPdfExtractor($ocr))->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(35, $result['page_count']);
        $this->assertTrue($result['complete']);
        $this->assertStringContainsString('Conteúdo 1.', $result['text']);
        $this->assertStringContainsString('Conteúdo 30.', $result['text']);
        $this->assertStringContainsString('Conteúdo 35.', $result['text']);
        Process::assertRan(fn ($process) => $process->command === ['pdftotext', '-layout', '-enc', 'UTF-8', '/tmp/ocr-batch-0.pdf', '-']);
        Process::assertRan(fn ($process) => $process->command === ['pdftotext', '-layout', '-enc', 'UTF-8', '/tmp/ocr-batch-1.pdf', '-']);
    }

    public function test_an_ocr_that_stopped_early_is_not_complete_and_says_so(): void
    {
        // Limite de páginas ou de tempo da FINE: leu 30 de 35.
        $path = tempnam(sys_get_temp_dir(), 'external-extractor-');
        file_put_contents($path, '%PDF-1.7');
        Process::fake(['*' => Process::sequence()
            ->push(Process::result(output: str_repeat("\f", 34)))
            ->push(Process::result(output: self::ocrPages(1, 30)))]);
        $ocr = $this->batchedOcr($path, 1, 30, 35);
        Log::spy();

        try {
            $result = (new MidaExternalPdfExtractor($ocr))->extract($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(30, $result['page_count']);
        $this->assertFalse($result['complete']);
        $this->assertStringContainsString('Conteúdo 30.', $result['text']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'só parte do PDF')
            && $context === ['pages_read' => 30, 'pages_total' => 35])->once();
    }
}
