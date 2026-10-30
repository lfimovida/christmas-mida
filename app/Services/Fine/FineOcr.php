<?php

namespace App\Services\Fine;

use Closure;
use RuntimeException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * LF-100447 (seguimento) — OCR local das páginas de uma FINE cujo texto não se
 * lê (Type 3 sem ToUnicode, digitalizada), para o texto seguir pelo MESMO
 * caminho de uma FINE legível: um só pedido ao modelo, com o mesmo prompt.
 *
 * Cada página: pdftoppm (PNG cinzento, lado maior limitado) -> tesseract (PDF pesquisável). Os PDFs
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


    /** LF-1524 — páginas do PDF e páginas 1..N lidas na última chamada (0 = nenhuma). */
    private int $pagesTotal = 0;

    private int $pagesRead = 0;

    public function pagesTotal(): int
    {
        return $this->pagesTotal;
    }

    public function pagesRead(): int
    {
        return $this->pagesRead;
    }

    /**
     * O PDF pesquisável de $pdf passado a $toText (que devolve o texto dele);
     * null se o OCR está desligado, falhou, ou passou o orçamento de tempo.
     *
     * LF-1524 — lê TODAS as páginas (até FINE_VISION_MAX_PAGES, o limite de
     * segurança), em lotes de FINE_OCR_BATCH_PAGES, cada um com o orçamento
     * FINE_OCR_BUDGET_SECONDS. O primeiro lote é o OCR de sempre: se falhar,
     * null (e quem chama lê as imagens). Um lote seguinte que falhe, ou que já
     * não caiba até $deadline, pára o OCR: o texto é o dos lotes lidos e
     * pagesRead() diz até onde (o ecrã de revisão avisa).
     *
     * @param  Closure(string): string  $toText
     * @param  float|null  $deadline  microtime até quando o OCR pode correr
     */
    public function searchableText(string $pdf, Closure $toText, ?float $deadline = null): ?string
    {
        $this->pagesTotal = 0;
        $this->pagesRead = 0;
        if (! (bool) config('services.fine.ocr_enabled', true)) {
            return null;
        }
        // #691: no usable shared temp dir = no OCR (never the system /tmp,
        // which the hourly sweep cannot see). Same outcome as an OCR failure.
        try {
            self::tmpDir();
        } catch (RuntimeException) {
            return null;
        }

        // Entre pedidos: no máximo FINE_OCR_MAX_RUNS OCRs ao mesmo tempo neste
        // servidor, senão N uploads seguidos arrancavam N x concorrência processos.
        $slot = $this->acquireSlot();
        if ($slot === null) {
            Log::warning('FINE OCR: all OCR slots busy — skipping the OCR');

            return null;
        }

        $dir = self::tmpBase() . '/fine_ocrrun_' . bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            Log::error('FINE OCR: could not create the temp dir');
            $this->releaseSlot($slot);

            return null;
        }

        $started = microtime(true);
        try {
            $pages = self::pdfPages($pdf);
            if ($pages < 1) {
                Log::warning('FINE OCR: no page count');

                return null;
            }
            $this->pagesTotal = $pages;
            $cap = max(1, (int) config('services.fine.vision_max_pages', 200));
            if ($pages > $cap) {
                Log::warning('FINE OCR: page cap reached — later pages not read', ['pages' => $pages, 'max_pages' => $cap]);
                $pages = $cap;
            }

            $batch = max(1, (int) config('services.fine.ocr_batch_pages', 30));
            $text = '';
            $slowest = 0.0;
            for ($from = 1; $from <= $pages; $from += $batch) {
                $to = min($pages, $from + $batch - 1);
                $first = $from === 1;
                if (! $first && $deadline !== null && microtime(true) + $slowest > $deadline) {
                    Log::warning('FINE OCR: no time left — later pages not read', ['pages_read' => $this->pagesRead, 'pages' => $this->pagesTotal]);
                    break;
                }

                $batchStarted = microtime(true);
                $merged = $this->recognise($pdf, $dir, $from, $to, $first ? null : $deadline);
                if ($merged === null) {
                    if ($first) {
                        return null;
                    }
                    Log::warning('FINE OCR: a later batch failed — later pages not read', ['pages_read' => $this->pagesRead, 'pages' => $this->pagesTotal]);
                    break;
                }
                $text .= $toText($merged);
                $this->pagesRead = $to;
                $slowest = max($slowest, microtime(true) - $batchStarted);
                foreach (glob($dir . '/*') ?: [] as $file) {
                    @unlink($file);
                }
            }

            Log::info('FINE OCR: done', [
                'pages' => $this->pagesRead,
                'pages_total' => $this->pagesTotal,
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
            $this->releaseSlot($slot);
        }
    }

    /**
     * Um dos FINE_OCR_MAX_RUNS bloqueios de ficheiro (flock: o sistema solta-o
     * se o processo morrer), à espera até FINE_OCR_SLOT_WAIT_SECONDS; null se
     * todos estiverem ocupados — quem chama lê as páginas como imagens.
     *
     * Um ficheiro de bloqueio criado por outro utilizador (o root de um
     * `artisan tinker`, com o Apache em www-data) não se abre para escrita, mas
     * o flock funciona também num handle só de leitura. Se nem assim se abrir
     * nenhum, o OCR corre SEM limite entre pedidos (true) e o log diz porquê:
     * um limite que não se consegue aplicar não pode desligar o OCR em silêncio.
     *
     * @return resource|true|null
     */
    private function acquireSlot()
    {
        $slots = max(1, (int) config('services.fine.ocr_max_runs', 2));
        $until = microtime(true) + max(0, (int) config('services.fine.ocr_slot_wait_seconds', 10));

        do {
            $opened = 0;
            for ($i = 0; $i < $slots; $i++) {
                $file = self::tmpBase() . '/fine_ocr_slot_' . $i . '.lock';
                $handle = @fopen($file, 'c');
                if ($handle === false) {
                    $handle = @fopen($file, 'r');
                } else {
                    @chmod($file, 0666);
                }
                if ($handle === false) {
                    continue;
                }
                $opened++;
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    return $handle;
                }
                fclose($handle);
            }
            if ($opened === 0) {
                Log::error('FINE OCR: the slot lock files cannot be opened — running without the host-wide cap');

                return true;
            }
            usleep(200000);
        } while (microtime(true) < $until);

        return null;
    }

    /** @param  resource|true  $handle */
    private function releaseSlot($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Páginas do PDF (pdfinfo); 0 se não se conseguir saber. */
    public static function pdfPages(string $pdf): int
    {
        $process = new Process([(string) config('services.fine.pdfinfo_bin', 'pdfinfo') ?: 'pdfinfo', $pdf]);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful() && preg_match('/^Pages:\s+(\d+)/m', $process->getOutput(), $m) ? (int) $m[1] : 0;
    }

    /**
     * Renderiza e reconhece as páginas $from..$to em paralelo e devolve o PDF
     * pesquisável (ou null se alguma página falhou ou o tempo acabou: um lote
     * com páginas em falta nunca segue para o modelo).
     */
    private function recognise(string $pdf, string $dir, int $from, int $to, ?float $until = null): ?string
    {
        $concurrency = max(1, (int) config('services.fine.ocr_concurrency', 6));
        $deadline = microtime(true) + max(1, (int) config('services.fine.ocr_budget_seconds', 75));
        if ($until !== null) {
            $deadline = min($deadline, $until);
        }

        /** @var list<array{int, string}> $queue [página, fase] */
        $queue = [];
        for ($page = $from; $page <= $to; $page++) {
            $queue[] = [$page, 'render'];
        }
        /** @var array<int, array{Process, int, string}> $active */
        $active = [];

        try {
            while ($queue !== [] || $active !== []) {
                if (microtime(true) > $deadline) {
                    Log::warning('FINE OCR: time budget exhausted', ['pages' => $to - $from + 1, 'from' => $from, 'budget_seconds' => (int) config('services.fine.ocr_budget_seconds', 75)]);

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
                        // isRunning() não aplica o setTimeout; um processo preso morre aqui.
                        try {
                            $process->checkTimeout();
                        } catch (ProcessTimedOutException) {
                            Log::warning('FINE OCR: a page step timed out', ['page' => $page, 'stage' => $stage]);

                            return null;
                        }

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

        return $this->merge($dir, $from, $to);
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
                // Lado maior em píxeis, não resolução: uma página de 200 x 200 in
                // a 200 dpi pedia ~3 GB de memória; assim todas as páginas custam o mesmo.
                '-scale-to', (string) max(600, (int) config('services.fine.ocr_scale_to', 2400)),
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
        $process->setTimeout(max(1, (int) config('services.fine.ocr_step_timeout_seconds', 60)));

        return $process;
    }

    /** Junta os PDFs das páginas $from..$to, pela ordem, num só. */
    private function merge(string $dir, int $from, int $to): ?string
    {
        $files = [];
        for ($page = $from; $page <= $to; $page++) {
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

    /** CPUs da máquina (linhas `processor` de /proc/cpuinfo); 2 se não se conseguir saber. */
    public static function cpuCount(): int
    {
        $info = @file_get_contents('/proc/cpuinfo');
        $count = $info === false ? 0 : preg_match_all('/^processor\s*:/m', $info);

        return $count > 0 ? $count : 2;
    }

    /**
     * Diretórios de OCR/imagem que um crash deixou para trás (RGPD: páginas de
     * clientes, incluindo as do CC). Corre no início de cada OCR/FINE e, para
     * não depender de haver um próximo, de hora a hora (fine:sweep-ocr-temp).
     * Devolve quantos diretórios saíram; um que não sai fica para a próxima.
     */
    public static function sweepStale(): int
    {
        $removed = 0;
        try {
            $base = realpath(self::tmpDir());
        } catch (RuntimeException) {
            // Already logged by tmpDir(); nothing can have been written there.
            return 0;
        }
        if ($base === false) {
            return 0;
        }
        // GLOB_ONLYDIR follows symlinks: a link is skipped, and nothing outside
        // the resolved base is ever deleted.
        foreach (glob($base . '/fine_{ocrrun,vision}_*', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $old) {
            $real = realpath($old);
            if (is_link($old) || $real === false || dirname($real) !== $base) {
                continue;
            }
            $mtime = @filemtime($real);
            if ($mtime === false || $mtime >= time() - self::STALE_AFTER) {
                continue;
            }
            foreach (glob($real . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
                // unlink() on a link removes the link, never its target.
                @unlink($file);
            }
            if (@rmdir($real)) {
                $removed++;
            } else {
                Log::warning('FINE OCR: stale temp directory could not be removed');
            }
        }

        return $removed;
    }

    /**
     * The ONE directory for OCR/FINE/CC page files and the OCR slot locks.
     * services.fine.ocr_tmp_dir: FINE_OCR_TMP_DIR, else storage/app/ocr-tmp
     * (config/services.php). By default it is on the storage volume, which the
     * `app` container (where the OCR runs) shares with the `scheduler` (where
     * fine:sweep-ocr-temp runs); a container's own /tmp is invisible to the
     * other. Created 0700 by the process user (www-data in both containers);
     * storage/app is never web-served.
     *
     * Whatever the base is (FINE_OCR_TMP_DIR may be a shared /tmp or any 0755
     * folder), the OCR works only in `<base>/lf-ocr`: a directory this process
     * user creates and owns, kept at 0700. It is refused (logged, then thrown)
     * when it cannot be created, is a symlink or not a real directory, belongs
     * to another uid, cannot be made 0700 or is not writable. Never a fallback
     * to the system temp dir, where the sweep cannot reach it: callers treat the
     * refusal as the OCR being unavailable.
     *
     * @throws RuntimeException
     */
    public static function tmpDir(): string
    {
        $base = rtrim(trim((string) config('services.fine.ocr_tmp_dir', '')), '/');
        if ($base === '') {
            $base = storage_path('app/ocr-tmp');
        }
        if (! is_dir($base) && ! @mkdir($base, 0700, true) && ! is_dir($base)) {
            self::refuseTmpDir('the OCR temp base could not be created');
        }

        $dir = $base.'/'.self::WORK_DIR;
        // mkdir never follows a symlink in the last component: an existing link
        // makes it fail, and the lstat below rejects it either way.
        if (! is_link($dir) && ! is_dir($dir)) {
            @mkdir($dir, 0700);
        }
        clearstatcache(true, $dir);
        $stat = @lstat($dir);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
            self::refuseTmpDir('the OCR work dir is missing, a symlink or not a directory');
        }
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($uid === null || $stat['uid'] !== $uid) {
            self::refuseTmpDir('the OCR work dir is not owned by this process user');
        }
        if (($stat['mode'] & 0777) !== 0700) {
            @chmod($dir, 0700);
            clearstatcache(true, $dir);
            $mode = @fileperms($dir);
            if ($mode === false || ($mode & 0777) !== 0700) {
                self::refuseTmpDir('the OCR work dir could not be made 0700');
            }
        }
        if (! is_writable($dir)) {
            self::refuseTmpDir('the OCR work dir is not writable');
        }

        return $dir;
    }

    /** The subfolder of the configured base the OCR owns. */
    private const WORK_DIR = 'lf-ocr';

    private static function refuseTmpDir(string $why): never
    {
        Log::error('FINE OCR: '.$why.'; OCR refused');

        throw new RuntimeException('OCR temp dir unavailable');
    }

    private static function tmpBase(): string
    {
        return self::tmpDir();
    }
}
