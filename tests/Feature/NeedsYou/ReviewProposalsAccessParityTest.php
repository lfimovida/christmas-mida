<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Proposal;
use App\Models\User;
use App\Support\ReviewProposalsAccess;

/**
 * LF-1710 (revisão t41) — o âmbito que o motor «Precisa de ti» usa para as
 * propostas paradas na seguradora é o MESMO que «Rever Propostas» entrega aos
 * papéis da empresa inteira. Sem este teste a cópia derivava em silêncio e o
 * número da home deixava de bater com a lista que o botão abre.
 */
class ReviewProposalsAccessParityTest extends NeedsYouTestCase
{
    /** @return list<int> */
    private function listedIds(User $viewer): array
    {
        $ids = null;
        $this->actingAs($viewer)->get(route('proposal.review', [
            'start_date' => now()->subYears(2)->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['proposals'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            });

        return $ids;
    }

    public function test_company_wide_roles_get_the_same_proposals_as_the_review_screen(): void
    {
        $consultantA = $this->user('Consultant');
        $consultantB = $this->user('Consultant');
        $ceo = $this->user('CEO');

        $seeded = [
            Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultantA->id]),
            Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultantB->id, 'assigned_id' => $consultantA->id]),
            Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $ceo->id]),
        ];
        // Crédito não entra em «Rever Propostas» (só seguros).
        $credit = Proposal::factory()->credit()->create(['creator_id' => $consultantA->id]);

        foreach (['CEO', 'FinancialDirector', 'AdministrativeCoordinator'] as $role) {
            $viewer = $this->user($role);

            $fromHelper = ReviewProposalsAccess::proposalsQuery($viewer)->pluck('proposals.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $fromScreen = $this->listedIds($viewer);

            $this->assertNotEmpty($fromScreen, "{$role}: premissa, a lista tem propostas");
            $this->assertSame($fromScreen, $fromHelper, "{$role}: o motor e o ecrã têm de contar as mesmas propostas");
            $this->assertNotContains($credit->id, $fromHelper);
            $this->assertEmpty(array_diff(collect($seeded)->pluck('id')->all(), $fromHelper), "{$role}: vê a empresa inteira");
        }
    }

    public function test_roles_outside_the_company_wide_branch_get_nothing_from_the_helper(): void
    {
        $consultant = $this->user('Consultant');
        Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id]);

        foreach (['Consultant', 'TeamDirector', 'Coordinator', 'Trainee'] as $role) {
            $this->assertSame(0, ReviewProposalsAccess::proposalsQuery($this->user($role))->count(), $role);
        }
    }
}
