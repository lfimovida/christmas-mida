<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1415 — «Rever Propostas», separador Propostas, pesquisa por autor/cliente.
 *
 * A pesquisa encontrava as propostas, mas as que já eram apólice saíam todas da
 * lista (uma proposta convertida vive no separador Apólices) e a página ficava a
 * zero sem dizer porquê. A regra fica; a página passa a dizer quantas foram para
 * o separador Apólices.
 */
class ReviewProposalsSearchTest extends TestCase
{
    use RefreshDatabase;

    private const AUTHOR = 'Consultora Pesquisada';
    private const CLIENT = 'Tomadora Procurada';

    private User $ceo;
    private User $coordinator;
    private User $author;
    private Proposal $converted;
    private Proposal $open;
    private Policy $policy;
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Coordinator', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $type = InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste',
            'rv_code' => 'VT',
        ]);
        $active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        foreach ([
            ['insurance-approved', 'Aprovada'],
            ['insurance-pending-validation', 'Pendente de Validação'],
        ] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();
            }
        }

        $this->ceo = $this->user('Diretor Geral', 'CEO');
        $this->coordinator = $this->user('Coordenador Regional', 'Coordinator');
        $this->author = $this->user(self::AUTHOR, 'Consultant', $this->coordinator);

        // Um ano atrás: a pesquisa ignora o período, por isso tem de os encontrar.
        $this->converted = $this->proposal('insurance-approved', $type, now()->subYear());
        $this->open = $this->proposal('insurance-pending-validation', $type, now()->subYear());

        $this->type = $type;
        $this->active = $active;
        $this->policy = $this->policy('07/141500', now()->subYear(), $this->converted);
    }

    private function policy(string $number, $start, ?Proposal $proposal): Policy
    {
        return Policy::create([
            'number' => $number,
            'start_date' => $start->toDateString(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'holder_name' => self::CLIENT,
            'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $this->author->id,
            'proposal_id' => $proposal?->id,
        ]);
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

    private function proposal(string $statusSlug, InsuranceType $type, $createdAt): Proposal
    {
        $proposal = Proposal::factory()->insurance()->create([
            'creator_id' => $this->author->id,
            'proposal_status_id' => ProposalStatus::where('slug', $statusSlug)->value('id'),
        ]);
        $proposal->forceFill(['created_at' => $createdAt])->save();

        $splitting = \App\Models\PaymentSplitting::firstWhere('name', 'Anual')
            ?? \App\Models\PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);

        $insurance = \App\Models\InsuranceProposal::forceCreate([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $type->id,
            'policyholder_first_insured' => false,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ]);
        $gender = \App\Models\Gender::firstWhere('name', 'Feminino')
            ?? \App\Models\Gender::forceCreate(['name' => 'Feminino']);

        \App\Models\Policyholder::forceCreate([
            'name' => self::CLIENT,
            'taxpayer_number' => '249876543',
            'citizen_card' => 'CC12345678ZZ9',
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-05-04',
            'citizenship' => 'Portuguesa',
            'gender_id' => $gender->id,
            'email' => 'tomadora.procurada@invalid.example',
            'phone_number' => '919876543',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-001',
            'marital_status' => 'Casado',
            'profession' => 'Engenheira',
            'weight' => '70',
            'height' => '170',
            'insurance_proposal_id' => $insurance->id,
        ]);

        return $proposal;
    }

    private function search(User $viewer, string $needle): array
    {
        return $this->actingAs($viewer)
            ->get(route('proposal.review', ['search' => $needle]))
            ->assertOk()
            ->viewData('page')['props'];
    }

    private function proposalIds(array $props): array
    {
        return collect($props['proposals'])->pluck('id')->all();
    }

    public function test_the_ceo_finds_a_submitters_proposals_and_is_told_where_the_converted_ones_are(): void
    {
        $props = $this->search($this->ceo, self::AUTHOR);

        $this->assertSame([$this->open->id], $this->proposalIds($props),
            'a pesquisa pelo autor deixou de encontrar a proposta ainda não convertida');
        $this->assertSame(1, $props['searchProposalsInPoliciesCount'],
            'a página tem de dizer que 1 resultado está no separador Apólices');
        $this->assertContains($this->policy->id, collect($props['policies'])->pluck('id')->all(),
            'a proposta convertida tem de estar no separador Apólices com a mesma pesquisa');
    }

    public function test_who_may_see_the_client_finds_it_by_name(): void
    {
        $props = $this->search($this->ceo, self::CLIENT);

        $this->assertSame([$this->open->id], $this->proposalIds($props));
        $this->assertSame(1, $props['searchProposalsInPoliciesCount']);
    }

    public function test_an_anonymised_role_still_gets_nothing_by_client_name(): void
    {
        $props = $this->search($this->coordinator, self::CLIENT);

        $this->assertSame([], $props['proposals'], 'o nome do cliente voltou a ser um oráculo (LF-1374)');
        $this->assertSame([], $props['policies'], 'o nome do cliente voltou a ser um oráculo (LF-1374)');
        // Nem a contagem pode responder à pergunta.
        $this->assertSame(0, $props['searchProposalsInPoliciesCount']);

        // Controlo: o mesmo papel continua a encontrar pelo autor.
        $byAuthor = $this->search($this->coordinator, self::AUTHOR);
        $this->assertSame([$this->open->id], $this->proposalIds($byAuthor));
        $this->assertSame(1, $byAuthor['searchProposalsInPoliciesCount']);
    }

    public function test_the_count_is_hidden_proposals_not_matched_policies(): void
    {
        // Uma segunda apólice do mesmo autor, importada sem proposta: a pesquisa
        // encontra 2 apólices, mas só 1 proposta ficou escondida.
        $this->policy('07/141501', now()->subYear(), null);

        $props = $this->search($this->ceo, self::AUTHOR);

        $this->assertCount(2, $props['policies']);
        $this->assertSame([$this->open->id], $this->proposalIds($props));
        $this->assertSame(1, $props['searchProposalsInPoliciesCount'],
            'a contagem tem de ser de propostas escondidas, não de apólices encontradas');
    }

    public function test_without_a_search_there_is_no_notice(): void
    {
        // Proposta convertida e apólice no mês corrente: sem pesquisa, a lista
        // por omissão também a esconde (a apólice está no período). Só a guarda
        // «com pesquisa» impede a contagem de dizer 1 aqui.
        $this->converted->forceFill(['created_at' => now()])->save();
        $this->policy->forceFill(['start_date' => now()->toDateString()])->save();

        $props = $this->actingAs($this->ceo)->get(route('proposal.review'))->assertOk()->viewData('page')['props'];

        $this->assertNotContains($this->converted->id, $this->proposalIds($props),
            'pré-condição: sem pesquisa a proposta convertida também sai da lista');
        $this->assertContains($this->policy->id, collect($props['policies'])->pluck('id')->all(),
            'pré-condição: a apólice está no período');
        $this->assertSame(0, $props['searchProposalsInPoliciesCount']);
    }
}
