<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1599 — «Comissão Bruta» é a bruta GRAVADA na geração (Commission::
 * displayedGross), a mesma de onde sai o líquido, em todos os sítios que a
 * mostram: resumo da comissão (folha e PDF), lista do mês, página do
 * consultor, Financeira, página de testes do CEO e a Mida.
 *
 * Caso real (prod, setembro de 2026, comissão 249): 80 apólices, bruta e
 * líquida gravadas 404,52 €, mas o ecrã somava as linhas já arredondadas ao
 * cêntimo e mostrava 404,48 € de bruta — um líquido acima da bruta.
 *
 * As duas garantias pedidas pelo André:
 *   1. o líquido mostrado nunca passa a bruta mostrada numa comissão sem
 *      ajustes manuais. Os ajustes somam-se ao líquido por cima (linha própria
 *      «Ajustes Manuais»): um ajuste positivo pode, por desenho, pôr o líquido
 *      acima da bruta, por isso compara-se a bruta com o líquido ANTES dos
 *      ajustes (net_amount gravado). A única exceção é uma bruta negativa: o
 *      líquido fica 0 e a diferença é a «Dívida de cancelados» gerada no mês.
 *   2. os extratos passados não mudam: nenhum caminho lido aqui grava, recalcula
 *      ou reescreve bruta/líquido/retenção de linhas existentes.
 */
class CommissionStoredGrossTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;
    private InsuranceType $type;
    private PolicyStatus $status;
    private int $policySeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BaseCommissionCalculator::forgetReceiptCoverage();
        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $this->type = InsuranceType::forceCreate(['business_sector_id' => $sector->id, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH']);
        $this->status = PolicyStatus::forceCreate(['name' => 'Ativa']);

        $this->ceo = User::factory()->create(['can_access_insurance' => true, 'email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
        $this->consultant = User::factory()->create(['can_access_insurance' => true, 'email_verified_at' => now()]);
        $this->consultant->assignRole('Consultant');

        GeneralSetting::publishCommissionMonth(2026, 9);
    }

    private function policy(): Policy
    {
        $this->policySeq++;

        return Policy::create([
            'number' => sprintf('09/%06d', 700000 + $this->policySeq),
            'start_date' => '2026-09-02',
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->status->id,
            'user_id' => $this->consultant->id,
        ]);
    }

    /**
     * Generate September 2026 through the real save path.
     *
     * @param  array<int, float>  $active     unrounded commission of each active line
     * @param  array<int, float>  $cancelled  commission to return of each cancelled line
     */
    private function generate(float $gross, float $retention, float $net, array $active, array $cancelled = [], float $refund = 0.0): Commission
    {
        $summary = new CommissionSummary(9, 2026);
        $summary->total_api = 1000;
        $summary->gross_commission = $gross;
        $summary->retention_fund = $retention;
        $summary->net_amount = $net;
        $summary->commission_refund_total = $refund;
        foreach ($active as $amount) {
            $summary->getPersonal()->addActivePolicy(['policy' => $this->policy(), 'total_api' => 100, 'total_commission' => $amount]);
        }
        foreach ($cancelled as $amount) {
            $summary->getPersonal()->addCancelledPolicy(['policy' => $this->policy(), 'total_api' => 100, 'total_commission' => $amount]);
        }
        CommissionToDBConverter::saveToDatabase($summary, $this->consultant->id);

        return Commission::where('user_id', $this->consultant->id)->forMonth(2026, 9)->firstOrFail();
    }

    /**
     * Gross and net of one commission as every reader shows them.
     *
     * @return array<string, array{gross: float, net: float}>
     */
    private function shownEverywhere(Commission $commission): array
    {
        $shown = [];

        $summary = $this->actingAs($this->ceo)->getJson('/web-api/commission-summary/' . $commission->id)->assertOk();
        $shown['commission-summary (folha + PDF)'] = ['gross' => (float) $summary->json('gross_commission'), 'net' => (float) $summary->json('net_amount')];

        $list = collect($this->actingAs($this->ceo)->getJson('/web-api/commission-list?year=2026&month=9')->assertOk()->json('commissions'))
            ->firstWhere('id', $commission->id);
        $shown['commission-list'] = ['gross' => (float) $list['gross_commission'], 'net' => (float) $list['net_amount']];

        $consultor = collect($this->actingAs($this->consultant)->get('/comissoes')->assertOk()->viewData('page')['props']['monthlySummaries'])
            ->firstWhere('id', $commission->id);
        $shown['/comissoes (consultor)'] = ['gross' => (float) $consultor['gross_commission'], 'net' => (float) $consultor['net_amount']];

        $financial = collect($this->actingAs($this->ceo)->get('/comissoes/financeira?user_id=' . $this->consultant->id)->assertOk()->viewData('page')['props']['commissions']['data'])
            ->firstWhere('id', $commission->id);
        $shown['/comissoes/financeira'] = ['gross' => (float) $financial['gross_commission'], 'net' => (float) $financial['net_amount']];

        $debugProps = $this->actingAs($this->ceo)->get('/comissoes/comissoes-test?user_id=' . $this->consultant->id)->assertOk()->viewData('page')['props'];
        $debug = collect($debugProps['commissions']['data'])->firstWhere('id', $commission->id);
        $shown['/comissoes/comissoes-test'] = ['gross' => (float) $debug['gross_commission'], 'net' => (float) $debug['net_amount']];
        $shown['/comissoes/comissoes-test (totais)'] = [
            'gross' => (float) $debugProps['aggregatedTotals']['total_gross_commission'],
            'net' => (float) $debugProps['aggregatedTotals']['total_net_amount'],
        ];

        $result = app(MidaToolRegistry::class)->execute('get_commission_summary', ['year' => 2026, 'month' => 9], $this->consultant);
        $this->assertTrue($result['ok'], $result['content']);
        $mida = json_decode($result['content'], true);
        $shown['Mida get_commission_summary'] = ['gross' => (float) $mida['gross_commission'], 'net' => (float) $mida['net_amount']];

        return $shown;
    }

    private function assertEveryReaderShows(Commission $commission, float $gross, float $net): void
    {
        foreach ($this->shownEverywhere($commission) as $reader => $values) {
            $this->assertEqualsWithDelta($gross, $values['gross'], 0.001, "{$reader}: gross shown");
            $this->assertEqualsWithDelta($net, $values['net'], 0.001, "{$reader}: net shown");
        }
    }

    public function test_lines_that_round_down_no_longer_show_a_gross_below_the_net(): void
    {
        // Eight lines of 50,5649 €: 404,5192 € unrounded → stored gross/net
        // 404,52 €; each line is stored at the cent (50,56 €) → 404,48 €.
        $commission = $this->generate(404.52, 0.0, 404.52, array_fill(0, 8, 50.5649));

        $lineSum = round((float) CommissionPolicy::where('commission_id', $commission->id)->sum('total_commission'), 2);
        $this->assertEqualsWithDelta(404.48, $lineSum, 0.001, 'Fixture: the stored lines add up to the old, wrong gross.');
        $this->assertEqualsWithDelta(404.52, (float) $commission->gross_commission, 0.001);
        $this->assertEqualsWithDelta(404.52, (float) $commission->net_amount, 0.001);

        $this->assertEveryReaderShows($commission, 404.52, 404.52);
    }

    public function test_a_cancelled_policy_refund_is_counted_once_in_the_gross_shown(): void
    {
        // 100 € active, 30 € to return for a cancelled policy: stored gross
        // 70 € (refund already subtracted), 5 % retention 3,50 €, net 66,50 €.
        // The old line sum dropped the cancelled row and showed 100 €.
        $commission = $this->generate(70.0, 3.5, 66.5, [100.0], [30.0], 30.0);

        $this->assertEveryReaderShows($commission, 70.0, 66.5);

        // The breakdown on the sheet/PDF adds up: gross − retention − debt
        // deducted + adjustments = net. The refund is shown as «já descontada
        // na bruta», not subtracted a second time.
        $summary = $this->actingAs($this->ceo)->getJson('/web-api/commission-summary/' . $commission->id)->assertOk();
        $this->assertEqualsWithDelta(30.0, $summary->json('commission_refund_total'), 0.001);
        $this->assertEqualsWithDelta(
            $summary->json('net_amount'),
            $summary->json('gross_commission') - $summary->json('retention_fund') - $summary->json('cancellation_debt_deducted') + $summary->json('adjustments_total'),
            0.001,
        );
    }

    public function test_the_net_shown_is_never_above_the_gross_shown_without_manual_adjustments(): void
    {
        $scenarios = [
            'rounding' => fn () => $this->generate(404.52, 0.0, 404.52, array_fill(0, 8, 50.5649)),
            'retention' => fn () => $this->generate(200.0, 10.0, 190.0, [120.004, 79.996]),
            'refund' => fn () => $this->generate(70.0, 3.5, 66.5, [100.0], [30.0], 30.0),
            'debt deducted' => function () {
                CancellationDebtBalance::create(['user_id' => $this->consultant->id, 'entry_type' => 'imported', 'amount' => 25, 'balance_after' => 25]);

                return $this->generate(100.0, 5.0, 95.0, [100.0]);
            },
        ];

        foreach ($scenarios as $name => $make) {
            $commission = $make();
            $this->assertSame(0, $commission->adjustments()->count());
            foreach ($this->shownEverywhere($commission) as $reader => $values) {
                $this->assertLessThanOrEqual($values['gross'] + 0.001, $values['net'], "{$name} / {$reader}: net above gross");
            }
            if ($name === 'debt deducted') {
                $this->assertEqualsWithDelta(25.0, (float) $commission->cancellation_debt_deducted, 0.001, 'Fixture: the debt is deducted.');
                $this->assertEqualsWithDelta(70.0, (float) $commission->net_amount, 0.001);
            }
            Commission::whereKey($commission->id)->delete();
            CancellationDebtBalance::where('user_id', $this->consultant->id)->delete();
        }

        // A positive manual adjustment rides on top of the net (its own line):
        // the net shown may pass the gross, but the stored net before
        // adjustments still does not.
        $commission = $this->generate(404.52, 0.0, 404.52, array_fill(0, 8, 50.5649));
        CommissionAdjustment::create(['commission_id' => $commission->id, 'description' => 'Acerto', 'amount' => 10, 'created_by' => $this->ceo->id]);
        foreach ($this->shownEverywhere($commission) as $reader => $values) {
            if (str_contains($reader, 'totais')) {
                continue;
            }
            $this->assertEqualsWithDelta(414.52, $values['net'], 0.001, "{$reader}: net shown = stored net + adjustments");
            $this->assertLessThanOrEqual($values['gross'] + 0.001, $values['net'] - 10, "{$reader}: net before adjustments above gross");
        }
    }

    public function test_a_negative_gross_shows_the_debt_it_creates_not_a_net_below_zero(): void
    {
        // The documented exception: refunds above the month's commission.
        $summary = new CommissionSummary(9, 2026);
        $summary->gross_commission = -50.0;
        $summary->net_amount = 0.0;
        $summary->commission_refund_total = 80.0;
        $summary->cancellation_debt_created = 50.0;
        $summary->getPersonal()->addActivePolicy(['policy' => $this->policy(), 'total_api' => 100, 'total_commission' => 30.0]);
        $summary->getPersonal()->addCancelledPolicy(['policy' => $this->policy(), 'total_api' => 100, 'total_commission' => 80.0]);
        CommissionToDBConverter::saveToDatabase($summary, $this->consultant->id);
        $commission = Commission::where('user_id', $this->consultant->id)->forMonth(2026, 9)->firstOrFail();

        $response = $this->actingAs($this->ceo)->getJson('/web-api/commission-summary/' . $commission->id)->assertOk();
        $this->assertEqualsWithDelta(-50.0, $response->json('gross_commission'), 0.001);
        $this->assertEqualsWithDelta(0.0, $response->json('net_amount'), 0.001);
        $this->assertEqualsWithDelta(
            $response->json('net_amount'),
            $response->json('gross_commission') + $response->json('cancellation_debt_created'),
            0.001,
            'gross + «Dívida de cancelados (este mês)» = net',
        );
    }

    public function test_reading_a_past_statement_changes_none_of_its_stored_amounts(): void
    {
        // A row as an older version wrote it: lines that do not add up to the
        // stored gross (rounding + a refund), a retention and a deducted debt.
        $commission = Commission::create([
            'user_id' => $this->consultant->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', 'pending-receipt')->id,
            'year' => 2026,
            'month' => 9,
            'total_api' => 4321.0,
            'gross_commission' => 374.52,
            'retention_fund' => 18.73,
            'net_amount' => 340.79,
            'commission_refund_total' => 30.0,
            'cancellation_debt_deducted' => 15.0,
            'cancellation_debt_created' => 0,
            'total_charged' => 100,
        ]);
        foreach ([[array_fill(0, 8, 50.56), 'A'], [[30.0], 'C']] as [$amounts, $status]) {
            foreach ($amounts as $amount) {
                $policy = $this->policy();
                CommissionPolicy::create([
                    'commission_id' => $commission->id, 'user_id' => $this->consultant->id, 'status' => $status, 'type' => 'P',
                    'policy_number' => $policy->number, 'start_date' => '2026-09-02', 'nif' => '123456789',
                    'insurance_type' => 'Vida', 'payment_splitting' => 'Anual', 'total_api' => 100,
                    'total_commission' => $amount, 'charged_base_ammount' => 0, 'base_api' => 100, 'base_rate' => 0.1,
                    'base_commission' => $amount, 'charged_complementary_ammount' => 0, 'complementary_api' => 0,
                    'complementary_rate' => 0, 'complementary_commission' => 0, 'months_paid' => 1,
                ]);
            }
        }
        $this->travel(5)->minutes();

        $before = Commission::findOrFail($commission->id)->getAttributes();
        $linesBefore = CommissionPolicy::where('commission_id', $commission->id)->orderBy('id')->get()->map->getAttributes()->all();

        // Every reader shows the stored gross and net, and reading twice
        // changes nothing (no recalculation, no write).
        $this->assertEveryReaderShows($commission, 374.52, 340.79);
        $this->assertEveryReaderShows($commission, 374.52, 340.79);

        $after = Commission::findOrFail($commission->id)->getAttributes();
        foreach (['gross_commission', 'net_amount', 'retention_fund', 'commission_refund_total', 'cancellation_debt_deducted', 'cancellation_debt_created', 'total_api', 'updated_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], "commissions.{$column} changed by a read");
        }
        $this->assertSame($linesBefore, CommissionPolicy::where('commission_id', $commission->id)->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(0, CancellationDebtBalance::where('user_id', $this->consultant->id)->count(), 'A read wrote a debt ledger entry.');
    }
}
