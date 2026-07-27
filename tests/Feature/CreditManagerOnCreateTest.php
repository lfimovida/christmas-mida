<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProcessAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-148 — which Gestor(a) de Crédito a credit process starts with.
 *
 * Only someone who is herself a credit manager keeps the process she creates.
 * Everyone else creates it unassigned, so that assigning stays a deliberate act
 * by the CEO, the Super Gestor(a) or the DDJ of the structure — and unassigned
 * processes surface in the "Por atribuir" queue instead of silently landing on
 * somebody's desk.
 */
class CreditManagerOnCreateTest extends TestCase
{
    use RefreshDatabase;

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
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_gestora_de_credito_keeps_her_own_process(): void
    {
        $gc = $this->makeUser('CreditTeamManager');

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($gc));
    }

    public function test_super_gestora_keeps_her_own_process(): void
    {
        $superGc = $this->makeUser('CreditManager');

        $this->assertSame($superGc->id, ProcessAssignmentService::creditManagerOnCreate($superGc));
    }

    /**
     * The roles that may assign a GC afterwards do NOT get one on creation —
     * assigning is the deliberate act, creating is not.
     */
    public function test_other_roles_create_without_a_gestora(): void
    {
        foreach (['CEO', 'JuniorDistrictDirector', 'TeamDirector', 'Consultant'] as $role) {
            $user = $this->makeUser($role);

            $this->assertNull(
                ProcessAssignmentService::creditManagerOnCreate($user),
                "{$role} should not become the Gestor(a) de Crédito on creation"
            );
        }
    }

    /**
     * Both creation flows resolve the creator first (the agent picked in
     * "Associar Agente" when there is one), so a CEO creating on behalf of a GC
     * hands her the process — creator, responsible and GC stay consistent.
     */
    public function test_resolved_creator_wins_over_who_submitted(): void
    {
        $this->makeUser('CEO');
        $gc = $this->makeUser('CreditTeamManager');

        $this->assertSame($gc->id, ProcessAssignmentService::creditManagerOnCreate($gc));
    }

    public function test_public_website_submission_has_no_creator_and_no_gestora(): void
    {
        $this->assertNull(ProcessAssignmentService::creditManagerOnCreate(null));
    }
}
