<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100640 — o Formando (Trainee, sempre em modo de treino) só chega a dados
 * fictícios. Fecha dois buracos da auditoria (run 2, #6 e #36):
 *  - a revisão de financiamento abria qualquer processo real por id (nomes,
 *    contactos, NIF); a Coordenação Administrativa abria qualquer um, embora o
 *    seu âmbito seja o dos processos que criou ou lhe estão atribuídos;
 *  - no Centro de Leads o Formando apanhava leads reais da bolsa e
 *    convertia-as em processos reais (com pedido RGPD ao cliente verdadeiro).
 */
class TraineeRealDataIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach ([
            'CEO', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
        foreach ([[1, 'Seguros', 'insurances'], [2, 'Financiamentos', 'fundings']] as [$sid, $sname, $sslug]) {
            BusinessSector::firstOrCreate(['id' => $sid], ['name' => $sname, 'slug' => $sslug]);
        }
        if (! ProposalStatus::where('slug', 'funding-pending-validation')->exists()) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function realFundingProposal(?User $creator = null): Proposal
    {
        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id'         => ($creator ?? $this->makeUser('Consultant'))->id,
            'number'             => 'LF-100640-' . uniqid(),
        ])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 150000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Ficticio',
            'email'               => 'titular@invalid.example',
            'phone_number'        => '910000001',
            'nif'                 => '999999990',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    // -- #6: revisão de financiamento ------------------------------------

    public function test_a_trainee_gets_404_on_a_real_funding_proposal(): void
    {
        $proposal = $this->realFundingProposal();

        $this->actingAs($this->makeUser('Trainee'))
            ->get(route('proposal.review-funding-specific', ['id' => $proposal->id]))
            ->assertNotFound();
    }

    public function test_a_trainee_still_opens_their_own_mock_funding_proposal(): void
    {
        $trainee = $this->makeUser('Trainee');
        $mock = [
            'id'                 => 'mock_proposal_1',
            'is_mock'            => true,
            'business_sector_id' => 2,
            'proposal_status_id' => 1,
            'creator_id'         => $trainee->id,
            'created_at'         => now()->toDateTimeString(),
            'proposal_details'   => ['account_holders' => [['name' => 'Titular de Treino']]],
        ];

        $this->actingAs($trainee)
            ->withSession(['mock_proposals' => [$mock]])
            ->get(route('proposal.review-funding-specific', ['id' => 'mock_proposal_1']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Proposal/ReviewFundingProposal')
                ->where('isMock', true)
                ->where('proposal.id', 'mock_proposal_1'));
    }

    public function test_an_administrative_coordinator_only_opens_funding_proposals_in_their_scope(): void
    {
        $coordinator = $this->makeUser('AdministrativeCoordinator');
        $outside = $this->realFundingProposal();
        $own = $this->realFundingProposal($coordinator);

        $this->actingAs($coordinator)
            ->get(route('proposal.review-funding-specific', ['id' => $outside->id]))
            ->assertNotFound();

        $this->actingAs($coordinator)
            ->get(route('proposal.review-funding-specific', ['id' => $own->id]))
            ->assertOk();
    }

    public function test_an_administrative_coordinator_cannot_change_the_status_of_a_proposal_outside_their_scope(): void
    {
        $coordinator = $this->makeUser('AdministrativeCoordinator');
        $outside = $this->realFundingProposal();
        $before = $outside->proposal_status_id;
        $next = new ProposalStatus();
        $next->forceFill([
            'slug'               => 'funding-lf100640-next',
            'name'               => 'Em Análise',
            'business_sector_id' => 2,
        ])->save();

        $this->actingAs($coordinator)
            ->post(route('proposal.review-funding-specific-post', ['id' => $outside->id]), ['new_status' => $next->id])
            ->assertNotFound();

        $this->assertSame($before, $outside->fresh()->proposal_status_id);
    }

    public function test_a_credit_manager_still_opens_any_funding_proposal(): void
    {
        $proposal = $this->realFundingProposal();

        $this->actingAs($this->makeUser('CreditManager'))
            ->get(route('proposal.review-funding-specific', ['id' => $proposal->id]))
            ->assertOk();
    }

    // -- #36: Centro de Leads --------------------------------------------

    private function poolLead(array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source'     => 'centro_lf',
            'name'       => 'Lead da Bolsa',
            'phone'      => '910000000',
            'email'      => 'lead@invalid.example',
            'interest'   => 'financiamento',
            'status'     => 'novo',
            'pool_state' => 'pool',
        ], $overrides));
    }

    public function test_a_trainee_cannot_claim_a_real_pool_lead_but_a_consultant_can(): void
    {
        $lead = $this->poolLead();

        $this->actingAs($this->makeUser('Trainee'))
            ->post(route('leads.claim', $lead->id))
            ->assertForbidden();
        $this->assertNull($lead->fresh()->assigned_consultant_id);
        $this->assertSame('pool', $lead->fresh()->pool_state);

        $consultant = $this->makeUser('Consultant');
        $this->actingAs($consultant)
            ->post(route('leads.claim', $lead->id))
            ->assertRedirect();
        $this->assertSame($consultant->id, $lead->fresh()->assigned_consultant_id);
    }

    // Revisão do #910: o Formando também não LÊ leads reais (substitui, para
    // ele, a regra de leitura do LF-100251) e nenhuma escrita passa.

    public function test_a_trainee_lists_no_real_lead(): void
    {
        $trainee = $this->makeUser('Trainee');
        $this->poolLead();
        $this->poolLead(['phone' => '910000002', 'pool_state' => 'none']); // sem dono
        $this->poolLead(['phone' => '910000003', 'pool_state' => 'distributed', 'assigned_consultant_id' => $trainee->id]);

        $this->actingAs($trainee)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('leads', 0)
                ->where('origins', fn ($origins) => collect($origins)->sum('count') === 0)
                // #910 validation: «+ Nova lead» was offered and ended in a 403.
                ->where('can.create', false));
    }

    public function test_a_consultant_is_still_offered_new_lead(): void
    {
        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('leads.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.create', true));
    }

    /**
     * A regra vive no modelo (Lead::visibleScopeIds / visibleToScopeIds): é a
     * que o cartão de campanhas do processo de imobiliário
     * (RealEstateProcessController::campaignsPayload e a contagem) e o
     * separador Leads do painel leem. Para o Formando, nenhuma lead real.
     */
    public function test_the_lead_visibility_scope_gives_a_trainee_nothing(): void
    {
        $trainee = $this->makeUser('Trainee');
        $this->poolLead();
        $this->poolLead(['phone' => '910000002', 'pool_state' => 'none']);
        $this->poolLead(['phone' => '910000003', 'pool_state' => 'distributed', 'owner_id' => $trainee->id, 'assigned_consultant_id' => $trainee->id]);

        $this->assertSame(0, Lead::query()->visibleTo($trainee)->count());
        $this->assertSame(0, Lead::query()->visibleToScopeIds(Lead::visibleScopeIds($trainee))->count());
        // Controlo: um Consultor continua a ver a bolsa e as sem dono.
        $this->assertSame(2, Lead::query()->visibleTo($this->makeUser('Consultant'))->count());
    }

    public function test_the_dashboard_leads_tab_counts_no_real_lead_for_a_trainee(): void
    {
        config(['lf.dashboards_available' => true]);
        $trainee = $this->makeUser('Trainee');
        $this->poolLead(['pool_state' => 'distributed', 'owner_id' => $trainee->id, 'assigned_consultant_id' => $trainee->id]);

        $this->actingAs($trainee)
            ->get(route('dashboard.leads'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.kpis.total', 0)
                // #910 validation: the empty scope read «Tu e a tua equipa (0 pessoas)».
                ->where('resultados.scope_label', 'Sem leads reais (modo de treino)'));
    }

    public function test_a_consultant_still_reads_only_their_own_leads_on_the_dashboard(): void
    {
        config(['lf.dashboards_available' => true]);

        $this->actingAs($this->makeUser('Consultant'))
            ->get(route('dashboard.leads'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('resultados.scope_label', 'Apenas as tuas leads'));
    }

    public function test_a_trainee_gets_404_on_a_real_lead(): void
    {
        $lead = $this->poolLead();

        $this->actingAs($this->makeUser('Trainee'))
            ->get(route('leads.show', $lead->id))
            ->assertNotFound();
    }

    public function test_a_trainee_cannot_create_a_real_lead(): void
    {
        $this->actingAs($this->makeUser('Trainee'))
            ->post(route('leads.store'), [
                'name' => 'Lead do Formando', 'phone' => '910000009', 'source' => 'centro_lf', 'interest' => 'seguro',
            ])
            ->assertForbidden();

        $this->assertFalse(Lead::where('name', 'Lead do Formando')->exists());
    }

    public function test_a_trainee_cannot_assign_a_real_pool_lead_to_themself(): void
    {
        $trainee = $this->makeUser('Trainee');
        $lead = $this->poolLead();

        $this->actingAs($trainee)
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $trainee->id])
            ->assertForbidden();

        $this->assertNull($lead->fresh()->assigned_consultant_id);
    }

    public function test_a_trainee_is_not_an_assign_target_for_real_leads(): void
    {
        $trainee = $this->makeUser('Trainee');
        $lead = $this->poolLead();

        $this->actingAs($this->makeUser('CEO'))
            ->patch(route('leads.assign', $lead->id), ['assigned_consultant_id' => $trainee->id])
            ->assertStatus(422);

        $this->assertNull($lead->fresh()->assigned_consultant_id);
    }

    /** As escritas numa lead que já é do Formando (apanhada antes desta correção). */
    public static function ownedLeadWrites(): array
    {
        return [
            'editar'     => ['put', 'leads.update', ['name' => 'Outro Nome', 'source' => 'centro_lf', 'interest' => 'financiamento']],
            'mover'      => ['patch', 'leads.move', ['status' => 'contactado']],
            'sinalizar'  => ['patch', 'leads.flags', ['priority_flag' => true, 'rating' => 3]],
            'nota'       => ['post', 'leads.note', ['note' => 'Nota do Formando', 'contacted' => true]],
            'resgatar'   => ['post', 'leads.rescue', ['note' => 'Devolvida']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownedLeadWrites')]
    public function test_a_trainee_cannot_write_to_a_real_lead_they_hold(string $method, string $route, array $payload): void
    {
        $trainee = $this->makeUser('Trainee');
        $lead = $this->poolLead([
            'pool_state'             => 'distributed',
            'owner_id'               => $trainee->id,
            'assigned_consultant_id' => $trainee->id,
        ]);
        $before = $lead->fresh()->getAttributes();
        $activities = $lead->activities()->count();

        $status = $this->actingAs($trainee)->{$method}(route($route, $lead->id), $payload)->status();

        $this->assertContains($status, [403, 404], "{$route} devolveu {$status}");
        $this->assertSame($before, $lead->fresh()->getAttributes());
        $this->assertSame($activities, $lead->activities()->count());
    }

    public function test_a_trainee_cannot_record_a_contact_attempt_on_a_real_lead(): void
    {
        $lead = $this->poolLead();

        $this->actingAs($this->makeUser('Trainee'))
            ->post(route('leads.attempt', $lead->id), ['outcome' => Lead::CONTACT_OUTCOMES[0]])
            ->assertForbidden();
    }

    public function test_a_trainee_cannot_convert_a_real_lead_they_hold_into_a_process(): void
    {
        Mail::fake();
        $trainee = $this->makeUser('Trainee');
        // Uma lead já na mão do Formando (apanhada antes desta correção, ou
        // criada por ele): converter criava um processo real.
        $lead = $this->poolLead([
            'pool_state'             => 'distributed',
            'owner_id'               => $trainee->id,
            'assigned_consultant_id' => $trainee->id,
        ]);

        $this->actingAs($trainee)
            ->post(route('leads.convert', $lead->id))
            ->assertForbidden();

        $this->assertNull($lead->fresh()->proposal_id);
        $this->assertFalse(Proposal::where('creator_id', $trainee->id)->exists());
    }
}
