<?php

namespace Tests\Feature;

use App\Models\BusinessPartner;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100085 — "a criação do Parceiro de Negócio como contacto é feita pelo
 * consultor, para que este possa depois enviar notas para o mesmo".
 *
 * The note-sending half already worked: that recipient checkbox is gated on the
 * process having a partner, not on the actor's role. What was missing was the
 * creation gate — only CreditTeamManager/CreditManager/CEO could associate one,
 * so a consultant could never get a partner onto his own process and therefore
 * could never send him notes.
 */
class BusinessPartnerConsultantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    private function makeProposal(?User $creator = null): Proposal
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
            'stage'              => 'Documentos requisitados',
            'priority'           => 'media',
        ]);
    }

    private function associate(User $actor, Proposal $proposal, array $payload)
    {
        return $this->actingAs($actor)
            ->post(route('process.update-business-partner', ['id' => $proposal->id]), $payload);
    }

    public function test_consultant_can_create_a_partner_on_his_own_process(): void
    {
        $consultant = $this->consultant();
        $proposal = $this->makeProposal($consultant);

        $this->associate($consultant, $proposal, [
            'new_partner' => [
                'name'  => 'Imobiliária Teste',
                'email' => 'parceiro@example.invalid',
                'phone' => '910000000',
            ],
        ])->assertRedirect();

        $partner = BusinessPartner::where('email', 'parceiro@example.invalid')->first();

        $this->assertNotNull($partner);
        $this->assertSame('Imobiliária Teste', $partner->name);
        $this->assertSame($partner->id, $proposal->fresh()->business_partner_id);
    }

    public function test_consultant_assigned_to_a_process_he_did_not_create_can_also_associate(): void
    {
        $consultant = $this->consultant();
        $proposal = $this->makeProposal();
        $proposal->forceFill(['assigned_id' => $consultant->id])->save();

        $this->associate($consultant, $proposal, [
            'new_partner' => ['name' => 'Parceiro', 'email' => 'atribuido@example.invalid'],
        ])->assertRedirect();

        $this->assertNotNull($proposal->fresh()->business_partner_id);
    }

    /**
     * The scope is the whole point: widening the gate must not let a consultant
     * touch somebody else's process.
     */
    public function test_consultant_is_forbidden_on_another_consultants_process(): void
    {
        $owner = $this->consultant();
        $intruder = $this->consultant();
        $proposal = $this->makeProposal($owner);

        $this->associate($intruder, $proposal, [
            'new_partner' => ['name' => 'Parceiro', 'email' => 'intruso@example.invalid'],
        ])->assertForbidden();

        $this->assertNull($proposal->fresh()->business_partner_id);
        $this->assertDatabaseMissing('business_partners', ['email' => 'intruso@example.invalid']);
    }

    public function test_credit_team_keeps_access_to_any_process(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $proposal = $this->makeProposal($this->consultant());

        $this->associate($ceo, $proposal, [
            'new_partner' => ['name' => 'Parceiro CEO', 'email' => 'ceo-partner@example.invalid'],
        ])->assertRedirect();

        $this->assertNotNull($proposal->fresh()->business_partner_id);
    }

    /**
     * The contacts memory is the reason the card exists: associating "the same"
     * partner on a second process must reuse the contact, not duplicate it.
     */
    public function test_the_same_partner_is_reused_across_processes(): void
    {
        $consultant = $this->consultant();
        $first = $this->makeProposal($consultant);
        $second = $this->makeProposal($consultant);

        $this->associate($consultant, $first, [
            'new_partner' => ['name' => 'Imobiliária Teste', 'email' => 'memoria@example.invalid'],
        ])->assertRedirect();

        $this->associate($consultant, $second, [
            'new_partner' => ['name' => 'Imobiliária Teste', 'email' => 'memoria@example.invalid'],
        ])->assertRedirect();

        $this->assertSame(1, BusinessPartner::where('email', 'memoria@example.invalid')->count());
        $this->assertSame(
            $first->fresh()->business_partner_id,
            $second->fresh()->business_partner_id
        );
    }

    /**
     * A consultant may pick from the whole contacts memory, not only partners he
     * introduced — that reuse is what the card's last sentence asks for.
     */
    public function test_consultant_can_pick_an_existing_partner_created_by_somebody_else(): void
    {
        $partner = BusinessPartner::create([
            'name'  => 'Parceiro Existente',
            'email' => 'existente@example.invalid',
        ]);

        $consultant = $this->consultant();
        $proposal = $this->makeProposal($consultant);

        $this->associate($consultant, $proposal, ['business_partner_id' => $partner->id])
            ->assertRedirect();

        $this->assertSame($partner->id, $proposal->fresh()->business_partner_id);
    }

    /**
     * The association is audited whoever makes it — a consultant-made one must
     * leave the same trail as a CEO-made one.
     */
    public function test_consultant_association_is_audited(): void
    {
        $consultant = $this->consultant();
        $proposal = $this->makeProposal($consultant);

        $this->associate($consultant, $proposal, [
            'new_partner' => ['name' => 'Parceiro Auditado', 'email' => 'auditado@example.invalid'],
        ])->assertRedirect();

        $this->assertDatabaseHas('proposal_status_histories', [
            'proposal_id' => $proposal->id,
            'user_id'     => $consultant->id,
        ]);
    }
}
