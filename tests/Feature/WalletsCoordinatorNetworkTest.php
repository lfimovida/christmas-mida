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
 * LF-100408 (decisão do André, 29/09) — em /painel/carteiras a coordenação vê
 * NOMES REAIS, mas só da sua rede. Substitui o primeiro nome e os ids opacos
 * do LF-100196/LF-100403.
 *
 * Rede: o Coordenador Nacional lê a rede de produção da empresa inteira —
 * consultores, DE e DDJ, os papéis dos seus separadores C's/DE's/DDJ's — e não
 * o CEO, outro coordenador ou a direção; o
 * Coordenador e os Coordenadores Norte/Sul leem só a própria subárvore por
 * supervisor_id. Quem está fora da rede não aparece em nenhuma das três
 * listas, nem nos totais, nem pelo ?user_id=.
 *
 * A produção (/painel/producao) continua anonimizada: não faz parte desta
 * decisão.
 */
class WalletsCoordinatorNetworkTest extends TestCase
{
    use RefreshDatabase;

    private const COORDINATION = ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    /** Os papéis de coordenação que só veem a própria subárvore. */
    private const SUBTREE_COORDINATION = ['Coordinator', 'NorthCoordinator', 'SouthCoordinator'];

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
        // Bruno: carteira de 6 dígitos, e também pagamentos esperados e uma
        // cancelada este ano — para cada lista e cada total ter com que falhar
        // se deixar de respeitar a rede.
        $this->policy($this->bruno, 987654.32, 'AP-BRUNO-ATIVA');
        $this->policy($this->bruno, 333.33, 'AP-BRUNO-CANCELADA', cancelled: true);
        $this->walletPayment($this->bruno, 70.07);
        // «Em dia» (paid_value) conta só as apólices com os pagamentos todos feitos.
        Policy::whereIn('number', ['AP-ANA-ATIVA', 'AP-BRUNO-ATIVA'])->update(['current_payment_status' => 'all_paid']);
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

    private function rowFor(array $rows, string $field, float $value): ?array
    {
        return collect($rows)->first(fn ($row) => (float) $row[$field] === $value);
    }

    /** A linha de uma pessoa, achada pelo id real (o ecrã junta as três listas por ele). */
    private function rowById(array $rows, int $id): ?array
    {
        return collect($rows)->firstWhere('id', $id);
    }

    public function test_o_coordenador_nacional_ve_a_rede_inteira_com_nomes(): void
    {
        $viewer = $this->makeUser('NationalCoordinator', 'Viewer Nacional');
        // A carteira do próprio coordenador (em dev o CN tem apólices suas).
        $this->policy($viewer, 55.55, 'AP-VIEWER-NACIONAL');

        // Fora da rede de produção, mesmo com carteira: o CEO, o outro
        // Coordenador Nacional e a Coordenadora Administrativa.
        $outside = [];
        foreach (['CEO' => 111.11, 'NationalCoordinator' => 222.22, 'AdministrativeCoordinator' => 444.44] as $role => $api) {
            $outside[] = $person = $this->makeUser($role, "Fora {$role}");
            $this->policy($person, $api, "AP-FORA-{$role}");
        }

        $r = $this->wallets($viewer, ['user_id' => $this->ana->id]);
        $byUser = $r['by_user'];

        // As duas pessoas da rede, com o nome completo e o id real, sem ninguém debaixo do viewer.
        $anaRow = $this->rowById($byUser['wallet_values'], $this->ana->id);
        $brunoRow = $this->rowById($byUser['wallet_values'], $this->bruno->id);
        $this->assertSame('Ana Carteira Silvestre', $anaRow['name'] ?? null);
        $this->assertEquals(1234.56, $anaRow['wallet_value']);
        $this->assertSame('Bruno Valor Quaresma', $brunoRow['name'] ?? null);
        $this->assertEquals(987654.32, $brunoRow['wallet_value']);
        $this->assertEquals(55.55, $this->rowById($byUser['wallet_values'], $viewer->id)['wallet_value'] ?? null, 'a própria carteira');

        // A mesma linha que a audiência nomeada recebe.
        $this->assertSame($this->ana->email, $anaRow['email']);
        $this->assertSame('2021-03-17', $anaRow['register_date']);
        $this->assertSame(13579, $anaRow['required_api']);
        $this->assertSame($this->ana->id, $this->rowFor($byUser['expected_payments'], 'total_expected', 50.25)['id'] ?? null);
        $this->assertSame('AP-ANA-CANCELADA', $byUser['cancelled_wallet'][$this->ana->id]['policies'][0]['number'] ?? null);
        $this->assertStringNotContainsString('anon-', json_encode($byUser));

        // O ?user_id= volta a escolher a pessoa.
        $this->assertSame($this->ana->id, $r['selected_user_id']);
        $this->assertSame($this->ana->id, $r['selected_user']['id'] ?? null);

        // O Bruno também está em todas as listas (âncora das asserções da subárvore).
        $this->assertSame($this->bruno->id, $this->rowFor($byUser['expected_payments'], 'total_expected', 70.07)['id'] ?? null);
        $this->assertSame(1, $byUser['cancelled_wallet'][$this->bruno->id]['count'] ?? null);

        // Quem não é rede não aparece, nem pelo ?user_id=.
        foreach ($outside as $person) {
            $this->assertNull($this->rowById($byUser['wallet_values'], $person->id), $person->name);
            $this->assertStringNotContainsString($person->name, json_encode($r));
            $this->assertNull($this->wallets($viewer, ['user_id' => $person->id])['selected_user_id'], $person->name);
        }

        // Totais da rede: Ana + Bruno + o próprio, sem o CEO, o colega nem a administrativa.
        $this->assertEqualsWithDelta(1234.56 + 987654.32 + 55.55, $r['global']['wallet_value'], 0.001);
        $this->assertEqualsWithDelta(1234.56 + 987654.32 + 55.55, $r['global']['portfolio_value'], 0.001);
        $this->assertEqualsWithDelta(1234.56 + 987654.32 + 55.55, $r['global']['paid_value'], 0.001);
        $this->assertEqualsWithDelta(50.25 + 70.07, $r['global']['total_expected_payments'], 0.001);
        $this->assertEqualsWithDelta(50.25 + 70.07, array_sum($r['chart']['data']), 0.001);
    }

    public function test_os_outros_coordenadores_veem_so_a_propria_subarvore(): void
    {
        foreach (self::SUBTREE_COORDINATION as $role) {
            // A Ana fica dois níveis abaixo do viewer (viewer → DE → Ana); o Bruno fora.
            // O viewer tem um superior com outro subordinado (o Bruno): a rede
            // é a subárvore do viewer, não a do superior.
            $boss = $this->makeUser('NationalCoordinator', "Superior de {$role}");
            $viewer = $this->makeUser($role, "Viewer {$role}");
            $viewer->forceFill(['supervisor_id' => $boss->id])->save();
            $this->bruno->forceFill(['supervisor_id' => $boss->id])->save();
            $director = $this->makeUser('TeamDirector', "Diretor de {$role}");
            $director->forceFill(['supervisor_id' => $viewer->id])->save();
            $this->ana->forceFill(['supervisor_id' => $director->id])->save();

            $r = $this->wallets($viewer, ['user_id' => $this->ana->id]);
            $byUser = $r['by_user'];

            // Âncora: a Ana, com nome completo e id real.
            $anaRow = $this->rowById($byUser['wallet_values'], $this->ana->id);
            $this->assertSame('Ana Carteira Silvestre', $anaRow['name'] ?? null, $role);
            $this->assertEquals(1234.56, $anaRow['wallet_value'], $role);
            $this->assertSame($this->ana->id, $r['selected_user_id'], $role);
            $this->assertSame(1, $byUser['cancelled_wallet'][$this->ana->id]['count'] ?? null, $role);
            $this->assertSame($this->ana->id, $this->rowFor($byUser['expected_payments'], 'total_expected', 50.25)['id'] ?? null, $role);

            // O Bruno está fora da rede: em nenhuma lista, nem nos totais.
            $this->assertSame([$this->ana->id], array_column($byUser['wallet_values'], 'id'), $role);
            $this->assertSame([$this->ana->id], array_column($byUser['expected_payments'], 'id'), $role);
            $this->assertSame([$this->ana->id], array_keys($byUser['cancelled_wallet']), $role);
            $this->assertStringNotContainsString('Bruno', json_encode($r), $role);
            $this->assertEqualsWithDelta(1234.56, $r['global']['wallet_value'], 0.001, $role);
            $this->assertEqualsWithDelta(1234.56, $r['global']['portfolio_value'], 0.001, $role);
            $this->assertEqualsWithDelta(1234.56, $r['global']['paid_value'], 0.001, $role);
            $this->assertEqualsWithDelta(50.25, $r['global']['total_expected_payments'], 0.001, $role);
            $this->assertEqualsWithDelta(50.25, array_sum($r['chart']['data']), 0.001, $role);

            // Nem pelo URL: o id do Bruno não escolhe ninguém.
            $out = $this->wallets($viewer, ['user_id' => $this->bruno->id]);
            $this->assertNull($out['selected_user_id'], $role);
            $this->assertNull($out['selected_user'], $role);
        }
    }

    public function test_a_producao_continua_anonimizada_para_a_coordenacao(): void
    {
        foreach (self::COORDINATION as $role) {
            $viewer = $this->makeUser($role, "Viewer URL {$role}");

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

            // A produção continua a filtrar pela pessoa para quem a vê com nome.
            $p = $this->actingAs($viewer)->get(route('dashboard.production', ['user_id' => $this->ana->id]))
                ->assertOk()->viewData('page')['props']['resultados'];
            $this->assertEquals(1234.56, array_sum($p['production']['insurance']['yearly']), $role);
        }
    }
}
