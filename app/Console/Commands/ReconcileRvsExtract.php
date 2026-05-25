<?php

namespace App\Console\Commands;

use App\Imports\RealVidaPdfImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessFailedException;

/**
 * Pre-publish reconciliation check for the RVS PDF extract.
 *
 * Reads the PDF and confirms three claims before commissions are published:
 *
 *  1. PARSER COVERAGE: every itemised data row in the PDF's recognised
 *     sections (lançadas / antec / rappel) is accounted for by the parser
 *     (matched + unmatched + rappel_rows). No silent drops.
 *
 *  2. SECTION VISIBILITY: surfaces the count of rows the parser saw but
 *     deliberately did NOT ingest (acertos / AR / bare / unknown) so an
 *     RVS format change is visible BEFORE it silently moves money.
 *
 *  3. UNMATCHED POLICIES: lists policies in the PDF that aren't in our DB
 *     so Liliana can spot data-entry gaps before publishing.
 *
 * Note: this is intentionally NOT a € sum reconciliation against the page-1
 * "Comissões lançadas no mês" totals — those totals include un-itemised
 * agent-level aggregates (e.g. the floating `0,00 € 26.844,83 €` line that
 * appears in April's PDF) that have no per-policy breakdown and cannot be
 * allocated to LF consultants. The xls path doesn't expose them either.
 *
 * Usage:
 *   php artisan commissions:rvs-reconcile {pdf} --month=N --year=Y
 *
 * Exit code 0 = ready to publish (assuming FD signoff), 1 = drift detected.
 */
class ReconcileRvsExtract extends Command
{
    protected $signature = 'commissions:rvs-reconcile
                            {pdf : Path to the RVS PDF (Extrato_Conta_Efectiva_*.pdf)}
                            {--month= : Target month 1-12 (defaults to previous month)}
                            {--year=  : Target year e.g. 2026 (defaults to previous month year)}';

    protected $description = 'Reconcile a RVS PDF extract: row-level coverage + skipped sections + unmatched policies.';

    public function handle(): int
    {
        $pdf   = $this->argument('pdf');
        $month = (int) ($this->option('month') ?: now()->subMonth()->month);
        $year  = (int) ($this->option('year')  ?: now()->subMonth()->year);

        if (!is_file($pdf)) {
            $this->error("PDF not found: {$pdf}");
            return self::FAILURE;
        }

        try {
            $text = $this->pdftotext($pdf);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Reconciling {$pdf} against target month {$month}/{$year}");
        $this->line('');

        // ----- 1. PARSER COVERAGE -----
        $rawCounts = $this->countItemizedRows($text);
        $captured  = $this->captureWithParser($pdf, $month, $year);
        $stats     = $captured['stats'];

        $totalItemized = array_sum($rawCounts);
        $totalCaptured = ($stats['policies_matched'] ?? 0)
            + ($stats['unmatched']    ?? 0)
            + ($stats['rappel_rows']  ?? 0);

        $rows = [];
        foreach ($rawCounts as $section => $count) {
            $rows[] = ['PDF section' => $section, 'Rows in PDF' => $count];
        }
        $rows[] = ['PDF section' => '──────────────────────', 'Rows in PDF' => '────────'];
        $rows[] = ['PDF section' => 'Total itemised',              'Rows in PDF' => $totalItemized];
        $rows[] = ['PDF section' => 'Parser policies_matched',     'Rows in PDF' => $stats['policies_matched'] ?? 0];
        $rows[] = ['PDF section' => 'Parser unmatched (in PDF, not in DB)', 'Rows in PDF' => $stats['unmatched']    ?? 0];
        $rows[] = ['PDF section' => 'Parser rappel_rows',          'Rows in PDF' => $stats['rappel_rows']  ?? 0];
        $rows[] = ['PDF section' => 'Sum captured',                'Rows in PDF' => $totalCaptured];
        $this->table(['PDF section', 'Rows in PDF'], $rows);

        $coverageOk = ($totalCaptured === $totalItemized);
        if ($coverageOk) {
            $this->info('✓ Every itemised PDF row is accounted for.');
        } else {
            $this->error('✗ COVERAGE DRIFT: ' . ($totalItemized - $totalCaptured)
                . ' itemised rows are not accounted for by the parser. Investigate before publishing.');
        }

        // ----- 2. SECTION VISIBILITY -----
        $this->line('');
        $this->info('Rows seen in PDF but intentionally NOT ingested (xls path doesn\'t expose them either):');
        $skippedRows = [
            ['Bucket' => 'Acertos por apuramento final de rappel', 'Rows' => $stats['acertos_skipped'] ?? 0],
            ['Bucket' => 'Comissões AR',                            'Rows' => $stats['ar_skipped']      ?? 0],
            ['Bucket' => 'Bare Comissões / Rappel summaries',       'Rows' => $stats['bare_skipped']    ?? 0],
            ['Bucket' => 'Unknown / format-changed sections',       'Rows' => $stats['unknown_skipped'] ?? 0],
        ];
        $this->table(['Bucket', 'Rows'], $skippedRows);

        if (($stats['unknown_skipped'] ?? 0) > 0) {
            $this->warn('⚠ Unknown PDF section headers detected. Check storage/logs/laravel.log for `RealVidaPdfImport: unknown RVS section header` entries — the parser may need an update.');
        }

        // ----- 3. UNMATCHED POLICIES -----
        $unmatched = $captured['unmatched'] ?? [];
        $this->line('');
        $this->info('Policies in PDF that don\'t exist in our DB: ' . count($unmatched));
        if (!empty($unmatched)) {
            $sample = array_slice($unmatched, 0, 15);
            $tbl = [];
            foreach ($sample as $u) {
                $tbl[] = [
                    'Policy'  => $u['number'],
                    'Produto' => $u['produto'],
                    'Prémio'  => isset($u['premio']) ? number_format($u['premio'], 2, ',', '.') . ' €' : '—',
                    'Source'  => $u['source'],
                ];
            }
            $this->table(['Policy', 'Produto', 'Prémio', 'Source'], $tbl);
            if (count($unmatched) > 15) {
                $this->line('  ... + ' . (count($unmatched) - 15) . ' more (see import-stats modal for full list).');
            }
        }

        $this->line('');
        if (!$coverageOk) {
            $this->error('Reconciliation FAILED. Do not publish until coverage drift is investigated.');
            return self::FAILURE;
        }

        $this->info('✓ Reconciliation passed. Safe to publish after FD signs off on the consultant numbers.');
        return self::SUCCESS;
    }

    private function pdftotext(string $pdf): string
    {
        // Explicit PATH: Symfony Process builds the child env from $_SERVER/$_ENV,
        // which can lack PATH under php-fpm / built-in server, causing exit 127.
        $path = trim((getenv('PATH') ?: '') . ':/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin', ':');
        $proc = new Process(['pdftotext', '-layout', $pdf, '-'], null, ['PATH' => $path]);
        $proc->setTimeout(60);
        try {
            $proc->mustRun();
        } catch (ProcessFailedException $e) {
            throw new \RuntimeException('Falha a executar `pdftotext`. Verifique que o Poppler está instalado (apt install poppler-utils).');
        }
        return $proc->getOutput();
    }

    private function countItemizedRows(string $text): array
    {
        $counts = [
            'Ramo Vida - lançadas'      => 0,
            'Ramo Vida - antec'         => 0,
            'Ramo Vida - rappel'        => 0,
            'Ramo Não Vida - lançadas'  => 0,
            'Ramo Não Vida - antec'     => 0,
            'Ramo Não Vida - rappel'    => 0,
        ];
        $section = null;
        foreach (preg_split('/\R/', $text) as $line) {
            $trim = trim($line);
            if      ($trim === 'Ramo Vida - Comissões antecipadas/a deduzir no mês')          $section = 'Ramo Vida - antec';
            elseif  ($trim === 'Ramo Não Vida - Comissões antecipadas/a deduzir no mês')      $section = 'Ramo Não Vida - antec';
            elseif  ($trim === 'Ramo Vida - Comissões lançadas/a deduzir no mês')             $section = 'Ramo Vida - lançadas';
            elseif  ($trim === 'Ramo Não Vida - Comissões lançadas/a deduzir no mês')         $section = 'Ramo Não Vida - lançadas';
            elseif  ($trim === 'Ramo Vida - Rappel antecipado/a deduzir no mês')              $section = 'Ramo Vida - rappel';
            elseif  ($trim === 'Ramo Não Vida - Rappel antecipado/a deduzir no mês')          $section = 'Ramo Não Vida - rappel';
            elseif  (preg_match('/^Ramo /', $trim) || str_starts_with($trim, 'Sub-total')
                  || str_starts_with($trim, 'Conta Corrente')) $section = null;

            if ($section !== null && preg_match('/^\s*\d{2}-\d{6}/', $line)) {
                $counts[$section]++;
            }
        }
        return $counts;
    }

    private function captureWithParser(string $pdf, int $month, int $year): array
    {
        $importer = new RealVidaPdfImport();
        $importer->setTargetMonth($month, $year);

        $stats = [];
        $unmatched = [];
        DB::beginTransaction();
        try {
            $importer->import($pdf);
            $stats = $importer->getStats();
            $unmatched = $importer->getUnmatched();
        } finally {
            DB::rollBack();
        }
        return ['stats' => $stats, 'unmatched' => $unmatched];
    }
}
