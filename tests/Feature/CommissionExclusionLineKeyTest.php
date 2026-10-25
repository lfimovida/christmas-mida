<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use App\Models\PolicyStatusHistory;
use App\Services\Commissions\ConsultantCommission;
use App\Services\Commissions\CoordinatorCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100428: a exclusão da DF segue a LINHA que excluiu (o caminho que a gerou,
 * `line_key`), não a posição nem o valor. Com a mesma apólice duas vezes no
 * mesmo balde, a ordem pode mudar entre gerações e os valores podem coincidir
 * (07/189367, 72,15/72,15). A soma descontada e a marcação usam a mesma regra.
 */
class CommissionExclusionLineKeyTest extends TestCase
{
    use RefreshDatabase;

    protected Policy $policy;
    protected User $director;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Coordinator', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BaseCommissionCalculator::forgetReceiptCoverage();
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $type = InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH',
        ]);
        $status = PolicyStatus::forceCreate(['name' => 'Ativa']);

        $this->director = User::factory()->create();
        $this->director->assignRole('Coordinator');
        $this->policy = Policy::create([
            'number' => '07/428001',
            'start_date' => '2026-03-01',
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $status->id,
            'user_id' => $this->director->id,
        ]);
    }

    /**
     * Resumo com a apólice no balde Equipa/Ativas, uma linha por [valor, chave].
     *
     * @param  array<int, array{0: float, 1: ?string}>  $rows
     */
    private function summary(array $rows): CommissionSummary
    {
        $s = new CommissionSummary(3, 2026);
        $s->total_api = 1000;
        $sum = array_sum(array_map(fn ($r) => $r[0], $rows));
        $s->gross_commission = $sum;
        $s->net_amount = $sum;
        foreach ($rows as [$amount, $key]) {
            $row = ['policy' => $this->policy, 'total_api' => 100, 'total_commission' => $amount];
            if ($key !== null) {
                $row['line_key'] = $key;
            }
            $s->getTeam()->addActivePolicy($row);
        }
        return $s;
    }

    private function generate(array $rows): Commission
    {
        CommissionToDBConverter::saveToDatabase($this->summary($rows), $this->director->id);

        return Commission::where('user_id', $this->director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
    }

    private function exclude(Commission $commission, callable $pick): void
    {
        $pick(CommissionPolicy::where('commission_id', $commission->id)->orderBy('id')->get())
            ->update(['excluded_at' => now(), 'excluded_by' => $this->director->id, 'exclusion_reason' => 'teste']);
    }

    /** @return array<int, array{0: float, 1: ?string, 2: bool}> */
    private function rows(Commission $commission): array
    {
        return CommissionPolicy::where('commission_id', $commission->id)->orderBy('id')->get()
            ->map(fn ($r) => [(float) $r->total_commission, $r->line_key, $r->excluded_at !== null])->all();
    }

    public function test_the_exclusion_follows_its_line_when_the_order_changes(): void
    {
        // [5, 30], a DF exclui a de 30 €. A seguir a ordem muda: [30, 12].
        $gen1 = $this->generate([[5.00, 'u11:P'], [30.00, 'u12:P']]);
        $this->exclude($gen1, fn ($rows) => $rows->firstWhere('line_key', 'u12:P'));

        $gen2 = $this->generate([[30.00, 'u12:P'], [12.00, 'u11:P']]);

        // Pela posição seria a de 12 € a sair e o agente receberia os 30 € (+18 €).
        $this->assertEqualsWithDelta(12.00, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[30.00, 'u12:P', true], [12.00, 'u11:P', false]], $this->rows($gen2));

        // E é reprodutível.
        $gen2Rows = $this->rows($gen2);
        $gen3 = $this->generate([[30.00, 'u12:P'], [12.00, 'u11:P']]);
        $this->assertEqualsWithDelta(12.00, (float) $gen3->gross_commission, 0.001);
        $this->assertSame($gen2Rows, $this->rows($gen3));
    }

    public function test_equal_amounts_keep_the_exclusion_on_its_line_in_any_order(): void
    {
        // A forma real (07/189367): 72,15/72,15, exclui-se a 2.ª. Na geração
        // seguinte só essa passa a 54,11 € e vem à frente.
        $gen1 = $this->generate([[72.15, 'u11:P'], [72.15, 'u12:P']]);
        $this->exclude($gen1, fn ($rows) => $rows[1]);

        $gen2 = $this->generate([[54.11, 'u12:P'], [72.15, 'u11:P']]);

        $this->assertEqualsWithDelta(72.15, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[54.11, 'u12:P', true], [72.15, 'u11:P', false]], $this->rows($gen2));
    }

    public function test_an_exclusion_whose_line_disappears_does_not_move_to_another(): void
    {
        // [5, 30] com a de 30 € excluída passa a [5]: a DF nunca excluiu a de 5 €.
        $gen1 = $this->generate([[5.00, 'u11:P'], [30.00, 'u12:P']]);
        $this->exclude($gen1, fn ($rows) => $rows->firstWhere('line_key', 'u12:P'));

        $gen2 = $this->generate([[5.00, 'u11:P']]);

        $this->assertEqualsWithDelta(5.00, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[5.00, 'u11:P', false]], $this->rows($gen2));
    }

    public function test_a_lone_excluded_line_survives_a_change_of_route(): void
    {
        // Sem duplicadas não há ambiguidade: se o consultor mudou de equipa e a
        // linha chega por outro caminho, a exclusão continua na apólice.
        $gen1 = $this->generate([[30.00, 'u12:P']]);
        $this->exclude($gen1, fn ($rows) => $rows[0]);

        $gen2 = $this->generate([[30.00, 'u15:T/u12:P']]);

        $this->assertEqualsWithDelta(0.00, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[30.00, 'u15:T/u12:P', true]], $this->rows($gen2));
    }

    public function test_rows_saved_before_line_keys_keep_the_position_rule_once_then_follow_the_key(): void
    {
        // Linhas antigas (sem line_key): a 1.ª regeneração faz o mesmo que antes
        // (a posição); a partir daí a linha tem chave e segue-a.
        $gen1 = $this->generate([[5.00, null], [30.00, null]]);
        $this->exclude($gen1, fn ($rows) => $rows[1]);

        $gen2 = $this->generate([[5.00, 'u11:P'], [30.00, 'u12:P']]);
        $this->assertEqualsWithDelta(5.00, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[5.00, 'u11:P', false], [30.00, 'u12:P', true]], $this->rows($gen2));

        $gen3 = $this->generate([[30.00, 'u12:P'], [12.00, 'u11:P']]);
        $this->assertEqualsWithDelta(12.00, (float) $gen3->gross_commission, 0.001);
        $this->assertSame([[30.00, 'u12:P', true], [12.00, 'u11:P', false]], $this->rows($gen3));
    }

    public function test_team_rows_carry_the_route_they_came_from(): void
    {
        $calculator = new CoordinatorCommission($this->director, 3, 2026);
        $compute = new ReflectionMethod($calculator, 'computeInsuranceAmount');
        $compute->setAccessible(true);

        // O resumo do subordinado #12 traz a apólice no pessoal e (pela equipa
        // dele, vinda do #30) outra vez: duas linhas, dois caminhos.
        $sub = new CommissionSummary(3, 2026);
        $sub->getPersonal()->addActivePolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => 5]);
        $sub->getTeam()->addActivePolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => 5, 'line_key' => 'u30:P']);
        $compute->invoke($calculator, $sub, false, 12);

        $summary = (new \ReflectionProperty($calculator, 'commissionsSummary'))->getValue($calculator);
        $keys = $summary->getTeam()->getActivePolicies()->pluck('line_key')->all();
        $this->assertSame(['u12:P', 'u12:T/u30:P'], $keys);
    }

    /** Consultor com a carteira desbloqueada e a apólice no balde Carteira Pessoal. */
    private function walletGenerate(User $agent, array $rows): Commission
    {
        $s = new CommissionSummary(3, 2026);
        $s->total_api = 1000;
        $sum = array_sum(array_map(fn ($r) => $r[0], $rows));
        $s->gross_commission = $sum;
        $s->net_amount = $sum;
        foreach ($rows as [$amount, $key]) {
            $s->getPersonalWallet()->addActivePolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => $amount, 'line_key' => $key]);
        }
        $s->getPersonalWallet()->commission_receivable = $sum;
        CommissionToDBConverter::saveToDatabase($s, $agent->id);

        return Commission::where('user_id', $agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
    }

    public function test_a_wallet_catch_up_exclusion_stays_on_the_catch_up_row_and_is_dropped_when_it_vanishes(): void
    {
        $agent = User::factory()->create(['wallet_unlocked' => true]);
        $agent->assignRole('Consultant');

        // Apólice reativada: a renovação normal (10 €) e a recuperação (25 €).
        // A DF exclui a recuperação.
        $gen1 = $this->walletGenerate($agent, [[10.00, 'renewal'], [25.00, 'catchup']]);
        CommissionPolicy::where('commission_id', $gen1->id)->where('line_key', 'catchup')->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $this->director->id, 'exclusion_reason' => 'teste']);

        // Regenerar com a recuperação à frente: a exclusão fica nela.
        $gen2 = $this->walletGenerate($agent, [[25.00, 'catchup'], [10.00, 'renewal']]);
        $this->assertEqualsWithDelta(10.00, (float) $gen2->gross_commission, 0.001);
        $this->assertSame([[25.00, 'catchup', true], [10.00, 'renewal', false]], $this->rows($gen2));

        // A recuperação desaparece: a exclusão não passa para a renovação, que a
        // DF nunca excluiu (pela posição, o agente perdia os 10 €).
        $gen3 = $this->walletGenerate($agent, [[10.00, 'renewal']]);
        $this->assertEqualsWithDelta(10.00, (float) $gen3->gross_commission, 0.001);
        $this->assertSame([[10.00, 'renewal', false]], $this->rows($gen3));
    }

    public function test_the_consultant_wallet_keys_the_renewal_and_the_catch_up_row(): void
    {
        $agent = User::factory()->create(['wallet_unlocked' => true]);
        $agent->assignRole('Consultant');
        $this->policy->update(['user_id' => $agent->id, 'start_date' => '2024-03-01', 'is_reactivated' => true]);
        PolicyStatusHistory::create(['policy_id' => $this->policy->id, 'status' => 'cancelled', 'effective_date' => '2025-02-10']);
        PolicyStatusHistory::create(['policy_id' => $this->policy->id, 'status' => 'reactivated', 'effective_date' => '2025-04-05']);

        // Um tipo com taxa de carteira na config (home-life), senão a recuperação vale 0 € e não sai.
        $this->policy->insuranceType->forceFill(['slug' => 'home-life'])->save();
        $this->policy->refresh();

        $calculator = new ConsultantCommission($agent, 3, 2026);
        $calculator->calculateTotalToReceiveFromWallet();
        $summary = (new \ReflectionProperty($calculator, 'commissionsSummary'))->getValue($calculator);

        $this->assertSame(['renewal', 'catchup'], $summary->getPersonalWallet()->getActivePolicies()->pluck('line_key')->all());
    }
}
