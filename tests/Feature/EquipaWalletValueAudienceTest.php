<?php

namespace Tests\Feature;

use App\Http\Middleware\DashboardAccess;
use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LF-100196 — /equipa enviava o `wallet_value` de cada pessoa a todos os papéis
 * do StaffManagementAccess (o ecrã só o mostrava à Direção Financeira).
 *
 * Decisão do André (29/09):
 *  - CEO, SuperAdmin e Direção Financeira: valores com nome de toda a gente —
 *    a mesma audiência nomeada do painel de carteiras
 *    (DashboardAccess::NAMED_WALLET_ROLES, uma constante só);
 *  - DE e DDJ: valores só da própria estrutura;
 *  - Diretor de Operações, Coordenação Nacional, Coordenação Administrativa e
 *    Gestora de Crédito: nenhum valor.
 * As asserções são sobre as props (o JSON), não sobre o ecrã.
 */
class EquipaWalletValueAudienceTest extends TestCase
{
    use RefreshDatabase;

    /** Todas as coleções de membros que Staff/Display recebe. */
    private const MEMBER_PROPS = [
        'internal_members', 'consultants', 'team_directors', 'junior_district_directors',
        'coordinators', 'north_coordinators', 'south_coordinators', 'ceos', 'operations_directors',
        'national_coordinators', 'financial_directors', 'administrative_coordinators',
        'marketing_directors', 'academy_directors', 'credit_managers', 'credit_team_managers',
        'inactive_members', 'trainees', 'trainers',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
    }

    private function makeUser(string $role, string $name, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['name' => $name, 'is_interno' => false, 'supervisor_id' => $supervisor?->id]);
        $user->assignRole($role);

        return $user;
    }

    /** Uma apólice ativa com o API dado: o valor de carteira esperado. */
    private function giveWallet(User $owner, float $api): void
    {
        $type = InsuranceType::firstWhere('slug', 'vida-teste')
            ?? InsuranceType::forceCreate([
                'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
                'business_sector_id' => BusinessSector::where('slug', 'insurances')->value('id'),
            ]);

        Policy::create([
            'number' => 'AP-'.$owner->id, 'start_date' => now()->toDateString(), 'cancel_date' => null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id, 'policy_status_id' => PolicyStatus::firstWhere('slug', 'active')->id,
            'user_id' => $owner->id,
        ]);
    }

    /** id → membro (array), de todas as coleções da página. */
    private function members(TestResponse $response): array
    {
        $props = $response->viewData('page')['props'];

        return collect(self::MEMBER_PROPS)
            ->flatMap(fn ($key) => collect($props[$key] ?? [])->map(fn ($m) => (array) $m))
            ->keyBy('id')
            ->all();
    }

    private function valued(array $members): array
    {
        return array_values(array_keys(array_filter($members, fn ($m) => array_key_exists('wallet_value', $m))));
    }

    public function test_ceo_e_direcao_financeira_recebem_o_valor_de_toda_a_gente(): void
    {
        $de = $this->makeUser('TeamDirector', 'Diretora Norte');
        $member = $this->makeUser('Consultant', 'Consultor Carteira', $de);
        $this->giveWallet($member, 1234.56);
        $other = $this->makeUser('Consultant', 'Consultora Solta');
        $this->giveWallet($other, 987654.32);

        foreach (['CEO', 'FinancialDirector'] as $role) {
            $members = $this->members($this->actingAs($this->makeUser($role, "Viewer {$role}"))->get(route('staff'))->assertOk());

            $this->assertSame('Consultor Carteira', $members[$member->id]['name'] ?? null, $role);
            $this->assertEquals(1234.56, $members[$member->id]['wallet_value'], $role);
            $this->assertEquals(987654.32, $members[$other->id]['wallet_value'], $role);
        }
    }

    /** O caso «só a própria estrutura», com uma equipa vizinha como controlo. */
    public function test_de_e_ddj_recebem_o_valor_so_da_propria_estrutura(): void
    {
        $ddj = $this->makeUser('JuniorDistrictDirector', 'DDJ Sul');
        $de = $this->makeUser('TeamDirector', 'DE Sul', $ddj);
        $own = $this->makeUser('Consultant', 'Consultora Da Equipa', $de);
        $this->giveWallet($own, 1234.56);
        $this->giveWallet($de, 4321.98);

        // Equipa vizinha: outro DDJ, outro DE, outra consultora — com carteira.
        $ddj2 = $this->makeUser('JuniorDistrictDirector', 'DDJ Norte');
        $de2 = $this->makeUser('TeamDirector', 'DE Norte', $ddj2);
        $neighbour = $this->makeUser('Consultant', 'Consultora Vizinha', $de2);
        $this->giveWallet($neighbour, 555555.55);

        // DE: a consultora da equipa com valor; a vizinha nem aparece, nem com valor.
        $members = $this->members($this->actingAs($de)->get(route('staff'))->assertOk());
        $this->assertEquals(1234.56, $members[$own->id]['wallet_value'] ?? null);
        $this->assertSame([$own->id], $this->valued($members));
        $this->assertArrayNotHasKey($neighbour->id, $members);

        // DDJ: a estrutura toda abaixo (o DE e a consultora dele), nada da vizinha.
        $members = $this->members($this->actingAs($ddj)->get(route('staff'))->assertOk());
        $this->assertEquals(1234.56, $members[$own->id]['wallet_value'] ?? null);
        $this->assertEquals(4321.98, $members[$de->id]['wallet_value'] ?? null);
        $this->assertEqualsCanonicalizing([$own->id, $de->id], $this->valued($members));

        // A regra fica no mesmo sítio, não na lista: a vizinha fora da estrutura.
        $this->assertNotContains($neighbour->id, DashboardAccess::walletValuesFor($ddj));
        $this->assertContains($neighbour->id, DashboardAccess::walletValuesFor($ddj2));
    }

    public function test_os_outros_papeis_de_equipa_nao_recebem_valores(): void
    {
        foreach (['OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator', 'CreditTeamManager'] as $role) {
            $viewer = $this->makeUser($role, "Viewer {$role}");
            // Um subordinado com carteira: a Gestora de Crédito também tem alguém na lista.
            $member = $this->makeUser('Consultant', "Membro de {$role}", $viewer);
            $this->giveWallet($member, 1234.56);

            $members = $this->members($this->actingAs($viewer)->get(route('staff'))->assertOk());

            // Âncora: o membro está lá, com nome.
            $this->assertSame("Membro de {$role}", $members[$member->id]['name'] ?? null, $role);
            $this->assertSame([], $this->valued($members), "{$role} recebeu wallet_value em /equipa.");
        }
    }

    /**
     * Uma constante só: a audiência nomeada é também a que vê o painel de
     * carteiras inteiro. LF-100408: a coordenação também vê nomes, mas só da
     * sua rede — o Coordenador Nacional a rede de produção (consultores, DE,
     * DDJ), os outros a subárvore.
     */
    public function test_a_audiencia_nomeada_e_a_do_painel_de_carteiras(): void
    {
        $this->assertSame(['CEO', 'SuperAdmin', 'FinancialDirector'], DashboardAccess::NAMED_WALLET_ROLES);
        $this->assertEmpty(array_diff(DashboardAccess::NAMED_WALLET_ROLES, DashboardAccess::ROUTE_ROLES['dashboard.wallets']));
        $this->assertTrue(DashboardAccess::walletValuesFor($this->makeUser('SuperAdmin', 'SA')));

        $member = $this->makeUser('Consultant', 'Consultora Com Apelido');
        $this->giveWallet($member, 1234.56);

        $nameFor = function (string $role) use ($member) {
            $props = $this->actingAs($this->makeUser($role, "Painel {$role}"))
                ->get(route('dashboard.wallets'))->assertOk()->viewData('page')['props'];

            return collect($props['resultados']['by_user']['wallet_values'])->firstWhere('id', $member->id)['name'] ?? null;
        };

        // Cada papel que a rota admite: nome completo para quem vê a empresa
        // inteira; nada para quem só vê a própria subárvore (a consultora não
        // está debaixo de ninguém).
        $this->assertSame('Consultora Com Apelido', $nameFor('FinancialDirector'));
        foreach (DashboardAccess::ROUTE_ROLES['dashboard.wallets'] as $role) {
            $wholeCompany = in_array($role, [...DashboardAccess::NAMED_WALLET_ROLES, 'NationalCoordinator'], true);
            $this->assertSame($wholeCompany ? 'Consultora Com Apelido' : null, $nameFor($role), $role);
        }
        $this->assertCount(7, DashboardAccess::ROUTE_ROLES['dashboard.wallets']);
    }
}
