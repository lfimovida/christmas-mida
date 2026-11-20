<?php

namespace Tests\Feature;

use App\Models\ProposalDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1909 — «Rascunhos de Propostas» works on the FIRST visit of a new
 * session. The account drafts (LF-324) live in proposal_drafts, so listing,
 * restoring, importing and deleting must not need the wizard session
 * (`proposal`). Before the fix EnsureProposalSessionExists sent every one of
 * them to «Emitir Proposta» with «A sessão da proposta expirou» until the
 * sector page had created the session (Vitor, DEV, 19/11/2026).
 *
 * Every test here starts WITHOUT a `proposal` session on purpose:
 * ProposalDraftAccountTest always seeds one, which is how this stayed hidden.
 */
class ProposalDraftsWithoutWizardSessionTest extends TestCase
{
    use RefreshDatabase;

    private const EXPIRED = 'A sessão da proposta expirou. Por favor, recomece.';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    /** @return array<string, mixed> */
    private function fundingDraft(): array
    {
        return [
            'current_route' => 'proposal.first-holder',
            'steps' => [
                'proposal.business-sector' => ['business_sector' => 2],
                'proposal.first-holder' => ['name' => 'Joana Teste', 'nif' => '232145678'],
            ],
        ];
    }

    public function test_the_first_visit_of_a_new_session_lists_the_drafts(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->fundingDraft());

        $this->actingAs($owner);
        $this->assertFalse(session()->has('proposal'), 'premise: no wizard session');

        $this->get(route('proposal.drafts'))
            ->assertOk()
            ->assertSessionMissing('error')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Proposal/Drafts')
                ->has('drafts', 1)
                ->where('drafts.0.id', $draft->id));
    }

    public function test_a_draft_restores_in_a_new_session(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->fundingDraft());

        $this->actingAs($owner)
            ->post(route('proposal.restore-draft', $draft->id))
            ->assertRedirect(route('proposal.first-holder'))
            ->assertSessionMissing('error');

        $this->assertSame('Joana Teste', session('proposal.steps')['proposal.first-holder']['name']);
    }

    public function test_a_draft_is_deleted_in_a_new_session(): void
    {
        $owner = $this->consultant();
        $draft = ProposalDraft::saveFor($owner->id, $this->fundingDraft());

        $this->actingAs($owner)
            ->delete(route('proposal.drafts.destroy', $draft->id))
            ->assertRedirect(route('proposal.drafts'));

        $this->assertNull($draft->fresh());
    }

    public function test_an_old_browser_draft_is_imported_in_a_new_session(): void
    {
        $owner = $this->consultant();

        $id = $this->actingAs($owner)
            ->postJson(route('proposal.drafts.import'), ['draft_data' => $this->fundingDraft()])
            ->assertOk()
            ->json('id');

        $this->assertSame($owner->id, (int) ProposalDraft::findOrFail($id)->user_id);
    }

    public function test_someone_elses_draft_is_still_a_404_without_a_session(): void
    {
        $draft = ProposalDraft::saveFor($this->consultant()->id, $this->fundingDraft());

        $this->actingAs($this->consultant())
            ->post(route('proposal.restore-draft', $draft->id))
            ->assertNotFound();
        $this->delete(route('proposal.drafts.destroy', $draft->id))
            ->assertNotFound();

        $this->assertNotNull($draft->fresh());
        $this->assertFalse(session()->has('proposal'));
    }

    public function test_saving_a_draft_and_the_wizard_steps_still_need_the_session(): void
    {
        $this->actingAs($this->consultant());

        $this->postJson(route('proposal.drafts.store'), [])
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionHas('error', self::EXPIRED);
        $this->assertSame(0, ProposalDraft::query()->count());

        $this->get(route('proposal.first-holder'))
            ->assertRedirect(route('proposal.business-sector'))
            ->assertSessionHas('error', self::EXPIRED);
    }
}
