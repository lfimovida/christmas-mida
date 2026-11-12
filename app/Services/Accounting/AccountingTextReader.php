<?php

namespace App\Services\Accounting;

use App\Services\Fine\FineOcr;
use App\Services\Fine\FineTextLayer;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * LF-1656 — o texto de um documento da contabilidade, para a IA o ler.
 *
 * O mesmo caminho da FINE, sem uma segunda arquitetura de OCR:
 *  - PDF: pdftotext -layout; se o texto não se ler (FineTextLayer: vazio,
 *    digitalizado, fontes sem ToUnicode) → OCR local (FineOcr: pdftoppm +
 *    tesseract, com os mesmos limites de concorrência e de tempo);
 *  - imagem (JPEG/PNG): tesseract diretamente.
 *
 * Os bytes são de documentos da empresa: escrevem-se só num diretório único
 * 0700 dentro do diretório temporário do OCR (FineOcr::tmpDir), com o prefixo
 * `fine_vision_` para o varrimento horário (fine:sweep-ocr-temp) o apanhar se
 * um crash o deixar para trás, e que desaparece sempre (finally). Nada do
 * conteúdo vai para o log.
 */
class AccountingTextReader
{
    /**
     * @return array{text: string, source: ?string, pages: ?int}
     *   source: 'text' | 'ocr' | null (nada se leu); pages: páginas do PDF
     *   (0 = PDF sem páginas/danificado), null numa imagem.
     */
    public function read(#[\SensitiveParameter] string $bytes, string $mime): array
    {
        $empty = ['text' => '', 'source' => null, 'pages' => null];
        if ($bytes === '') {
            return $empty;
        }

        try {
            $base = FineOcr::tmpDir();
        } catch (Throwable) {
            return $empty;
        }
        FineOcr::sweepStale();
        $dir = $base.'/fine_vision_acc_'.bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            return $empty;
        }

        try {
            $input = $dir.'/input.'.($mime === 'application/pdf' ? 'pdf' : ($mime === 'image/png' ? 'png' : 'jpg'));
            if (file_put_contents($input, $bytes) !== strlen($bytes)) {
                return $empty;
            }
            @chmod($input, 0600);

            if ($mime !== 'application/pdf') {
                $text = $this->run([
                    (string) config('services.fine.tesseract_bin', 'tesseract') ?: 'tesseract',
                    $input, 'stdout', '-l', (string) config('services.fine.ocr_lang', 'por') ?: 'por', '--psm', '4',
                ], 90);

                return ['text' => (string) $text, 'source' => trim((string) $text) === '' ? null : 'ocr', 'pages' => null];
            }

            $pages = FineOcr::pdfPages($input);
            if ($pages < 1) {
                return ['text' => '', 'source' => null, 'pages' => 0];
            }

            $text = (string) $this->pdfToText($input);
            if (FineTextLayer::assess($text)['usable']) {
                return ['text' => $text, 'source' => 'text', 'pages' => $pages];
            }

            $ocr = (new FineOcr)->searchableText($input, fn (string $pdf) => (string) $this->pdfToText($pdf));
            if ($ocr !== null && trim($ocr) !== '') {
                return ['text' => $ocr, 'source' => 'ocr', 'pages' => $pages];
            }

            // Um texto curto mas legível (uma guia com poucos campos) ainda serve.
            return ['text' => $text, 'source' => trim($text) === '' ? null : 'text', 'pages' => $pages];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function pdfToText(string $path): ?string
    {
        return $this->run([(string) config('services.fine.pdftotext_bin', 'pdftotext') ?: 'pdftotext', '-layout', '-enc', 'UTF-8', $path, '-'], 60);
    }

    /** O stdout do processo, ou null se falhar (nunca a mensagem: traz o texto). */
    private function run(array $argv, int $timeout): ?string
    {
        try {
            $process = new Process($argv, null, ['OMP_THREAD_LIMIT' => '1']);
            $process->setTimeout($timeout);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
