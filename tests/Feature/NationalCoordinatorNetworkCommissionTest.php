<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionGenerator;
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
 *   coordA (também produz) VH 400 → fora da sua base, dentro da do coordB (+20 → 152 €).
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

        foreach (['Consultant', 'TeamDirector', 'NationalCoordinator', 'OperationsDirector'] as $role) {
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
            'taxpayer_number' => '123456789',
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

        $this->assertSame($this->ids([...$this->companyPolicies, $this->ownPolicy]), $this->networkIds($summary));
        $this->assertEqualsWithDelta(152.0, $summary->getTeam()->commission_receivable, 0.001);
    }

    public function test_both_coordinators_read_the_same_company_production_minus_their_own(): void
    {
        $a = (new NationalCoordinatorCommission($this->coordA, self::MONTH, self::YEAR))->calculate();
        $b = (new NationalCoordinatorCommission($this->coordB, self::MONTH, self::YEAR))->calculate();

        // Sem as próprias, a base é a mesma para os dois.
        $this->assertSame(
            $this->networkIds($a),
            array_values(array_diff($this->networkIds($b), [$this->ownPolicy->id])),
        );
        // E sem produção própria de nenhum deles, é exatamente a mesma.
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
            ->expectsOutputToContain('6 apólice(s) · API base 3 200,00 €')
            ->expectsOutputToContain('Comissão de coordenação: 152,00 €')
            ->assertExitCode(0);

        $this->assertSame($before, [Commission::count(), CommissionPolicy::count()]);
    }
}
