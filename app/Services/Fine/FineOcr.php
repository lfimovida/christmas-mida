<?php

namespace App\Services\Fine;

use Closure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * LF-100447 (seguimento) — OCR local das páginas de uma FINE cujo texto não se
 * lê (Type 3 sem ToUnicode, digitalizada), para o texto seguir pelo MESMO
 * caminho de uma FINE legível: um só pedido ao modelo, com o mesmo prompt.
 *
 * Cada página: pdftoppm (PNG cinzento) -> tesseract (PDF pesquisável). Os PDFs
 * das páginas juntam-se com pdfunite e quem chama tira o texto do resultado
 * (pdftotext -layout, o mesmo de sempre). Medido em dev (01/10, 27 páginas): ~25 s
 * no total, contra 2–4 min a ler as páginas como imagens.
 *
 * Os processos correm em paralelo (no máximo FINE_OCR_CONCURRENCY ao mesmo
 * tempo, com `nice`, e o tesseract com OMP_THREAD_LIMIT=1) e todo o OCR tem um
 * orçamento de tempo: passado esse, mata tudo e devolve null (quem chama lê as
 * páginas como imagens). As páginas são dados de cliente: vivem num diretório
 * único 0700 que desaparece sempre (finally), e os que um crash deixou para
 * trás são varridos ao fim de uma hora. Nada do conteúdo vai para o log.
 */
class FineOcr
{
    /** Diretórios temporários de FINE com mais de isto (segundos) são de um crash. */
    private const STALE_AFTER = 3600;

    /**
     * O PDF pesquisável de $pdf passado a $toText (que devolve o texto dele);
     * null se o OCR está desligado, falhou, ou passou o orçamento de tempo.
     *
     * @param  Closure(string): string  $toText
     */
    public function searchableText(string $pdf, Closure $toText): ?string
    {
        if (! (bool) config('services.fine.ocr_enabled', true)) {
            return null;
        }

        self::sweepStale();

        $dir = sys_get_temp_dir() . '/fine_ocrrun_' . bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            Log::error('FINE OCR: could not create the temp dir');

            return null;
        }

        $started = microtime(true);
        try {
            $pages = $this->pageCount($pdf);
            if ($pages < 1) {
                Log::warning('FINE OCR: no page count');

                return null;
            }
            $cap = max(1, (int) config('services.fine.vision_max_pages', 30));
            if ($pages > $cap) {
                Log::warning('FINE OCR: page cap reached — later pages not read', ['pages' => $pages, 'max_pages' => $cap]);
                $pages = $cap;
            }

            $merged = $this->recognise($pdf, $dir, $pages);
            if ($merged === null) {
                return null;
            }

            $text = $toText($merged);
            Log::info('FINE OCR: done', [
                'pages' => $pages,
                'seconds' => round(microtime(true) - $started, 1),
                'text_chars' => mb_strlen($text),
            ]);

            return $text;
        } catch (Throwable $e) {
            Log::error('FINE OCR failed', ['error' => $e::class, 'seconds' => round(microtime(true) - $started, 1)]);

            return null;
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function pageCount(string $pdf): int
    {
        $process = new Process([(string) config('services.fine.pdfinfo_bin', 'pdfinfo') ?: 'pdfinfo', $pdf]);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful() && preg_match('/^Pages:\s+(\d+)/m', $process->getOutput(), $m) ? (int) $m[1] : 0;
    }

    /**
     * Renderiza e reconhece as páginas 1..$pages em paralelo e devolve o PDF
     * pesquisável (ou null se alguma página falhou ou o tempo acabou: uma FINE
     * com páginas em falta nunca segue para o modelo).
     */
    private function recognise(string $pdf, string $dir, int $pages): ?string
    {
        $concurrency = max(1, (int) config('services.fine.ocr_concurrency', 6));
        $deadline = microtime(true) + max(1, (int) config('services.fine.ocr_budget_seconds', 90));

        /** @var list<array{int, string}> $queue [página, fase] */
        $queue = [];
        for ($page = 1; $page <= $pages; $page++) {
            $queue[] = [$page, 'render'];
        }
        /** @var array<int, array{Process, int, string}> $active */
        $active = [];

        try {
            while ($queue !== [] || $active !== []) {
                if (microtime(true) > $deadline) {
                    Log::warning('FINE OCR: time budget exhausted', ['pages' => $pages, 'budget_seconds' => (int) config('services.fine.ocr_budget_seconds', 90)]);

                    return null;
                }

                while ($queue !== [] && count($active) < $concurrency) {
                    [$page, $stage] = array_shift($queue);
                    $process = $this->command($pdf, $dir, $page, $stage);
                    $process->start();
                    $active[] = [$process, $page, $stage];
                }

                usleep(10000);

                foreach ($active as $key => [$process, $page, $stage]) {
                    if ($process->isRunning()) {
                        continue;
                    }
                    unset($active[$key]);
                    if (! $process->isSuccessful()) {
                        Log::warning('FINE OCR: a page step failed', ['page' => $page, 'stage' => $stage, 'exit_code' => $process->getExitCode()]);

                        return null;
                    }
                    if ($stage === 'render') {
                        // A página já renderizada reconhece-se antes de começar outra: o PNG é dado de cliente.
                        array_unshift($queue, [$page, 'ocr']);
                    } else {
                        @unlink($this->png($dir, $page));
                    }
                }
            }
        } finally {
            foreach ($active as [$process]) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }

        return $this->merge($dir, $pages);
    }

    private function png(string $dir, int $page): string
    {
        return sprintf('%s/pg-%03d.png', $dir, $page);
    }

    private function command(string $pdf, string $dir, int $page, string $stage): Process
    {
        $base = sprintf('%s/pg-%03d', $dir, $page);

        if ($stage === 'render') {
            $argv = [
                (string) config('services.fine.pdftoppm_bin', 'pdftoppm') ?: 'pdftoppm',
                '-r', (string) max(72, (int) config('services.fine.ocr_dpi', 200)),
                '-gray', '-png', '-singlefile', '-f', (string) $page, '-l', (string) $page, $pdf, $base,
            ];
        } else {
            $argv = [
                (string) config('services.fine.tesseract_bin', 'tesseract') ?: 'tesseract',
                $base . '.png', $base, '-l', (string) config('services.fine.ocr_lang', 'por') ?: 'por', '--psm', '4', 'pdf',
            ];
        }

        // Num servidor ocupado o OCR cede o CPU aos pedidos web.
        $nice = (int) config('services.fine.ocr_nice', 10);
        if ($nice > 0) {
            $argv = ['nice', '-n', (string) $nice, ...$argv];
        }

        $process = new Process($argv, null, ['OMP_THREAD_LIMIT' => '1']);
        $process->setTimeout(90);

        return $process;
    }

    /** Junta os PDFs das páginas, pela ordem, num só. */
    private function merge(string $dir, int $pages): ?string
    {
        $files = [];
        for ($page = 1; $page <= $pages; $page++) {
            $file = sprintf('%s/pg-%03d.pdf', $dir, $page);
            if (! is_file($file)) {
                Log::warning('FINE OCR: a page has no output', ['page' => $page]);

                return null;
            }
            $files[] = $file;
        }

        $out = $dir . '/ocr.pdf';
        if (count($files) === 1) {
            return copy($files[0], $out) ? $out : null;
        }

        $process = new Process([(string) config('services.fine.pdfunite_bin', 'pdfunite') ?: 'pdfunite', ...$files, $out]);
        $process->setTimeout(60);
        $process->run();
        if (! $process->isSuccessful()) {
            Log::warning('FINE OCR: pdfunite failed', ['exit_code' => $process->getExitCode()]);

            return null;
        }

        return $out;
    }

    /** Diretórios de OCR/imagem que um crash deixou para trás (RGPD: páginas de clientes). */
    private static function sweepStale(): void
    {
        foreach (glob(sys_get_temp_dir() . '/fine_{ocrrun,vision}_*', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $old) {
            if (filemtime($old) < time() - self::STALE_AFTER) {
                foreach (glob($old . '/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($old);
            }
        }
    }
}
