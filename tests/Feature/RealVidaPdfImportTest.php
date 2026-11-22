<?php

namespace Tests\Feature;

use App\Imports\RealVidaPdfImport;
use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * LF-100975 (audit round 12) — the «Extrato RVS (PDF)» path of the commission
 * import (source pdf/hybrid in CommissionController::importCommissions). It
 * writes the month's paid receipts, the upfront (antecipated) commissions and
 * their clawbacks straight into policy_payments, the input of every
 * commission. No test read this class.
 *
 * Each test builds a REAL one-page PDF (Courier, WinAnsi) and lets the real
 * `pdftotext -layout` (poppler-utils, installed by the Dockerfile) read it, so
 * the text the parser sees is what production sees.
 */
class RealVidaPdfImportTest extends TestCase
{
    use RefreshDatabase;

    private const VIDA_ANTEC = 'Ramo Vida - Comissões antecipadas/a deduzir no mês';
    private const NVIDA_LANC = 'Ramo Não Vida - Comissões lançadas/a deduzir no mês';

    private InsuranceType $type;
    private PolicyStatus $active;
    private User $owner;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            $this->fail('pdftotext (poppler-utils) is required: the importer shells out to it in production too.');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT', 'acronym' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $this->owner = User::factory()->create(['can_access_insurance' => true]);
        $this->travelTo(Carbon::create(2026, 5, 3, 10, 0, 0));
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function policy(string $number, array $extra = []): Policy
    {
        return Policy::create($extra + [
            'number' => $number,
            'start_date' => '2025-01-10',
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $this->owner->id,
        ]);
    }

    /** A minimal valid one-page PDF with one Courier line per entry. */
    private function pdf(array $lines): string
    {
        $ops = "BT /F1 9 Tf 11 TL 20 800 Td\n";
        foreach ($lines as $l) {
            $s = iconv('UTF-8', 'Windows-1252', $l);
            $s = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
            $ops .= "($s) Tj T*\n";
        }
        $ops .= 'ET';
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            '<< /Length ' . strlen($ops) . " >>\nstream\n{$ops}\nendstream",
        ];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n{$o}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }
        $out .= 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        $base = tempnam(sys_get_temp_dir(), 'rvspdf');
        $path = $base . '.pdf';
        file_put_contents($path, $out);
        array_push($this->files, $base, $path);

        return $path;
    }

    private function import(array $lines, int $month = 4, int $year = 2026): RealVidaPdfImport
    {
        $import = new RealVidaPdfImport();
        $import->setTargetMonth($month, $year);
        $import->import($this->pdf($lines));

        return $import;
    }

    private function payment(string $receipt): ?PolicyPayment
    {
        return PolicyPayment::where('receipt_number', $receipt)->first();
    }

    // --- antecipated commissions ------------------------------------------

    public function test_an_antecipated_commission_is_a_paid_synthetic_receipt_of_the_target_month(): void
    {
        $policy = $this->policy('07/192448');

        $import = $this->import([
            self::VIDA_ANTEC,
            '07-192448  Comissão                       2026/04/08    1.424,08 €    144,12 €',
        ]);

        $p = $this->payment('ANT-07-192448-202604');
        $this->assertNotNull($p, 'receipt ANT-<policy>-YYYYMM written');
        $this->assertSame($policy->id, $p->policy_id);
        $this->assertSame('paid', $p->payment_status);
        $this->assertEqualsWithDelta(1424.08, (float) $p->premium_commercial, 0.001, 'thousands dot stripped');
        $this->assertEqualsWithDelta(144.12, (float) $p->commission_amount, 0.001);
        $this->assertSame('2026-04-08', Carbon::parse($p->payment_date)->toDateString());
        $this->assertSame('2026-04-08', Carbon::parse($p->period_from)->toDateString());
        $this->assertSame('2026-04-08', Carbon::parse($p->due_date)->toDateString());
        $this->assertSame('Extrato RVS (PDF) - antecipações', $p->source_file);
        $this->assertNull($policy->fresh()->cancel_date, 'a paid upfront commission never cancels the policy');

        $stats = $import->getStats();
        $this->assertSame(1, $stats['antecipated']);
        $this->assertSame(0, $stats['cancelled']);
        $this->assertSame(1, $stats['payments_created']);
        $this->assertSame(1, $stats['policies_matched']);
    }

    public function test_an_antecipation_annulment_is_a_cancelled_clawback_that_stamps_the_cycle(): void
    {
        $policy = $this->policy('07/173031');

        $import = $this->import([
            self::VIDA_ANTEC,
            '07-173031  Comissão - Anulação apólice    2026/04/11      198,96 €    -38,64 €',
        ]);

        $this->assertNull($this->payment('ANT-07-173031-202604'), 'the clawback never lands on the paid receipt id');
        $p = $this->payment('ANT-CANCEL-07-173031-202604');
        $this->assertNotNull($p);
        $this->assertSame('cancelled', $p->payment_status);
        $this->assertNull($p->payment_date, 'nothing was paid');
        $this->assertEqualsWithDelta(-38.64, (float) $p->commission_amount, 0.001, 'the clawback keeps its sign');
        $this->assertEqualsWithDelta(198.96, (float) $p->premium_commercial, 0.001);

        $policy->refresh();
        $this->assertSame('2026-04-11', Carbon::parse($policy->cancel_date)->toDateString());
        $this->assertSame(2026, (int) $policy->cancellation_cycle_year);
        $this->assertSame(4, (int) $policy->cancellation_cycle_month);
        $this->assertTrue(PolicyStatusHistory::where('policy_id', $policy->id)->where('status', 'cancelled')->exists());

        $stats = $import->getStats();
        $this->assertSame(1, $stats['cancelled']);
        $this->assertSame(0, $stats['antecipated']);
    }

    public function test_paid_and_annulled_antecipations_of_one_policy_are_two_receipts(): void
    {
        $this->policy('07/173031');

        $this->import([
            self::VIDA_ANTEC,
            '07-173031  Comissão                       2026/04/02      198,96 €     38,64 €',
            '07-173031  Comissão - Anulação apólice    2026/04/11      198,96 €    -38,64 €',
        ]);

        $this->assertSame(2, PolicyPayment::count());
        $this->assertSame('paid', $this->payment('ANT-07-173031-202604')->payment_status);
        $this->assertSame('cancelled', $this->payment('ANT-CANCEL-07-173031-202604')->payment_status);
    }

    public function test_each_month_gets_its_own_antecipation_receipt_and_a_reimport_updates_it(): void
    {
        $this->policy('07/192448');
        $line = '07-192448  Comissão                       2026/04/08      424,08 €    144,12 €';

        $this->import([self::VIDA_ANTEC, $line], 4);
        $again = $this->import([self::VIDA_ANTEC, str_replace('144,12', '150,00', $line)], 4);
        $this->import([self::VIDA_ANTEC, $line], 5);

        $this->assertSame(2, PolicyPayment::count(), 'April re-import updates; May is a new receipt');
        $this->assertEqualsWithDelta(150.00, (float) $this->payment('ANT-07-192448-202604')->commission_amount, 0.001);
        $this->assertNotNull($this->payment('ANT-07-192448-202605'));
        $this->assertSame(1, $again->getStats()['payments_updated']);
        $this->assertSame(0, $again->getStats()['payments_created']);
    }

    // --- wallet («lançadas») receipts -------------------------------------

    public function test_a_wallet_row_writes_the_pdf_receipt_with_the_commission_column_not_the_deduction(): void
    {
        $policy = $this->policy('07/162612');

        $import = $this->import([
            self::NVIDA_LANC,
            '07-162612   29-03-05932   00   12   1   2026/04/09   1.030,02 €   -9,92 €   19,84 €',
        ]);

        $p = $this->payment('29-03-05932');
        $this->assertNotNull($p, 'the receipt number comes from the PDF');
        $this->assertSame($policy->id, $p->policy_id);
        $this->assertSame('paid', $p->payment_status);
        $this->assertEqualsWithDelta(19.84, (float) $p->commission_amount, 0.001, 'Dedução is IS/IRS, never the commission');
        $this->assertEqualsWithDelta(1030.02, (float) $p->premium_commercial, 0.001);
        $this->assertSame('2026-04-09', Carbon::parse($p->payment_date)->toDateString());
        $this->assertSame('Extrato RVS (PDF) - lançadas', $p->source_file);
        $this->assertSame(1, PolicyPayment::count());

        $stats = $import->getStats();
        $this->assertSame(1, $stats['wallet_rows']);
        $this->assertSame(1, $stats['payments_created']);
        $this->assertSame([$this->owner->id], $import->getMatchedUserIds());
    }

    public function test_matched_agents_are_listed_once_whatever_the_section(): void
    {
        $this->policy('07/162612');
        $this->policy('07/192448');
        $other = User::factory()->create();
        $this->policy('07/555555', ['user_id' => $other->id]);

        $import = $this->import([
            self::VIDA_ANTEC,
            '07-192448  Comissão                       2026/04/08      424,08 €    144,12 €',
            self::NVIDA_LANC,
            '07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
            '07-555555   29-03-05933   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
        ]);

        $ids = $import->getMatchedUserIds();
        sort($ids);
        $expected = [$this->owner->id, $other->id];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    // --- policies we do not know -------------------------------------------

    public function test_an_unknown_policy_is_listed_as_unmatched_and_writes_nothing(): void
    {
        $import = $this->import([
            self::VIDA_ANTEC,
            '07-999999  Comissão                       2026/04/08    1.424,08 €    144,12 €',
            self::NVIDA_LANC,
            '07-888888   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
        ]);

        $this->assertSame(0, PolicyPayment::count());
        $this->assertSame(0, Policy::count(), 'never creates a policy');
        $this->assertSame(2, $import->getStats()['unmatched']);
        $this->assertSame([], $import->getMatchedUserIds());

        $u = $import->getUnmatched();
        $this->assertSame('07/999999', $u[0]['number']);
        $this->assertSame('Comissão', $u[0]['produto']);
        $this->assertEqualsWithDelta(1424.08, $u[0]['premio'], 0.001);
        $this->assertSame('Extrato RVS (PDF) - antecipações', $u[0]['source']);
        $this->assertSame('07/888888', $u[1]['number']);
        $this->assertSame('Extrato RVS (PDF) - lançadas', $u[1]['source']);
    }

    // --- sections that must not write ---------------------------------------

    public function test_rappel_rows_are_only_counted(): void
    {
        $this->policy('07/189808');

        $import = $this->import([
            'Ramo Vida - Rappel antecipado/a deduzir no mês',
            '07-189808  Rappel                       2026/03/03  152,04 €  15,20 €',
            '07-189808  Rappel - Anulação apólice    2026/03/11  717,00 €  -172,08 €',
        ]);

        $this->assertSame(0, PolicyPayment::count());
        $this->assertSame(2, $import->getStats()['rappel_rows']);
    }

    public function test_skipped_sections_are_counted_per_bucket_and_never_written(): void
    {
        $this->policy('07/162612');
        $walletShaped = '07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €';

        $import = $this->import([
            'Ramo Vida - Acertos por apuramento final de rappel',
            'Apólice    Motivo     Data     Valor',
            $walletShaped,
            'Ramo Vida - Comissões AR',
            $walletShaped,
            $walletShaped,
            'Ramo Vida - Comissões',
            '07-162612   Saldo transitado   12,00 €',
            'Ramo Vida - Comissões de um formato novo',
            $walletShaped,
        ]);

        $this->assertSame(0, PolicyPayment::count());
        $stats = $import->getStats();
        $this->assertSame(1, $stats['acertos_skipped'], 'the column-header line is not a data row');
        $this->assertSame(2, $stats['ar_skipped']);
        $this->assertSame(1, $stats['bare_skipped']);
        $this->assertSame(1, $stats['unknown_skipped']);
        $this->assertSame(0, $stats['skipped']);
        $this->assertSame(0, $stats['wallet_rows']);
    }

    public function test_an_unknown_header_after_wallet_rows_stops_the_wallet_section(): void
    {
        $this->policy('07/162612');

        $this->import([
            self::NVIDA_LANC,
            '07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
            'Ramo Não Vida - Estornos especiais',
            '07-162612   29-03-07777   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
        ]);

        $this->assertSame(['29-03-05932'], PolicyPayment::pluck('receipt_number')->all());
    }

    public function test_payment_blocks_after_a_wallet_section_are_not_read_as_receipts(): void
    {
        $this->policy('07/162612');

        $this->import([
            self::NVIDA_LANC,
            '07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
            'Ramo Vida - Pagamentos no mês',
            '07-162612   29-03-08888   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
        ]);

        $this->assertSame(['29-03-05932'], PolicyPayment::pluck('receipt_number')->all());
    }

    public function test_rows_before_any_section_header_are_ignored(): void
    {
        $this->policy('07/162612');

        $import = $this->import([
            'Extrato de Conta Efectiva - Agente 12345',
            '07-162612   29-03-05932   00   12   1   2026/04/09   30,02 €   -9,92 €   9,92 €',
        ]);

        $this->assertSame(0, PolicyPayment::count());
        $this->assertSame(0, $import->getStats()['policies_matched']);
    }

    // --- broken input -------------------------------------------------------

    public function test_a_missing_file_is_refused(): void
    {
        $import = new RealVidaPdfImport();
        $import->setTargetMonth(4, 2026);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PDF file not found');
        $import->import('/nonexistent/extrato-' . uniqid() . '.pdf');
    }

    public function test_a_file_pdftotext_cannot_read_fails_loudly(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rvsbad');
        file_put_contents($path, 'not a pdf at all');
        $this->files[] = $path;

        $import = new RealVidaPdfImport();
        $import->setTargetMonth(4, 2026);

        try {
            $import->import($path);
            $this->fail('an unreadable extract must throw, never import nothing silently');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pdftotext', $e->getMessage());
        }
    }
}
