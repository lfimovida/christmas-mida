<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1124 (Francisco, 28/08) — o DONO do processo (quem o submeteu) pode
 * associar o Parceiro de Negócio, seja qual for o papel. Os limites dos
 * restantes mantêm-se. Testa a decisão (canAssignBusinessPartner) directamente.
 */
class BusinessPartnerOwnerGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function proposal(?User $creator, ?User $assigned = null): Proposal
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
            'assigned_id'        => $assigned?->id,
            'stage'              => 'Documentos requisitados',
            'priority'           => 'media',
        ]);
    }

    private function can(User $actor, Proposal $proposal): bool
    {
        $this->actingAs($actor);
        $m = new \ReflectionMethod(ProcessManagementController::class, 'canAssignBusinessPartner');
        $m->setAccessible(true);

        return $m->invoke(app(ProcessManagementController::class), $proposal);
    }

    public function test_owner_of_any_role_may_assign_the_partner(): void
    {
        $director = $this->user('TeamDirector');

        $this->assertTrue($this->can($director, $this->proposal($director)));
    }

    public function test_non_owner_who_was_refused_is_still_refused(): void
    {
        $director = $this->user('TeamDirector');
        $other = $this->user('Consultant');

        // Não é dono; ser apenas o atribuído também não dá permissão a quem não é consultor.
        $this->assertFalse($this->can($director, $this->proposal($other)));
        $this->assertFalse($this->can($director, $this->proposal($other, $director)));
        // Sem criador registado ninguém ganha por acaso.
        $this->assertFalse($this->can($director, $this->proposal(null)));
    }

    public function test_previously_allowed_roles_keep_access(): void
    {
        $creator = $this->user('Consultant');
        $proposal = $this->proposal($creator);

        $this->assertTrue($this->can($this->user('CreditManager'), $proposal));
        $this->assertTrue($this->can($creator, $proposal));
        $this->assertFalse($this->can($this->user('Consultant'), $proposal));
    }
}
