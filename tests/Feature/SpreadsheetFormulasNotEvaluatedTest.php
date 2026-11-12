<?php

namespace Tests\Feature;

use App\Console\Commands\ImportCarteira;
use App\Models\CancellationDebtBalance;
use App\Models\Policy;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\Rvs\RvsFileDetector;
use App\Services\Rvs\RvsSnapshotImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * LF-1140 hardening: the readers of uploaded / operator-supplied workbooks
 * never run the formula engine. A formula cell reads as the result the file
 * saved (what Excel shows). Cells with no formula read exactly as before.
 *
 * Each case writes the SAME invented workbook in up to four ways:
 *  - plain:       no formulas — today's result, unchanged;
 *  - cached:      formulas saved with their result (what Excel writes);
 *  - placeholder: written WITHOUT pre-calculation — PhpSpreadsheet stores
 *                 <v>0</v> as each formula's "result";
 *  - no-result:   the formula has no <v> at all (the file carries no value).
 *
 * The money imports (carteira, cancellation debt) must REFUSE a file whose
 * numbers it does not carry, naming the sheet and cell, and store nothing.
 * The RVS snapshot/detector must read such a cell as unreadable (null), never 0.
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

    /**
     * @param callable(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet):void $fill
     * @param 'plain'|'cached'|'placeholder'|'no-result' $mode
     */
    private function workbook(callable $fill, string $mode, ?string $sheetTitle = null): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        if ($sheetTitle) {
            $sheet->setTitle($sheetTitle);
        }
        $fill($sheet);

        $path = tempnam(sys_get_temp_dir(), 'fx1140') . '.xlsx';
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas($mode === 'plain' || $mode === 'cached');
        $writer->save($path);

        if ($mode === 'no-result') {
            // Drop the <v> PhpSpreadsheet writes after each formula.
            $zip = new \ZipArchive();
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $stripped = preg_replace('#(</f>)<v>[^<]*</v>#', '$1', $xml, -1, $count);
            $this->assertGreaterThan(0, $count, 'pré-condição: havia <v> para retirar');
            $zip->addFromString('xl/worksheets/sheet1.xml', $stripped);
            $zip->close();
        }

        return $this->paths[] = $path;
    }

    private function formulas(string $mode): bool
    {
        return $mode !== 'plain';
    }

    // ---- RvsFileDetector::probe ------------------------------------------

    private function rvsExport(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->fromArray([['Tomador', 'Recibo', 'Situacao']], null, 'A1');
            $sheet->setCellValue('A2', 'Cliente Inventado');
            $sheet->setCellValue('B2', 'R1');
            $sheet->setCellValue('C2', $this->formulas($mode) ? '="anu"&"lado"' : 'anulado');
        }, $mode);
    }

    public function test_the_rvs_detector_reads_saved_values_and_never_runs_a_formula(): void
    {
        $detector = app(RvsFileDetector::class);

        $this->assertSame('cancelled-receipts', $detector->detect($this->rvsExport('plain'))['key'] ?? null, 'sem fórmulas: igual a hoje');
        $this->assertSame('cancelled-receipts', $detector->detect($this->rvsExport('cached'))['key'] ?? null, 'valor gravado pelo Excel');
        $this->assertNull($detector->detect($this->rvsExport('placeholder')), 'a fórmula foi avaliada');
        $this->assertNull($detector->detect($this->rvsExport('no-result')), 'sem valor gravado: ilegível, não reconhecido');
    }

    // ---- RvsSnapshotImporter -------------------------------------------------

    public function test_the_rvs_snapshot_reads_a_formula_with_no_saved_result_as_null_never_zero(): void
    {
        $path = $this->workbook(function ($sheet) {
            $sheet->fromArray([['Modalidade', 'Apolice', 'Recibo', 'Premio Total', 'Situacao']], null, 'A1');
            $sheet->fromArray([['7', '900001', 'R-FX', null, 'anulado']], null, 'A2');
            $sheet->setCellValue('D2', '=10+32.1');
        }, 'no-result');

        app(RvsSnapshotImporter::class)->import($path, 'cancelled-receipts');

        $this->assertNull(RvsSnapshotReceipt::where('receipt_number', 'R-FX')->value('premium_total'), 'ilegível = null, nunca 0');
    }

    // ---- import:cancellation-debt-excel -----------------------------------

    /** Atraso: Total = 10 + 20 (formula or plain), 2025 = 5. */
    private function atraso(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->setTitle('Atraso 2026');
            $sheet->fromArray([['Mediador', 'Dezembro', 'Janeiro', 'Total', '2025']], null, 'A1');
            $sheet->fromArray([['Mediador Inventado-105', 10, 20, null, 5]], null, 'A2');
            $sheet->setCellValue('D2', $this->formulas($mode) ? '=B2+C2' : 30);
        }, $mode);
    }

    /** Saldos: the "Totais:" row sums 40 (formula or plain). */
    private function saldos(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->fromArray([['Mediadores:', 'Mediador Inventado 105', 'Totais:']], null, 'A1');
            $sheet->fromArray([['Jan', 40, null]], null, 'A2');
            $sheet->setCellValue('A3', 'Totais:');
            $sheet->setCellValue('B3', $this->formulas($mode) ? '=SUBTOTAL(9,B2:B2)' : 40);
        }, $mode);
    }

    private function debtUser(): User
    {
        return User::where('agent_code', '1105')->first()
            ?? User::factory()->create(['agent_code' => '1105', 'email_verified_at' => now(), 'opening_retention_fund' => 0]);
    }

    /** @return array{0: ?float, 1: float} [imported dívida, opening retention] */
    private function runDebtImport(string $mode): array
    {
        $user = $this->debtUser();

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso($mode),
            'saldos' => $this->saldos($mode),
            '--force' => true,
            '--sign-reviewed' => true,
        ])->assertSuccessful();

        $debt = CancellationDebtBalance::where('user_id', $user->id)->where('entry_type', 'imported')->value('amount');

        return [$debt === null ? null : (float) $debt, (float) $user->fresh()->opening_retention_fund];
    }

    public function test_the_cancellation_debt_import_reads_saved_values_and_never_runs_a_formula(): void
    {
        $this->assertSame([35.0, 40.0], $this->runDebtImport('plain'), 'sem fórmulas: igual a hoje');
        $this->assertSame([35.0, 40.0], $this->runDebtImport('cached'), 'valores gravados pelo Excel');
    }

    public function test_the_cancellation_debt_import_refuses_a_formula_with_no_saved_result_and_stores_nothing(): void
    {
        $user = $this->debtUser();

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso('no-result'),
            'saldos' => $this->saldos('plain'),
            '--force' => true,
            '--sign-reviewed' => true,
        ])
            ->expectsOutputToContain('Folha «Atraso 2026», célula D2')
            ->assertFailed();

        $this->assertSame(0, CancellationDebtBalance::where('user_id', $user->id)->count(), 'nada gravado');
        $this->assertSame(0.0, (float) $user->fresh()->opening_retention_fund, 'nada gravado (nem a retenção do outro livro)');

        // The SUBTOTAL of the Saldos book, same rule.
        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso('plain'),
            'saldos' => $this->saldos('no-result'),
            '--force' => true,
            '--sign-reviewed' => true,
        ])
            ->expectsOutputToContain('célula B3')
            ->assertFailed();

        $this->assertSame(0, CancellationDebtBalance::where('user_id', $user->id)->count(), 'nada gravado');
    }

    /**
     * A book written without pre-calculation carries <v>0</v> as each
     * formula's "result". Read as data, Total 30 → 0 and SUBTOTAL 40 → 0: the
     * dívida would drop from 35 to 5 and the retention fund from 40 to 0,
     * replacing the entries already there. A formula saved as 0 over non-zero
     * inputs is refused, the whole file, before any write.
     */
    public function test_the_cancellation_debt_import_refuses_zero_placeholders_and_keeps_what_was_there(): void
    {
        // What a previous, good import left.
        $this->assertSame([35.0, 40.0], $this->runDebtImport('plain'), 'pré-condição');
        $user = $this->debtUser();
        $before = CancellationDebtBalance::where('user_id', $user->id)->orderBy('id')->get(['id', 'amount', 'balance_after'])->toArray();

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso('placeholder'),
            'saldos' => $this->saldos('plain'),
            '--force' => true,
            '--sign-reviewed' => true,
        ])
            ->expectsOutputToContain('Folha «Atraso 2026», célula D2')
            ->assertFailed();

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso('plain'),
            'saldos' => $this->saldos('placeholder'),
            '--force' => true,
            '--sign-reviewed' => true,
        ])
            ->expectsOutputToContain('célula B3')
            ->assertFailed();

        $this->assertSame($before, CancellationDebtBalance::where('user_id', $user->id)->orderBy('id')->get(['id', 'amount', 'balance_after'])->toArray(), 'a dívida ficou como estava');
        $this->assertSame(40.0, (float) $user->fresh()->opening_retention_fund, 'o fundo de retenção ficou como estava');
    }

    public function test_a_formula_genuinely_worth_zero_is_still_accepted(): void
    {
        // =B2-B2 saved as 0 by Excel over a non-zero input would look the
        // same — but a SUBTOTAL over zeros is a real 0 and must pass.
        $path = $this->workbook(function ($sheet) {
            $sheet->fromArray([['Mediadores:', 'Mediador Inventado 105', 'Totais:']], null, 'A1');
            $sheet->setCellValue('A2', 'Jan');
            // setCellValue, not fromArray: fromArray skips a 0 (loose null
            // comparison), and an absent input would not test anything.
            $sheet->setCellValue('B2', 0);
            $sheet->setCellValue('A3', 'Totais:');
            $sheet->setCellValue('B3', '=SUBTOTAL(9,B2:B2)');
        }, 'cached');
        $this->assertTrue(IOFactory::load($path)->getActiveSheet()->cellExists('B2'), 'pré-condição: a entrada existe e vale 0');
        $this->debtUser();

        $this->artisan('import:cancellation-debt-excel', [
            'atraso' => $this->atraso('plain'),
            'saldos' => $path,
            '--force' => true,
            '--sign-reviewed' => true,
        ])->assertSuccessful();
    }

    // ---- import:carteira ---------------------------------------------------

    private const CARTEIRA_SHEET = 'Carteira do Agente 900';

    /**
     * One agent sheet: portfolio total in C6, one policy row whose G column
     * is the annualised amount (=F10*7 → 70; deliberately NOT the splitting's
     * ×12, so the command's own fallback would read differently).
     */
    private function carteiraFile(string $mode): string
    {
        return $this->workbook(function ($sheet) use ($mode) {
            $sheet->setCellValue('A3', 'Nome');
            $sheet->setCellValue('C3', 'Agente Inventado');
            $sheet->setCellValue('A6', 'Carteira do Agente');
            $sheet->fromArray([['Apólice', 'Início', 'Tipo', 'NIF', 'Fracionamento', 'Cobrado', 'Anualizado', 'Estado', 'Anulação']], null, 'A9');
            $sheet->fromArray([['07/900001', null, 'VHB', '999999990', 'Mensal', 10, null, 'Ativa', null]], null, 'A10');
            if ($this->formulas($mode)) {
                $sheet->setCellValue('G10', '=F10*7');
                $sheet->setCellValue('C6', '=SUM(G10:G10)');
            } else {
                $sheet->setCellValue('G10', 70);
                $sheet->setCellValue('C6', 70);
            }
        }, $mode, self::CARTEIRA_SHEET);
    }

    /** @return array{0: float, 1: float} [portfolio total, annualised amount of the row] */
    private function readCarteira(string $mode): array
    {
        $command = app(ImportCarteira::class);
        $command->setLaravel($this->app);
        $command->setOutput(new \Illuminate\Console\OutputStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\NullOutput(),
        ));

        $sheet = IOFactory::load($this->carteiraFile($mode))->getActiveSheet();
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
    }

    /** @dataProvider unreadableCarteiras */
    public function test_the_carteira_import_refuses_a_file_whose_numbers_it_does_not_carry(string $mode, string $cell): void
    {
        // The command exit()s without these (loadCaches); they are seeded on DEV/prod.
        foreach (['active' => 'Ativa', 'cancelled' => 'Anulada'] as $slug => $name) {
            \App\Models\PolicyStatus::firstWhere('slug', $slug)
                ?? \App\Models\PolicyStatus::forceCreate(['name' => $name, 'slug' => $slug]);
        }

        $policies = Policy::count();
        $users = User::count();

        $this->artisan('import:carteira', ['path' => $this->carteiraFile($mode), '--force' => true])
            ->expectsOutputToContain('Folha «' . self::CARTEIRA_SHEET . '», célula ' . $cell)
            ->assertFailed();

        $this->assertSame($policies, Policy::count(), 'nenhuma apólice gravada');
        $this->assertSame($users, User::count(), 'nenhum utilizador criado');
    }

    public static function unreadableCarteiras(): array
    {
        return [
            // No <v>: the first formula in the sheet (C6, the portfolio total).
            'formula with no saved result' => ['no-result', 'C6'],
            // <v>0</v> placeholders: G10 = 0 while F10 charges 10.
            'saved 0 in G with a charge in F' => ['placeholder', 'G10'],
        ];
    }
}
