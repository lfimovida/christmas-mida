<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Support\CommissionMonthLock;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100434 — dois buracos à volta de meses fechados que ficaram fora do
 * LF-100421 (nenhum é regeneração de um mês pago):
 *
 *  1. `commission:generate-from-files` regenerava um mês PUBLICADO sem aviso;
 *     a página e a API recusam («Despublique o mês primeiro»).
 *  2. Apagar uma apólice / proposta de seguro apagava as `commission_policies`
 *     dessa apólice em TODOS os meses, pagos incluídos: a comissão paga ficava
 *     com totais que já não batiam com o detalhe.
 *
 * Mês fechado = a definição do LF-100421 (CommissionMonthLock::isLocked):
 * uma comissão em «Pago»/«Pendente de Pagamento», ou com recibo.
 */
class CommissionClosedMonthFollowupsTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    private const PAID_MONTH = 5;

    /** Vizinho imediato do mês pago, para apanhar um filtro trocado. */
    private const OPEN_MONTH = 6;

    private const PUBLISHED_MESSAGE = 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro em "Comissões geradas".';

    private User $ceo;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        foreach ([
            'pending-receipt' => 'Pendente de Recibo',
            'pending-payment' => 'Pendente de Pagamento',
            'paid' => 'Pago',
        ] as $slug => $name) {
            CommissionStatus::firstWhere('slug', $slug) ?? CommissionStatus::forceCreate(['name' => $name, 'slug' => $slug]);
        }

        $this->ceo = User::factory()->create(['can_access_insurance' => true]);
        $this->ceo->assignRole('CEO');
        $this->agent = User::factory()->create();
        $this->agent->assignRole('Consultant');
    }

    private function commission(int $month, string $slug = 'pending-receipt', int $year = self::YEAR, ?User $user = null): Commission
    {
        return Commission::create([
            'year' => $year,
            'month' => $month,
            'user_id' => ($user ?? $this->agent)->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', $slug)->id,
            'total_api' => 1000,
            'gross_commission' => 321.87,
            'retention_fund' => 0,
            'net_amount' => 321.87,
            'commission_refund_total' => 0,
            'total_charged' => 0,
            'cancellation_debt_created' => 0,
            'cancellation_debt_deducted' => 0,
        ]);
    }

    private function receipt(Commission $commission): void
    {
        CommissionReceipt::create([
            'commission_id' => $commission->id,
            'user_id' => $commission->user_id,
            'file_name' => 'recibo-verde.pdf',
            'path' => 'commission-receipts/recibo-verde.pdf',
            'bucket' => 'local',
        ]);
    }

    private function commissionPolicy(Commission $commission, string $policyNumber): CommissionPolicy
    {
        return CommissionPolicy::create([
            'commission_id' => $commission->id,
            'status' => 'A',
            'type' => 'P',
            'policy_number' => $policyNumber,
            'start_date' => '2026-04-10',
            'nif' => '123456789',
            'insurance_type' => 'VH',
            'payment_splitting' => 'Mensal',
            'total_api' => 1000,
            'total_commission' => 87.65,
            'charged_base_ammount' => 100,
            'base_api' => 1000,
            'base_rate' => 0.1,
            'base_commission' => 87.65,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'user_id' => $this->agent->id,
        ]);
    }

    private function insuranceType(): InsuranceType
    {
        return InsuranceType::firstWhere('slug', 'home-life') ?? InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'VH',
            'acronym' => 'VH',
        ]);
    }

    private function policy(?Proposal $proposal = null): Policy
    {
        $status = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $policy = new Policy();
        $policy->forceFill([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => '2026-04-10',
            'is_reactivated' => false,
            'base_api' => 1000,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->insuranceType()->id,
            'policy_status_id' => $status->id,
            'user_id' => $this->agent->id,
            'proposal_id' => $proposal?->id,
        ])->save();

        return $policy->fresh();
    }

    private function insuranceProposal(): Proposal
    {
        $status = ProposalStatus::where('business_sector_id', 1)->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill(['name' => 'Em análise', 'slug' => 'insurance-in-analysis', 'business_sector_id' => 1])->save();
        }
        $splitting = PaymentSplitting::first() ?? PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);

        $proposal = new Proposal();
        $proposal->forceFill(['business_sector_id' => 1, 'proposal_status_id' => $status->id, 'creator_id' => $this->ceo->id])->save();

        $details = new InsuranceProposal();
        $details->forceFill([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->insuranceType()->id,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ])->save();

        return $proposal->fresh();
    }

    /**
     * A apólice tem detalhe em maio (pago) e em junho (por pagar); outra
     * apólice tem detalhe em junho — não pode ser tocada.
     *
     * @return array{0: CommissionPolicy, 1: CommissionPolicy, 2: CommissionPolicy}
     */
    private function detailRows(Policy $policy): array
    {
        $may = $this->commission(self::PAID_MONTH, 'paid');
        $june = $this->commission(self::OPEN_MONTH);

        return [
            $this->commissionPolicy($may, $policy->number),
            $this->commissionPolicy($june, $policy->number),
            $this->commissionPolicy($june, '07/000001'),
        ];
    }

    private function assertDetailKept(CommissionPolicy $row): void
    {
        $now = CommissionPolicy::find($row->id);
        $this->assertNotNull($now, "O detalhe {$row->id} de um mês pago foi apagado.");
        $this->assertSame(87.65, $now->total_commission);
    }

    // ── 2. Apagar apólice / proposta ────────────────────────────────────

    public function test_deleting_a_policy_keeps_the_paid_month_detail_and_drops_the_open_one(): void
    {
        $policy = $this->policy();
        [$paidRow, $openRow, $otherPolicy] = $this->detailRows($policy);

        $this->actingAs($this->ceo)->deleteJson(route('policy.delete', $policy->id))
            ->assertOk()->assertJson(['success' => true]);

        // Âncora: o apagar aconteceu (apólice e detalhe do mês por pagar).
        $this->assertDatabaseMissing('policies', ['id' => $policy->id]);
        $this->assertNull(CommissionPolicy::find($openRow->id));
        $this->assertDetailKept($paidRow);
        $this->assertNotNull(CommissionPolicy::find($otherPolicy->id));
    }

    public function test_deleting_an_insurance_proposal_keeps_the_paid_month_detail_and_drops_the_open_one(): void
    {
        $proposal = $this->insuranceProposal();
        $policy = $this->policy($proposal);
        [$paidRow, $openRow, $otherPolicy] = $this->detailRows($policy);

        $this->actingAs($this->ceo)->deleteJson(route('proposal.delete-insurance', $proposal->id))
            ->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseMissing('proposals', ['id' => $proposal->id]);
        $this->assertDatabaseMissing('policies', ['id' => $policy->id]);
        $this->assertNull(CommissionPolicy::find($openRow->id));
        $this->assertDetailKept($paidRow);
        $this->assertNotNull(CommissionPolicy::find($otherPolicy->id));
    }

    /** Um recibo carregado fecha o mês mesmo sem «Pago» (definição do LF-100421). */
    public function test_a_month_closed_only_by_a_receipt_keeps_its_detail_too(): void
    {
        $withReceipt = $this->commission(self::PAID_MONTH);
        $this->receipt($withReceipt);
        $keep = $this->commissionPolicy($withReceipt, '07/123456');
        $drop = $this->commissionPolicy($this->commission(self::OPEN_MONTH), '07/123456');

        $this->assertSame(
            ['deleted' => 1, 'kept' => 1],
            CommissionMonthLock::deleteOpenCommissionPolicies('07/123456'),
        );
        $this->assertNull(CommissionPolicy::find($drop->id));
        $this->assertDetailKept($keep);
    }

    /**
     * O mês vem de cada linha, com o ano: maio de 2025 pago não fecha maio de
     * 2026. As duas ordens de inserção, porque uma cache por mês sem o ano
     * erra conforme a ordem em que os vê.
     */
    public function test_the_same_month_of_another_year_is_judged_on_its_own(): void
    {
        foreach ([[2025, 2026], [2026, 2025]] as [$first, $second]) {
            $number = "07/{$first}{$second}";
            $rows = [];
            foreach ([$first, $second] as $year) {
                $commission = $this->commission(self::PAID_MONTH, $year === 2025 ? 'paid' : 'pending-receipt', $year);
                $rows[$year] = $this->commissionPolicy($commission, $number);
            }

            $this->assertSame(['deleted' => 1, 'kept' => 1], CommissionMonthLock::deleteOpenCommissionPolicies($number));
            $this->assertDetailKept($rows[2025]);
            $this->assertNull(CommissionPolicy::find($rows[2026]->id), "Ordem {$first}→{$second}: o detalhe de 2026 (por pagar) ficou.");

            Commission::query()->delete();
        }
    }

    /**
     * O fecho é do MÊS (definição do LF-100421), não da comissão: a linha de
     * uma comissão ainda por pagar fica se outra pessoa já foi paga nesse mês.
     */
    public function test_a_month_closed_by_someone_elses_payment_keeps_the_detail(): void
    {
        $colleague = User::factory()->create();
        $this->commission(self::PAID_MONTH, 'paid', self::YEAR, $colleague);
        $keep = $this->commissionPolicy($this->commission(self::PAID_MONTH), '07/654321');
        $drop = $this->commissionPolicy($this->commission(self::OPEN_MONTH), '07/654321');

        $this->assertSame(['deleted' => 1, 'kept' => 1], CommissionMonthLock::deleteOpenCommissionPolicies('07/654321'));
        $this->assertDetailKept($keep);
        $this->assertNull(CommissionPolicy::find($drop->id));
    }

    // ── 3. Renumerar a apólice ──────────────────────────────────────────

    /**
     * Decisão contrária ao follow-up inicial (revisões A/B do #494): o
     * detalhe de TODOS os meses segue o novo número. `policy_number` é o único
     * elo para o histórico — as devoluções da reactivação (LF-150) somam as
     * linhas 'C' de meses anteriores (pagos) pelo número ACTUAL; deixá-las no
     * número antigo perdia o dinheiro devido ao agente.
     */
    public function test_renaming_a_policy_moves_the_whole_detail_history_including_paid_months(): void
    {
        $policy = $this->policy();
        [$paidRow, $openRow, $otherPolicy] = $this->detailRows($policy);

        $this->actingAs($this->ceo)
            ->patch(route('policy.update', $policy->id), ['number' => '07/777777'])
            ->assertSessionHasNoErrors();

        $this->assertSame('07/777777', $policy->fresh()->number);
        $this->assertSame('07/777777', $openRow->fresh()->policy_number);
        $this->assertSame('07/777777', $paidRow->fresh()->policy_number, 'O histórico do mês pago ficou no número antigo.');
        $this->assertSame('07/000001', $otherPolicy->fresh()->policy_number);
    }

    // ── 4. Excluir / repor uma linha de detalhe ─────────────────────────

    private function exclude(CommissionPolicy $row)
    {
        return $this->actingAs($this->ceo)->postJson("/web-api/commission-policy/{$row->id}/exclude", ['reason' => 'teste']);
    }

    private function restore(CommissionPolicy $row)
    {
        return $this->actingAs($this->ceo)->postJson("/web-api/commission-policy/{$row->id}/restore");
    }

    /**
     * Antes só se olhava para o estado da PRÓPRIA comissão («Pago»). Um mês
     * fechado pelo pagamento de outra pessoa, ou por um recibo, deixava
     * excluir e repor linhas — e isso muda o PDF e a lista de um mês pago.
     */
    public function test_exclude_follows_the_closed_month_not_only_the_rows_own_status(): void
    {
        // Âncora: num mês por pagar, excluir funciona.
        $open = $this->commissionPolicy($this->commission(self::OPEN_MONTH), '07/111111');
        $this->exclude($open)->assertOk();
        $this->assertNotNull($open->fresh()->excluded_at);

        // Maio fechado pelo pagamento de OUTRA pessoa; a linha é de uma comissão por pagar.
        $colleague = User::factory()->create();
        $this->commission(self::PAID_MONTH, 'paid', self::YEAR, $colleague);
        $closed = $this->commissionPolicy($this->commission(self::PAID_MONTH), '07/222222');
        $this->exclude($closed)->assertStatus(400);
        $this->assertNull($closed->fresh()->excluded_at);

        // Março fechado só por um recibo (sem «Pago»).
        $withReceipt = $this->commission(3);
        $this->receipt($withReceipt);
        $byReceipt = $this->commissionPolicy($withReceipt, '07/333333');
        $this->exclude($byReceipt)->assertStatus(400);
        $this->assertNull($byReceipt->fresh()->excluded_at);
    }

    public function test_restore_follows_the_closed_month_too(): void
    {
        $excluded = ['excluded_at' => now(), 'excluded_by' => $this->ceo->id, 'exclusion_reason' => 'antes do pagamento'];

        // Âncora: num mês por pagar, repor funciona.
        $open = $this->commissionPolicy($this->commission(self::OPEN_MONTH), '07/444444');
        $open->forceFill($excluded)->save();
        $this->restore($open)->assertOk();
        $this->assertNull($open->fresh()->excluded_at);

        $colleague = User::factory()->create();
        $this->commission(self::PAID_MONTH, 'paid', self::YEAR, $colleague);
        $closed = $this->commissionPolicy($this->commission(self::PAID_MONTH), '07/555555');
        $closed->forceFill($excluded)->save();
        $this->restore($closed)->assertStatus(400);
        $this->assertNotNull($closed->fresh()->excluded_at, 'Uma linha excluída de um mês fechado foi reposta.');
    }

    // ── 1. Comando: mês publicado ───────────────────────────────────────

    public function test_command_regenerates_an_unpublished_month(): void
    {
        GeneralSetting::publishCommissionMonth(self::YEAR, self::PAID_MONTH);
        $old = $this->commission(self::OPEN_MONTH);

        $this->artisan('commission:generate-from-files', ['month' => self::OPEN_MONTH, 'year' => self::YEAR])
            ->assertExitCode(0);

        // O agente não tem apólices: a regeneração apaga a linha antiga.
        $this->assertFalse(Commission::whereKey($old->id)->exists());
    }

    public function test_command_refuses_a_published_month(): void
    {
        GeneralSetting::publishCommissionMonth(self::YEAR, self::OPEN_MONTH);
        $old = $this->commission(self::OPEN_MONTH);

        // Um ficheiro que não existe: se a recusa viesse DEPOIS das
        // importações, o comando dizia «File not found» em vez disto.
        $this->artisan('commission:generate-from-files', ['month' => self::OPEN_MONTH, 'year' => self::YEAR, '--paid-receipts' => '/nao/existe/ListaDeRecibos.xls'])
            ->expectsOutput(self::PUBLISHED_MESSAGE)
            ->assertExitCode(1);

        $this->assertTrue(Commission::whereKey($old->id)->exists());
    }

    public function test_command_dry_run_also_refuses_a_published_month(): void
    {
        GeneralSetting::publishCommissionMonth(self::YEAR, self::OPEN_MONTH);

        $this->artisan('commission:generate-from-files', ['month' => self::OPEN_MONTH, 'year' => self::YEAR, '--dry-run' => true])
            ->expectsOutput(self::PUBLISHED_MESSAGE)
            ->assertExitCode(1);
    }
}
