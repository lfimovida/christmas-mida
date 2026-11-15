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
 * LF-100916 — the review pages put whole User models in their props (the
 * creator, the creator's supervisor, every author of the status history, the
 * policy owner). User::$hidden keeps IBAN, NIF, birth date, phone and address
 * on purpose, so a Team Director got them for every consultant of the
 * structure, and the back office for everyone. Setup copied from
 * CoordinatorProductionScopeTest (same network, same helpers).
 */
class ReviewPagesUserShapeTest extends TestCase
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





    // -------------------------------------------------------------------
    // Separadores C's / DE's / DDJ's: todas as estruturas
    // -------------------------------------------------------------------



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



    /**
     * O detalhe da PROPOSTA segue a regra da lista: criada pelo CEO, fica fora.
     * Revisão do PR #420: a lista escondia-a e o detalhe da apólice dava 404,
     * mas /proposta/revisao/proposta/seguros/{id} abria-a a qualquer coordenador.
     */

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



    private const PII = ['iban', 'taxpayer_number', 'birth_date', 'phone_number', 'morada'];

    private function withPii(User $user): User
    {
        $user->forceFill([
            'iban' => 'PT50000000000000000000099', 'taxpayer_number' => '299999990',
            'birth_date' => '1990-01-01', 'phone_number' => '910000000', 'morada' => 'Rua da Sonda 1',
        ])->save();

        return $user->fresh();
    }

    private function assertOnly(array $allowed, mixed $person, string $what): void
    {
        $this->assertIsArray($person, "{$what} vem no payload");
        $this->assertSame([], array_values(array_diff(array_keys($person), $allowed)), "{$what} só leva ".implode(', ', $allowed));
        foreach (self::PII as $key) {
            $this->assertArrayNotHasKey($key, $person, "{$what}: {$key}");
        }
    }

    private function supervisedConsultant(): array
    {
        Role::findOrCreate('TeamDirector', 'web');
        $director = $this->withPii($this->user('Diretora Sonda', 'TeamDirector'));
        $this->consultantB->forceFill(['supervisor_id' => $director->id])->save();

        return [$this->withPii($this->consultantB->fresh()), $director];
    }

    private function viewer(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = $role === 'Coordinator' ? $this->coordinator : $this->user("Leitor {$role}", $role);
        $user->forceFill(['can_access_insurance' => true])->save();

        return $user->fresh();
    }

    public function test_the_review_list_sends_the_creator_name_only(): void
    {
        [$consultant, $director] = $this->supervisedConsultant();
        $proposal = $this->insuranceProposal($consultant);
        $year = ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString()];

        $viewers = ['CEO' => $this->ceo, 'FinancialDirector' => $this->viewer('FinancialDirector'),
            'AdministrativeCoordinator' => $this->viewer('AdministrativeCoordinator'),
            'TeamDirector' => $director, 'Coordinator' => $this->viewer('Coordinator')];
        foreach ($viewers as $role => $viewer) {
            $viewer->forceFill(['can_access_insurance' => true])->save();
            $row = collect($this->open($viewer->fresh(), 'proposal.review', $year)->assertOk()->viewData('page')['props']['proposals'])
                ->firstWhere('id', $proposal->id);
            $this->assertNotNull($row, "{$role} vê a proposta (âncora)");
            $this->assertOnly(['id', 'name'], $row['creator'] ?? null, "{$role}: creator");
            $this->assertNotEmpty($row['creator']['name'], "{$role}: o nome continua lá");
        }
    }

    public function test_the_policies_tab_sends_the_owner_name_only(): void
    {
        $this->withPii($this->consultantB);
        $year = ['start_date' => now()->startOfYear()->toDateString(), 'end_date' => now()->endOfYear()->toDateString()];
        $rows = collect($this->open($this->ceo, 'proposal.review', $year + ['view' => 'policies'])->assertOk()->viewData('page')['props']['policies'])
            ->where('user_id', $this->consultantB->id);
        $this->assertNotEmpty($rows, 'a apólice da consultora está na lista (âncora)');
        foreach ($rows as $row) {
            $this->assertOnly(['id', 'name'], $row['user'] ?? null, 'policy.user');
        }
    }

    public function test_the_insurance_review_sends_creator_supervisor_and_history_authors_without_personal_data(): void
    {
        [$consultant, $director] = $this->supervisedConsultant();
        $proposal = $this->insuranceProposalWithDetails($consultant);
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $proposal->proposal_status_id, 'user_id' => $director->id]);
        // The person the proposal is assigned to (t3z, #1259 review).
        Role::findOrCreate('AdministrativeCoordinator', 'web');
        $assignee = $this->withPii($this->user('Atribuída Sonda', 'AdministrativeCoordinator'));
        $proposal->forceFill(['assigned_id' => $assignee->id])->save();

        $props = $this->open($this->ceo, 'proposal.review-insurance-specific', ['id' => $proposal->id])->assertOk()->viewData('page')['props'];

        $this->assertOnly(['id', 'name'], $props['proposal']['creator'] ?? null, 'creator');
        $this->assertOnly(['id', 'name', 'role'], $props['proposal']['supervisor'] ?? null, 'supervisor');
        $this->assertSame('Diretora Sonda', $props['proposal']['supervisor']['name']);
        $this->assertOnly(['id', 'name'], $props['proposal']['assignee'] ?? null, 'assignee');
        $this->assertSame('Atribuída Sonda', $props['proposal']['assignee']['name']);
        $author = collect($props['statusHistory'])->firstWhere('user_id', $director->id)['user'] ?? null;
        $this->assertOnly(['id', 'name', 'roles'], $author, 'statusHistory.user');
        $this->assertSame('TeamDirector', $author['roles'][0]['name'] ?? null, 'o papel continua lá (StatusHistoryModal)');
    }

    public function test_the_funding_review_sends_creator_supervisor_and_history_authors_without_personal_data(): void
    {
        [$consultant, $director] = $this->supervisedConsultant();
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-lf100916', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        $proposal = new Proposal();
        $proposal->forceFill(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'creator_id' => $consultant->id, 'number' => 'LF-100916-'.uniqid()])->save();
        \App\Models\FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 150000]);
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $proposal->id, 'proposal_status_id' => $status->id, 'user_id' => $director->id]);

        $manager = $this->viewer('CreditManager');
        $props = $this->actingAs($manager)->get(route('proposal.review-funding-specific', ['id' => $proposal->id]))
            ->assertOk()->viewData('page')['props'];

        $this->assertOnly(['id', 'name'], $props['proposal']['creator'] ?? null, 'creator');
        $this->assertOnly(['id', 'name', 'role'], $props['proposal']['supervisor'] ?? null, 'supervisor');
        $author = collect($props['statusHistory'])->firstWhere('user_id', $director->id)['user'] ?? null;
        $this->assertOnly(['id', 'name', 'roles'], $author, 'statusHistory.user');
    }

    public function test_the_policy_page_sends_the_agent_name_email_and_code_only(): void
    {
        $this->withPii($this->consultantB);
        $policy = Policy::where('user_id', $this->consultantB->id)->firstOrFail();
        $props = $this->open($this->ceo, 'proposal.review-policy', ['id' => $policy->id])->assertOk()->viewData('page')['props'];

        $this->assertOnly(['id', 'name', 'email', 'agent_code'], $props['policy']['user'] ?? null, 'policy.user');
    }

    public function test_the_coordinator_scrubber_blanks_a_home_address(): void
    {
        $out = \App\Support\ClientIdentityScrubber::withoutClientIdentity(['creator' => ['name' => 'X', 'morada' => 'Rua da Sonda 1']]);
        $this->assertEmpty($out['creator']['morada'] ?? null);
    }
}
