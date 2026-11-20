<?php

namespace Tests\Feature;

use App\Imports\OverduePaymentsImport;
use App\Imports\PaidReceiptsImport;
use App\Imports\RealVidaBaseImport;
use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyPriceHistory;
use App\Models\PolicyStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100970 (audit round 10) — the Real Vida xls receipt files («Recibos
 * cobrados», «Apólices com atraso», ...) feed RealVidaBaseImport, the path
 * behind `commission:generate-from-files` and the commission upload. Nothing
 * tested it: which policy a row lands on (number built from Modalidade +
 * Apólice, zero-padding variants, never a new policy), which rows count for
 * the commission month, and how the per-receipt premium is annualised into
 * the policy's base/complementary API (the input of every commission).
 *
 * Rows are fed to collection() exactly as Maatwebsite hands them over: the
 * header row first, then one array per line.
 */
class RealVidaReceiptImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = [
        'Situacao', 'Modalidade', 'Apolice', 'Recibo', 'Tomador', 'Produto',
        'Data Emissao', 'Data Periodo De', 'Data Periodo Ate', 'Data Vencimento',
        'Prémio Total', 'Premio Comercial', 'Comissao', 'Cobrança', 'Posicao SDD',
        'Dias Em Atraso', 'Espécie',
    ];

    private InsuranceType $type;
    private PolicyStatus $active;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT', 'acronym' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $this->owner = User::factory()->create(['can_access_insurance' => true]);
        $this->travelTo(Carbon::create(2026, 11, 3, 10, 0, 0));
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

    private function splitting(string $name): PaymentSplitting
    {
        $s = PaymentSplitting::where('name', $name)->first();
        if ($s) {
            return $s;
        }
        $s = new PaymentSplitting();
        $s->forceFill(['name' => $name, 'order' => (int) PaymentSplitting::max('order') + 1])->save();

        return $s;
    }

    /** One file line; anything not given is a plausible October receipt. */
    private function row(array $v): array
    {
        $v += [
            'Situacao' => 'Cobrado', 'Modalidade' => '07', 'Apolice' => '093996', 'Recibo' => 'R-1',
            'Tomador' => 'Cliente Teste', 'Produto' => 'Vida Risco',
            'Data Emissao' => '2026-09-20', 'Data Periodo De' => '2026-10-01', 'Data Periodo Ate' => '2026-10-31',
            'Data Vencimento' => '2026-10-05', 'Prémio Total' => '11,20', 'Premio Comercial' => '10,00',
            'Comissao' => '1,50', 'Cobrança' => 'SDD', 'Posicao SDD' => 'Enviado', 'Dias Em Atraso' => '0',
            'Espécie' => 'Renovação',
        ];

        return array_map(fn ($h) => $v[$h] ?? null, self::HEADERS);
    }

    private function import(array $rows, string $class = PaidReceiptsImport::class, array $headers = self::HEADERS): RealVidaBaseImport
    {
        /** @var RealVidaBaseImport $import */
        $import = new $class();
        $import->setTargetMonth(10, 2026);
        $import->collection(collect([$headers, ...$rows]));

        return $import;
    }

    // --- what one paid line writes ---------------------------------------

    public function test_a_paid_line_writes_the_receipt_with_parsed_amounts_and_dates(): void
    {
        $policy = $this->policy('07/093996');

        $import = $this->import([$this->row([
            'Recibo' => 'R-77', 'Prémio Total' => '1 234,56', 'Comissao' => '12,34', 'Dias Em Atraso' => '3',
        ])]);

        $p = PolicyPayment::where('receipt_number', 'R-77')->firstOrFail();
        $this->assertSame($policy->id, (int) $p->policy_id);
        $this->assertSame('paid', $p->payment_status);
        $this->assertEqualsWithDelta(1234.56, (float) $p->premium_total, 0.001);
        $this->assertEqualsWithDelta(10.00, (float) $p->premium_commercial, 0.001);
        $this->assertEqualsWithDelta(12.34, (float) $p->commission_amount, 0.001);
        $this->assertSame(3, (int) $p->days_overdue);
        $this->assertSame('2026-10-01', Carbon::parse($p->period_from)->toDateString());
        $this->assertSame('2026-10-31', Carbon::parse($p->period_to)->toDateString());
        $this->assertSame('2026-10-05', Carbon::parse($p->due_date)->toDateString());
        // A paid file has no payment date column: the receipt's period start stands in.
        $this->assertSame('2026-10-01', Carbon::parse($p->payment_date)->toDateString());
        $this->assertSame('Cobrado', $p->collection_status);
        $this->assertSame('Recibos cobrados (confirmar pagamento de carteira e 1º ano)', $p->source_file);
        $this->assertSame(1, $import->getStats()['policies_matched']);
        $this->assertSame(1, $import->getStats()['payments_created']);
        $this->assertSame([$this->owner->id], array_values($import->getMatchedUserIds()));
    }

    public function test_an_overdue_line_is_not_marked_as_paid(): void
    {
        $this->policy('07/093996');

        $this->import([$this->row(['Recibo' => 'R-OV', 'Situacao' => 'Em atraso', 'Dias Em Atraso' => '40'])], OverduePaymentsImport::class);

        $p = PolicyPayment::where('receipt_number', 'R-OV')->firstOrFail();
        $this->assertSame('overdue', $p->payment_status);
        $this->assertNull($p->payment_date);
        $this->assertSame(40, (int) $p->days_overdue);
    }

    public function test_reimporting_a_receipt_updates_the_same_row(): void
    {
        $this->policy('07/093996');
        $this->import([$this->row(['Recibo' => 'R-1'])], OverduePaymentsImport::class);

        $import = $this->import([$this->row(['Recibo' => 'R-1'])]);

        $this->assertSame(1, PolicyPayment::where('receipt_number', 'R-1')->count());
        $this->assertSame('paid', PolicyPayment::where('receipt_number', 'R-1')->value('payment_status'));
        $this->assertSame(1, $import->getStats()['payments_updated']);
    }

    public function test_headers_are_matched_ignoring_case_and_spaces(): void
    {
        $this->policy('07/093996');
        $headers = array_map(fn ($h) => '  ' . strtoupper($h) . ' ', self::HEADERS);

        $this->import([$this->row(['Recibo' => 'R-H'])], PaidReceiptsImport::class, $headers);

        $this->assertSame(1, PolicyPayment::where('receipt_number', 'R-H')->count());
    }

    public function test_excel_serial_dates_are_read_as_dates(): void
    {
        $this->policy('07/093996');
        $serial = fn (string $d) => Date::PHPToExcel(Carbon::parse($d . ' 00:00:00', 'UTC'));

        $this->import([$this->row([
            'Recibo' => 'R-XL',
            'Data Periodo De' => $serial('2026-10-01'), 'Data Periodo Ate' => $serial('2026-10-31'),
            'Data Vencimento' => $serial('2026-10-05'),
        ])]);

        $p = PolicyPayment::where('receipt_number', 'R-XL')->firstOrFail();
        $this->assertSame('2026-10-01', Carbon::parse($p->period_from)->toDateString());
        $this->assertSame('2026-10-05', Carbon::parse($p->due_date)->toDateString());
    }

    public function test_a_line_without_situacao_is_ignored(): void
    {
        $this->policy('07/093996');

        $import = $this->import([$this->row(['Recibo' => 'R-BLANK', 'Situacao' => ''])]);

        $this->assertSame(0, PolicyPayment::count());
        $this->assertSame(0, $import->getStats()['policies_matched']);
        $this->assertSame(0, $import->getStats()['skipped']);
    }

    // --- which lines count for the commission month (October) -----------

    public function test_only_receipts_whose_period_touches_the_month_are_imported(): void
    {
        $this->policy('07/093996');

        $import = $this->import([
            $this->row(['Recibo' => 'IN-START', 'Data Periodo De' => '2026-10-15', 'Data Periodo Ate' => '2026-11-14']),
            $this->row(['Recibo' => 'IN-END', 'Data Periodo De' => '2026-09-15', 'Data Periodo Ate' => '2026-10-14']),
            $this->row(['Recibo' => 'IN-SPAN', 'Data Periodo De' => '2026-01-01', 'Data Periodo Ate' => '2026-12-31']),
            $this->row(['Recibo' => 'OUT-SEP', 'Data Periodo De' => '2026-09-01', 'Data Periodo Ate' => '2026-09-30']),
            $this->row(['Recibo' => 'OUT-NOV', 'Data Periodo De' => '2026-11-01', 'Data Periodo Ate' => '2026-11-30']),
        ]);

        $this->assertEqualsCanonicalizing(
            ['IN-START', 'IN-END', 'IN-SPAN'],
            PolicyPayment::pluck('receipt_number')->all(),
        );
        $this->assertSame(2, $import->getStats()['skipped']);
    }

    // --- which policy a line lands on ------------------------------------

    public function test_a_line_lands_on_the_zero_padded_policy_number(): void
    {
        $padded = $this->policy('07/093996');

        $this->import([
            $this->row(['Recibo' => 'PAD-PREFIX', 'Modalidade' => '7', 'Apolice' => '093996']),
            $this->row(['Recibo' => 'PAD-BOTH', 'Modalidade' => '7', 'Apolice' => '93996']),
        ]);

        $this->assertSame($padded->id, (int) PolicyPayment::where('receipt_number', 'PAD-PREFIX')->value('policy_id'));
        $this->assertSame($padded->id, (int) PolicyPayment::where('receipt_number', 'PAD-BOTH')->value('policy_id'));
    }

    public function test_a_padded_line_lands_on_a_policy_stored_without_leading_zeros(): void
    {
        $short = $this->policy('07/93996');

        $this->import([$this->row(['Recibo' => 'STRIP', 'Modalidade' => '7', 'Apolice' => '093996'])]);

        $this->assertSame($short->id, (int) PolicyPayment::where('receipt_number', 'STRIP')->value('policy_id'));
    }

    public function test_a_repeated_modalidade_prefix_is_collapsed(): void
    {
        $policy = $this->policy('91/078039');

        $this->import([$this->row(['Recibo' => 'DUP', 'Modalidade' => '91', 'Apolice' => '91/91/078039'])]);

        $this->assertSame($policy->id, (int) PolicyPayment::where('receipt_number', 'DUP')->value('policy_id'));
    }

    public function test_an_unknown_policy_is_reported_and_never_created(): void
    {
        $this->policy('07/093996');

        $import = $this->import([$this->row([
            'Recibo' => 'NOPE', 'Modalidade' => '12', 'Apolice' => '555555',
            'Tomador' => 'Desconhecido', 'Produto' => 'Vida X', 'Premio Comercial' => '9,99',
        ])]);

        $this->assertSame(1, Policy::count());
        $this->assertSame(0, PolicyPayment::count());
        $this->assertSame(1, $import->getStats()['unmatched']);
        $this->assertSame([[
            'number' => '12/555555', 'tomador' => 'Desconhecido', 'produto' => 'Vida X', 'premio' => '9,99',
            'source' => 'Recibos cobrados (confirmar pagamento de carteira e 1º ano)',
        ]], $import->getUnmatched());
        $this->assertSame([], $import->getMatchedUserIds());
    }

    public function test_the_holder_name_is_taken_from_the_line(): void
    {
        $policy = $this->policy('07/093996', ['holder_name' => 'Nome Antigo']);

        $this->import([$this->row(['Tomador' => '  Maria Exemplo  '])]);

        $this->assertSame('Maria Exemplo', $policy->fresh()->holder_name);
    }

    // --- premium annualisation into the policy API -----------------------

    /** @return array<string, array{string, string, string, string, float}> */
    public static function periods(): array
    {
        // The stored splitting is deliberately wrong in every case: the period decides.
        return [
            'monthly (x12)'    => ['2026-10-01', '2026-10-31', '10,00', 'Anual', 120.0],
            'quarterly (x4)'   => ['2026-10-01', '2026-12-31', '30,00', 'Mensal', 120.0],
            'semi-annual (x2)' => ['2026-10-01', '2027-03-31', '60,00', 'Mensal', 120.0],
            'annual (x1)'      => ['2026-10-01', '2027-09-30', '120,00', 'Mensal', 120.0],
        ];
    }

    #[DataProvider('periods')]
    public function test_the_premium_is_annualised_by_the_receipt_period(string $from, string $to, string $premium, string $stored, float $annual): void
    {
        $policy = $this->policy('07/093996', ['payment_splitting_id' => $this->splitting($stored)->id]);

        $this->import([$this->row(['Data Periodo De' => $from, 'Data Periodo Ate' => $to, 'Premio Comercial' => $premium])]);

        $this->assertEqualsWithDelta($annual, (float) $policy->fresh()->base_api, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $policy->fresh()->complementary_api, 0.001);
    }

    /** @return array<string, array{?string, float}> */
    public static function storedSplittings(): array
    {
        return [
            'Trimestral' => ['Trimestral', 40.0],
            'Semestral'  => ['Semestral', 20.0],
            'Anual'      => ['Anual', 10.0],
            'none'       => [null, 120.0],
        ];
    }

    #[DataProvider('storedSplittings')]
    public function test_an_irregular_period_falls_back_to_the_stored_splitting(?string $splitting, float $annual): void
    {
        $policy = $this->policy('07/093996', $splitting ? ['payment_splitting_id' => $this->splitting($splitting)->id] : []);

        // 10-day catch-up receipt: no periodicity can be read from it.
        $this->import([$this->row(['Data Periodo De' => '2026-10-01', 'Data Periodo Ate' => '2026-10-11', 'Premio Comercial' => '10,00'])]);

        $this->assertEqualsWithDelta($annual, (float) $policy->fresh()->base_api, 0.001);
    }

    public function test_the_annual_premium_keeps_the_base_and_complementary_ratio(): void
    {
        $policy = $this->policy('07/093996', ['base_api' => 200, 'complementary_api' => 100]);

        $this->import([$this->row(['Premio Comercial' => '10,01'])]); // monthly → 120.12

        $fresh = $policy->fresh();
        $this->assertEqualsWithDelta(80.08, (float) $fresh->base_api, 0.001);
        $this->assertEqualsWithDelta(40.04, (float) $fresh->complementary_api, 0.001);
    }

    public function test_a_change_of_api_is_saved_with_a_price_history_row_dated_by_the_emission(): void
    {
        $policy = $this->policy('07/093996');

        $this->import([$this->row(['Data Emissao' => '2026-09-20', 'Premio Comercial' => '10,00'])]);

        $this->assertEqualsWithDelta(120.0, (float) $policy->fresh()->base_api, 0.001);
        $h = PolicyPriceHistory::where('policy_id', $policy->id)->get();
        $this->assertCount(1, $h);
        $this->assertSame('rvs_import', $h[0]->source);
        $this->assertSame('2026-09-20', $h[0]->effective_date->toDateString());
        $this->assertEqualsWithDelta(120.0, (float) $h[0]->base_api, 0.001);

        // Same premium again: nothing new.
        $this->import([$this->row(['Recibo' => 'R-2', 'Premio Comercial' => '10,00'])]);
        $this->assertSame(1, PolicyPriceHistory::where('policy_id', $policy->id)->count());
    }

    public function test_a_negative_premium_leaves_the_policy_api_alone(): void
    {
        $policy = $this->policy('07/093996');

        $this->import([$this->row(['Recibo' => 'R-NEG', 'Premio Comercial' => '-5,00'])]);

        $this->assertEqualsWithDelta(100.0, (float) $policy->fresh()->base_api, 0.001);
        $this->assertSame(0, PolicyPriceHistory::count());
        $this->assertSame(1, PolicyPayment::where('receipt_number', 'R-NEG')->count());
    }
}
