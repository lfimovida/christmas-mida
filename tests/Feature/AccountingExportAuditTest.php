<?php

namespace Tests\Feature;

use App\Models\AccountingDocument;
use App\Models\User;
use App\Services\Accounting\AccountingExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * LF-100976 — auditoria de testes, ronda 13: o que a exportação para a
 * contabilidade (LF-1656, AccountingExport) faz e que AccountingPackTest deixava
 * passar. Cada teste falha com um mutante à mão aplicado ao código de origin/main
 * (/root/Shared/lf-team/audit13/mutants13.py). Só dados sintéticos.
 */
class AccountingExportAuditTest extends TestCase
{
    use RefreshDatabase;

    private const EURO = '#,##0.00\ [$€-1]';

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.accounting' => true]);
        Storage::fake('private');
        Storage::disk('private')->put('accounting/default.pdf', Crypt::encrypt(AccountingPackTest::pdf()));
    }

    private function doc(array $attributes = []): AccountingDocument
    {
        if (! array_key_exists('path', $attributes) && ($attributes['source'] ?? AccountingDocument::SOURCE_UPLOAD) === AccountingDocument::SOURCE_UPLOAD) {
            $attributes['path'] = 'accounting/default.pdf';
        }

        return AccountingDocument::create($attributes + [
            'period_year' => 2026, 'period_month' => 9, 'source' => AccountingDocument::SOURCE_UPLOAD,
            'original_name' => 'doc.pdf', 'mime' => 'application/pdf', 'size' => 100,
            'read_status' => AccountingDocument::READ_DONE, 'confidence' => 0.95,
        ]);
    }

    private function sheet(): Worksheet
    {
        $path = app(AccountingExport::class)->spreadsheet(2026, 9);
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        return $sheet;
    }

    /** Os nomes e o conteúdo de um ZIP gerado (e apaga-o). */
    private function unzip(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $files;
    }

    private static function zipName(array $attributes, array &$used = []): string
    {
        $doc = new AccountingDocument;
        $doc->forceFill($attributes + ['id' => 77, 'mime' => 'application/pdf', 'original_name' => 'doc.pdf']);

        return AccountingExport::fileName($doc, $used);
    }

    // ---- Excel ----

    public function test_rows_without_a_date_come_last_and_a_row_without_an_entity_shows_the_file_name(): void
    {
        // Ainda por ler (sem data nem entidade), carregado primeiro: id menor.
        $this->doc(['original_name' => 'scan-sem-data.pdf', 'direction' => 'despesa', 'total' => '7.00']);
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-05', 'direction' => 'despesa', 'total' => '3.00']);

        $sheet = $this->sheet();

        $this->assertSame('Fornecedor', $sheet->getCell('B2')->getValue());
        $this->assertSame('scan-sem-data.pdf', $sheet->getCell('B3')->getValue(), 'sem entidade lida, o nome do ficheiro');
        $this->assertNull($sheet->getCell('A3')->getValue(), 'sem data, a célula fica vazia');
        $this->assertEquals(10, $sheet->getCell('C4')->getCalculatedValue());
    }

    public function test_a_document_without_direction_is_neither_an_expense_nor_an_income_and_the_excel_matches_the_screen(): void
    {
        $ceo = User::factory()->create(['email_verified_at' => now()]);
        $ceo->assignRole(Role::findOrCreate('CEO', 'web'));
        $this->doc(['entity_name' => 'Banco', 'doc_date' => '2026-09-01', 'doc_type' => 'extrato-bancario', 'direction' => null, 'total' => '40.00']);
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-02', 'direction' => 'despesa', 'total' => '10.00']);
        $this->doc(['entity_name' => 'Cliente', 'doc_date' => '2026-09-03', 'direction' => 'receita', 'total' => '30.00']);

        $sheet = $this->sheet();

        $this->assertNull($sheet->getCell('C2')->getValue(), 'o extrato não é uma saída');
        $this->assertNull($sheet->getCell('D2')->getValue(), 'nem uma entrada');
        $this->assertEquals(10, $sheet->getCell('C5')->getCalculatedValue());
        $this->assertEquals(30, $sheet->getCell('D5')->getCalculatedValue());
        $this->assertEquals(20, $sheet->getCell('D6')->getCalculatedValue());
        $this->actingAs($ceo)->get(route('accounting.month', [2026, 9]))
            ->assertInertia(fn ($page) => $this->assertEquals(['out' => 10, 'in' => 30, 'profit' => 20], $page->toArray()['props']['totals']));
    }

    public function test_the_document_number_is_its_own_text_and_the_vat_column_has_its_total(): void
    {
        // O nº de documento vem do que a IA leu num PDF de fora: «2026.10» como
        // número perdia o zero, e um texto começado por «=» seria uma fórmula
        // que o Excel da contabilidade executava ao abrir.
        $this->doc(['entity_name' => 'Fornecedor A', 'entity_nif' => '501234567', 'doc_number' => '2026.10',
            'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '123.00', 'vat' => '23.00']);
        $this->doc(['entity_name' => 'Fornecedor B', 'doc_number' => '=1+2',
            'doc_date' => '2026-09-02', 'direction' => 'despesa', 'total' => '24.60', 'vat' => '4.60']);

        $sheet = $this->sheet();

        $this->assertSame('2026.10', $sheet->getCell('G2')->getValue());
        $this->assertSame('501234567', $sheet->getCell('F2')->getValue());
        $this->assertFalse($sheet->getCell('G3')->isFormula(), 'texto lido nunca é fórmula');
        $this->assertSame('=1+2', $sheet->getCell('G3')->getValue());
        $this->assertSame('Total', $sheet->getCell('A4')->getValue());
        $this->assertEquals(147.6, $sheet->getCell('C4')->getCalculatedValue());
        $this->assertEqualsWithDelta(27.6, $sheet->getCell('H4')->getCalculatedValue(), 0.001, 'o total do IVA, não o das saídas');
    }

    public function test_the_entity_and_its_nif_read_from_an_emailed_invoice_are_text_never_formulas(): void
    {
        // O nome e o NIF da entidade vêm do que a IA leu numa fatura recebida por
        // email (ou do nome do ficheiro anexado): um «=HYPERLINK(...)» seria um
        // link que o Excel da contabilidade abria, e «+1» perdia o texto.
        $this->doc(['entity_name' => '=HYPERLINK("http://evil.example","Clique")', 'entity_nif' => '=1+1',
            'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '10.00']);
        $this->doc(['entity_name' => '+351912345678', 'entity_nif' => '+1',
            'doc_date' => '2026-09-02', 'direction' => 'despesa', 'total' => '10.00']);
        $this->doc(['entity_name' => null, 'original_name' => '=cmd|calc!A1.pdf', 'entity_nif' => '@SUM(1)',
            'doc_date' => '2026-09-03', 'direction' => 'despesa', 'total' => '10.00']);

        $sheet = $this->sheet();

        foreach (['B2', 'F2', 'B3', 'F3', 'B4', 'F4'] as $cell) {
            $this->assertFalse($sheet->getCell($cell)->isFormula(), "{$cell} nunca é fórmula");
            $this->assertIsString($sheet->getCell($cell)->getValue(), "{$cell} fica texto");
        }
        $this->assertSame('=HYPERLINK("http://evil.example","Clique")', $sheet->getCell('B2')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('F2')->getValue());
        $this->assertSame('+351912345678', $sheet->getCell('B3')->getValue());
        $this->assertSame('+1', $sheet->getCell('F3')->getValue());
        $this->assertSame('=cmd|calc!A1.pdf', $sheet->getCell('B4')->getValue());
        $this->assertSame('@SUM(1)', $sheet->getCell('F4')->getValue());
    }

    public function test_documents_on_the_same_day_keep_the_upload_order_and_the_type_shows_its_label(): void
    {
        $this->doc(['entity_name' => 'Primeiro', 'doc_date' => '2026-09-10', 'doc_type' => 'nota-credito', 'direction' => 'despesa', 'total' => '1.00']);
        $this->doc(['entity_name' => 'Segundo', 'doc_date' => '2026-09-10', 'doc_type' => 'tipo-desconhecido', 'direction' => 'despesa', 'total' => '2.00']);

        $sheet = $this->sheet();

        $this->assertSame('Primeiro', $sheet->getCell('B2')->getValue(), 'no mesmo dia, o carregado primeiro vem primeiro');
        $this->assertSame('Segundo', $sheet->getCell('B3')->getValue());
        $this->assertSame('Nota de crédito', $sheet->getCell('E2')->getValue(), 'o nome do tipo, não o código');
        $this->assertSame('', (string) $sheet->getCell('E3')->getValue(), 'um tipo desconhecido fica vazio');
    }

    public function test_an_empty_month_still_exports_a_sheet_with_zero_totals(): void
    {
        $sheet = $this->sheet();

        $this->assertSame('Setembro', $sheet->getTitle());
        $this->assertSame('Total', $sheet->getCell('A2')->getValue());
        // Sem linhas, «=SUM(C2:C1)» na própria C2 seria uma referência circular
        // (o Excel avisa ao abrir): os totais vazios são zeros, não fórmulas.
        foreach (['C2', 'D2', 'H2'] as $cell) {
            $this->assertFalse($sheet->getCell($cell)->isFormula(), $cell);
        }
        $this->assertEquals(0, $sheet->getCell('C2')->getCalculatedValue());
        $this->assertEquals(0, $sheet->getCell('D2')->getCalculatedValue());
        $this->assertEquals(0, $sheet->getCell('H2')->getCalculatedValue());
        $this->assertSame('Lucro', $sheet->getCell('A3')->getValue());
        $this->assertEquals(0, $sheet->getCell('D3')->getCalculatedValue());
    }

    public function test_the_profit_line_is_formatted_in_euros_like_the_totals(): void
    {
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '10.00']);

        $sheet = $this->sheet();

        $this->assertSame('Lucro', $sheet->getCell('A4')->getValue());
        $this->assertSame(self::EURO, $sheet->getStyle('C3')->getNumberFormat()->getFormatCode());
        $this->assertSame(self::EURO, $sheet->getStyle('D4')->getNumberFormat()->getFormatCode());
    }

    // ---- ficheiros temporários ----

    public function test_temporary_files_are_private_unique_and_the_zip_leaves_no_excel_behind(): void
    {
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '10.00']);
        $export = app(AccountingExport::class);
        $temp = storage_path('app/temp');
        $xlsxBefore = glob($temp.'/*.xlsx') ?: [];

        $one = $export->spreadsheet(2026, 9);
        $two = $export->spreadsheet(2026, 9);
        $zip = $export->zip(2026, 9);
        try {
            $this->assertNotSame($one, $two, 'dois pedidos ao mesmo tempo não partilham o ficheiro');
            $this->assertSame(0600, fileperms($one) & 0777);
            $this->assertSame(0600, fileperms($zip) & 0777);
            $left = array_diff(glob($temp.'/*.xlsx') ?: [], $xlsxBefore, [$one, $two]);
            $this->assertSame([], array_values($left), 'o Excel do ZIP é apagado depois de entrar no ZIP');
        } finally {
            @unlink($one);
            @unlink($two);
            @unlink($zip);
        }
    }

    // ---- «FICHEIROS EM FALTA.txt» ----

    public function test_a_missing_file_and_a_withdrawn_receipt_are_listed_in_two_blocks_and_the_missing_one_is_not_in_the_zip(): void
    {
        $this->doc(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01', 'direction' => 'despesa', 'total' => '5.00']);
        $this->doc(['path' => 'accounting/perdido.pdf', 'original_name' => 'perdido.pdf', 'entity_name' => 'Perdido Lda',
            'doc_date' => '2026-09-02', 'direction' => 'despesa', 'total' => '6.00']);
        $this->doc(['source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT, 'read_error' => 'receipt_withdrawn', 'excluded_at' => now(),
            'entity_name' => 'Agente Sintético', 'total' => '25.00', 'original_name' => 'recibo-verde.pdf']);

        $missing = null;
        $files = $this->unzip(app(AccountingExport::class)->zip(2026, 9, $missing));

        $this->assertSame(['perdido.pdf'], $missing);
        $this->assertSame(['Despesas Setembro 2026.xlsx', 'documentos/2026-09-01 Fornecedor.pdf', 'FICHEIROS EM FALTA.txt'], array_keys($files));
        $this->assertSame(
            "Documentos do pacote cujo ficheiro já não está no servidor:\r\n- perdido.pdf\r\n"
            ."\r\n"
            ."Recibos de agentes retirados da plataforma pelo agente (fora do pacote, do Excel e dos totais):\r\n- Agente Sintético — 25,00 € — recibo-verde.pdf\r\n",
            $files['FICHEIROS EM FALTA.txt']
        );
    }

    public function test_withdrawn_receipts_are_listed_in_order_without_inventing_a_total_and_never_as_an_empty_line(): void
    {
        $receipt = ['source' => AccountingDocument::SOURCE_COMMISSION_RECEIPT, 'read_error' => 'receipt_withdrawn', 'excluded_at' => now()];
        $this->doc($receipt + ['entity_name' => 'Agente B', 'total' => null, 'original_name' => 'r1.pdf']);
        $blank = $this->doc($receipt + ['entity_name' => null, 'total' => null, 'original_name' => '']);
        $this->doc($receipt + ['entity_name' => 'Agente C', 'total' => '1234.5', 'original_name' => 'r3.pdf']);
        // Outro mês: não entra.
        $this->doc($receipt + ['period_month' => 8, 'entity_name' => 'Agosto', 'total' => '1.00', 'original_name' => 'r0.pdf']);

        $this->assertSame([
            'Agente B — r1.pdf',
            'recibo '.$blank->id,
            'Agente C — 1 234,50 € — r3.pdf',
        ], app(AccountingExport::class)->withdrawnReceipts(2026, 9));
    }

    // ---- nomes dos ficheiros no ZIP ----

    public function test_the_extension_comes_from_the_checked_type_then_from_the_original_name_in_lower_case(): void
    {
        $this->assertSame('scan.jpg', self::zipName(['mime' => 'image/jpeg', 'original_name' => 'scan.jpeg']));
        $this->assertSame('Foto.png', self::zipName(['mime' => 'application/octet-stream', 'original_name' => 'Foto.PNG']));
        $this->assertSame('sem-extensao.pdf', self::zipName(['mime' => 'application/octet-stream', 'original_name' => 'sem-extensao']));
    }

    public function test_a_name_without_an_entity_is_the_original_stem_and_a_name_without_a_type_has_no_dash(): void
    {
        $this->assertSame('fatura-marco.pdf', self::zipName(['original_name' => 'fatura-março.pdf']));
        $this->assertSame('2026-09-01 Fornecedor.pdf', self::zipName(['entity_name' => 'Fornecedor', 'doc_date' => '2026-09-01']));
    }

    public function test_names_are_stripped_to_safe_characters_and_never_end_in_a_dot(): void
    {
        $this->assertSame('2026-09-01 AB Lda - fatura.pdf', self::zipName(['entity_name' => 'A/B: Lda?', 'doc_date' => '2026-09-01', 'doc_type' => 'fatura']));
        $this->assertSame('2026-09-01 Fornecedor Lda.pdf', self::zipName(['entity_name' => 'Fornecedor Lda.', 'doc_date' => '2026-09-01']));
        $this->assertSame('documento-77.pdf', self::zipName(['original_name' => '???.pdf']));
    }

    public function test_names_that_differ_only_in_case_never_collide_in_the_zip(): void
    {
        // O ZIP aberto em Windows/macOS não distingue maiúsculas: o segundo
        // ficheiro substituía o primeiro.
        $used = [];
        $this->assertSame('Fornecedor.pdf', self::zipName(['entity_name' => 'Fornecedor'], $used));
        $this->assertSame('FORNECEDOR (2).pdf', self::zipName(['entity_name' => 'FORNECEDOR'], $used));
        $this->assertSame('fornecedor (3).pdf', self::zipName(['entity_name' => 'fornecedor'], $used));
    }

    public function test_long_names_are_cut(): void
    {
        $entity = str_repeat('Fornecedor ', 10); // 110 caracteres
        $this->assertSame('2026-09-01 '.rtrim(mb_substr($entity, 0, 60)).' - fatura.pdf',
            self::zipName(['entity_name' => $entity, 'doc_date' => '2026-09-01', 'doc_type' => 'fatura']));

        $original = str_repeat('a', 150).'.pdf';
        $this->assertSame(str_repeat('a', 100).'.pdf', self::zipName(['original_name' => $original]));
    }
}
