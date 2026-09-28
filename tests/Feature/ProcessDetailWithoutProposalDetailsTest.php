<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100125 — um processo de crédito (business_sector_id = 2) SEM linha em
 * funding_proposals tem de abrir no detalhe, com a lista de titulares vazia,
 * em vez de rebentar com 500 ("Attempt to read property accountHolders on
 * null"). O caminho de escrita da mesma família (updateAccountHolder) tem de
 * responder 404, não 500.
 */
class ProcessDetailWithoutProposalDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('CreditTeamManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** Processo de crédito sem linha em funding_proposals (nem titulares). */
    private function fundingPendingStatus(): ProposalStatus
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    private function makeBareCreditProcess(User $creator, ?User $creditManager = null): Proposal
    {
        $status = $this->fundingPendingStatus();

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $creditManager?->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ])->fresh();
    }

    public function test_a_gc_opens_a_credit_process_without_funding_proposal_and_sees_no_holders(): void
    {
        $consultant = $this->userWithRole('Consultant');
        $gc = $this->userWithRole('CreditTeamManager');
        $proposal = $this->makeBareCreditProcess($consultant, $gc);

        $this->assertNull($proposal->proposalDetails, 'precondição: sem linha em funding_proposals');

        $response = $this->actingAs($gc)->get(route('process.detail', ['processId' => $proposal->number]));
        $response->assertOk();

        $page = $response->viewData('page');
        $this->assertSame('ProcessManagement/Detail', $page['component']);

        $props = json_decode(json_encode($page['props']), true);
        $this->assertSame([], $props['proposal']['fundingProposal']['accountHolders']);
        $this->assertNull($props['proposal']['fundingProposal']['id']);
        $this->assertSame([], $props['proposal']['rgpdConsentsByHolder']);
    }

    public function test_the_ceo_opens_the_same_process_by_id(): void
    {
        $ceo = $this->userWithRole('CEO');
        $proposal = $this->makeBareCreditProcess($ceo);

        $response = $this->actingAs($ceo)->get(route('process.detail', ['processId' => $proposal->id]));
        $response->assertOk();

        $props = json_decode(json_encode($response->viewData('page')['props']), true);
        $this->assertSame([], $props['proposal']['fundingProposal']['accountHolders']);
    }

    /**
     * O caminho exacto do cliente a 23/09: os processos de crédito do
     * QaAccountsSeeder (LF-100274) nasciam com `number` QA-C-…, na etapa «Novo»,
     * atribuídos ao próprio criador e SEM linha em funding_proposals. O CEO
     * abre-os a partir da lista da etapa (?from=stage&filter=Novo) e tem de
     * ver a página, com titulares vazios — não o 500 do log.
     *
     * Desde a LF-100332 o seeder cria a ficha e o titular, por isso este teste
     * fabrica ele próprio o processo sem ficha, com a forma exacta das linhas
     * que ficaram em dev antes disso (e de qualquer processo cuja ficha tenha
     * sido apagada). Não depende do seeder e não deve passar a depender.
     */
    public function test_the_ceo_opens_a_qa_seeded_credit_process_from_the_stage_list(): void
    {
        $ceo = $this->userWithRole('CEO');
        $consultant = $this->userWithRole('Consultant');
        $status = $this->fundingPendingStatus();

        $proposal = Proposal::create([
            'number'             => 'QA-C-' . $consultant->id . '-4',
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $consultant->id,
            'assigned_id'        => $consultant->id,
            'stage'              => 'Novo',
            'process_notes'      => 'Processo sintético criado por QaAccountsSeeder (LF-100274).',
        ])->fresh();

        $this->assertNull($proposal->proposalDetails, 'precondição: sem linha em funding_proposals');

        $response = $this->actingAs($ceo)->get(
            route('process.detail', ['processId' => $proposal->number, 'from' => 'stage', 'filter' => 'Novo'])
        );
        $response->assertOk();

        $props = json_decode(json_encode($response->viewData('page')['props']), true);
        $this->assertSame($proposal->number, $props['proposal']['number']);
        $this->assertSame('Novo', $props['proposal']['stage']);
        $this->assertSame([], $props['proposal']['fundingProposal']['accountHolders']);
        $this->assertNull($props['proposal']['fundingProposal']['id']);
        $this->assertSame([], $props['proposal']['rgpdConsentsByHolder']);
    }

    public function test_updating_a_holder_on_a_process_without_funding_proposal_is_a_404_not_a_500(): void
    {
        $ceo = $this->userWithRole('CEO');
        $proposal = $this->makeBareCreditProcess($ceo);

        $response = $this->actingAs($ceo)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => 999999]),
            ['name' => 'Titular Teste', 'email' => 'titular@example.com', 'phone' => '910000000']
        );

        $response->assertNotFound();
    }

    /**
     * Caso vizinho: a linha de funding_proposals EXISTE mas não tem nenhum
     * titular. O payload tem de trazer o id do detalhe e titulares vazios —
     * é o que distingue, no frontend, «sem ficha» de «sem titulares».
     */
    public function test_a_credit_process_whose_detail_row_has_no_holders_opens_with_an_empty_list(): void
    {
        $ceo = $this->userWithRole('CEO');
        $proposal = $this->makeBareCreditProcess($ceo);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 150000]);

        $response = $this->actingAs($ceo)->get(route('process.detail', ['processId' => $proposal->number]));
        $response->assertOk();

        $props = json_decode(json_encode($response->viewData('page')['props']), true);
        $this->assertSame($details->id, $props['proposal']['fundingProposal']['id']);
        $this->assertSame([], $props['proposal']['fundingProposal']['accountHolders']);
        $this->assertSame([], $props['proposal']['rgpdConsentsByHolder']);
    }

    /**
     * O 404 do updateAccountHolder não pode virar porta lateral: um titular
     * que existe mas pertence ao detalhe de OUTRO processo também é 404 (e
     * fica intacto), quer o processo alvo tenha detalhe quer não.
     */
    public function test_updating_a_holder_of_another_process_is_a_404_and_leaves_it_untouched(): void
    {
        $ceo = $this->userWithRole('CEO');

        $other = $this->makeBareCreditProcess($ceo);
        $otherDetails = FundingProposal::create(['proposal_id' => $other->id, 'requested_capital' => 90000]);
        $foreignHolder = new AccountHolder();
        $foreignHolder->forceFill([
            'funding_proposal_id' => $otherDetails->id,
            'name'                => 'Titular Alheio',
            'email'               => 'alheio@example.com',
            'phone_number'        => '910000001',
            'birth_date'          => '1980-01-01',
            'first_holder'        => true,
        ])->save();

        $payload = ['name' => 'Sequestrado', 'email' => 'sequestrado@example.com', 'phone' => '910000002'];

        // Alvo sem detalhe.
        $bare = $this->makeBareCreditProcess($ceo);
        $this->actingAs($ceo)
            ->patch(route('process.update-holder', ['proposalId' => $bare->id, 'holderId' => $foreignHolder->id]), $payload)
            ->assertNotFound();

        // Alvo com detalhe mas sem esse titular.
        $target = $this->makeBareCreditProcess($ceo);
        FundingProposal::create(['proposal_id' => $target->id, 'requested_capital' => 120000]);
        $this->actingAs($ceo)
            ->patch(route('process.update-holder', ['proposalId' => $target->id, 'holderId' => $foreignHolder->id]), $payload)
            ->assertNotFound();

        $this->assertSame('Titular Alheio', $foreignHolder->fresh()->name);
    }
}
