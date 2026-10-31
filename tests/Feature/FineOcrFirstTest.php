<?php

namespace Tests\Feature;

use App\Services\Fine\FineExtractionService;
use App\Services\Fine\FineFieldMapper;
use App\Services\Fine\FineOcr;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Fixtures\FineSyntheticText;
use Tests\TestCase;

/**
 * LF-100447 (seguimento) — quando o texto do PDF não se lê, as páginas passam
 * primeiro por OCR local (pdftoppm + tesseract + pdfunite) e o texto segue pelo
 * caminho de uma FINE legível: UM pedido ao modelo, sem imagens. Só se o OCR
 * falhar, passar o orçamento de tempo ou der texto ilegível é que as páginas
 * vão como imagens. As ferramentas são scripts de faz-de-conta que registam o
 * que lhes pedem; nada aqui corre poppler nem tesseract a sério.
 */
class FineOcrFirstTest extends TestCase
{
    private string $dir;

    /** O diretório temporário do OCR deste teste (FINE_OCR_TMP_DIR): nenhuma corrida paralela o toca. */
    private string $tmp;

    /** The OCR's own work dir inside FINE_OCR_TMP_DIR (FineOcr::tmpDir()). */
    private string $ocr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/fine-ocr-test-' . uniqid();
        $this->tmp = $this->dir . '/tmp';
        mkdir($this->tmp, 0700, true);
        $this->ocr = $this->tmp . '/lf-ocr';
        mkdir($this->ocr, 0700);
        config([
            'services.fine.ocr_tmp_dir' => $this->tmp,
            'services.fine.ocr_max_runs' => 2,
            'services.fine.ocr_slot_wait_seconds' => 0,
            'services.fine.ocr_step_timeout_seconds' => 60,
            'services.fine.vision_after_ocr_seconds' => 120,
            'services.fine.ocr_enabled' => true,
            'services.fine.ocr_concurrency' => 4,
            'services.fine.ocr_budget_seconds' => 30,
            'services.fine.vision_max_pages' => 30,
            'services.fine.ocr_nice' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->ocr . '/*') ?: [] as $entry) {
            foreach (glob($entry . '/*') ?: [] as $file) {
                @unlink($file);
            }
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        foreach (glob($this->tmp . '/*') ?: [] as $entry) {
            foreach (glob($entry . '/*') ?: [] as $file) {
                @unlink($file);
            }
            is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }
        @rmdir($this->tmp);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private const FIELDS = [
        'mutuante_nome' => ['value' => 'Banco Exemplo', 'confidence' => 0.9],
        'montante_credito' => ['value' => 150000, 'confidence' => 0.9],
        'prazo_meses' => ['value' => 360, 'confidence' => 0.9],
        'tan' => ['value' => 3.25, 'confidence' => 0.9],
        'prestacao' => ['value' => 652.10, 'confidence' => 0.9],
    ];

    private function script(string $name, string $body): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, "#!/bin/bash\n" . $body);
        chmod($path, 0755);

        return $path;
    }

    /**
     * Todas as ferramentas. O pdftotext devolve $original para o PDF carregado
     * e $ocr para o PDF pesquisável (ocr.pdf). $pages é o que o pdfinfo diz.
     *
     * @param  array{pages?: int, tesseract?: string, render?: string, pdfunite?: string}  $opts  corpos alternativos
     */
    private function stubTools(string $original, string $ocr, array $opts = []): string
    {
        $d = escapeshellarg($this->dir);
        file_put_contents($this->dir . '/original.txt', $original);
        file_put_contents($this->dir . '/ocr.txt', $ocr);
        file_put_contents($this->dir . '/input.pdf', '%PDF-1.4 dummy');

        config(['services.fine.pdftotext_bin' => $this->script('pdftotext',
            'last="${@: -2:1}"' . "\n"
            . 'if [[ "$last" == *ocr.pdf ]]; then cat ' . $d . '/ocr.txt; else cat ' . $d . '/original.txt; fi' . "\n"
            . 'echo "$last" >> ' . $d . '/pdftotext.calls' . "\n")]);

        config(['services.fine.pdfinfo_bin' => $this->script('pdfinfo',
            'echo "pdfinfo" >> ' . $d . '/tools.calls' . "\n"
            . 'echo "Pages:          ' . ($opts['pages'] ?? 3) . '"' . "\n")]);

        // Regista os argumentos e quantos processos corriam ao mesmo tempo.
        $track = 'exec 9>' . $d . '/lock; flock 9; n=$(cat ' . $d . '/running 2>/dev/null || echo 0); n=$((n+1)); echo $n > ' . $d . '/running;'
            . ' m=$(cat ' . $d . '/max 2>/dev/null || echo 0); [ $n -gt $m ] && echo $n > ' . $d . '/max; flock -u 9' . "\n";
        $untrack = 'flock 9; n=$(cat ' . $d . '/running); echo $((n-1)) > ' . $d . '/running; flock -u 9' . "\n";

        config(['services.fine.pdftoppm_bin' => $this->script('pdftoppm',
            'echo "pdftoppm $@" >> ' . $d . '/tools.calls' . "\n"
            . 'prefix="${@: -1}"' . "\n"
            . 'if [[ " $* " == *" -jpeg "* ]]; then for n in 01 02 03; do printf "jpeg-page-$n" > "$prefix-$n.jpg"; done; exit 0; fi' . "\n"
            . $track
            . 'echo "dir $(dirname "$prefix")" >> ' . $d . '/dirs.calls' . "\n"
            . '[ -d "$(dirname "$prefix")" ] && echo alive >> ' . $d . '/alive.calls' . "\n"
            . ($opts['render'] ?? 'sleep 0.2' . "\n")
            . 'printf png > "$prefix.png"' . "\n"
            . $untrack)]);

        config(['services.fine.tesseract_bin' => $this->script('tesseract',
            'echo "tesseract $@" >> ' . $d . '/tools.calls' . "\n"
            . 'echo "OMP=$OMP_THREAD_LIMIT" >> ' . $d . '/omp.calls' . "\n"
            . $track
            . 'ls "$(dirname "$2")"/*.png 2>/dev/null | wc -l >> ' . $d . '/pngs.calls' . "\n"
            . ($opts['tesseract'] ?? 'sleep 0.2' . "\n")
            . 'printf pdf > "$2.pdf"' . "\n"
            . $untrack)]);

        config(['services.fine.pdfunite_bin' => $this->script('pdfunite',
            'echo "pdfunite $@" >> ' . $d . '/tools.calls' . "\n"
            . ($opts['pdfunite'] ?? 'out="${@: -1}"; printf united > "$out"' . "\n"))]);

        return $this->dir . '/input.pdf';
    }

    /** @param  string|list<string>|null  $reply  uma resposta, ou uma por pedido (a última repete-se) */
    private function provider(string|array|null $reply = null): object
    {
        return new class(array_values((array) ($reply ?? json_encode(['fields' => self::FIELDS])))) implements MidaProvider {
            public array $calls = [];

            public function __construct(private array $replies) {}

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;
                $reply = $this->replies[min(count($this->calls), count($this->replies)) - 1];

                return ['content' => $reply, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    private function run_(string $pdf, ?object $provider = null): array
    {
        return (new FineExtractionService($provider ?? $this->provider(), new FineFieldMapper()))->extractFromPdf($pdf);
    }

    private static function imageParts(array $messages): array
    {
        $content = $messages[1]['content'];

        return is_array($content) ? array_values(array_filter($content, fn ($part) => ($part['type'] ?? null) === 'image_url')) : [];
    }

    /** @return list<string> as linhas do registo de ferramentas */
    private function toolCalls(): array
    {
        $file = $this->dir . '/tools.calls';

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    private function toolCount(string $tool): int
    {
        return count(array_filter($this->toolCalls(), fn ($l) => str_starts_with($l, $tool . ' ') || $l === $tool));
    }

    /** @return list<string> os diretórios de OCR que este teste deixou */
    private function ocrDirs(): array
    {
        return glob($this->ocr . '/fine_ocrrun_*') ?: [];
    }

    public function test_garbage_text_goes_through_ocr_into_one_text_request_without_images(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 3]);
        $provider = $this->provider();

        $result = $this->run_($pdf, $provider);

        // Âncora positiva: o OCR correu mesmo, página a página.
        $this->assertSame(3, $this->toolCount('tesseract'));
        $this->assertSame(1, $this->toolCount('pdfunite'));
        // Um só pedido ao modelo, com o texto do OCR e sem imagens.
        $this->assertCount(1, $provider->calls);
        $this->assertSame([], self::imageParts($provider->calls[0]));
        $user = $provider->calls[0][1]['content'];
        $this->assertIsString($user);
        $this->assertStringContainsString('Montante do empréstimo a conceder: 150 000,00 EUR', $user);
        $this->assertStringNotContainsString(mb_substr(FineSyntheticText::scrambled(20), 0, 40), $user, 'o lixo do pdftotext não vai ao modelo');
        // Nenhuma página foi pedida como JPEG.
        $this->assertSame([], array_values(array_filter($this->toolCalls(), fn ($l) => str_contains($l, '-jpeg'))));
        // O que vem depois do modelo é o de sempre.
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
    }

    public function test_the_ocr_text_uses_the_same_system_prompt_as_a_readable_fine(): void
    {
        $readable = $this->provider();
        $pdf = $this->stubTools(FineSyntheticText::readable(20), '');
        $this->run_($pdf, $readable);

        $ocr = $this->provider();
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $this->run_($pdf, $ocr);

        $this->assertSame($readable->calls[0][0], $ocr->calls[0][0]);
    }

    public function test_a_readable_pdf_never_runs_the_ocr(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::readable(20), FineSyntheticText::readable(3));
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertCount(1, $provider->calls);
        $this->assertStringContainsString('Montante do empréstimo', $provider->calls[0][1]['content']);
        $this->assertSame([], $this->toolCalls(), 'nem pdfinfo, nem pdftoppm, nem tesseract');
    }

    public function test_ocr_that_is_also_garbage_falls_back_to_images(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::scrambled(3, 2));
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertGreaterThan(0, $this->toolCount('tesseract'), 'o OCR tentou-se primeiro');
        $this->assertCount(1, $provider->calls);
        $this->assertCount(3, self::imageParts($provider->calls[0]));
    }

    public function test_a_failing_tesseract_falls_back_to_images(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['tesseract' => 'exit 1' . "\n"]);
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertGreaterThan(0, $this->toolCount('tesseract'));
        $this->assertCount(3, self::imageParts($provider->calls[0]));
        $this->assertSame([], $this->ocrDirs(), 'o diretório do OCR desapareceu mesmo com a falha');
    }

    public function test_exceeding_the_time_budget_stops_the_tools_and_falls_back_to_images(): void
    {
        config(['services.fine.ocr_budget_seconds' => 1]);
        $d = escapeshellarg($this->dir);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), [
            'tesseract' => 'echo $$ >> ' . $d . '/pids' . "\n" . 'sleep 30' . "\n",
        ]);
        $provider = $this->provider();

        $started = microtime(true);
        $this->run_($pdf, $provider);
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(10, $elapsed, 'o orçamento de 1 s interrompe o OCR');
        $this->assertCount(3, self::imageParts($provider->calls[0]));
        $pids = array_filter(explode("\n", (string) file_get_contents($this->dir . '/pids')));
        $this->assertNotEmpty($pids, 'o tesseract chegou a arrancar');
        foreach ($pids as $pid) {
            $this->assertFalse(file_exists('/proc/' . $pid) && ! str_contains((string) @file_get_contents('/proc/' . $pid . '/stat'), ' Z '), "o processo {$pid} foi morto");
        }
        $this->assertSame([], $this->ocrDirs());
    }

    public function test_ocr_text_with_no_fine_number_still_tries_the_images(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider(json_encode(['fields' => ['mutuante_nome' => ['value' => null, 'confidence' => 0]]]));

        try {
            $this->run_($pdf, $provider);
            $this->fail('Esperava-se a mensagem de PDF ilegível.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }

        $this->assertCount(2, $provider->calls, 'um pedido com o texto do OCR, outro com as imagens');
        $this->assertSame([], self::imageParts($provider->calls[0]));
        $this->assertCount(3, self::imageParts($provider->calls[1]));
    }

    public function test_ocr_disabled_goes_straight_to_images(): void
    {
        config(['services.fine.ocr_enabled' => false]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertSame(0, $this->toolCount('tesseract'));
        $this->assertSame(0, $this->toolCount('pdfinfo'));
        $this->assertCount(3, self::imageParts($provider->calls[0]));
    }

    public function test_the_temp_dir_exists_while_the_tools_run_and_is_gone_afterwards(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 2]);

        $this->run_($pdf);

        $dirs = array_unique(array_map(fn ($l) => substr($l, 4), array_filter(explode("\n", (string) file_get_contents($this->dir . '/dirs.calls')))));
        $this->assertCount(1, $dirs, 'um só diretório único por chamada');
        $this->assertMatchesRegularExpression('#/fine_ocrrun_[0-9a-f]{16}$#', $dirs[0]);
        $this->assertStringStartsWith($this->ocr . '/', $dirs[0], 'FINE_OCR_TMP_DIR é respeitado (na subpasta lf-ocr)');
        $this->assertNotEmpty(file_get_contents($this->dir . '/alive.calls'), 'o diretório existia enquanto as ferramentas corriam');
        $this->assertDirectoryDoesNotExist($dirs[0]);
        $this->assertSame([], $this->ocrDirs());
    }

    public function test_the_temp_dir_is_private_and_removed_when_the_text_step_throws(): void
    {
        $mode = null;
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), [
            'pdfunite' => 'stat -c %a "$(dirname "${@: -1}")" > ' . escapeshellarg($this->dir) . '/mode' . "\n" . 'exit 1' . "\n",
        ]);
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertSame('700', trim((string) file_get_contents($this->dir . '/mode')), 'só o dono lê as páginas');
        $this->assertCount(3, self::imageParts($provider->calls[0]), 'pdfunite falhou: imagens');
        $this->assertSame([], $this->ocrDirs());
    }

    public function test_stale_ocr_and_vision_dirs_from_a_crash_are_swept_but_fresh_ones_are_not(): void
    {
        $stale = $this->ocr . '/fine_ocrrun_' . bin2hex(random_bytes(8));
        $fresh = $this->ocr . '/fine_ocrrun_' . bin2hex(random_bytes(8));
        $staleVision = $this->ocr . '/fine_vision_' . bin2hex(random_bytes(8));
        foreach ([$stale, $fresh, $staleVision] as $d) {
            mkdir($d, 0700);
        }
        file_put_contents($stale . '/pg-001.png', 'x');
        file_put_contents($staleVision . '/p-01.jpg', 'x');
        touch($stale, time() - 7200);
        touch($staleVision, time() - 7200);

        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        try {
            $this->run_($pdf);

            $this->assertDirectoryDoesNotExist($stale);
            $this->assertDirectoryDoesNotExist($staleVision);
            $this->assertDirectoryExists($fresh, 'o de outra chamada em curso não se toca');
        } finally {
            if (is_dir($staleVision)) {
                @unlink($staleVision . '/p-01.jpg');
                @rmdir($staleVision);
            }
        }
    }

    public function test_pages_are_rendered_one_process_each_and_never_more_than_the_concurrency(): void
    {
        config(['services.fine.ocr_concurrency' => 3]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(8), ['pages' => 8]);

        $this->run_($pdf);

        $renders = array_values(array_filter($this->toolCalls(), fn ($l) => str_starts_with($l, 'pdftoppm ')));
        $this->assertCount(8, $renders);
        // Os processos arrancam em paralelo: a ordem do registo não é a das páginas.
        $pages = [];
        foreach ($renders as $line) {
            $this->assertSame(1, preg_match('/-f (\d+) -l (\d+) /', $line, $m), $line);
            $this->assertSame($m[1], $m[2], 'um processo por página');
            $pages[] = (int) $m[1];
        }
        sort($pages);
        $this->assertSame(range(1, 8), $pages);
        $max = (int) file_get_contents($this->dir . '/max');
        $this->assertGreaterThan(1, $max, 'correram em paralelo');
        $this->assertLessThanOrEqual(3, $max, 'nunca mais do que a concorrência configurada');
    }

    public function test_concurrency_one_runs_serially(): void
    {
        config(['services.fine.ocr_concurrency' => 1]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(4), ['pages' => 4]);

        $this->run_($pdf);

        $this->assertSame(1, (int) file_get_contents($this->dir . '/max'));
        $this->assertSame(4, $this->toolCount('tesseract'));
    }

    public function test_tesseract_runs_single_threaded_in_portuguese(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 2]);

        $this->run_($pdf);

        $this->assertSame(['OMP=1', 'OMP=1'], array_values(array_filter(explode("\n", (string) file_get_contents($this->dir . '/omp.calls')))));
        foreach (array_filter($this->toolCalls(), fn ($l) => str_starts_with($l, 'tesseract ')) as $line) {
            $this->assertStringContainsString('-l por --psm 4 pdf', $line);
        }
    }

    public function test_the_page_cap_applies_to_the_ocr(): void
    {
        config(['services.fine.vision_max_pages' => 5]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 40]);

        $this->run_($pdf);

        $this->assertSame(5, $this->toolCount('pdftoppm'));
        $this->assertSame(5, $this->toolCount('tesseract'));
    }

    /**
     * LF-1524 — mais de 30 páginas: o OCR lê-as todas, em lotes de
     * FINE_OCR_BATCH_PAGES (cada lote o seu pdfunite), e o resultado diz que se
     * leu tudo. Antes parava na página 30 com uma linha no log.
     */
    public function test_a_long_scan_is_ocrd_to_the_last_page_in_batches(): void
    {
        config(['services.fine.vision_max_pages' => 200, 'services.fine.ocr_batch_pages' => 30, 'services.fine.ocr_concurrency' => 8]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), [
            'pages' => 40, 'render' => "sleep 0.01\n", 'tesseract' => "sleep 0.01\n",
        ]);

        $result = $this->run_($pdf);

        $this->assertSame(40, $this->toolCount('pdftoppm'));
        $this->assertSame(40, $this->toolCount('tesseract'));
        $this->assertSame(2, $this->toolCount('pdfunite'), 'um lote de 30 e um de 10');
        $this->assertSame(40, $result['coverage']['pages_read']);
        $this->assertSame(40, $result['coverage']['pages_total']);
        $this->assertSame('ocr', $result['source']);
    }

    /**
     * LF-1524 — um lote depois do primeiro que falha não deita fora o que já se
     * leu: a análise segue com as páginas 1–30 e o resultado di-lo (o ecrã de
     * revisão avisa a GC). O primeiro lote a falhar continua a ser «o OCR
     * falhou» (imagens), como antes.
     */
    public function test_a_failed_later_batch_keeps_the_pages_read_and_reports_the_rest(): void
    {
        config(['services.fine.vision_max_pages' => 200, 'services.fine.ocr_batch_pages' => 30, 'services.fine.ocr_concurrency' => 8]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), [
            'pages' => 40, 'render' => "sleep 0.01\n",
            'tesseract' => 'if [[ "$2" == *pg-035 ]]; then exit 1; fi' . "\nsleep 0.01\n",
        ]);
        $provider = $this->provider();

        $result = $this->run_($pdf, $provider);

        $this->assertSame(30, $result['coverage']['pages_read']);
        $this->assertSame(40, $result['coverage']['pages_total']);
        $this->assertSame([], self::imageParts($provider->calls[0]), 'segue pelo texto do OCR, sem imagens');
    }

    public function test_the_pages_are_united_in_order(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 12]);

        $this->run_($pdf);

        $line = array_values(array_filter($this->toolCalls(), fn ($l) => str_starts_with($l, 'pdfunite ')))[0];
        preg_match_all('#pg-(\d{3})\.pdf#', $line, $m);
        $this->assertSame(range(1, 12), array_map('intval', $m[1]), 'pg-010 depois de pg-009, não depois de pg-001');
    }

    public function test_a_single_page_pdf_does_not_need_pdfunite(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 1]);
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertSame(0, $this->toolCount('pdfunite'));
        $this->assertSame([], self::imageParts($provider->calls[0]));
    }

    public function test_the_log_names_the_path_without_content(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = ['m' => $e->message, 'c' => $e->context];
        });
        $ocrText = FineSyntheticText::readable(3);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), $ocrText);

        $this->run_($pdf);

        $all = json_encode($logged, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('FINE extraction: ocr path', $all);
        $this->assertStringContainsString('FINE extraction completed', $all);
        $this->assertStringContainsString('"path":"ocr"', $all);
        foreach ([mb_substr($ocrText, 0, 40), mb_substr($ocrText, 200, 30), 'Banco Exemplo'] as $needle) {
            $this->assertStringNotContainsString(json_encode($needle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $all, 'nada do conteúdo vai para o log');
        }
    }

    public function test_the_ocr_text_obeys_the_character_cap(): void
    {
        config(['services.fine.max_chars' => 500]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(30));
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertLessThan(800, mb_strlen($provider->calls[0][1]['content']));
        $this->assertGreaterThan(0, $this->toolCount('tesseract'));
    }

    /** @return array<string, array{string, bool}> */
    public static function outorgaLines(): array
    {
        return [
            'linha com 3 dígitos' => ["  Outorga: 563,89€\n  Certifique-se", true],
            'linha com milhares' => ["Outorga: 1 563,89 €", true],
            'milhares com ponto' => ["Outorga: 1.563,89€", true],
            'prosa que menciona outorga' => ['Contratação e recolha de documentação para formalização (outorga, escritura publica ou Casa Pronta).', false],
            'a meio da linha' => ["Outros custos: Outorga: 563,89€", false],
            'Outorga sem valor' => ["Outorga: a definir", false],
            'outra linha de custos' => ["Imposto de Selo sobre Compra e Venda: 1 400,00€", false],
        ];
    }

    /**
     * @dataProvider outorgaLines
     */
    public function test_the_outorga_note_is_added_only_when_the_text_has_that_line(string $line, bool $expected): void
    {
        $text = FineSyntheticText::readable(3) . $line . "\n";
        $pdf = $this->stubTools($text, '');
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $user = $provider->calls[0][1]['content'];
        $this->assertStringContainsString('Montante do empréstimo a conceder', $user, 'âncora: o texto da FINE foi mesmo enviado');
        $this->assertSame($expected, str_contains($user, 'Outorga: <valor>'));
        if ($expected) {
            $this->assertStringContainsString('despesas_escritura', $user);
            $this->assertStringEndsWith("\n\nDevolve o JSON com os campos extraídos.", $user);
        }
    }

    public function test_a_fine_without_the_outorga_line_gets_exactly_the_old_user_prompt(): void
    {
        $text = FineSyntheticText::readable(3);
        $pdf = $this->stubTools($text, '');
        $provider = $this->provider();

        $this->run_($pdf, $provider);

        $this->assertSame("Texto integral da FINE:\n\n" . $text . "\n\nDevolve o JSON com os campos extraídos.", $provider->calls[0][1]['content']);
    }

    public function test_pages_are_rendered_with_a_pixel_bound_not_a_dpi(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 2]);

        $this->run_($pdf);

        $renders = array_values(array_filter($this->toolCalls(), fn ($l) => str_starts_with($l, 'pdftoppm ')));
        $this->assertCount(2, $renders);
        foreach ($renders as $line) {
            $this->assertStringContainsString('-scale-to 2400 ', $line, 'o lado maior fica limitado, seja qual for o tamanho da página');
            $this->assertStringNotContainsString(' -r ', $line, 'uma resolução fixa pede gigabytes numa página enorme');
        }
    }

    public function test_at_most_the_concurrency_of_page_images_exist_at_any_time(): void
    {
        config(['services.fine.ocr_concurrency' => 2]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(8), ['pages' => 8]);

        $this->run_($pdf);

        $counts = array_map('intval', array_filter(explode("\n", (string) file_get_contents($this->dir . '/pngs.calls')), 'strlen'));
        $this->assertCount(8, $counts, 'âncora: o tesseract correu nas 8 páginas');
        $this->assertGreaterThan(0, max($counts));
        $this->assertLessThanOrEqual(2, max($counts), 'cada página reconhece-se e apaga-se antes de se renderizarem muitas mais');
    }

    public function test_the_ocr_commands_run_under_nice(): void
    {
        config(['services.fine.ocr_nice' => 7]);
        $bin = $this->dir . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/nice', "#!/bin/bash\necho \"nice \$1 \$2\" >> " . escapeshellarg($this->dir . '/nice.calls') . "\nshift 2\nexec \"\$@\"\n");
        chmod($bin . '/nice', 0755);
        $oldPath = getenv('PATH');
        putenv('PATH=' . $bin . ':' . $oldPath);
        try {
            $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['pages' => 2]);
            $provider = $this->provider();

            $this->run_($pdf, $provider);
        } finally {
            putenv('PATH=' . $oldPath);
            @unlink($bin . '/nice');
            @rmdir($bin);
        }

        $this->assertSame(4, substr_count((string) file_get_contents($this->dir . '/nice.calls'), 'nice -n 7'), '2 renders + 2 OCR');
        $this->assertSame([], self::imageParts($provider->calls[0]), 'e o OCR funcionou através do nice');
    }

    public function test_a_busy_host_skips_the_ocr_instead_of_piling_up_processes(): void
    {
        config(['services.fine.ocr_max_runs' => 1]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $held = fopen($this->ocr . '/fine_ocr_slot_0.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB), 'âncora: o lugar único está ocupado por outro OCR');
        $provider = $this->provider();

        try {
            $this->run_($pdf, $provider);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $this->assertSame(0, $this->toolCount('tesseract'));
        $this->assertSame(0, $this->toolCount('pdfinfo'));
        $this->assertCount(3, self::imageParts($provider->calls[0]));
    }

    public function test_the_slot_is_released_after_a_run_and_after_a_failure(): void
    {
        config(['services.fine.ocr_max_runs' => 1]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['tesseract' => 'exit 1' . "\n"]);
        $this->run_($pdf);   // falha -> imagens
        $before = $this->toolCount('tesseract');
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider();

        $this->run_($pdf, $provider);   // se o lugar não tivesse sido libertado, saltava o OCR

        $this->assertSame([], self::imageParts($provider->calls[0]));
        $this->assertSame(3, $this->toolCount('tesseract') - $before);
    }

    public function test_a_hung_page_step_times_out_without_waiting_for_the_whole_budget(): void
    {
        config(['services.fine.ocr_step_timeout_seconds' => 1, 'services.fine.ocr_budget_seconds' => 60]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['tesseract' => 'sleep 30' . "\n"]);
        $provider = $this->provider();

        $started = microtime(true);
        $this->run_($pdf, $provider);

        $this->assertLessThan(15, microtime(true) - $started, 'o passo preso morreu ao fim de ~1 s e não ao fim dos 60 s do orçamento');
        $this->assertCount(3, self::imageParts($provider->calls[0]));
        $this->assertSame([], $this->ocrDirs());
    }

    public function test_a_non_json_answer_on_the_ocr_text_is_retried_on_the_images(): void
    {
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider(['Não consigo ler isto.', json_encode(['fields' => self::FIELDS])]);

        $result = $this->run_($pdf, $provider);

        $this->assertCount(2, $provider->calls);
        $this->assertSame([], self::imageParts($provider->calls[0]));
        $this->assertCount(3, self::imageParts($provider->calls[1]));
        $this->assertSame(150000.0, (float) $result['extracted']['montante_credito']['value']);
    }

    public function test_ocr_text_that_does_not_look_like_a_fine_says_so_without_a_second_reading(): void
    {
        // Prosa portuguesa que se lê (passa o FineTextLayer) mas sem palavras de FINE.
        $prose = '';
        for ($page = 1; $page <= 3; $page++) {
            $prose .= str_repeat('O cliente deve entregar os documentos que o banco pede para a marcação da visita e não esquecer de levar o cartão. ', 8) . "\n\x0C";
        }
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), $prose);
        $provider = $this->provider(json_encode(['fields' => ['mutuante_nome' => ['value' => null, 'confidence' => 0]]]));

        try {
            $this->run_($pdf, $provider);
            $this->fail('Esperava-se «não parece uma FINE».');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::NOT_A_FINE_MESSAGE, $e->getMessage(), 'o texto leu-se bem: «ilegível» seria falso');
        }

        $this->assertGreaterThan(0, $this->toolCount('tesseract'), 'âncora: o OCR correu');
        $this->assertCount(1, $provider->calls, 'sem segunda leitura por imagem');
    }

    public function test_no_images_are_tried_when_the_time_for_them_is_gone(): void
    {
        config(['services.fine.vision_after_ocr_seconds' => 0]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider(json_encode(['fields' => ['mutuante_nome' => ['value' => null, 'confidence' => 0]]]));

        try {
            $this->run_($pdf, $provider);
            $this->fail('Esperava-se a mensagem de PDF ilegível.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }

        $this->assertCount(1, $provider->calls, 'só o pedido com o texto do OCR');
        $this->assertSame([], array_values(array_filter($this->toolCalls(), fn ($l) => str_contains($l, '-jpeg'))));
    }

    public function test_a_pdftotext_failure_does_not_log_the_text_it_printed(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = ['m' => $e->message, 'c' => $e->context];
        });
        $pdf = $this->stubTools('', '');
        config(['services.fine.pdftotext_bin' => $this->script('pdftotext-fail', 'echo "Montante 150 000,00 EUR Maria Silva"' . "\n" . 'exit 1' . "\n")]);

        try {
            $this->run_($pdf);
            $this->fail('Esperava-se a falha do pdftotext.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Falha ao converter o PDF', $e->getMessage());
        }

        $all = json_encode($logged, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('FINE pdftotext failed', $all, 'âncora: a falha foi registada');
        $this->assertStringNotContainsString('Maria Silva', $all);
        $this->assertStringNotContainsString('150 000', $all);
    }

    /** @return array<string, array{string, bool}> palavras de FINE no texto do OCR -> volta a tentar pelas imagens? */
    public static function anchorBoundaries(): array
    {
        return [
            'duas palavras de FINE: é outro documento' => ['taeg euribor', false],
            'três palavras de FINE: tem cara de FINE' => ['taeg euribor mutuante', true],
        ];
    }

    /**
     * @dataProvider anchorBoundaries
     */
    public function test_the_retry_on_the_images_starts_exactly_at_three_fine_words(string $anchors, bool $retries): void
    {
        $prose = '';
        for ($page = 1; $page <= 3; $page++) {
            $prose .= str_repeat('O cliente deve entregar os documentos que o banco pede para a marcação da visita e não esquecer de levar o cartão. ', 8) . "\n\x0C";
        }
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), $prose . $anchors . "\n");
        $provider = $this->provider(json_encode(['fields' => ['mutuante_nome' => ['value' => null, 'confidence' => 0]]]));

        try {
            $this->run_($pdf, $provider);
            $this->fail('Esperava-se uma mensagem de erro.');
        } catch (RuntimeException $e) {
            $this->assertSame($retries ? FineExtractionService::UNREADABLE_PDF_MESSAGE : FineExtractionService::NOT_A_FINE_MESSAGE, $e->getMessage());
        }

        $this->assertGreaterThan(0, $this->toolCount('tesseract'), 'âncora: o OCR correu');
        $this->assertCount($retries ? 2 : 1, $provider->calls);
    }

    public function test_no_images_are_tried_after_a_slow_ocr_failure_either(): void
    {
        config(['services.fine.vision_after_ocr_seconds' => 0]);
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3), ['tesseract' => 'exit 1' . "\n"]);
        $provider = $this->provider();

        try {
            $this->run_($pdf, $provider);
            $this->fail('Esperava-se a mensagem de PDF ilegível.');
        } catch (RuntimeException $e) {
            $this->assertSame(FineExtractionService::UNREADABLE_PDF_MESSAGE, $e->getMessage());
        }

        $this->assertGreaterThan(0, $this->toolCount('tesseract'), 'âncora: o OCR falhou mesmo');
        $this->assertSame([], $provider->calls, 'nem texto nem imagens foram ao modelo');
        $this->assertSame([], array_values(array_filter($this->toolCalls(), fn ($l) => str_contains($l, '-jpeg'))));
    }

    public function test_a_lock_file_that_cannot_be_opened_for_writing_does_not_switch_the_ocr_off(): void
    {
        // Um ficheiro de bloqueio de outro utilizador não se abre com 'c'. Aqui um
        // diretório no seu lugar faz o mesmo (a abertura de escrita falha, a de leitura não).
        mkdir($this->ocr . '/fine_ocr_slot_0.lock');
        mkdir($this->ocr . '/fine_ocr_slot_1.lock');
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));
        $provider = $this->provider();

        try {
            $this->run_($pdf, $provider);
        } finally {
            @rmdir($this->ocr . '/fine_ocr_slot_0.lock');
            @rmdir($this->ocr . '/fine_ocr_slot_1.lock');
        }

        $this->assertSame(3, $this->toolCount('tesseract'));
        $this->assertSame([], self::imageParts($provider->calls[0]));
    }

    public function test_an_ocr_failure_logs_only_the_exception_class(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = ['m' => $e->message, 'c' => $e->context];
        });
        $pdf = $this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3));

        $text = (new FineOcr())->searchableText($pdf, fn () => throw new RuntimeException('Maria Silva 150 000,00'));

        $this->assertNull($text);
        $all = json_encode($logged, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('FINE OCR failed', $all, 'âncora: a falha foi registada');
        $this->assertStringContainsString('RuntimeException', $all);
        $this->assertStringNotContainsString('Maria Silva', $all);
        $this->assertSame([], $this->ocrDirs());
    }

    /** O que os valores por omissão valem quando a Coolify passa as variáveis vazias (compose). */
    public function test_the_defaults_survive_empty_environment_variables(): void
    {
        $keys = ['FINE_OCR_ENABLED', 'FINE_OCR_CONCURRENCY', 'FINE_OCR_MAX_RUNS', 'FINE_OCR_BUDGET_SECONDS', 'FINE_OCR_SLOT_WAIT_SECONDS',
            'FINE_OCR_STEP_TIMEOUT_SECONDS', 'FINE_OCR_NICE', 'FINE_OCR_SCALE_TO', 'FINE_OCR_TMP_DIR', 'FINE_VISION_AFTER_OCR_SECONDS',
            'FINE_TESSERACT_BIN', 'FINE_PDFINFO_BIN', 'FINE_PDFUNITE_BIN', 'FINE_OCR_LANG'];
        $old = [];
        foreach ($keys as $key) {
            $old[$key] = getenv($key);
            putenv($key . '=');
        }
        try {
            $fine = (require base_path('config/services.php'))['fine'];
        } finally {
            foreach ($old as $key => $value) {
                $value === false ? putenv($key) : putenv($key . '=' . $value);
            }
        }

        $this->assertTrue($fine['ocr_enabled'], 'ligado por omissão');
        $this->assertSame(max(1, min(6, intdiv(FineOcr::cpuCount(), 2))), $fine['ocr_concurrency'], 'metade dos CPUs, no máximo 6');
        $this->assertLessThanOrEqual(6, $fine['ocr_concurrency']);
        $this->assertSame(2, $fine['ocr_max_runs']);
        $this->assertSame(60, $fine['ocr_budget_seconds']);
        $this->assertSame(10, $fine['ocr_slot_wait_seconds']);
        $this->assertSame(60, $fine['ocr_step_timeout_seconds']);
        $this->assertSame(10, $fine['ocr_nice']);
        $this->assertSame(2400, $fine['ocr_scale_to']);
        // #691 F5: on the storage volume the scheduler shares, not a container's /tmp.
        $this->assertSame(storage_path('app/ocr-tmp'), $fine['ocr_tmp_dir']);
        $this->assertSame(90, $fine['vision_after_ocr_seconds']);
        $this->assertSame(['tesseract', 'pdfinfo', 'pdfunite', 'por'], [$fine['tesseract_bin'], $fine['pdfinfo_bin'], $fine['pdfunite_bin'], $fine['ocr_lang']]);
    }

    /** @return array<string, array{string, bool}> */
    public static function enabledValues(): array
    {
        return ['0' => ['0', false], 'false' => ['false', false], 'off' => ['off', false], 'no' => ['no', false], '1' => ['1', true], 'true' => ['true', true], 'vazio' => ['', true]];
    }

    /**
     * @dataProvider enabledValues
     */
    public function test_the_kill_switch_reads_the_usual_off_words(string $value, bool $expected): void
    {
        $old = getenv('FINE_OCR_ENABLED');
        putenv('FINE_OCR_ENABLED=' . $value);
        try {
            $fine = (require base_path('config/services.php'))['fine'];
        } finally {
            $old === false ? putenv('FINE_OCR_ENABLED') : putenv('FINE_OCR_ENABLED=' . $old);
        }

        $this->assertSame($expected, $fine['ocr_enabled']);
    }

    public function test_the_result_carries_where_the_text_came_from(): void
    {
        $text = $this->provider();
        $r = $this->run_($this->stubTools(FineSyntheticText::readable(20), ''), $text);
        $this->assertSame('text', $r['source']);

        $ocr = $this->provider();
        $r = $this->run_($this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::readable(3)), $ocr);
        $this->assertSame('ocr', $r['source']);

        $vision = $this->provider();
        $r = $this->run_($this->stubTools(FineSyntheticText::scrambled(20), FineSyntheticText::scrambled(3, 2)), $vision);
        $this->assertSame('vision', $r['source']);
    }

    public function test_the_source_never_changes_what_the_model_is_asked(): void
    {
        $a = $this->provider();
        $this->run_($this->stubTools(FineSyntheticText::readable(20), ''), $a);
        $this->assertStringNotContainsString('source', json_encode($a->calls[0]));
    }

    /**
     * Regressão vigiada (LF-100447): um reescrever do prompt (p. ex. o do valor de
     * aquisição) deixou em dúvida se as despesas e os impostos da escritura
     * continuavam a ser pedidos. O que tem de se manter são as instruções, não as palavras.
     */
    public function test_the_prompt_keeps_asking_for_the_deed_expenses_and_taxes_as_parcels(): void
    {
        $text = FineSyntheticText::readable(3)
            . "A transmissão do imóvel está sujeita a impostos e outros custos, nomeadamente:\n"
            . "  Imposto Municipal de Transmissão de Imóveis: 2 258,98€ (valor indicativo)\n"
            . "  Imposto de Selo sobre Compra e Venda: 1 400,00€\n"
            . "  Outorga: 563,89€\n";
        $provider = $this->provider();

        $this->run_($this->stubTools($text, ''), $provider);

        $system = $provider->calls[0][0]['content'];
        $user = $provider->calls[0][1]['content'];
        foreach (['despesas_escritura', 'impostos_escritura', 'parcelas'] as $needle) {
            $this->assertStringContainsString($needle, $system, "o prompt de sistema continua a pedir {$needle}");
        }
        $this->assertMatchesRegularExpression('/despesas_escritura[^\n]*\n?[^\n]*DPA/u', $system, 'as despesas da escritura são o DPA');
        // A linha Outorga do texto leva a nota que a manda para as despesas, e o texto segue inteiro.
        $this->assertStringContainsString('Outorga: <valor>', $user);
        $this->assertStringContainsString('Imposto Municipal de Transmissão de Imóveis', $user);
        $this->assertStringContainsString('Outorga: 563,89€', $user);
        $this->assertStringEndsWith("\n\nDevolve o JSON com os campos extraídos.", $user);
    }
}
