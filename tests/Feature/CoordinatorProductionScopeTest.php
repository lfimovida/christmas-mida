<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Support\ProductionScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100341 — decisão da reunião de 25/09/2026: os Coordenadores (Coordenador,
 * Coordenador Nacional, Norte e Sul) veem a carteira GLOBAL de produção da
 * rede, EXCEPTO a produção pessoal do CEO. Uma regra só: App\Support\ProductionScope.
 *
 * O cenário tem duas estruturas que não se tocam (o consultor A pende do
 * coordenador; a consultora B não pende de ninguém) e a produção pessoal do
 * CEO com valores que não se confundem com nenhuma soma da rede:
 *
 *   apólices ativas deste ano  A 100 · B 2 500 · DE 40   · CEO 7 000  → rede 2 640 / tudo 9 640
 *   escrituras deste mês       B 80 000 · sem dono 3 000 · CEO 50 000 → rede 83 000 / tudo 133 000
 *   comissões WP deste ano     B 125 · CEO 300                          → rede 125 / tudo 425
 *   apólices canceladas (ano)  A 60 · CEO 900
 *
 * A escritura sem dono prova que tirar o CEO não arrasta as linhas sem
 * `user_id` (um `NOT IN` com NULL deixá-las-ia cair).
 */
class CoordinatorProductionScopeTest extends TestCase
{
    use RefreshDatabase;

    private const NETWORK_API = 2640.0;
    private const ALL_API = 9640.0;
    private const NETWORK_DEEDS = 83000.0;
    private const ALL_DEEDS = 133000.0;
    private const NETWORK_WP = 125.0;
    private const ALL_WP = 425.0;

    private User $ceo;
    private User $coordinator;
    private User $consultantA;   // na estrutura do coordenador
    private User $consultantB;   // noutra estrutura (sem superior)
    private User $teamDirector;
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator',
            'Consultant', 'TeamDirector', 'JuniorDistrictDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => $sector])->save();
            }
        }

        $this->ceo = $this->user('Presidente Executiva', 'CEO');
        $this->coordinator = $this->user('Coordenador Regional', 'Coordinator');
        $this->consultantA = $this->user('Consultor Alfa', 'Consultant', $this->coordinator);
        $this->consultantB = $this->user('Consultora Beta', 'Consultant');
        $this->teamDirector = $this->user('Diretora de Equipa', 'TeamDirector', $this->ceo);

        $day = $this->day();

        $this->policy($this->consultantA, $day, 100);
        $this->policy($this->consultantB, $day, 2500);
        $this->policy($this->teamDirector, $day, 40);
        $this->policy($this->ceo, $day, 7000);

        $this->policy($this->consultantA, now()->startOfYear()->toDateString(), 60, $day);
        $this->policy($this->ceo, now()->startOfYear()->toDateString(), 900, $day);

        $this->deed($this->consultantB, $day, 80000);
        $this->deed(null, $day, 3000);
        $this->deed($this->ceo, $day, 50000);

        $this->walletCommission($this->consultantB, 125);
        $this->walletCommission($this->ceo, 300);
    }

    private function day(): string
    {
        return now()->startOfMonth()->addDays(2)->toDateString();
    }

    private function user(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, string $start, float $api, ?string $cancel = null): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '41/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => $start,
            'cancel_date' => $cancel,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'holder_name' => 'Tomador Teste',
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function deed(?User $owner, string $date, float $amount): Funding
    {
        static $n = 0;

        return Funding::create([
            'number' => 'LFS.41.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => $date,
            'deed_amount' => $amount,
            'user_id' => $owner?->id,
        ]);
    }

    private function walletCommission(User $owner, float $amount): void
    {
        $status = CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        $commission = Commission::create([
            'month' => now()->month,
            'year' => now()->year,
            'user_id' => $owner->id,
            'commission_status_id' => $status->id,
        ]);

        CommissionPolicy::create([
            'commission_id' => $commission->id,
            'status' => 'A',
            'type' => 'WP',
            'policy_number' => 'WP-' . $owner->id,
            'start_date' => $this->day(),
            'nif' => '249876543',
            'insurance_type' => 'VT',
            'payment_splitting' => 'Anual',
            'total_api' => 0,
            'total_commission' => $amount,
            'charged_base_ammount' => 0,
            'base_api' => 0,
            'base_rate' => 0,
            'base_commission' => 0,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'months_paid' => 0,
            'user_id' => $owner->id,
        ]);
    }

    private function viewerWith(string $role): User
    {
        return $role === 'Coordinator' ? $this->coordinator : $this->user("Visitante {$role}", $role);
    }

    private function open(User $viewer, string $route, array $query = []): TestResponse
    {
        return $this->actingAs($viewer)->get(route($route, $query));
    }

    private function resultados(TestResponse $response): array
    {
        $response->assertOk();

        return $response->viewData('page')['props']['resultados'];
    }

    /** O valor do mês corrente num gráfico anual de 12 posições. */
    private function thisMonth(array $yearly): float
    {
        return (float) $yearly[now()->month - 1];
    }

    private function assertMoney(float $expected, $actual, string $message): void
    {
        $this->assertEqualsWithDelta($expected, (float) $actual, 0.005, $message);
    }

    // -------------------------------------------------------------------
    // Carteiras e Produção: a rede toda, sem o CEO
    // -------------------------------------------------------------------

    public function test_the_national_coordinator_sees_the_whole_network_wallet_without_the_ceo(): void
    {
        // LF-100408: só o Coordenador Nacional lê a carteira da rede inteira.
        $viewer = $this->viewerWith('NationalCoordinator');
        $wallets = $this->resultados($this->open($viewer, 'dashboard.wallets'));

        $ids = collect($wallets['by_user']['wallet_values'])->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Âncora positiva: as DUAS estruturas estão lá, e a soma é a da rede.
        $this->assertContains($this->consultantA->id, $ids, 'falta a estrutura do coordenador');
        $this->assertContains($this->consultantB->id, $ids, 'falta a outra estrutura');
        $this->assertMoney(self::NETWORK_API, $wallets['global']['portfolio_value'], 'carteira global');
        $this->assertMoney(self::NETWORK_WP, $wallets['global']['total_expected_payments'], 'pagamentos de carteira');
        $this->assertArrayHasKey($this->consultantA->id, $wallets['by_user']['cancelled_wallet'], 'canceladas da rede');

        // E o CEO não.
        $this->assertNotContains($this->ceo->id, $ids, 'a produção pessoal do CEO apareceu na carteira');
        $this->assertNotContains(
            $this->ceo->id,
            collect($wallets['by_user']['expected_payments'])->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'pagamentos de carteira do CEO'
        );
        $this->assertArrayNotHasKey($this->ceo->id, $wallets['by_user']['cancelled_wallet'], 'canceladas do CEO');
    }

    public function test_the_other_coordinators_see_only_their_own_subtree_wallet_without_the_ceo(): void
    {
        // Coordenador, Norte e Sul: a subárvore própria (LF-100408), nunca a
        // outra estrutura, e o CEO fica fora em qualquer caso.
        foreach (['Coordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            $viewer = $this->viewerWith($role);
            $own = $role === 'Coordinator' ? $this->consultantA : $this->user("Subordinado {$role}", 'Consultant', $viewer);
            if ($role !== 'Coordinator') {
                $this->policy($own, $this->day(), 33);
            }
            $expected = $role === 'Coordinator' ? 100.0 : 33.0;

            $wallets = $this->resultados($this->open($viewer, 'dashboard.wallets'));
            $ids = collect($wallets['by_user']['wallet_values'])->pluck('id')->map(fn ($id) => (int) $id)->all();

            $this->assertContains($own->id, $ids, "{$role}: falta a estrutura do próprio");
            $this->assertMoney($expected, $wallets['global']['portfolio_value'], "{$role}: carteira da subárvore");
            $this->assertMoney(0, $wallets['global']['total_expected_payments'], "{$role}: sem pagamentos de outra estrutura");

            // A outra estrutura (consultora B, equipa do CEO) está ausente.
            $this->assertNotContains($this->consultantB->id, $ids, "{$role}: apareceu a outra estrutura");
            $this->assertNotContains($this->teamDirector->id, $ids, "{$role}: apareceu a equipa do CEO");
            $this->assertNotContains($this->ceo->id, $ids, "{$role}: a produção pessoal do CEO apareceu na carteira");
            $this->assertArrayNotHasKey($this->ceo->id, $wallets['by_user']['cancelled_wallet'], "{$role}: canceladas do CEO");
            $this->assertArrayNotHasKey($this->consultantB->id, $wallets['by_user']['cancelled_wallet'], "{$role}: canceladas da outra estrutura");
        }
    }

    public function test_every_coordinator_sees_the_whole_network_production_without_the_ceo(): void
    {
        foreach (ProductionScope::COORDINATOR_ROLES as $role) {
            $production = $this->resultados($this->open($this->viewerWith($role), 'dashboard.production'))['production'];

            $this->assertMoney(self::NETWORK_API, $this->thisMonth($production['insurance']['yearly']), "{$role}: seguros do mês");
            $this->assertMoney(self::NETWORK_API, array_sum($production['insurance']['monthly']), "{$role}: seguros por dia");
            // A escritura sem dono (3 000) conta; a do CEO (50 000) não.
            $this->assertMoney(self::NETWORK_DEEDS, $this->thisMonth($production['funding']['yearly']), "{$role}: escrituras do mês");
            $this->assertMoney(self::NETWORK_DEEDS, array_sum($production['funding']['monthly']), "{$role}: escrituras por dia");
        }
    }

    public function test_a_coordinator_asking_for_the_ceo_by_url_stays_in_scope(): void
    {
        // Produção (LF-100403): a coordenação não escolhe pessoas por URL; o
        // id é ignorado e a produção é sempre a da rede, sem o CEO.
        foreach ([$this->consultantB->id, $this->ceo->id] as $asked) {
            $production = $this->resultados($this->open($this->coordinator, 'dashboard.production', ['user_id' => $asked]));
            $this->assertNull($production['selected_user']);
            $this->assertNull($production['selected_user_id']);
            $this->assertMoney(self::NETWORK_API, $this->thisMonth($production['production']['insurance']['yearly']), 'continua na rede, sem o CEO');
        }

        // Carteiras (LF-100408): a subárvore própria seleciona por URL; o CEO
        // e quem está fora da subárvore não selecionam ninguém.
        $inside = $this->resultados($this->open($this->coordinator, 'dashboard.wallets', ['user_id' => $this->consultantA->id]));
        $this->assertSame($this->consultantA->id, $inside['selected_user_id']);
        $this->assertSame($this->consultantA->id, $inside['selected_user']['id']);

        foreach ([$this->ceo->id, $this->consultantB->id] as $asked) {
            $wallets = $this->resultados($this->open($this->coordinator, 'dashboard.wallets', ['user_id' => $asked]));
            $this->assertNull($wallets['selected_user']);
            $this->assertNull($wallets['selected_user_id']);
        }
    }

    // -------------------------------------------------------------------
    // Separadores C's / DE's / DDJ's: todas as estruturas
    // -------------------------------------------------------------------

    public function test_every_coordinator_reads_consultants_of_every_structure(): void
    {
        foreach (ProductionScope::COORDINATOR_ROLES as $role) {
            $team = $this->resultados($this->open($this->viewerWith($role), 'dashboard.cs'));

            $scope = collect($team['team']['scope_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $expected = collect([$this->consultantA->id, $this->consultantB->id])->sort()->values()->all();

            $this->assertTrue($team['team']['network'], "{$role}: o separador C's devia ser a rede");
            $this->assertSame($expected, $scope, "{$role}: consultores das duas estruturas");
            $this->assertSame(2, $team['policies']['aprovadas'], "{$role}: uma apólice de cada consultor");
            $this->assertNotContains($this->ceo->id, $scope, "{$role}: o CEO no separador C's");
        }
    }

    public function test_the_regional_coordinators_get_the_coordinator_dashboard(): void
    {
        foreach (['NorthCoordinator', 'SouthCoordinator'] as $role) {
            $viewer = $this->viewerWith($role);

            foreach (['dashboard.cs', 'dashboard.des', 'dashboard.ddjs', 'dashboard.wallets', 'dashboard.production'] as $route) {
                $this->open($viewer, $route)->assertOk()->assertInertia(fn (Assert $page) => $page->where('role', $role));
            }
        }
    }

    // -------------------------------------------------------------------
    // «Rever Propostas» e o detalhe da apólice (o Coordenador entra; o
    // Coordenador Nacional está fora desde o PR #412)
    // -------------------------------------------------------------------

    private function insuranceProposal(User $creator): Proposal
    {
        return Proposal::factory()->insurance()->create([
            'creator_id' => $creator->id,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->value('id'),
        ]);
    }

    private function ids(array $rows, string $key): array
    {
        return collect($rows)->pluck($key)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function test_the_coordinator_review_lists_leave_out_the_ceo(): void
    {
        $fromB = $this->insuranceProposal($this->consultantB);
        $fromCeo = $this->insuranceProposal($this->ceo);
        $year = ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString()];

        $props = $this->open($this->coordinator, 'proposal.review', $year)->assertOk()->viewData('page')['props'];
        $proposalIds = $this->ids($props['proposals'], 'id');
        $this->assertContains($fromB->id, $proposalIds, 'proposta de outra estrutura');
        $this->assertNotContains($fromCeo->id, $proposalIds, 'proposta pessoal do CEO');
        $this->assertContains($this->consultantB->id, $this->ids($props['users'], 'id'));
        $this->assertNotContains($this->ceo->id, $this->ids($props['users'], 'id'), 'o CEO no filtro de propostas');
        $this->assertNotContains($this->ceo->id, $this->ids($props['policyUsers'], 'id'), 'o CEO no filtro de apólices');

        $policies = $this->open($this->coordinator, 'proposal.review', $year + ['view' => 'policies'])
            ->assertOk()->viewData('page')['props']['policies'];
        $owners = $this->ids($policies, 'user_id');
        $this->assertContains($this->consultantA->id, $owners, 'apólices da estrutura do próprio');
        $this->assertContains($this->consultantB->id, $owners, 'apólices de outra estrutura');
        $this->assertNotContains($this->ceo->id, $owners, 'apólices pessoais do CEO');

        // Um id pedido à mão também não as traz.
        $asked = $this->open($this->coordinator, 'proposal.review', $year + ['view' => 'policies', 'user_id' => $this->ceo->id])
            ->assertOk()->viewData('page')['props']['policies'];
        $this->assertSame([], $asked);

        // O CEO continua a ver as dele na mesma página.
        $ceoProps = $this->open($this->ceo, 'proposal.review', $year + ['view' => 'policies'])->assertOk()->viewData('page')['props'];
        $this->assertContains($this->ceo->id, $this->ids($ceoProps['policies'], 'user_id'));
        $this->assertContains($fromCeo->id, $this->ids($this->open($this->ceo, 'proposal.review', $year)->viewData('page')['props']['proposals'], 'id'));
    }

    public function test_a_coordinator_cannot_open_a_ceo_policy_by_id(): void
    {
        $ceoPolicy = Policy::where('user_id', $this->ceo->id)->whereNull('cancel_date')->firstOrFail();
        $otherPolicy = Policy::where('user_id', $this->consultantB->id)->firstOrFail();

        // Âncora: a apólice de outra estrutura abre.
        $this->open($this->coordinator, 'proposal.review-policy', ['id' => $otherPolicy->id])->assertOk();
        $this->open($this->coordinator, 'proposal.review-policy', ['id' => $ceoPolicy->id])->assertNotFound();

        // O CEO abre a sua.
        $this->open($this->ceo, 'proposal.review-policy', ['id' => $ceoPolicy->id])->assertOk();
    }

    /**
     * O detalhe da PROPOSTA segue a regra da lista: criada pelo CEO, fica fora.
     * Revisão do PR #420: a lista escondia-a e o detalhe da apólice dava 404,
     * mas /proposta/revisao/proposta/seguros/{id} abria-a a qualquer coordenador.
     */
    public function test_a_coordinator_cannot_open_a_ceo_proposal_by_id(): void
    {
        $fromB = $this->insuranceProposalWithDetails($this->consultantB);
        $fromCeo = $this->insuranceProposalWithDetails($this->ceo);
        $national = $this->user('Coordenador Nacional', 'NationalCoordinator');

        foreach ([$this->coordinator, $national] as $coordinator) {
            // Âncora: a proposta de outra estrutura abre.
            $this->open($coordinator, 'proposal.review-insurance-specific', ['id' => $fromB->id])
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('proposal.id', $fromB->id)->etc());
            $this->open($coordinator, 'proposal.review-insurance-specific', ['id' => $fromCeo->id])->assertNotFound();
        }

        // O CEO abre a sua.
        $this->open($this->ceo, 'proposal.review-insurance-specific', ['id' => $fromCeo->id])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('proposal.id', $fromCeo->id)->etc());
    }

    private function insuranceProposalWithDetails(User $creator): Proposal
    {
        $proposal = $this->insuranceProposal($creator);

        // forceCreate: estas tabelas de referência protegem todos os atributos.
        $splitting = \App\Models\PaymentSplitting::firstWhere('name', 'Anual')
            ?? \App\Models\PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);

        \App\Models\InsuranceProposal::forceCreate([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->type->id,
            'policyholder_first_insured' => false,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ]);

        return $proposal;
    }

    // -------------------------------------------------------------------
    // Quem não muda
    // -------------------------------------------------------------------

    // -------------------------------------------------------------------
    // LF-1861 — a Mida dá os mesmos totais de empresa que o /painel/producao
    // -------------------------------------------------------------------

    private function midaCompany(User $viewer): array
    {
        $result = app(\App\Services\Mida\MidaToolRegistry::class)->execute('get_production_summary',
            ['scope' => 'company', 'year' => now()->year, 'month' => now()->month], $viewer);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    public function test_mida_company_production_matches_the_production_screen_for_every_role_that_has_it(): void
    {
        // Every role of DashboardAccess ROUTE_ROLES['dashboard.production'] (OperationsDirector: its own test).
        foreach (['SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'] as $extra) {
            \Spatie\Permission\Models\Role::findOrCreate($extra, 'web');
        }
        foreach (['CEO', 'SuperAdmin', 'FinancialDirector', 'Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator'] as $role) {
            $viewer = $role === 'CEO' ? $this->ceo : $this->viewerWith($role);
            $screen = $this->resultados($this->open($viewer, 'dashboard.production'))['production'];
            [$ok, $mida] = $this->midaCompany($viewer);

            $this->assertTrue($ok, "{$role}: ".json_encode($mida, JSON_UNESCAPED_UNICODE));
            $this->assertMoney($this->thisMonth($screen['insurance']['yearly']), $mida['insurance']['api'], "{$role}: API do mês = ecrã");
            $this->assertMoney($this->thisMonth($screen['funding']['yearly']), $mida['funding']['amount'], "{$role}: escrituras do mês = ecrã");
        }
        // Âncoras: o CEO vê tudo, a coordenação a rede sem o CEO (e a escritura sem dono conta).
        $this->assertMoney(self::ALL_DEEDS, $this->midaCompany($this->ceo)[1]['funding']['amount'], 'CEO: tudo');
        $this->assertMoney(self::NETWORK_DEEDS, $this->midaCompany($this->coordinator)[1]['funding']['amount'], 'coordenação: sem o CEO');
        $this->assertMoney(self::NETWORK_API, $this->midaCompany($this->coordinator)[1]['insurance']['api'], 'coordenação: seguros sem o CEO');
    }

    /** #1489 LOW (t40, Francisco): the screen shows both sectors whatever can_access_insurance or the first role. */
    public function test_mida_company_production_gives_both_sectors_like_the_screen_without_insurance_access(): void
    {
        $this->ceo->forceFill(['can_access_insurance' => false])->save();
        $ceo = $this->ceo->fresh();
        $screen = $this->resultados($this->open($ceo, 'dashboard.production'))['production'];
        [$ok, $mida] = $this->midaCompany($ceo);

        $this->assertTrue($ok);
        $this->assertMoney($this->thisMonth($screen['insurance']['yearly']), $mida['insurance']['api'], 'CEO sem acesso a seguros: API = ecrã');
        $this->assertMoney(self::ALL_DEEDS, $mida['funding']['amount'], 'CEO sem acesso a seguros: escrituras');
    }

    public function test_mida_company_production_is_refused_to_roles_without_the_production_screen(): void
    {
        foreach ([$this->consultantA, $this->teamDirector] as $viewer) {
            $this->open($viewer, 'dashboard.production')->assertForbidden();
            [$ok, $mida] = $this->midaCompany($viewer);
            $this->assertFalse($ok);
            $this->assertStringContainsString('não está disponível', $mida['error']);
            $this->assertArrayNotHasKey('funding', $mida);
        }
    }

    public function test_the_ceo_still_sees_their_own_production(): void
    {
        $wallets = $this->resultados($this->open($this->ceo, 'dashboard.wallets'));
        $ids = collect($wallets['by_user']['wallet_values'])->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($this->ceo->id, $ids);
        $this->assertMoney(self::ALL_API, $wallets['global']['portfolio_value'], 'carteira do CEO');
        $this->assertMoney(self::ALL_WP, $wallets['global']['total_expected_payments'], 'pagamentos de carteira do CEO');

        $production = $this->resultados($this->open($this->ceo, 'dashboard.production'))['production'];
        $this->assertMoney(self::ALL_API, $this->thisMonth($production['insurance']['yearly']), 'seguros do CEO');
        $this->assertMoney(self::ALL_DEEDS, $this->thisMonth($production['funding']['yearly']), 'escrituras do CEO');

        $own = $this->resultados($this->open($this->ceo, 'dashboard.production', ['user_id' => $this->ceo->id]));
        $this->assertSame($this->ceo->id, $own['selected_user']['id']);
        $this->assertMoney(7000, $this->thisMonth($own['production']['insurance']['yearly']), 'a produção pessoal do CEO');
    }

    public function test_directors_are_unchanged(): void
    {
        // DE: o separador Equipa continua a ser a equipa dele. A página de
        // Carteiras deixou de lhe abrir: desde o LF-100124 (#424) o grupo
        // /painel/* tem gate de papel (DashboardAccess::ROUTE_ROLES) e
        // 'dashboard.wallets' não lista o DE nem o DDJ. Antes este teste
        // fixava como esperado o buraco (a soma da empresa toda sem guarda).
        $member = $this->user('Consultor da DE', 'Consultant', $this->teamDirector);
        $team = $this->resultados($this->open($this->teamDirector, 'dashboard.team'));
        $this->assertSame([$member->id], collect($team['team']['members'] ?? $team['team']['scope_ids'])
            ->map(fn ($m) => (int) (is_array($m) ? $m['id'] : $m))->values()->all());
        $this->assertFalse($team['team']['network']);

        $this->open($this->teamDirector, 'dashboard.wallets')->assertForbidden();

        // DDJ: o mesmo.
        $ddj = $this->user('Diretor Distrital', 'JuniorDistrictDirector');
        $this->open($ddj, 'dashboard.wallets')->assertForbidden();
        $this->open($ddj, 'dashboard.cs')->assertRedirect(route('dashboard'));
    }
}
