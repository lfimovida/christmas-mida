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
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LF-100407 — /painel/carteiras dava 500 quando uma apólice ativa não tinha
 * dono: `user_id` nulo (a FK é ON DELETE SET NULL, portanto apagar um
 * colaborador deixa-o assim) ou um id que já não existe (tabelas MyISAM da
 * base de produção não têm FK). A página tem de abrir, com a linha órfã como
 * «N/A» e os totais a bater certo. /painel/contratos e /painel/pagamentos têm
 * o mesmo padrão ($policies->first()->user) e ficam cobertos aqui.
 */
class WalletsOrphanPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const DANGLING_ID = 987650;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
        $this->seed(CommissionStatusSeeder::class);

        $this->ana = $this->makeUser('Consultant', 'Ana Com Dono');
        $this->policy($this->ana->id, 1234.56, 'AP-ANA');

        // Órfã por user_id nulo: o dono foi apagado e a FK pôs NULL.
        $gone = $this->makeUser('Consultant', 'Zé Apagado');
        $this->policy($gone->id, 987654.32, 'AP-NULA');
        DB::table('users')->where('id', $gone->id)->delete();

        // Órfã por id pendurado (o caso MyISAM): sem FK a proteger.
        Schema::disableForeignKeyConstraints();
        $this->policy(self::DANGLING_ID, 4321.09, 'AP-PENDURADA');
        $this->paidWalletCommission(self::DANGLING_ID, 77.7);
        Schema::enableForeignKeyConstraints();
    }

    private function makeUser(string $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'is_interno' => false]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(int $userId, float $api, string $number): void
    {
        $type = InsuranceType::firstWhere('slug', 'vida-teste')
            ?? InsuranceType::forceCreate([
                'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
                'business_sector_id' => BusinessSector::where('slug', 'insurances')->value('id'),
            ]);

        Policy::create([
            'number' => $number, 'start_date' => now()->toDateString(), 'cancel_date' => null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id, 'policy_status_id' => PolicyStatus::firstWhere('slug', 'active')->id,
            'user_id' => $userId,
        ]);
    }

    private function paidWalletCommission(int $userId, float $value): void
    {
        $commission = Commission::create([
            'user_id' => $userId,
            'commission_status_id' => CommissionStatus::where('slug', 'paid')->firstOrFail()->id,
            'year' => now()->year, 'month' => now()->month,
            'gross_commission' => $value, 'net_amount' => $value, 'retention_fund' => 0,
            'commission_refund_total' => 0, 'total_api' => 0, 'total_charged' => 0,
        ]);

        CommissionPolicy::create([
            'commission_id' => $commission->id, 'user_id' => $userId, 'status' => 'A', 'type' => 'WP',
            'policy_number' => 'CP-PENDURADA', 'start_date' => now()->toDateString(), 'nif' => '999999990',
            'insurance_type' => 'Vida Teste', 'payment_splitting' => 'Anual', 'total_api' => 0,
            'total_commission' => $value, 'charged_base_ammount' => 0, 'base_api' => 0, 'base_rate' => 0,
            'base_commission' => $value, 'charged_complementary_ammount' => 0, 'complementary_api' => 0,
            'complementary_rate' => 0, 'complementary_commission' => 0, 'months_paid' => 1,
        ]);
    }

    private function row(array $rows, float $value): ?array
    {
        return collect($rows)->first(fn ($r) => (float) $r['wallet_value'] === $value);
    }

    public function test_as_carteiras_abrem_com_apolices_sem_dono(): void
    {
        // A audiência que lê a empresa inteira, órfãs incluídas.
        foreach (['CEO' => 'Ana Com Dono', 'FinancialDirector' => 'Ana Com Dono'] as $role => $anaName) {
            $r = $this->actingAs($this->makeUser($role, "Viewer {$role}"))
                ->get(route('dashboard.wallets'))->assertOk()->viewData('page')['props']['resultados'];
            $rows = $r['by_user']['wallet_values'];

            // Âncora: a pessoa com dono está lá, com o valor e o nome certos.
            $this->assertSame($anaName, $this->row($rows, 1234.56)['name'] ?? null, $role);

            // As órfãs ficam, como «N/A», sem desbloqueio nem limiar.
            foreach ([987654.32, 4321.09] as $value) {
                $orphan = $this->row($rows, $value);
                $this->assertSame('N/A', $orphan['name'] ?? null, "{$role} {$value}");
                $this->assertFalse($orphan['wallet_supported'], "{$role} {$value}");
                $this->assertFalse($orphan['wallet_unlocked'], "{$role} {$value}");
            }

            // A lista irmã (pagamentos de carteira esperados) segue a mesma regra:
            // a comissão de 77,7 do id pendurado aparece, como «N/A».
            $expected = collect($r['by_user']['expected_payments'])
                ->first(fn ($p) => (float) $p['total_expected'] === 77.7);
            $this->assertSame('N/A', $expected['name'] ?? null, "{$role} pagamentos esperados");

            // Os totais batem: o global é a soma das linhas.
            $this->assertEqualsWithDelta(1234.56 + 987654.32 + 4321.09, $r['global']['wallet_value'], 0.001, $role);
            $this->assertEqualsWithDelta($r['global']['wallet_value'], array_sum(array_column($rows, 'wallet_value')), 0.001, $role);
        }

        // LF-100408 — o Coordenador Nacional vê a rede de produção: as órfãs
        // não têm dono, portanto não são rede. A página abre na mesma e os
        // totais continuam a bater com as linhas.
        $r = $this->actingAs($this->makeUser('NationalCoordinator', 'Viewer Nacional'))
            ->get(route('dashboard.wallets'))->assertOk()->viewData('page')['props']['resultados'];
        $rows = $r['by_user']['wallet_values'];
        $this->assertSame('Ana Com Dono', $this->row($rows, 1234.56)['name'] ?? null);
        $this->assertSame(['Ana Com Dono'], array_column($rows, 'name'));
        $this->assertEqualsWithDelta(1234.56, $r['global']['wallet_value'], 0.001);
    }

    public function test_contratos_e_pagamentos_abrem_com_donos_em_falta(): void
    {
        $ceo = $this->makeUser('CEO', 'Viewer CEO');

        $ranking = $this->actingAs($ceo)->get(route('dashboard.contracts'))
            ->assertOk()->viewData('page')['props']['resultados']['contracts']['ranking'];
        $this->assertContains('Ana Com Dono', array_column($ranking, 'name'));
        $this->assertContains('N/A', array_column($ranking, 'name'));

        $vouchers = $this->actingAs($ceo)->get(route('dashboard.payments'))
            ->assertOk()->viewData('page')['props']['resultados']['payments']['vouchersEntregues'];
        $this->assertSame([['name' => 'N/A', 'value' => 77.7, 'avatar' => null]], $vouchers);
    }
}
