<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use Database\Seeders\ProposalStatusSeeder;

/** #17 insurer_proposals_stalled (Qd a: 7 dias, «Pendente…» menos a validação). */
class InsurerProposalsStalledProviderTest extends NeedsYouTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProposalStatusSeeder::class);
    }

    private function insurance(string $slug, int $daysSinceChange, bool $withHistory = false): Proposal
    {
        $status = ProposalStatus::where('slug', $slug)->firstOrFail();
        $proposal = Proposal::factory()->insurance()->create(['proposal_status_id' => $status->id]);
        $this->rawUpdate('proposals', $proposal->id, ['updated_at' => now()->subDays($daysSinceChange)]);
        if ($withHistory) {
            ProposalStatusHistory::forceCreate(['proposal_id' => $proposal->id, 'proposal_status_id' => $status->id, 'created_at' => now()->subDays($daysSinceChange), 'updated_at' => now()]);
        }

        return $proposal;
    }

    public function test_company_wide_back_office_roles_count_the_stalled_pending_proposals(): void
    {
        $this->insurance('insurance-pending-elements', 10);
        $this->insurance('insurance-pending-payment', 8, withHistory: true);
        $this->insurance('insurance-pending-generic', 2, withHistory: true);  // recente
        $this->insurance('insurance-pending-validation', 30);              // validação interna: fora
        $this->insurance('insurance-approved', 30);                        // aprovada: fora

        // A coluna velha com um histórico recente: manda o histórico.
        $moved = $this->insurance('insurance-pending-medica', 20);
        ProposalStatusHistory::forceCreate(['proposal_id' => $moved->id, 'proposal_status_id' => $moved->proposal_status_id, 'created_at' => now()->subDay(), 'updated_at' => now()]);

        foreach (['CEO', 'FinancialDirector', 'AdministrativeCoordinator'] as $role) {
            $group = $this->group($this->user($role), 'insurer_proposals_stalled');
            $this->assertNotNull($group, $role);
            $this->assertSame(2, $group->count, $role);
            $this->assertSame('2 propostas paradas na seguradora há mais de 7 dias', $group->items[0]->title);
            $this->assertSame(route('proposal.review', ['status_id' => ProposalStatus::PENDING_FILTER_VALUE]), $group->items[0]->url);
        }

        foreach (['Consultant', 'Coordinator', 'TeamDirector', 'CreditTeamManager'] as $role) {
            $this->assertNoItem($this->user($role), 'insurer_proposals_stalled', $role);
        }
        $this->assertNoItem($this->user('CEO', ['can_access_insurance' => false]), 'insurer_proposals_stalled', 'Só-crédito não entra na área de seguros.');
    }
}
