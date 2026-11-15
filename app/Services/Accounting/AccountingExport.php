<?php

namespace App\Services\Accounting;

use App\Models\AccountingDocument;
use App\Services\ProcessEmail\AttachmentStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/**
 * LF-1656 — o que ela envia à contabilidade: um ZIP com os ficheiros do mês
 * (decifrados, com nomes legíveis e únicos) e o Excel no formato da folha dela
 * («DESPESAS 2026»: uma folha por mês com DIAS, Nomes, Saídas, Entradas e as
 * linhas Total e Lucro), mais as colunas que a contabilidade pede a seguir
 * (tipo, NIF, nº do documento, IVA).
 *
 * Só os documentos incluídos. A linha «Acumulado» da folha dela soma o lucro
 * dos meses anteriores ao ano todo, que a plataforma não tem antes desta
 * funcionalidade: fica de fora em vez de sair errada.
 *
 * Os ficheiros temporários (ZIP/Excel) vivem em storage/app/temp, 0600, e quem
 * chama apaga-os depois de enviados (deleteFileAfterSend).
 */
class AccountingExport
{
    public const MONTHS = [
        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril', 5 => 'Maio', 6 => 'Junho',
        7 => 'Julho', 8 => 'Agosto', 9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
    ];

    public const HEADERS = ['DIAS', 'Nomes', 'Saídas', 'Entradas', 'Tipo', 'NIF', 'Nº documento', 'IVA'];

    private const EURO = '#,##0.00\ [$€-1]';

    public function __construct(private readonly AccountingDocumentStore $store) {}

    /** @return Collection<int, AccountingDocument> os incluídos do mês, pela data. */
    public function documents(int $year, int $month): Collection
    {
        // Os recibos dos agentes leem o ficheiro do Document: carregado de uma vez
        // (sem lazy loading, proibido fora de produção).
        return AccountingDocument::forPeriod($year, $month)->included()->with('document')->get()
            ->sortBy(fn ($d) => [$d->doc_date?->format('Y-m-d') ?? '9999-99-99', $d->id])
            ->values();
    }

    public static function baseName(int $year, int $month): string
    {
        return 'Despesas '.self::MONTHS[$month].' '.$year;
    }

    /** Caminho do .xlsx gerado (temporário). */
    public function spreadsheet(int $year, int $month): string
    {
        $docs = $this->documents($year, $month);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(self::MONTHS[$month]);
        $sheet->fromArray(self::HEADERS, null, 'A1');
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);

        $row = 2;
        foreach ($docs as $doc) {
            if ($doc->doc_date !== null) {
                $sheet->setCellValue("A{$row}", ExcelDate::PHPToExcel(CarbonImmutable::parse($doc->doc_date)->startOfDay()));
            }
            $sheet->setCellValueExplicit("B{$row}", (string) ($doc->entity_name ?: $doc->original_name), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            if ($doc->total !== null && $doc->direction === 'despesa') {
                $sheet->setCellValue("C{$row}", (float) $doc->total);
            }
            if ($doc->total !== null && $doc->direction === 'receita') {
                $sheet->setCellValue("D{$row}", (float) $doc->total);
            }
            $sheet->setCellValueExplicit("E{$row}", AccountingDocument::TYPES[$doc->doc_type] ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            // NIF e número como texto: «012345678» não pode perder o zero.
            $sheet->setCellValueExplicit("F{$row}", (string) $doc->entity_nif, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("G{$row}", (string) $doc->doc_number, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            if ($doc->vat !== null) {
                $sheet->setCellValue("H{$row}", (float) $doc->vat);
            }
            $row++;
        }

        $last = $row - 1;
        $totalRow = $row;
        $sheet->setCellValue("A{$totalRow}", 'Total');
        $sheet->setCellValue("C{$totalRow}", $last >= 2 ? "=SUM(C2:C{$last})" : 0);
        $sheet->setCellValue("D{$totalRow}", $last >= 2 ? "=SUM(D2:D{$last})" : 0);
        $sheet->setCellValue("H{$totalRow}", $last >= 2 ? "=SUM(H2:H{$last})" : 0);
        $profitRow = $row + 1;
        $sheet->setCellValue("A{$profitRow}", 'Lucro');
        // A fórmula da folha dela: =-C(Total)+D(Total).
        $sheet->setCellValue("D{$profitRow}", "=-C{$totalRow}+D{$totalRow}");
        $sheet->getStyle("A{$totalRow}:A{$profitRow}")->getFont()->setBold(true);

        $sheet->getStyle("A2:A{$profitRow}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        foreach (['C', 'D', 'H'] as $col) {
            $sheet->getStyle("{$col}2:{$col}{$profitRow}")->getNumberFormat()->setFormatCode(self::EURO);
        }
        foreach (['A' => 12, 'B' => 30, 'C' => 16, 'D' => 16, 'E' => 16, 'F' => 13, 'G' => 20, 'H' => 13] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $path = $this->tempPath('xlsx');
        (new Xlsx($book))->save($path);
        @chmod($path, 0600);

        return $path;
    }

    /**
     * Caminho do ZIP gerado (temporário): o Excel na raiz e os ficheiros em
     * «documentos/». Um ficheiro que já não existe no servidor fica de fora e
     * vem em $missing (o ecrã já o mostra «por ler / ficheiro não encontrado»).
     *
     * @param  list<string>  $missing
     */
    public function zip(int $year, int $month, ?array &$missing = null): string
    {
        $missing = [];
        $docs = $this->documents($year, $month);
        $path = $this->tempPath('zip');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar o ZIP.');
        }

        $xlsx = $this->spreadsheet($year, $month);
        try {
            $zip->addFromString(self::baseName($year, $month).'.xlsx', (string) file_get_contents($xlsx));
            $used = [];
            foreach ($docs as $doc) {
                $bytes = $this->store->contents($doc);
                if ($bytes === null) {
                    $missing[] = (string) $doc->original_name;

                    continue;
                }
                $zip->addFromString('documentos/'.self::fileName($doc, $used), $bytes);
            }
            // Um ficheiro em falta nunca desaparece em silêncio: a lista vai no
            // ZIP (e o ecrã do mês já a mostra nas verificações). Também os
            // recibos que o agente retirou da plataforma: saíram do pacote e
            // dos totais, e a contabilidade tem de saber porquê (spec LF-1656).
            $withdrawn = $this->withdrawnReceipts($year, $month);
            if ($missing !== [] || $withdrawn !== []) {
                $text = '';
                if ($missing !== []) {
                    $text .= "Documentos do pacote cujo ficheiro já não está no servidor:\r\n- ".implode("\r\n- ", $missing)."\r\n";
                }
                if ($withdrawn !== []) {
                    $text .= ($text === '' ? '' : "\r\n")
                        ."Recibos de agentes retirados da plataforma pelo agente (fora do pacote, do Excel e dos totais):\r\n- "
                        .implode("\r\n- ", $withdrawn)."\r\n";
                }
                $zip->addFromString('FICHEIROS EM FALTA.txt', $text);
            }
            if (! $zip->close()) {
                throw new RuntimeException('Não foi possível gravar o ZIP.');
            }
        } finally {
            @unlink($xlsx);
        }
        @chmod($path, 0600);

        return $path;
    }

    /**
     * Os recibos de agentes deste mês que o agente retirou (AccountingPack::syncReceipts
     * marca-os «receipt_withdrawn» e exclui-os): «Agente X — 25,00 € — recibo.pdf».
     *
     * @return list<string>
     */
    public function withdrawnReceipts(int $year, int $month): array
    {
        return AccountingDocument::forPeriod($year, $month)
            ->where('source', AccountingDocument::SOURCE_COMMISSION_RECEIPT)
            ->where('read_error', 'receipt_withdrawn')
            ->orderBy('id')
            ->get()
            ->map(fn ($d) => implode(' — ', array_filter([
                $d->entity_name ?: null,
                $d->total !== null ? number_format((float) $d->total, 2, ',', ' ').' €' : null,
                (string) $d->original_name ?: null,
            ])) ?: 'recibo '.$d->id)
            ->values()
            ->all();
    }

    /**
     * «2026-09-03 Fornecedor X - fatura.pdf»: data, entidade e tipo, em ASCII
     * (o explorador do Windows da contabilidade lê qualquer um), sem caminhos;
     * sem nada lido, o nome original. Único dentro do ZIP (sufixo « (2)»).
     *
     * @param  array<string, true>  $used
     */
    public static function fileName(AccountingDocument $doc, array &$used): string
    {
        $ext = AttachmentStore::ALLOWED[$doc->mime][0] ?? (strtolower(pathinfo((string) $doc->original_name, PATHINFO_EXTENSION)) ?: 'pdf');
        $stem = $doc->entity_name
            ? trim($doc->doc_date?->format('Y-m-d').' '.Str::limit($doc->entity_name, 60, '')).($doc->doc_type ? ' - '.$doc->doc_type : '')
            : pathinfo((string) ($doc->original_name ?: 'documento-'.$doc->id), PATHINFO_FILENAME);
        $stem = Str::ascii($stem);
        $stem = trim(preg_replace('/[^A-Za-z0-9 ._\-]+/', '', $stem) ?? '', ' .-');
        $stem = $stem === '' ? 'documento-'.$doc->id : mb_substr($stem, 0, 100);

        $name = $stem.'.'.$ext;
        for ($i = 2; isset($used[strtolower($name)]); $i++) {
            $name = $stem.' ('.$i.').'.$ext;
        }
        $used[strtolower($name)] = true;

        return $name;
    }

    private function tempPath(string $ext): string
    {
        $dir = storage_path('app/temp');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar a pasta temporária.');
        }

        return $dir.'/contabilidade_'.bin2hex(random_bytes(8)).'.'.$ext;
    }
}
