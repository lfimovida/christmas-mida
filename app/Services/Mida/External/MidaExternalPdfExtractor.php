<?php

namespace App\Services\Mida\External;

use App\Services\Fine\FineOcr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class MidaExternalPdfExtractor
{
    public function __construct(private readonly FineOcr $ocr = new FineOcr) {}

    /**
     * `complete` é false quando o OCR leu menos páginas do que o PDF tem (limite
     * de páginas ou de tempo da FINE): o sync guarda o texto mas não o dá como
     * lido, para voltar a tentar na semana seguinte.
     *
     * $maxPages (LF-1661, anexos do chat): só as primeiras N páginas (pdftotext -l).
     *
     * `ocr` (LF-1661): o texto veio do OCR (PDF digitalizado), não da camada de texto.
     *
     * `page_texts` (LF-1661): o texto de cada página, pela ordem, com as páginas
     * vazias (uma página só de imagem num PDF com texto) — o chat classifica o
     * CC página a página.
     *
     * @return array{text: string, page_count: int, complete: bool, ocr: bool, page_texts: list<string>}
     */
    public function extract(string $pdfPath, ?int $maxPages = null): array
    {
        if (! is_file($pdfPath)) {
            throw new RuntimeException("Documento oficial não encontrado: {$pdfPath}");
        }

        $binary = trim((string) config('services.mida.external.pdftotext_bin', 'pdftotext')) ?: 'pdftotext';
        $raw = $this->rawPages($binary, $pdfPath, $maxPages);
        $pages = self::nonEmpty($raw);
        $complete = true;
        $ocr = $pages === [];

        // LF-1519 — um PDF digitalizado (ex.: Circular Informativa n.º 02/IMPIC/2020,
        // impressa para PDF como imagens) não tem camada de texto: pdftotext devolve
        // só quebras de página e o sync falhava todas as semanas. Passa pelo mesmo
        // OCR local da FINE (pdftoppm + tesseract) e o texto segue o caminho normal.
        if ($pages === []) {
            $ocrPages = [];
            $raw = [];
            // FineOcr chama isto UMA VEZ POR LOTE (FINE_OCR_BATCH_PAGES): as
            // páginas acumulam-se, senão só ficava o último lote (revisão #844).
            $this->ocr->searchableText($pdfPath, function (string $ocrPdf) use ($binary, $maxPages, &$ocrPages, &$raw) {
                $batchRaw = $this->rawPages($binary, $ocrPdf, $maxPages);
                $raw = [...$raw, ...$batchRaw];
                $batch = self::nonEmpty($batchRaw);
                $ocrPages = [...$ocrPages, ...$batch];

                return implode("\f", $batch)."\f";
            });
            $pages = $ocrPages;
            $read = $this->ocr->pagesRead();
            $total = $this->ocr->pagesTotal();
            if ($pages !== [] && $total > 0 && $read < $total) {
                $complete = false;
                Log::warning('Documento oficial: o OCR leu só parte do PDF — fica por completar', [
                    'pages_read' => $read, 'pages_total' => $total,
                ]);
            }
        }

        return ['text' => $this->normalizePages($pages), 'page_count' => max(1, count($pages)), 'complete' => $complete, 'ocr' => $ocr, 'page_texts' => $raw];
    }

    /** @return list<string> todas as páginas, também as vazias (o pdftotext fecha cada uma com \f) */
    private function rawPages(string $binary, string $pdfPath, ?int $maxPages = null): array
    {
        $limit = $maxPages !== null && $maxPages > 0 ? ['-l', (string) $maxPages] : [];
        $result = Process::timeout(180)->run([$binary, '-layout', '-enc', 'UTF-8', ...$limit, $pdfPath, '-']);
        if (! $result->successful()) {
            throw new RuntimeException('pdftotext falhou no documento oficial: '.trim($result->errorOutput()));
        }

        $pages = preg_split('/\f/u', str_replace("\r\n", "\n", $result->output())) ?: [];
        if ($pages !== [] && trim((string) end($pages)) === '') {
            array_pop($pages);
        }

        return array_values($pages);
    }

    /**
     * @param  list<string>  $pages
     * @return list<string> páginas com texto
     */
    private static function nonEmpty(array $pages): array
    {
        return array_values(array_filter($pages, fn (string $page) => trim($page) !== ''));
    }

    /** @param list<string> $pages */
    public function normalizePages(array $pages): string
    {
        $frequency = [];
        $pageLines = [];
        foreach ($pages as $page) {
            $seen = [];
            $lines = explode("\n", str_replace("\r", '', $page));
            foreach ($lines as $line) {
                $normalized = $this->normalizeLine($line);
                $key = mb_strtolower($normalized);
                if ($key !== '' && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $frequency[$key] = ($frequency[$key] ?? 0) + 1;
                }
            }
            $pageLines[] = $lines;
        }

        $threshold = max(2, (int) ceil(max(1, count($pages)) * 0.5));
        $output = [];
        foreach ($pageLines as $lines) {
            foreach ($lines as $line) {
                $normalized = $this->normalizeLine($line);
                $key = mb_strtolower($normalized);
                if ($normalized === '') {
                    $output[] = '';

                    continue;
                }
                if (($frequency[$key] ?? 0) >= $threshold || preg_match('/^(?:p[áa]g(?:ina)?\.?\s*)?\d+(?:\s*\/\s*\d+)?$/iu', $normalized)) {
                    continue;
                }
                $output[] = $normalized;
            }
            $output[] = '';
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $output)));
    }

    private function normalizeLine(string $line): string
    {
        return trim((string) preg_replace('/[ \t]+/u', ' ', $line));
    }
}
