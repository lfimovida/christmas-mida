<?php

namespace Tests\Unit\Mida;

use App\Services\Fine\FineOcr;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use Closure;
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
}
