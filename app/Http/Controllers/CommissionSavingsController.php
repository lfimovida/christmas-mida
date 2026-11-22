<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\CommissionSavings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Support\NoStore;

/**
 * LF-1651 — «Comissões a guardar»: quanto dinheiro a empresa tem de ter de
 * lado — comissões em atraso e fundo de retenção dos cancelados — por pessoa
 * e no total, acumulado até ao mês escolhido. As contas vivem em
 * App\Support\CommissionSavings; a página e a exportação leem a mesma
 * construção, para nunca divergirem.
 *
 * QUEM VÊ: só o CEO e a Direção Financeira (o `role:` da rota é ROLES, e a
 * ligação nas páginas de comissões lê canOpen — uma regra só).
 */
class CommissionSavingsController extends Controller
{
    public const ROLES = ['CEO', 'FinancialDirector'];

    /** O aviso da evolução mensal, na página e no Excel. */
    public const SERIES_CAVEAT = 'Valores recalculados com o estado de pagamento de hoje; não é o histórico do que estava guardado em cada mês.';

    public static function canOpen(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(self::ROLES);
    }

    public function index(Request $request)
    {
        $data = $this->build($request);

        return Inertia::render('Comissoes/AGuardar', [
            'month' => CommissionSavings::formatMonth($data['ym']),
            'rows' => $data['rows'],
            'totals' => $data['totals'],
            'series' => $data['series'],
            'seriesCaveat' => self::SERIES_CAVEAT,
            'today' => now()->format('d/m/Y'),
        ]);
    }

    public function export(Request $request)
    {
        $data = $this->build($request);
        $month = CommissionSavings::formatMonth($data['ym']);

        $book = new Spreadsheet();

        // ---------------------------------------------- folha 1: por pessoa
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Por pessoa');
        $sheet->fromArray([['Comissões a guardar hoje (' . now()->format('d/m/Y') . ') — acumulado até ' . $month]], null, 'A1');
        $header = ['Código', 'Nome', 'Falta recibo', 'Recibo entregue, por pagar', 'Saldo anterior (crédito)',
            'Total em atraso', 'Fundo de retenção', 'Total a guardar', 'Dívida de cancelados (deve o consultor)'];
        $keys = ['pending_receipt', 'pending_payment', 'opening_credit', 'overdue_total', 'retention_fund', 'to_keep', 'cancellation_debt'];
        $sheet->fromArray($header, null, 'A3');
        $r = 4;
        foreach ($data['rows'] as $row) {
            $sheet->fromArray(array_merge(['', ''], array_map(fn ($k) => $row[$k], $keys)), null, 'A' . $r, true);
            $this->writeIdentity($sheet, $r, $row);
            $r++;
        }
        $sheet->fromArray(array_merge(['', 'TOTAL'], array_map(fn ($k) => $data['totals'][$k], $keys)), null, 'A' . $r, true);
        $sheet->getStyle('A3:I3')->getFont()->setBold(true);
        $sheet->getStyle('A' . $r . ':I' . $r)->getFont()->setBold(true);
        $sheet->getStyle('C4:I' . $r)->getNumberFormat()->setFormatCode('#,##0.00');

        // ------------------------- folha 2: em atraso por pessoa e por mês
        $byMonth = $book->createSheet();
        $byMonth->setTitle('Em atraso por mês');
        $periods = collect($data['rows'])->flatMap(fn ($row) => array_keys($row['months']))->unique()->sort()->values()->all();
        $byMonth->fromArray(array_merge(['Código', 'Nome', 'Saldo anterior (crédito)'], $periods, ['Total em atraso']), null, 'A1');
        $r = 2;
        foreach ($data['rows'] as $row) {
            $cells = array_map(fn ($p) => $row['months'][$p] ?? 0, $periods);
            $byMonth->fromArray(array_merge(['', '', $row['opening_credit']], $cells, [$row['overdue_total']]), null, 'A' . $r, true);
            $this->writeIdentity($byMonth, $r, $row);
            $r++;
        }
        $byMonth->getStyle('1:1')->getFont()->setBold(true);

        // ------------------------------------- folha 3: acumulado mês a mês
        $series = $book->createSheet();
        $series->setTitle('Acumulado por mês');
        // A série é recalculada com o estado de hoje: o aviso vai na 1.ª linha,
        // para ninguém a ler como o saldo histórico de cada mês.
        $series->fromArray([[self::SERIES_CAVEAT]], null, 'A1');
        $series->fromArray(['Até ao mês', 'Total em atraso', 'Fundo de retenção', 'Total a guardar', 'Dívida de cancelados'], null, 'A2');
        $r = 3;
        foreach ($data['series'] as $s) {
            $series->fromArray([$s['period'], $s['overdue_total'], $s['retention_fund'], $s['to_keep'], $s['cancellation_debt']], null, 'A' . $r, true);
            $r++;
        }
        $series->getStyle('A1')->getFont()->setItalic(true);
        $series->getStyle('2:2')->getFont()->setBold(true);

        $book->setActiveSheetIndex(0);
        $filename = 'comissoes-a-guardar-' . $month . '.xlsx';

        return NoStore::apply(response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']));
    }

    /**
     * Código e nome sempre como TEXTO: o binder do PhpSpreadsheet lê um valor
     * começado por «=» como fórmula, e um nome é texto livre.
     */
    private function writeIdentity(Worksheet $sheet, int $row, array $person): void
    {
        $sheet->setCellValueExplicit('A' . $row, (string) ($person['agent_code'] ?? ''), DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('B' . $row, (string) $person['name'], DataType::TYPE_STRING);
    }

    /** O mês pedido (?mes=AAAA-MM) ou, por omissão, o último com extratos. */
    private function build(Request $request): array
    {
        $ym = CommissionSavings::parseMonth($request->query('mes')) ?? CommissionSavings::defaultMonth();
        $report = new CommissionSavings();
        $rows = $report->rows($ym);

        return [
            'ym' => $ym,
            'rows' => $rows,
            'totals' => CommissionSavings::totals($rows),
            'series' => $report->series($ym),
        ];
    }
}
