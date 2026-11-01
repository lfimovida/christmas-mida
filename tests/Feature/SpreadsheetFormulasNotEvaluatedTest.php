<?php

namespace Tests\Feature;

use App\Console\Commands\ImportCarteira;
use App\Models\CancellationDebtBalance;
use App\Models\User;
use App\Services\Rvs\RvsFileDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * LF-1140 hardening: the readers of uploaded / operator-supplied workbooks
 * never run the formula engine. A formula cell reads as the result the file
 * saved (what Excel shows); a formula saved without a result reads as nothing.
 * Cells with no formula read exactly as before.
 *
 * Each case writes the SAME workbook three ways:
 *  - plain values (no formulas): today's result, unchanged;
 *  - formulas saved with their result (what Excel writes): same result;
 *  - formulas saved WITHOUT pre-calculation (PhpSpreadsheet then stores 0
 *    as the saved result): only the engine could produce the real number,
 *    so getting it would prove the formula was evaluated.
 *
 * Values are invented.
 */
class SpreadsheetFormulasNotEvaluatedTest extends TestCase
{
    use RefreshDatabase;

    /** @var string[] */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $p) {
            @unlink($p);
        }
        parent::tearDown();
    }

    /** @param callable(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet):void $fill */
    private function workbook(callable $fill, bool $precalc = true, ?string $sheetTitle = null): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        if ($sheetTitle) {
            $sheet->setTitle($sheetTitle);
        }
        $fill($sheet);

        $path = tempnam(sys_get_temp_dir(), 'fx1140') . '.xlsx';
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas($precalc);
        $writer->save($path);

        return $this->paths[] = $path;
    }

    // ---- RvsFileDetector::probe ------------------------------------------

    private function rvsExport(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->fromArray([['Tomador', 'Recibo', 'Situacao']], null, 'A1');
            $sheet->setCellValue('A2', 'Cliente Inventado');
            $sheet->setCellValue('B2', 'R1');
            $sheet->setCellValue('C2', $mode === 'plain' ? 'anulado' : '="anu"&"lado"');
        }, precalc: $mode !== 'no-cache');
    }

    public function test_the_rvs_detector_reads_saved_values_and_never_runs_a_formula(): void
    {
        $detector = app(RvsFileDetector::class);

        $this->assertSame('cancelled-receipts', $detector->detect($this->rvsExport('plain'))['key'] ?? null, 'sem fórmulas: igual a hoje');
        $this->assertSame('cancelled-receipts', $detector->detect($this->rvsExport('cached'))['key'] ?? null, 'valor gravado pelo Excel');
        $this->assertNull($detector->detect($this->rvsExport('no-cache')), 'a fórmula foi avaliada');
    }

    // ---- import:cancellation-debt-excel -----------------------------------

    /** Atraso: Total = 10 + 20 (formula or plain), 2025 = 5. */
    private function atraso(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->fromArray([['Mediador', 'Dezembro', 'Janeiro', 'Total', '2025']], null, 'A1');
            $sheet->fromArray([['Mediador Inventado-105', 10, 20, null, 5]], null, 'A2');
            $sheet->setCellValue('D2', $mode === 'plain' ? 30 : '=B2+C2');
        }, precalc: $mode !== 'no-cache');
    }

    /** Saldos: the "Totais:" row sums 40 (formula or plain). */
    private function saldos(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->fromArray([['Mediadores:', 'Mediador Inventado 105', 'Totais:']], null, 'A1');
            $sheet->fromArray([['Jan', 40, null]], null, 'A2');
            $sheet->setCellValue('A3', 'Totais:');
            $sheet->setCellValue('B3', $mode === 'plain' ? 40 : '=SUBTOTAL(9,B2:B2)');
        }, precalc: $mode !== 'no-cache');
    }

    /** @return array{0: ?float, 1: float} [imported dívida, opening retention] */
    private function runDebtImport(string $mode): array
    {
        $user = User::where('agent_code', '1105')->first()
            ?? User::factory()->create(['agent_code' => '1105', 'email_verified_at' => now()]);

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso($mode),
            'saldos' => $this->saldos($mode),
            '--force' => true,
        ])->assertSuccessful();

        $debt = CancellationDebtBalance::where('user_id', $user->id)->where('entry_type', 'imported')->value('amount');

        return [$debt === null ? null : (float) $debt, (float) $user->fresh()->opening_retention_fund];
    }

    public function test_the_cancellation_debt_import_reads_saved_values_and_never_runs_a_formula(): void
    {
        $this->assertSame([35.0, 40.0], $this->runDebtImport('plain'), 'sem fórmulas: igual a hoje');
        $this->assertSame([35.0, 40.0], $this->runDebtImport('cached'), 'valores gravados pelo Excel');

        // Without a saved result the Total and the SUBTOTAL read as nothing:
        // only the 2025 column (a plain 5) is left, and no retention.
        $this->assertSame([5.0, 0.0], $this->runDebtImport('no-cache'), 'a fórmula foi avaliada');
    }

    // ---- import:carteira ---------------------------------------------------

    /**
     * One agent sheet: portfolio total in C6, one policy row whose G column
     * is the annualised amount (=F10*7 → 70; deliberately NOT the
     * splitting's ×12, so the command's own fallback reads differently).
     */
    private function carteira(string $mode): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
    {
        $path = $this->workbook(function ($sheet) use ($mode) {
            $sheet->setCellValue('A3', 'Nome');
            $sheet->setCellValue('C3', 'Agente Inventado');
            $sheet->setCellValue('A6', 'Carteira do Agente');
            $sheet->fromArray([['Apólice', 'Início', 'Tipo', 'NIF', 'Fracionamento', 'Cobrado', 'Anualizado', 'Estado', 'Anulação']], null, 'A9');
            $sheet->fromArray([['07/900001', null, 'VHB', '999999990', 'Mensal', 10, null, 'Ativa', null]], null, 'A10');
            if ($mode === 'plain') {
                $sheet->setCellValue('G10', 70);
                $sheet->setCellValue('C6', 70);
            } else {
                $sheet->setCellValue('G10', '=F10*7');
                $sheet->setCellValue('C6', '=SUM(G10:G10)');
            }
        }, precalc: $mode !== 'no-cache', sheetTitle: 'Carteira do Agente 900');

        return IOFactory::load($path)->getActiveSheet();
    }

    /** @return array{0: float, 1: float} [portfolio total, annualised amount of the row] */
    private function readCarteira(string $mode, string $splitting = 'Mensal'): array
    {
        $command = app(ImportCarteira::class);
        $command->setLaravel($this->app);
        $command->setOutput(new \Illuminate\Console\OutputStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\NullOutput(),
        ));

        $sheet = $this->carteira($mode);
        $call = fn (string $method, ...$args) => (new \ReflectionMethod($command, $method))->invoke($command, ...$args);

        $metadata = $call('readMetadata', $sheet, 900);
        $policies = $call('readAndPairPolicies', $sheet);
        $row = array_values($policies)[0]['raw_rows'][0];

        return [(float) $metadata['portfolio_total'], (float) $row['annualized_amount']];
    }

    public function test_the_carteira_import_reads_saved_values_and_never_runs_a_formula(): void
    {
        $this->assertSame([70.0, 70.0], $this->readCarteira('plain'), 'sem fórmulas: igual a hoje');
        $this->assertSame([70.0, 70.0], $this->readCarteira('cached'), 'valores gravados pelo Excel');

        // Saved without pre-calculation, the file carries 0 as each formula's
        // result: that 0 is what is read, never the engine's 70.
        [$total, $annual] = $this->readCarteira('no-cache');
        $this->assertSame(0.0, $total, 'a fórmula do total foi avaliada');
        $this->assertSame(0.0, $annual, 'a fórmula da linha foi avaliada');
    }
}
