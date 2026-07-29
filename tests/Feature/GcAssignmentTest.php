<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-148 — permissions of the "Atribuir Gestor(a) de Crédito" endpoint
 * (POST /processos/{id}/gestora-credito).
 *
 * CEO and CreditManager assign anywhere; a JuniorDistrictDirector only inside
 * his own supervisor-chain structure; everyone else is rejected. Targets must
 * be either a Gestor(a) de Crédito or the Super Gestor(a) de Crédito — an empty
 * value hands the process back to the Super Gestor(a) rather than clearing it.
 */
class GcAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;
    private User $superGc;
    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'CEO',
            'CreditManager',
            'CreditTeamManager',
            'JuniorDistrictDirector',
            'TeamDirector',
            'Consultant',
        ] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->gc = $this->makeUser('CreditTeamManager');
        // Exactly one CreditManager: ProcessAssignmentService::superCreditManager()
        // deliberately returns null when the role is vacant or shared, and the
        // "hand back to the Super Gestor(a)" path depends on it resolving.
        $this->superGc = $this->makeUser('CreditManager');
    }

    private function makeUser(string $role, ?int $supervisorId = null): User
    {
        $user = User::factory()->create($supervisorId ? ['supervisor_id' => $supervisorId] : []);
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator): Proposal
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
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    private function assignUrl(Proposal $proposal): string
    {
        return "/processos/{$proposal->id}/gestora-credito";
    }

    public function test_ceo_can_assign_gc_anywhere(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $response = $this->actingAs($ceo)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->gc->id,
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame($this->gc->id, $proposal->fresh()->credit_manager_id);

        // Audit trail written (who assigned, old → new GC).
        $this->assertTrue(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', 'Gestor(a) de Crédito alterada de %')
                ->exists()
        );
    }

    public function test_credit_manager_can_assign_and_hand_back(): void
    {
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($this->superGc)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->gc->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->gc->id, $proposal->fresh()->credit_manager_id);

        // An empty value hands the process back to the Super Gestor(a) — inside the
        // app a credit process always has an owner, so this is a reassignment and
        // never a clear. NULL is reserved for staff-created processes awaiting a
        // triage decision; since 2026-07-29 website submissions start assigned.
        $this->actingAs($this->superGc)->post($this->assignUrl($proposal), [
            'credit_manager_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->superGc->id, $proposal->fresh()->credit_manager_id);
    }

    public function test_super_gestora_is_a_valid_target(): void
    {
        $ceo = $this->makeUser('CEO');
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($ceo)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->superGc->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->superGc->id, $proposal->fresh()->credit_manager_id);
    }

    public function test_ddj_can_assign_inside_own_structure(): void
    {
        $ddj = $this->makeUser('JuniorDistrictDirector');
        $consultant = $this->makeUser('Consultant', $ddj->id);
        $proposal = $this->makeCreditProposal($consultant);

        $response = $this->actingAs($ddj)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->gc->id,
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame($this->gc->id, $proposal->fresh()->credit_manager_id);
    }

    public function test_ddj_cannot_assign_outside_own_structure(): void
    {
        $ddj = $this->makeUser('JuniorDistrictDirector');
        $foreignConsultant = $this->makeUser('Consultant'); // no supervisor link to the DDJ
        $proposal = $this->makeCreditProposal($foreignConsultant);

        $response = $this->actingAs($ddj)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->gc->id,
        ]);

        $response->assertStatus(403);
        $this->assertNull($proposal->fresh()->credit_manager_id);
    }

    public function test_consultant_cannot_assign(): void
    {
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $response = $this->actingAs($consultant)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $this->gc->id,
        ]);

        // The role middleware bounces unauthorized roles to the homepage.
        $response->assertRedirect(route('homepage'));
        $this->assertNull($proposal->fresh()->credit_manager_id);
    }

    public function test_target_must_be_a_gc_or_the_super_gestora(): void
    {
        $ceo = $this->makeUser('CEO');
        $notAGc = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($notAGc);

        $response = $this->actingAs($ceo)->post($this->assignUrl($proposal), [
            'credit_manager_id' => $notAGc->id,
        ]);

        $response->assertSessionHasErrors('credit_manager_id');
        $this->assertNull($proposal->fresh()->credit_manager_id);
    }
}
