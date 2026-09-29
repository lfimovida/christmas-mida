<?php

namespace Tests\Feature;

use App\Http\Middleware\DashboardAccess;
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
use Tests\TestCase;

/**
 * LF-100403 — o /painel/carteiras anonimiza os nomes para a coordenação, mas
 * cada linha levava o users.id real (wallet_values, expected_payments e as
 * chaves de cancelled_wallet). O Coordenador Nacional vê id e nome no /equipa:
 * cruzando pelo id, sabia o valor de carteira de cada pessoa.
 *
 * Aqui: nenhuma linha anonimizada leva um id real (nem outro dado cruzável),
 * o ecrã continua a conseguir juntar as três listas, e a audiência nomeada
 * (CEO, SuperAdmin, Direção Financeira) continua com os ids reais.
 */
class WalletsAnonymisedIdsTest extends TestCase
{
    use RefreshDatabase;

    private const COORDINATION = ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    private User $ana;

    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
        $this->seed(CommissionStatusSeeder::class);

        // Ids afastados dos que o viewer recebe, e apelidos que o primeiro nome não traz.
        $this->ana = $this->makeUser('Consultant', 'Ana Carteira Silvestre', ['register_date' => '2021-03-17']);
        // Limiar individual: o /equipa mostra-o, portanto também identifica.
        $this->ana->forceFill(['unlock_start_date' => '2022-08-09', 'wallet_personal_unlock_threshold' => 13579])->save();
        $this->bruno = $this->makeUser('Consultant', 'Bruno Valor Quaresma', ['register_date' => '2019-11-05']);

        // Ana: carteira de 4 dígitos, pagamentos esperados, uma apólice cancelada este ano.
        $this->policy($this->ana, 1234.56, 'AP-ANA-ATIVA');
        $this->policy($this->ana, 777.77, 'AP-ANA-CANCELADA', cancelled: true);
        $this->walletPayment($this->ana, 50.25);
        // Bruno: carteira de 6 dígitos, sem pagamentos esperados.
        $this->policy($this->bruno, 987654.32, 'AP-BRUNO-ATIVA');
    }

    private function makeUser(string $role, string $name, array $attributes = []): User
    {
        $user = User::factory()->create(['name' => $name, 'is_interno' => false] + $attributes);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, float $api, string $number, bool $cancelled = false): void
    {
        $type = InsuranceType::firstWhere('slug', 'vida-teste')
            ?? InsuranceType::forceCreate([
                'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
                'business_sector_id' => BusinessSector::where('slug', 'insurances')->value('id'),
            ]);

        Policy::create([
            'number' => $number, 'start_date' => now()->toDateString(),
            'cancel_date' => $cancelled ? now()->toDateString() : null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => PolicyStatus::firstWhere('slug', $cancelled ? 'cancelled' : 'active')->id,
            'user_id' => $owner->id,
        ]);
    }

    private function walletPayment(User $owner, float $value): void
    {
        $commission = Commission::create([
            'user_id' => $owner->id,
            'commission_status_id' => CommissionStatus::where('slug', 'pending-payment')->firstOrFail()->id,
            'year' => now()->year, 'month' => now()->month,
            'gross_commission' => $value, 'net_amount' => $value, 'retention_fund' => 0,
            'commission_refund_total' => 0, 'total_api' => 0, 'total_charged' => 0,
        ]);

        CommissionPolicy::create([
            'commission_id' => $commission->id, 'user_id' => $owner->id, 'status' => 'A', 'type' => 'WP',
            'policy_number' => 'CP-ANA', 'start_date' => now()->toDateString(), 'nif' => '999999990',
            'insurance_type' => 'Vida Teste', 'payment_splitting' => 'Anual', 'total_api' => 0,
            'total_commission' => $value, 'charged_base_ammount' => 0, 'base_api' => 0, 'base_rate' => 0,
            'base_commission' => $value, 'charged_complementary_ammount' => 0, 'complementary_api' => 0,
            'complementary_rate' => 0, 'complementary_commission' => 0, 'months_paid' => 1,
        ]);
    }

    private function wallets(User $viewer, array $query = []): array
    {
        return $this->actingAs($viewer)->get(route('dashboard.wallets', $query))
            ->assertOk()->viewData('page')['props']['resultados'];
    }

    /** @return list<string> os ids reais de toda a gente na base, como texto */
    private function realIds(): array
    {
        return User::pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    private function rowFor(array $rows, string $field, float $value): ?array
    {
        return collect($rows)->first(fn ($row) => (float) $row[$field] === $value);
    }

    public function test_a_coordenacao_nao_recebe_nenhum_id_real_nas_linhas_anonimizadas(): void
    {
        foreach (self::COORDINATION as $role) {
            $r = $this->wallets($this->makeUser($role, "Viewer {$role}"));
            $byUser = $r['by_user'];

            // Âncora: as linhas existem, com os valores e o primeiro nome.
            $anaRow = $this->rowFor($byUser['wallet_values'], 'wallet_value', 1234.56);
            $brunoRow = $this->rowFor($byUser['wallet_values'], 'wallet_value', 987654.32);
            $this->assertSame('Ana', $anaRow['name'] ?? null, $role);
            $this->assertSame('Bruno', $brunoRow['name'] ?? null, $role);
            $anaPayment = $this->rowFor($byUser['expected_payments'], 'total_expected', 50.25);
            $this->assertNotEmpty($anaPayment, $role);
            $this->assertCount(1, $byUser['cancelled_wallet'], $role);
            $this->assertTrue($r['is_anonymized'], $role);

            // Nenhum id (nem chave) é um users.id real.
            $ids = array_merge(
                array_column($byUser['wallet_values'], 'id'),
                array_column($byUser['expected_payments'], 'id'),
                array_keys($byUser['cancelled_wallet']),
            );
            $real = $this->realIds();
            foreach ($ids as $id) {
                $this->assertNotContains((string) $id, $real, "{$role}: id real {$id} numa linha anonimizada.");
                // Nem embutido nem derivado: só o formato opaco.
                $this->assertMatchesRegularExpression('/^anon-[0-9a-f]{16}$/', (string) $id, $role);
            }

            // O ecrã junta as três listas pelo id: continua a dar.
            $this->assertSame($anaRow['id'], $anaPayment['id'], $role);
            $this->assertSame(1, $byUser['cancelled_wallet'][$anaRow['id']]['count'] ?? null, $role);
            $this->assertEquals(777.77, $byUser['cancelled_wallet'][$anaRow['id']]['total_wallet_value'], $role);
            $this->assertNotSame($anaRow['id'], $brunoRow['id'], $role);

            // Nada mais cruzável: email, datas da pessoa, apelido, números de apólice.
            $this->assertNull($anaRow['email'], $role);
            $this->assertNull($anaRow['register_date'], $role);
            $this->assertNull($anaRow['unlock_start_date'], $role);
            $this->assertNull($anaRow['required_api'], $role);
            $this->assertNull($anaRow['api_percentage'], $role);
            $this->assertSame([], $byUser['cancelled_wallet'][$anaRow['id']]['policies'], $role);
            $json = json_encode($byUser);
            foreach ([$this->ana->email, $this->bruno->email, 'Silvestre', 'Quaresma', 'AP-ANA', '2021-03-17', '2022-08-09', '13579'] as $needle) {
                $this->assertStringNotContainsString($needle, $json, "{$role}: «{$needle}» no payload anonimizado.");
            }

            // Por pedido: o mesmo viewer, outro pedido, outro id (um id estável
            // por pessoa seria cruzável entre pedidos).
            $again = $this->rowFor($this->wallets(User::where('name', "Viewer {$role}")->firstOrFail())['by_user']['wallet_values'], 'wallet_value', 1234.56);
            $this->assertSame('Ana', $again['name'] ?? null, $role);
            $this->assertNotSame($anaRow['id'], $again['id'], $role);
        }
    }

    public function test_um_id_real_no_url_nao_seleciona_ninguem_para_a_coordenacao(): void
    {
        foreach (self::COORDINATION as $role) {
            $viewer = $this->makeUser($role, "Viewer URL {$role}");

            $r = $this->wallets($viewer, ['user_id' => $this->ana->id]);
            $this->assertNotEmpty($this->rowFor($r['by_user']['wallet_values'], 'wallet_value', 1234.56), $role);
            $this->assertNull($r['selected_user_id'], $role);
            $this->assertNull($r['selected_user'], $role);

            // /painel/producao?user_id=<id real> dava a produção daquela pessoa.
            $p = $this->actingAs($viewer)->get(route('dashboard.production', ['user_id' => $this->ana->id]))
                ->assertOk()->viewData('page')['props']['resultados'];
            $this->assertNull($p['selected_user'], $role);
            $this->assertNull($p['selected_user_id'], $role);
            // Âncora: a produção é a da empresa (Ana + Bruno), não a da Ana.
            $this->assertEquals(1234.56 + 987654.32, array_sum($p['production']['insurance']['yearly']), $role);
        }
    }

    public function test_a_audiencia_nomeada_continua_com_os_ids_reais(): void
    {
        foreach (DashboardAccess::NAMED_WALLET_ROLES as $role) {
            $viewer = $this->makeUser($role, "Viewer {$role}");
            $r = $this->wallets($viewer, ['user_id' => $this->ana->id]);
            $byUser = $r['by_user'];

            $anaRow = collect($byUser['wallet_values'])->firstWhere('id', $this->ana->id);
            $this->assertSame('Ana Carteira Silvestre', $anaRow['name'] ?? null, $role);
            $this->assertEquals(1234.56, $anaRow['wallet_value'], $role);
            $this->assertSame('2021-03-17', $anaRow['register_date'], $role);
            $this->assertSame(13579, $anaRow['required_api'], $role);
            $this->assertSame($this->ana->id, collect($byUser['expected_payments'])->firstWhere('total_expected', 50.25)['id'] ?? null, $role);
            $this->assertSame('AP-ANA-CANCELADA', $byUser['cancelled_wallet'][$this->ana->id]['policies'][0]['number'] ?? null, $role);
            $this->assertSame($this->ana->id, $r['selected_user_id'], $role);
            $this->assertSame($this->ana->id, $r['selected_user']['id'] ?? null, $role);
            $this->assertFalse($r['is_anonymized'], $role);

            // A produção continua a filtrar pela pessoa para quem a vê com nome.
            $p = $this->actingAs($viewer)->get(route('dashboard.production', ['user_id' => $this->ana->id]))
                ->assertOk()->viewData('page')['props']['resultados'];
            $this->assertEquals(1234.56, array_sum($p['production']['insurance']['yearly']), $role);
        }
    }
}
