<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\GeneralSetting;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\RoleHistory;
use App\Models\Supervision;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionGenerator;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Support\Facades\DB;
use App\Services\Commissions\NationalCoordinatorCommission;
use App\Services\Commissions\OperationsDirectorCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1470 — comissão de coordenação nacional.
 *
 * A base do Coordenador Nacional é a produção da empresa inteira no mês
 * (todas as apólices iniciadas no mês, de todos os utilizadores) SEM as
 * apólices do próprio coordenador, às taxas `global`/NationalCoordinator das
 * Definições. Em produção os coordenadores não têm subordinados: a subárvore
 * dava sempre zero. A produção própria paga-se como agente (P).
 *
 * Números do cenário de setembro 2026 (taxas das Definições, diferentes das do
 * config para provar de onde vêm: VH 5 %/3 %, SH 2 %/1 %):
 *   c1 VH 1000 + 200 · c2 VH 500 · c3 SH 300 + 100 · c4 VH 800 · c5 SH 200
 *   → API base 2800, complementar 300;
 *     VH (1000+500+800)×5 % + 200×3 % = 121; SH (300+200)×2 % + 100×1 % = 11 → 132 €
 *   coordA (também produz) VH 400 → fora da sua base E da do coordB (LF-1475:
 *   nenhum coordenador nacional ganha sobre as apólices de outro) → 132 € para os dois.
 */
class NationalCoordinatorNetworkCommissionTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = 9;
    private const YEAR = 2026;

    private User $coordA;
    private User $coordB;
    private array $consultants = [];
    private array $companyPolicies = [];
    private Policy $ownPolicy;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'NationalCoordinator', 'OperationsDirector', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);
        BaseCommissionCalculator::forgetReceiptCoverage();

        $this->setRates('home-life', 0.05, 0.03);
        $this->setRates('health-hospitalization', 0.02, 0.01);

        $this->coordA = $this->makeUser('NationalCoordinator');
        $this->coordB = $this->makeUser('NationalCoordinator');
        foreach (range(1, 5) as $i) {
            $this->consultants[$i] = $this->makeUser('Consultant');
        }

        $this->companyPolicies = [
            $this->makePolicy($this->consultants[1], 'home-life', '2026-09-03', 1000, 200),
            $this->makePolicy($this->consultants[2], 'home-life', '2026-09-10', 500, 0),
            $this->makePolicy($this->consultants[3], 'health-hospitalization', '2026-09-12', 300, 100),
            $this->makePolicy($this->consultants[4], 'home-life', '2026-09-20', 800, 0),
            $this->makePolicy($this->consultants[5], 'health-hospitalization', '2026-09-28', 200, 0),
        ];

        // A do Tiago: iniciada 18/09, com recibos importados mas nenhum cobrado.
        $this->ownPolicy = $this->makePolicy($this->coordA, 'home-life', '2026-09-18', 400, 0);
        PolicyPayment::create([
            'policy_id' => $this->ownPolicy->id,
            'receipt_number' => 'R-OWN-1',
            'payment_status' => 'in_collection',
            'premium_total' => 40.0,
            'premium_commercial' => 40.0,
            'period_from' => '2026-09-18',
            'period_to' => '2026-10-17',
            'due_date' => '2026-09-18',
        ]);

        // Ruído que NÃO é produção de setembro.
        $this->makePolicy($this->consultants[1], 'home-life', '2026-08-28', 9000, 0);           // agosto
        $this->makePolicy($this->consultants[2], 'home-life', '2026-09-05', 7000, 0, ['cancel_date' => '2026-09-25']); // anulada no mês
        $this->makePolicy($this->consultants[3], 'home-life', '2026-09-06', 6000, 0, ['is_reactivated' => true]);      // reativada
    }

    // ---------------------------------------------------------------- helpers

    private function setRates(string $slug, float $base, float $comp): void
    {
        foreach (['base_commission' => $base, 'complementary_commission' => $comp] as $key => $value) {
            CommissionSetting::updateOrCreate(
                ['category' => 'global', 'role' => 'NationalCoordinator', 'insurance_type_slug' => $slug, 'setting_key' => $key, 'user_id' => null],
                ['setting_value' => (string) $value, 'value_type' => 'decimal'],
            );
        }
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function insuranceType(string $slug): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $meta = [
            'home-life' => ['Vida Habitação', 'VH'],
            'health-hospitalization' => ['Saúde e Hospitalização', 'SH'],
        ][$slug];

        return InsuranceType::firstWhere('slug', $slug) ?? InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => $meta[0],
            'slug' => $slug,
            'rv_code' => $meta[1],
            'acronym' => $meta[1],
        ]);
    }

    private function makePolicy(User $owner, string $slug, string $start, float $base, float $comp, array $extra = []): Policy
    {
        $status = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return Policy::create(array_merge([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => $start,
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => $base,
            'complementary_api' => $comp,
            // NIF único por apólice: os testes de RGPD procuram-no nos payloads.
            'taxpayer_number' => (string) fake()->unique()->numberBetween(200000000, 299999999),
            'insurance_type_id' => $this->insuranceType($slug)->id,
            'policy_status_id' => $status->id,
            'user_id' => $owner->id,
        ], $extra));
    }

    private function supervise(User $supervisor, User $user): void
    {
        Supervision::create([
            'user_id' => $user->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => '2026-01-05',
            'end_date' => null,
        ]);
    }

    private function networkIds($summary): array
    {
        return $summary->getTeam()->getActivePolicies()
            ->map(fn ($row) => $row['policy']->id)->sort()->values()->all();
    }

    private function ids(array $policies): array
    {
        return collect($policies)->pluck('id')->sort()->values()->all();
    }

    private function generate(User $user, int $month, int $year = self::YEAR): ?Commission
    {
        app(CommissionGenerator::class)->generateCommission($user, $month, $year);

        return Commission::where('user_id', $user->id)->where('month', $month)->where('year', $year)->first();
    }

    // ------------------------------------------------------------------ base

    public function test_network_base_is_the_company_production_without_the_coordinators_own_policies(): void
    {
        $summary = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $team = $summary->getTeam();

        $this->assertSame($this->ids($this->companyPolicies), $this->networkIds($summary));
        $this->assertNotContains($this->ownPolicy->id, $this->networkIds($summary));
        $this->assertEqualsWithDelta(2800.0, $team->getActivePolicies()->sum('base_api'), 0.001);
        $this->assertEqualsWithDelta(300.0, $team->getActivePolicies()->sum('complementary_api'), 0.001);
        $this->assertEqualsWithDelta(132.0, $team->commission_receivable, 0.001);
    }

    public function test_a_coordinator_with_no_subordinates_still_gets_the_company_base(): void
    {
        // Em produção os dois coordenadores têm 0 subordinados (a subárvore era vazia).
        $this->assertCount(0, $this->coordB->subordinatesAt(now()));

        $summary = (new NationalCoordinatorCommission($this->coordB, self::MONTH, self::YEAR))->calculate();

        $this->assertSame($this->ids($this->companyPolicies), $this->networkIds($summary));
        $this->assertEqualsWithDelta(132.0, $summary->getTeam()->commission_receivable, 0.001);
    }

    public function test_both_coordinators_read_the_same_company_production_minus_their_own(): void
    {
        $a = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $b = (new NationalCoordinatorCommission($this->coordB, self::MONTH, self::YEAR))->calculate();

        // LF-1475: sem as apólices de nenhum coordenador, a base é a mesma para os dois.
        $this->assertSame($this->networkIds($a), $this->networkIds($b));
        // E sem produção própria de nenhum deles, continua a mesma.
        $this->ownPolicy->update(['user_id' => $this->consultants[1]->id]);
        $a2 = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $b2 = (new NationalCoordinatorCommission($this->coordB, self::MONTH, self::YEAR))->calculate();
        $this->assertSame($this->networkIds($a2), $this->networkIds($b2));
        $this->assertEqualsWithDelta($a2->getTeam()->commission_receivable, $b2->getTeam()->commission_receivable, 0.001);
    }

    public function test_a_subordinate_of_the_coordinator_is_counted_once(): void
    {
        $this->supervise($this->coordA, $this->consultants[1]);

        $summary = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();

        $this->assertSame($this->ids($this->companyPolicies), $this->networkIds($summary));
        $this->assertEqualsWithDelta(132.0, $summary->getTeam()->commission_receivable, 0.001);
    }

    public function test_rates_come_from_the_settings_page(): void
    {
        $this->setRates('home-life', 0.10, 0.10);

        $summary = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();

        // VH (2300 + 200) × 10 % = 250 ; SH igual = 11.
        $this->assertEqualsWithDelta(261.0, $summary->getTeam()->commission_receivable, 0.001);
        $row = $summary->getTeam()->getActivePolicies()->first(fn ($r) => $r['policy']->id === $this->companyPolicies[0]->id);
        $this->assertEqualsWithDelta(0.10, $row['base_rate'], 0.0001);
    }

    public function test_own_policies_pay_as_agent_without_a_collected_receipt(): void
    {
        $summary = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $personal = $summary->getPersonal()->getActivePolicies();

        $this->assertSame([$this->ownPolicy->id], $personal->map(fn ($r) => $r['policy']->id)->values()->all());
        // Taxa de consultor (first_year, 12 % no config): 400 × 12 % = 48.
        $this->assertEqualsWithDelta(48.0, $personal->first()['total_commission'], 0.001);
        $this->assertEqualsWithDelta(132.0 + 48.0, $summary->gross_commission - $summary->getPersonal()->bonus_receivable, 0.001);
    }

    public function test_generation_saves_the_network_as_team_lines_and_own_policy_as_personal(): void
    {
        $commission = $this->generate($this->coordA, self::MONTH);
        $this->assertNotNull($commission);

        $team = CommissionPolicy::where('commission_id', $commission->id)->where('type', 'T')->where('status', 'A')->get();
        $this->assertSame(
            collect($this->companyPolicies)->pluck('number')->sort()->values()->all(),
            $team->pluck('policy_number')->sort()->values()->all(),
        );
        $this->assertEqualsWithDelta(132.0, $team->sum('total_commission'), 0.01);

        $personal = CommissionPolicy::where('commission_id', $commission->id)->where('type', 'P')->get();
        $this->assertSame([$this->ownPolicy->number], $personal->pluck('policy_number')->all());

        // O coordenador sem produção também tem extrato (o Samartinho nunca teve).
        $this->assertNotNull($this->generate($this->coordB, self::MONTH));
    }

    // ------------------------------------------------- nunca sobe para outro rollup

    public function test_company_base_never_leaks_into_a_supervisors_team_rollup(): void
    {
        $director = $this->makeUser('OperationsDirector');
        $this->supervise($director, $this->coordA);

        $summary = (new OperationsDirectorCommission($director, self::MONTH, self::YEAR))->calculate();

        // O coordenador não tem subárvore: nada da empresa chega ao diretor.
        $this->assertSame([], $this->networkIds($summary));
        $this->assertEqualsWithDelta(0.0, $summary->getTeam()->commission_receivable, 0.001);
    }

    // ------------------------------------------------------------- estornos

    public function test_a_cancelled_policy_claws_back_once_from_the_consultant_the_director_and_each_coordinator(): void
    {
        $director = $this->makeUser('TeamDirector');
        $x = $this->consultants[1];
        $this->supervise($director, $x);
        $policy = $this->companyPolicies[0]; // c1 VH 1000 + 200, iniciada 03/09

        // Setembro: os coordenadores recebem a linha de rede desta apólice.
        $this->generate($this->coordA, 9);
        $this->generate($this->coordB, 9);

        // Uma apólice de agosto que nunca entrou na base (o coordenador nada recebeu).
        $august = Policy::where('start_date', '2026-08-28')->firstOrFail();

        // Outubro: o cliente pagou 1 mês e anulou.
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-X-1', 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-09-03', 'period_to' => '2026-10-02', 'payment_date' => '2026-09-03',
        ]);
        foreach ([$policy, $august] as $p) {
            PolicyPayment::create([
                'policy_id' => $p->id, 'receipt_number' => 'R-C-' . $p->id, 'payment_status' => 'cancelled',
                'premium_total' => 100.0, 'premium_commercial' => 100.0,
                'period_from' => '2026-10-15', 'period_to' => '2026-10-15', 'due_date' => '2026-10-15',
            ]);
            $p->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);
        }

        foreach ([$x, $director, $this->coordA, $this->coordB, $this->coordA] as $user) { // coordA duas vezes: regenerar não duplica
            $this->generate($user, 10);
        }

        $clawbacks = fn (User $u, string $type, Policy $p) => CommissionPolicy::where('user_id', $u->id)
            ->where('policy_number', $p->number)->where('type', $type)->where('status', 'C')->get();

        $this->assertCount(1, $clawbacks($x, 'P', $policy));
        $this->assertCount(1, $clawbacks($director, 'T', $policy));
        $this->assertCount(1, $clawbacks($this->coordA, 'T', $policy));
        $this->assertCount(1, $clawbacks($this->coordB, 'T', $policy));

        // 11 de 12 meses por pagar, à taxa das Definições: (1000×5 % + 200×3 %) × 11/12 = 51,33.
        $this->assertEqualsWithDelta(51.33, $clawbacks($this->coordA, 'T', $policy)->first()->total_commission, 0.01);
        $this->assertEqualsWithDelta(51.33, $clawbacks($this->coordB, 'T', $policy)->first()->total_commission, 0.01);

        // Só se devolve o que foi pago: a de agosto não estorna aos coordenadores.
        $this->assertCount(0, $clawbacks($this->coordA, 'T', $august));
        $this->assertCount(0, $clawbacks($this->coordB, 'T', $august));
        $this->assertCount(1, $clawbacks($director, 'T', $august));

        // Ninguém mais tem esta devolução.
        $this->assertSame(4, CommissionPolicy::where('policy_number', $policy->number)->where('status', 'C')->count());

        $october = Commission::where('user_id', $this->coordA->id)->where('month', 10)->firstOrFail();
        $this->assertEqualsWithDelta(51.33, (float) $october->commission_refund_total, 0.01);
    }

    /**
     * LF-1393 (revisão #822, MED-1) — «recebe comissões» desligado num mês
     * com devoluções: não paga nada, mas a devolução vai para a dívida de
     * cancelados. Antes o gerador saltava a pessoa e a devolução perdia-se.
     */
    public function test_commissions_off_still_records_the_cancellation_debt_and_pays_nothing(): void
    {
        $policy = $this->companyPolicies[0];
        $this->generate($this->coordA, 9);

        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-X-1', 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-09-03', 'period_to' => '2026-10-02', 'payment_date' => '2026-09-03',
        ]);
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-C-1', 'payment_status' => 'cancelled',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-10-15', 'period_to' => '2026-10-15', 'due_date' => '2026-10-15',
        ]);
        $policy->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);

        \App\Support\PayFlags::set($this->coordA, \App\Support\PayFlags::COMMISSIONS, false, \Carbon\Carbon::create(2026, 10, 1), $this->makeUser('CEO'));

        $october = $this->generate($this->coordA->fresh(), 10);

        $this->assertNotNull($october, 'o mês desligado tem de ficar registado (a dívida)');
        $this->assertSame(0.0, (float) $october->net_amount);
        $this->assertSame(0.0, (float) $october->cancellation_debt_deducted);
        $this->assertEqualsWithDelta(51.33, (float) $october->cancellation_debt_created, 0.01);
        $this->assertEqualsWithDelta(51.33, \App\Models\CancellationDebtBalance::latestBalanceFor($this->coordA->id), 0.01);

        // Regenerar o mês desligado não duplica a dívida.
        $this->generate($this->coordA->fresh(), 10);
        $this->assertEqualsWithDelta(51.33, \App\Models\CancellationDebtBalance::latestBalanceFor($this->coordA->id), 0.01);
    }

    /**
     * LF-1393 (revisão #822, MED-A) — só se devolve o que foi pago. Desligado
     * desde setembro: a linha de setembro foi gravada com líquido 0, nada foi
     * pago. A anulação de outubro não cria dívida (nem desligado em outubro,
     * nem religado), e não há linha de devolução.
     */
    public function test_a_refund_of_a_line_from_an_off_month_never_becomes_debt(): void
    {
        $policy = $this->companyPolicies[0];
        $ceo = $this->makeUser('CEO');
        \App\Support\PayFlags::set($this->coordA, \App\Support\PayFlags::COMMISSIONS, false, \Carbon\Carbon::create(2026, 9, 1), $ceo);

        $september = $this->generate($this->coordA->fresh(), 9);
        $this->assertNotNull($september);
        $this->assertSame(0.0, (float) $september->net_amount);
        // Revisão #822, MED-C: sem pagamento, nada retido para o fundo.
        $this->assertSame(0.0, (float) $september->retention_fund);
        $this->assertGreaterThan(0, (float) $september->gross_commission, 'âncora: havia bruto que daria fundo');
        $this->assertTrue((bool) $september->payout_off);
        $this->assertGreaterThan(0, CommissionPolicy::where('commission_id', $september->id)->where('policy_number', $policy->number)->where('status', 'A')->count(), 'âncora: a linha original existe');

        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-X-1', 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-09-03', 'period_to' => '2026-10-02', 'payment_date' => '2026-09-03',
        ]);
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-C-1', 'payment_status' => 'cancelled',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-10-15', 'period_to' => '2026-10-15', 'due_date' => '2026-10-15',
        ]);
        $policy->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);

        // Outubro ainda desligado: sem dívida.
        $october = $this->generate($this->coordA->fresh(), 10);
        $this->assertSame(0.0, (float) ($october?->cancellation_debt_created ?? 0));
        $this->assertSame(0.0, \App\Models\CancellationDebtBalance::latestBalanceFor($this->coordA->id));

        // Religado a partir de outubro: a devolução também não desconta.
        \App\Support\PayFlags::set($this->coordA->fresh(), \App\Support\PayFlags::COMMISSIONS, true, \Carbon\Carbon::create(2026, 10, 1), $ceo);
        $october = $this->generate($this->coordA->fresh(), 10);
        $this->assertSame(0.0, (float) ($october?->commission_refund_total ?? 0));
        $this->assertSame(0.0, (float) ($october?->cancellation_debt_created ?? 0));
        $this->assertSame(0, CommissionPolicy::where('user_id', $this->coordA->id)->where('policy_number', $policy->number)->where('status', 'C')->count());
        $this->assertSame(0.0, \App\Models\CancellationDebtBalance::latestBalanceFor($this->coordA->id));

        // Âncora: o outro coordenador, ligado em setembro, continua a devolver.
        $this->generate($this->coordB, 9);
        $this->generate($this->coordB, 10);
        $this->assertSame(1, CommissionPolicy::where('user_id', $this->coordB->id)->where('policy_number', $policy->number)->where('status', 'C')->count());
    }

    /**
     * LF-1393 (revisão #822, MED-B) — decide o que foi pago, não o interruptor
     * de hoje. Setembro gerado LIGADO (171 a pagar); depois desligado a partir
     * de setembro (a linha a pagar fica, pergunta 1) e religado em outubro. A
     * anulação de outubro devolve os 51,33 como se nunca tivesse sido desligado.
     */
    public function test_a_month_generated_with_payout_and_switched_off_later_still_claws_back(): void
    {
        $policy = $this->companyPolicies[0];
        $ceo = $this->makeUser('CEO');

        $september = $this->generate($this->coordA, 9);
        $this->assertGreaterThan(0, (float) $september->net_amount, 'âncora: setembro foi a pagar');

        \App\Support\PayFlags::set($this->coordA->fresh(), \App\Support\PayFlags::COMMISSIONS, false, \Carbon\Carbon::create(2026, 9, 1), $ceo);
        \App\Support\PayFlags::set($this->coordA->fresh(), \App\Support\PayFlags::COMMISSIONS, true, \Carbon\Carbon::create(2026, 10, 1), $ceo);
        $this->assertFalse(\App\Support\PayFlags::receivesCommissions($this->coordA->fresh(), 2026, 9), 'âncora: o histórico diz desligado em setembro');
        // Regenerar setembro desligado não mexe na linha a pagar (pergunta 1).
        $this->generate($this->coordA->fresh(), 9);
        $this->assertDatabaseHas('commissions', ['id' => $september->id, 'payout_off' => false]);

        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-X-1', 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-09-03', 'period_to' => '2026-10-02', 'payment_date' => '2026-09-03',
        ]);
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-C-1', 'payment_status' => 'cancelled',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-10-15', 'period_to' => '2026-10-15', 'due_date' => '2026-10-15',
        ]);
        $policy->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);

        $october = $this->generate($this->coordA->fresh(), 10);

        $this->assertNotNull($october);
        $this->assertEqualsWithDelta(51.33, (float) $october->commission_refund_total, 0.01);
        $this->assertSame(1, CommissionPolicy::where('user_id', $this->coordA->id)->where('policy_number', $policy->number)->where('status', 'C')->count());
        $this->assertEqualsWithDelta(51.33, \App\Models\CancellationDebtBalance::latestBalanceFor($this->coordA->id), 0.01);
    }

    // ------------------------------------- LF-1475: os CN não ganham uns sobre os outros

    private function roleHistory(User $user, string $role, string $start, ?string $end = null): void
    {
        RoleHistory::create(['user_id' => $user->id, 'role_name' => $role, 'start_date' => $start, 'end_date' => $end]);
    }

    public function test_each_coordinators_base_excludes_the_other_coordinators_policies(): void
    {
        $bPolicy = $this->makePolicy($this->coordB, 'home-life', '2026-09-22', 600, 0);

        $a = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $b = (new NationalCoordinatorCommission($this->coordB, self::MONTH, self::YEAR))->calculate();

        // As dos consultores ficam nas duas bases; as de A e de B em nenhuma.
        $this->assertSame($this->ids($this->companyPolicies), $this->networkIds($a));
        $this->assertSame($this->ids($this->companyPolicies), $this->networkIds($b));
        $this->assertEqualsWithDelta(132.0, $a->getTeam()->commission_receivable, 0.001);
        $this->assertEqualsWithDelta(132.0, $b->getTeam()->commission_receivable, 0.001);

        // A linha P de cada um (produção própria, 12 %) não muda.
        $personalIds = fn ($s) => $s->getPersonal()->getActivePolicies()->map(fn ($r) => $r['policy']->id)->values()->all();
        $this->assertSame([$this->ownPolicy->id], $personalIds($a));
        $this->assertSame([$bPolicy->id], $personalIds($b));
        $this->assertEqualsWithDelta(72.0, $b->getPersonal()->commission_receivable, 0.001);

        // A pré-visualização lista as do outro coordenador como excluídas.
        $this->assertSame([$bPolicy->id], (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->otherCoordinatorPoliciesInMonth()->pluck('id')->all());
    }

    public function test_the_coordinators_of_the_month_are_who_gets_a_coordinator_statement(): void
    {
        // Revisão B (#583): conta como CN para a exclusão exatamente quem recebe
        // extrato de CN no mês — o papel no último dia do mês pela regra do
        // gerador (role_history, ou o papel atual sem histórico nessa data).

        // CN até 10/09, depois consultor: em setembro não tem extrato de CN → dentro.
        $leftMidMonth = $this->makeUser('Consultant');
        $this->roleHistory($leftMidMonth, 'NationalCoordinator', '2026-06-01', '2026-09-10');
        $this->roleHistory($leftMidMonth, 'Consultant', '2026-09-11');
        // CN desde 15/09: extrato de CN em setembro → fora.
        $promotedMidMonth = $this->makeUser('NationalCoordinator');
        $this->roleHistory($promotedMidMonth, 'Consultant', '2026-01-01', '2026-09-14');
        $this->roleHistory($promotedMidMonth, 'NationalCoordinator', '2026-09-15');
        // Hoje é CN, promovido a 01/10 como o StaffController o faz (fecha a
        // linha anterior e abre a nova no mesmo dia): em setembro era consultor → dentro.
        $promotedLater = $this->makeUser('NationalCoordinator');
        $this->roleHistory($promotedLater, 'Consultant', '2026-01-01', '2026-10-01');
        $this->roleHistory($promotedLater, 'NationalCoordinator', '2026-10-01');
        // Sem histórico, papel atual CN → fora.
        $noHistory = $this->makeUser('NationalCoordinator');

        $in1 = $this->makePolicy($leftMidMonth, 'home-life', '2026-09-05', 100, 0);
        $in2 = $this->makePolicy($promotedLater, 'home-life', '2026-09-15', 100, 0);
        $out1 = $this->makePolicy($promotedMidMonth, 'home-life', '2026-09-20', 100, 0);
        $out2 = $this->makePolicy($noHistory, 'home-life', '2026-09-21', 100, 0);

        $calc = new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR);
        $summary = $calc->calculate();

        $this->assertSame($this->ids([...$this->companyPolicies, $in1, $in2]), $this->networkIds($summary));
        $this->assertNotContains($out1->id, $this->networkIds($summary));
        $this->assertNotContains($out2->id, $this->networkIds($summary));

        // A mesma lista que a pré-visualização (e o gerador) tratam como CN.
        $statements = NationalCoordinatorCommission::coordinatorsAt(\Carbon\Carbon::create(2026, 9, 1)->endOfMonth())->pluck('id')->all();
        $this->assertEqualsCanonicalizing($statements, $calc->coordinatorIdsInMonth(\Carbon\Carbon::create(2026, 9, 30)));
        $this->assertEqualsCanonicalizing(
            [$this->coordA->id, $this->coordB->id, $promotedMidMonth->id, $noHistory->id],
            $statements,
        );
    }

    public function test_a_clawback_of_another_coordinators_policy_never_hits_a_coordinator(): void
    {
        $bPolicy = $this->makePolicy($this->coordB, 'home-life', '2026-09-22', 600, 0);
        $c1 = $this->companyPolicies[0];

        $this->generate($this->coordA, 9);
        $this->generate($this->coordB, 9);
        // Setembro: a de B nunca entrou na base de A (nem na do próprio B).
        $this->assertSame(0, CommissionPolicy::where('policy_number', $bPolicy->number)->where('type', 'T')->count());

        foreach ([$bPolicy, $c1] as $p) {
            $this->cancelInOctoberWithOneMonthPaid($p);
        }

        $this->generate($this->coordA, 10);
        $this->generate($this->coordB, 10);

        $this->assertSame(0, $this->networkClawbackCount($this->coordA, $bPolicy));
        $this->assertSame(0, $this->networkClawbackCount($this->coordB, $bPolicy));
        // A de um consultor continua a estornar aos dois.
        $this->assertSame(1, $this->networkClawbackCount($this->coordA, $c1));
        $this->assertSame(1, $this->networkClawbackCount($this->coordB, $c1));
    }

    public function test_a_paid_policy_still_claws_back_after_its_owner_is_promoted_to_coordinator(): void
    {
        // Revisão A (#583): o dono da c1 era consultor em setembro, sem linha de
        // role_history (como 45 utilizadores na réplica), e é promovido a CN a
        // 05/10 pelo StaffController, que abre UMA linha datada do dia.
        $c1 = $this->companyPolicies[0];
        $this->generate($this->coordA, 9); // A recebe a linha T da c1

        $owner = $this->consultants[1];
        $owner->syncRoles(['NationalCoordinator']);
        $this->roleHistory($owner, 'NationalCoordinator', '2026-10-05');
        $this->cancelInOctoberWithOneMonthPaid($c1);

        $this->generate($this->coordA, 10);

        // O que foi pago devolve-se: 11/12 de (1000×5 % + 200×3 %).
        $this->assertSame(1, $this->networkClawbackCount($this->coordA, $c1));
        $row = CommissionPolicy::where('user_id', $this->coordA->id)->where('policy_number', $c1->number)
            ->where('type', 'T')->where('status', 'C')->firstOrFail();
        $this->assertEqualsWithDelta(51.33, (float) $row->total_commission, 0.01);
    }

    private function cancelInOctoberWithOneMonthPaid(Policy $p): void
    {
        PolicyPayment::create([
            'policy_id' => $p->id, 'receipt_number' => 'R-P-' . $p->id, 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => $p->start_date, 'period_to' => '2026-10-02', 'payment_date' => $p->start_date,
        ]);
        $p->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);
    }

    private function networkClawbackCount(User $u, Policy $p): int
    {
        return CommissionPolicy::where('user_id', $u->id)
            ->where('policy_number', $p->number)->where('type', 'T')->where('status', 'C')->count();
    }

    // ------------------------------------------------------------- comando

    public function test_preview_command_prints_base_rates_amount_and_excluded_policies_without_writing(): void
    {
        $before = [Commission::count(), CommissionPolicy::count()];

        $this->artisan('commissions:coordination-preview', ['year' => 2026, 'month' => 9])
            ->expectsOutputToContain('2 coordenador(es)')
            ->expectsOutputToContain("#{$this->coordA->id} {$this->coordA->name}")
            ->expectsOutputToContain('5 apólice(s) · API base 2 800,00 € · API complementar 300,00 €')
            ->expectsOutputToContain('Comissão de coordenação: 132,00 €')
            ->expectsOutputToContain('Apólices próprias excluídas da base: 1')
            ->expectsOutputToContain($this->ownPolicy->number)
            ->expectsOutputToContain("#{$this->coordB->id} {$this->coordB->name}")
            ->expectsOutputToContain('Apólices próprias excluídas da base: 0')
            ->expectsOutputToContain('Apólices de outros coordenadores nacionais excluídas da base: 1')
            ->assertExitCode(0);

        // LF-1475: a base de B é a mesma de A (sem a apólice de A): 5 apólices,
        // 132 € para CADA um. A saída inteira, porque uma linha igual nas duas
        // secções satisfaria uma expectativa repetida acima.
        $this->withoutMockingConsoleOutput();
        \Illuminate\Support\Facades\Artisan::call('commissions:coordination-preview', ['year' => 2026, 'month' => 9]);
        $out = \Illuminate\Support\Facades\Artisan::output();
        [, $sectionB] = explode("#{$this->coordB->id} {$this->coordB->name}", $out, 2);
        $this->assertStringContainsString('5 apólice(s) · API base 2 800,00 € · API complementar 300,00 €', $sectionB);
        $this->assertStringContainsString('Comissão de coordenação: 132,00 €', $sectionB);
        $this->assertSame(2, substr_count($out, 'Comissão de coordenação: 132,00 €'));

        $this->assertSame($before, [Commission::count(), CommissionPolicy::count()]);
    }

    // ------------------------------------------------- estorno à taxa paga

    /** Gera setembro, anula a c1 em outubro com 1 mês pago e devolve a apólice. */
    private function payInSeptemberAndCancelInOctober(): Policy
    {
        $policy = $this->companyPolicies[0]; // c1 VH 1000 + 200
        $this->generate($this->coordA, 9);
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-X-1', 'payment_status' => 'paid',
            'premium_total' => 100.0, 'premium_commercial' => 100.0,
            'period_from' => '2026-09-03', 'period_to' => '2026-10-02', 'payment_date' => '2026-09-03',
        ]);
        $policy->update(['cancel_date' => '2026-10-15', 'cancellation_cycle_month' => 10, 'cancellation_cycle_year' => 2026]);

        return $policy;
    }

    private function octoberNetworkClawbacks(): \Illuminate\Support\Collection
    {
        $october = $this->generate($this->coordA, 10);

        return $october
            ? CommissionPolicy::where('commission_id', $october->id)->where('type', 'T')->where('status', 'C')->get()
            : collect();
    }

    public function test_network_clawback_uses_the_rate_actually_paid_not_the_settings_at_start_date(): void
    {
        $policy = $this->payInSeptemberAndCancelInOctober();

        // A linha de setembro foi paga a 10 %/10 % (ex.: taxa tornada efetiva
        // depois); as Definições à data de início dizem 5 %/3 %.
        $paid = CommissionPolicy::where('user_id', $this->coordA->id)->where('policy_number', $policy->number)
            ->where('type', 'T')->where('status', 'A')->firstOrFail();
        $paid->update(['base_rate' => 0.10, 'complementary_rate' => 0.10, 'total_commission' => 120.00]);

        $rows = $this->octoberNetworkClawbacks();

        // 120 × 11/12 = 110, não 51,33.
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(110.00, (float) $rows->first()->total_commission, 0.01);
        $this->assertEqualsWithDelta(0.10, (float) $rows->first()->base_rate, 0.0001);
    }

    public function test_an_excluded_paid_network_row_is_not_clawed_back(): void
    {
        $policy = $this->payInSeptemberAndCancelInOctober();
        CommissionPolicy::where('user_id', $this->coordA->id)->where('policy_number', $policy->number)
            ->where('type', 'T')->where('status', 'A')->update(['excluded_at' => now(), 'exclusion_reason' => 'teste']);

        $this->assertCount(0, $this->octoberNetworkClawbacks());
    }

    public function test_a_renumbered_policy_is_still_clawed_back(): void
    {
        $policy = $this->payInSeptemberAndCancelInOctober();
        $old = $policy->number;
        $policy->update(['number' => '07/999001']);
        DB::table('policy_number_changes')->insert([
            'policy_id' => $policy->id, 'old_number' => $old, 'new_number' => '07/999001',
            'reason' => 'teste', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $rows = $this->octoberNetworkClawbacks();

        $this->assertCount(1, $rows);
        $this->assertSame('07/999001', $rows->first()->policy_number);
        $this->assertEqualsWithDelta(51.33, (float) $rows->first()->total_commission, 0.01);
    }

    // ------------------------------------------------------------------ RGPD

    public function test_network_rows_carry_no_client_nif_while_producers_keep_theirs(): void
    {
        $this->generate($this->coordA, 9);
        $this->generate($this->consultants[1], 9);
        $companyNifs = collect($this->companyPolicies)->pluck('taxpayer_number')->all();

        $network = CommissionPolicy::where('user_id', $this->coordA->id)->where('type', 'T')->get();
        $this->assertCount(5, $network);
        $this->assertSame([''], $network->pluck('nif')->unique()->values()->all());

        // O consultor continua a ver o NIF do seu cliente; o coordenador o das suas.
        $this->assertSame([$this->companyPolicies[0]->taxpayer_number],
            CommissionPolicy::where('user_id', $this->consultants[1]->id)->where('type', 'P')->pluck('nif')->all());
        $this->assertSame([$this->ownPolicy->taxpayer_number],
            CommissionPolicy::where('user_id', $this->coordA->id)->where('type', 'P')->pluck('nif')->all());

        GeneralSetting::publishCommissionMonth(self::YEAR, self::MONTH);

        // Extrato (página /comissoes): as linhas aparecem, sem NIF de clientes da empresa.
        $page = $this->actingAs($this->coordA)->get('/comissoes');
        $page->assertOk();
        $json = str_replace('\/', '/', json_encode($page->viewData('page')));
        foreach ($companyNifs as $nif) {
            $this->assertStringNotContainsString($nif, $json);
        }
        $this->assertStringContainsString($this->companyPolicies[0]->number, $json);

        // Mida: a lista de linhas também não leva NIFs.
        $mida = app(MidaToolRegistry::class)->execute('list_commission_policies', ['year' => self::YEAR, 'month' => self::MONTH, 'type' => 'T'], $this->coordA);
        $midaJson = str_replace('\/', '/', json_encode($mida, JSON_UNESCAPED_UNICODE));
        foreach ($companyNifs as $nif) {
            $this->assertStringNotContainsString($nif, $midaJson);
        }
        $this->assertStringContainsString($this->companyPolicies[0]->number, $midaJson);
    }

    // ------------------------------------------------- geração por ficheiros

    public function test_file_driven_generation_always_includes_the_national_coordinators(): void
    {
        $director = $this->makeUser('TeamDirector');
        $this->consultants[2]->update(['supervisor_id' => $director->id]);
        $roles = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'OperationsDirector', 'CreditTeamManager'];

        // Só o c2 está nos ficheiros RVS.
        $ids = CommissionGenerator::usersAffectedByFiles([$this->consultants[2]->id], $roles)->pluck('id')->sort()->values()->all();

        $expected = collect([$this->consultants[2]->id, $director->id, $this->coordA->id, $this->coordB->id])->sort()->values()->all();
        $this->assertSame($expected, $ids);
    }

    // ------------------------------------------------------- set-rate

    private function ceo(): User
    {
        return User::role('CEO')->first() ?? $this->makeUser('CEO');
    }

    private function setRateArgs(array $extra = []): array
    {
        return array_merge([
            '--role' => 'NationalCoordinator', '--category' => 'global', '--type' => 'home-life',
            '--key' => 'base_commission', '--value' => '0.10', '--effective' => '2026-09-01',
            '--by' => $this->ceo()->id,
        ], $extra);
    }

    private function vhBaseSetting(): CommissionSetting
    {
        return CommissionSetting::where('category', 'global')->where('role', 'NationalCoordinator')
            ->where('insurance_type_slug', 'home-life')->where('setting_key', 'base_commission')->firstOrFail();
    }

    public function test_set_rate_makes_a_rate_effective_from_a_past_month_with_an_audit_row(): void
    {
        $this->artisan('commissions:set-rate', $this->setRateArgs(['--confirm' => true]))
            ->expectsOutputToContain('Valor atual: 0.05 · novo: 0.10 · efetivo desde 2026-09-01')
            ->expectsOutputToContain('Gravado.')
            ->assertExitCode(0);

        $setting = $this->vhBaseSetting();
        $this->assertSame('0.10', $setting->setting_value);
        $audit = CommissionSettingAudit::where('commission_setting_id', $setting->id)->sole();
        $this->assertSame(['0.05', '0.10', $this->ceo()->id], [$audit->old_value, $audit->new_value, (int) $audit->changed_by]);
        $this->assertSame('2026-09-01 00:00:00', $audit->created_at->toDateTimeString());
        $this->assertStringContainsString('retroativo', $audit->change_reason);

        // Agosto continua a 5 %, setembro passa a 10 %.
        $this->assertSame('0.05', CommissionSetting::getRate('global', 'NationalCoordinator', 'home-life', 'base_commission', \Carbon\Carbon::parse('2026-08-31')));
        $this->assertSame('0.10', CommissionSetting::getRate('global', 'NationalCoordinator', 'home-life', 'base_commission', \Carbon\Carbon::parse('2026-09-30')));

        // E chega ao cálculo de setembro: VH base 2300 × 10 % + 200 × 3 % + SH 11 = 247.
        $summary = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $this->assertEqualsWithDelta(247.0, $summary->getTeam()->commission_receivable, 0.001);

        // A pré-visualização diz que taxa usou e desde quando.
        $this->artisan('commissions:coordination-preview', ['year' => 2026, 'month' => 9])
            ->expectsOutputToContain('10 % (desde 2026-09-01)')
            ->expectsOutputToContain('Comissão de coordenação: 247,00 €')
            ->assertExitCode(0);
    }

    public function test_set_rate_dry_run_writes_nothing_and_no_flag_is_refused(): void
    {
        $this->artisan('commissions:set-rate', $this->setRateArgs(['--dry-run' => true]))
            ->expectsOutputToContain('Depois (previsto)')
            ->expectsOutputToContain('nada foi gravado')
            ->assertExitCode(0);
        $this->artisan('commissions:set-rate', $this->setRateArgs())
            ->expectsOutputToContain('Recusado')
            ->assertExitCode(1);

        $this->assertSame('0.05', $this->vhBaseSetting()->setting_value);
        $this->assertSame(0, CommissionSettingAudit::count());
    }

    public function test_set_rate_validates_like_the_settings_page(): void
    {
        $consultant = $this->consultants[1];
        $cases = [
            ['--value' => '5'],                       // 500 %: não é fração
            ['--key' => 'api_threshold'],             // não é uma taxa
            ['--type' => 'nao-existe'],               // definição inexistente
            ['--effective' => '2099-01-01'],          // futuro
            ['--effective' => '01/09/2026'],          // formato
            ['--by' => $consultant->id],              // sem acesso às Definições
        ];
        foreach ($cases as $extra) {
            $this->artisan('commissions:set-rate', array_merge($this->setRateArgs(['--confirm' => true]), $extra))->assertExitCode(1);
        }
        $this->assertSame('0.05', $this->vhBaseSetting()->setting_value);
        $this->assertSame(0, CommissionSettingAudit::count());
    }

    public function test_set_rate_refuses_when_the_setting_changed_after_the_effective_date(): void
    {
        CommissionSettingAudit::create([
            'commission_setting_id' => $this->vhBaseSetting()->id, 'old_value' => '0.04', 'new_value' => '0.05',
            'changed_by' => $this->ceo()->id, 'change_reason' => 'página', 'created_at' => '2026-09-15 10:00:00',
        ]);

        $this->artisan('commissions:set-rate', $this->setRateArgs(['--confirm' => true]))
            ->expectsOutputToContain('já foi alterada depois de 2026-09-01')
            ->assertExitCode(1);
        $this->assertSame('0.05', $this->vhBaseSetting()->setting_value);
        $this->assertSame(1, CommissionSettingAudit::count());
    }

    // ------------------------------------------- LF-100903 (audit round 4)

    /**
     * N1: the network clawback is for a policy cancelled within its first 12
     * months. Cancelled in its 13th month (12 full months between start and
     * cancel), nothing is returned; in its 12th month, it is.
     */
    public function test_a_network_clawback_stops_at_the_13th_month_of_the_policy(): void
    {
        $policy = $this->payInSeptemberAndCancelInOctober(); // cancel 2026-10-15
        $clawbacks = fn () => (new NationalCoordinatorCommission($this->coordA, 10, 2026))->calculate()
            ->getTeam()->getCancelledPolicies()->count();

        // Calculator level on purpose: in the 13th month the refund would be
        // 0 € and the generator drops 0 € lines, so the statement alone cannot
        // tell the rule from its absence.
        $policy->update(['start_date' => '2025-10-10']); // 12 full months → 13th month
        $this->assertSame(0, $clawbacks(), '13th month: no clawback line');

        $policy->update(['start_date' => '2025-10-20']); // 11 full months → 12th month
        $this->assertSame(1, $clawbacks(), '12th month: clawed back');
    }

    /**
     * N4, N5, N7: every term of the coordinator's gross. Each value is distinct,
     * so dropping any one term moves the total.
     */
    public function test_the_gross_counts_every_refund_and_reversal_term(): void
    {
        $calc = new NationalCoordinatorCommission($this->coordA, 10, 2026);
        $summary = (fn () => $this->commissionsSummary)->call($calc);
        $p = $summary->getPersonal();
        $p->commission_receivable = 100.0;
        $p->commission_refund = 10.0;
        $p->bonus_refund = 5.0;
        $p->commission_reversal = 3.0;
        $p->bonus_reversal = 2.0;
        $t = $summary->getTeam();
        $t->commission_receivable = 50.0;
        $t->commission_refund = 7.0;
        $summary->getPersonalWallet()->commission_receivable = 20.0;

        $out = (fn () => $this->computeTotalCommission())->call($calc);

        // 100 - 10 - 5 + 3 + 2 + 50 - 7 + 20 (carteira própria; review t41)
        $this->assertSame(153.0, (float) $out->gross_commission);
        $this->assertSame(17.0, (float) $out->commission_refund_total);
    }
}
