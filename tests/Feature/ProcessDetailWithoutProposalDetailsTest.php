<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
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
    private function makeBareCreditProcess(User $creator, ?User $creditManager = null): Proposal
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
}
