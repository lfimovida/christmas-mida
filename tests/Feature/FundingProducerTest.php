<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\ProcessAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who earns the production commission on a credit process.
 *
 * Resolved once, at deed time, and frozen into fundings.user_id — nothing in
 * the app can change it afterwards, so getting it right here is the whole game.
 *
 *     Responsável   — if eligible AND not the Gestor(a) de Crédito
 *     else Criador  — if eligible (the Gestor(a) de Crédito DOES count here)
 *     else nobody
 */
class FundingProducerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO',
            'CreditManager',
            'CreditTeamManager',
            'AdministrativeCoordinator',
            'TeamDirector',
            'Consultant',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProposal(?User $creator, ?User $responsible = null, ?User $gc = null): Proposal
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
            'creator_id'         => $creator?->id,
            'assigned_id'        => $responsible?->id,
            'credit_manager_id'  => $gc?->id,
            'stage'              => 'Escriturado',
            'priority'           => 'media',
        ]);
    }

    public function test_responsavel_takes_priority_over_the_creator(): void
    {
        $creator = $this->makeUser('Consultant');
        $responsible = $this->makeUser('Consultant');

        $proposal = $this->makeProposal($creator, $responsible);

        $this->assertSame($responsible->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    /**
     * The fallback that stops a reassignment from destroying commission: moving
     * a process to somebody who cannot be paid must not take it away from a
     * creator who can.
     */
    public function test_falls_back_to_the_creator_when_the_responsavel_cannot_earn(): void
    {
        $creator = $this->makeUser('Consultant');
        $superGc = $this->makeUser('CreditManager');

        $proposal = $this->makeProposal($creator, $superGc);

        $this->assertSame($creator->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    /**
     * The Gestor(a) de Crédito is a legitimate Responsável — she follows the
     * case — but naming her must not move production off the consultant who
     * sourced it, which would also hand her the 0.25% fee on the same deed.
     */
    public function test_gestora_de_credito_as_responsavel_does_not_take_the_production(): void
    {
        $creator = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeProposal($creator, $gc, $gc);

        $this->assertSame($creator->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    /**
     * ...but her own business is still hers. Confirmed with L&F on 2026-07-29:
     * sourcing and case management are two jobs and both are paid.
     */
    public function test_gestora_de_credito_keeps_the_production_of_what_she_created(): void
    {
        $gc = $this->makeUser('CreditTeamManager');

        $proposal = $this->makeProposal($gc, null, $gc);

        $this->assertSame($gc->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    public function test_creator_alone_earns_when_there_is_no_responsavel(): void
    {
        $creator = $this->makeUser('Consultant');

        $proposal = $this->makeProposal($creator);

        $this->assertSame($creator->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    /**
     * The 1.142.550 € case: an internal registers in their own name and the
     * commission engine never runs for their role.
     */
    public function test_nobody_earns_when_neither_side_is_eligible(): void
    {
        $creator = $this->makeUser('CreditManager');
        $responsible = $this->makeUser('AdministrativeCoordinator');

        $proposal = $this->makeProposal($creator, $responsible);

        $this->assertNull(ProcessAssignmentService::fundingProducerId($proposal));
    }

    /** A website submission that reached the deed with nobody named. */
    public function test_nobody_earns_when_there_is_neither_creator_nor_responsavel(): void
    {
        $proposal = $this->makeProposal(null);

        $this->assertNull(ProcessAssignmentService::fundingProducerId($proposal));
    }

    /** A website submission that a consultant picked up before the deed. */
    public function test_website_process_earns_for_the_responsavel_named_on_it(): void
    {
        $responsible = $this->makeUser('Consultant');

        $proposal = $this->makeProposal(null, $responsible);

        $this->assertSame($responsible->id, ProcessAssignmentService::fundingProducerId($proposal));
    }

    /**
     * The financeira may correct the producer at deed time, but only among
     * people already on the process — so a correction cannot become an
     * arbitrary attribution.
     *
     * LF-100136: this case still asserted that the Gestor(a) de Crédito is
     * offered in the dropdown. That stopped being true on 2026-07-29, point 2
     * of the client review (62d9504ab): "A Gestora de Crédito is no longer
     * offered in the producer dropdown — it contradicted the rule that
     * following a case does not absorb production." The service change shipped;
     * this assertion was never updated with it, and the failure has been
     * sitting in the chronic red bucket ever since. Flipped to assert the
     * decision that was actually taken, so the dropdown is now guarded against
     * a silent regression back to the old behaviour.
     */
    public function test_producer_choices_are_limited_to_eligible_people_on_the_process(): void
    {
        $creator = $this->makeUser('Consultant');
        $responsible = $this->makeUser('TeamDirector');
        $gc = $this->makeUser('CreditTeamManager');
        $superGc = $this->makeUser('CreditManager');
        $stranger = $this->makeUser('Consultant');

        $proposal = $this->makeProposal($creator, $responsible, $gc);
        $choices = ProcessAssignmentService::eligibleProducerChoices($proposal);

        $this->assertArrayHasKey($creator->id, $choices);
        $this->assertArrayHasKey($responsible->id, $choices);
        $this->assertArrayNotHasKey($gc->id, $choices, 'Managing the case does not absorb production: the Gestor(a) de Crédito is not offered (client decision 2026-07-29)');
        $this->assertArrayNotHasKey($stranger->id, $choices, 'Somebody unrelated to the process must never be offered');
        $this->assertArrayNotHasKey($superGc->id, $choices, 'A role the commission engine never runs for must never be offered');
    }
}
